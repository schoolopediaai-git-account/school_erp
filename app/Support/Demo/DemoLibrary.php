<?php

namespace App\Support\Demo;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Library\Library;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Models\Student;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibrarySetupService;
use Database\Seeders\LibrarySeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Library lending for about 30% of the students, through the circulation
 * service with the clock wound back to each day - so every issue, return,
 * event and copy state is what the counter would have written (demo data
 * only).
 *
 *   - the school's first library is used; one is made only when there is none;
 *   - it gets books from the demo catalogue (LibrarySeeder's lists) until it
 *     has at least 40 titles, two copies each;
 *   - each borrower takes one book: about half have returned it (a few
 *     late), 30% have it and it is not due yet, 20% have it overdue.
 *
 * A student who has ever borrowed from that library is left alone.
 */
final class DemoLibrary
{
    public const BOOKS = 'library_book_ids';

    public const ISSUES = 'library_issue_ids';

    public const MEMBERS = 'library_member_ids';

    public const LIBRARY = 'library_ids';

    private const TITLES = 40;

    public function __construct(
        private readonly LibraryBookService $books,
        private readonly LibraryCirculationService $circulation,
        private readonly LibraryMembershipService $members,
        private readonly LibrarySetupService $setup,
    ) {}

    /** @return array<string, array{created: int, skipped: int, note: string}> */
    public function fill(AcademicSession $session, DemoManifest $manifest, callable $warn): array
    {
        $clock = Carbon::getTestNow();

        try {
            $library = $this->library($manifest);
            $books = $this->catalogue($library, $manifest);
            $issues = $this->lending($library, $session, $manifest, $warn);
        } finally {
            Carbon::setTestNow($clock);
        }

        return ['library books' => $books, 'library issues' => $issues];
    }

    /** Take away the lending, members, books and library this command made. */
    public function remove(DemoManifest $manifest): int
    {
        $issueIds = array_map('intval', $manifest->get(self::ISSUES));
        $bookIds = array_map('intval', $manifest->get(self::BOOKS));
        $memberIds = array_map('intval', $manifest->get(self::MEMBERS));
        $libraryIds = array_map('intval', $manifest->get(self::LIBRARY));
        $removed = 0;

        DB::transaction(function () use ($issueIds, $bookIds, $memberIds, $libraryIds, &$removed) {
            // An issue a fine was charged on stays: the fine is money.
            $fined = DB::table('library_fines')->whereIn('library_issue_id', $issueIds ?: [0])->pluck('library_issue_id')->map(fn ($id) => (int) $id)->all();
            $issueIds = array_values(array_diff($issueIds, $fined));
            $copyIds = DB::table('library_issues')->whereIn('id', $issueIds ?: [0])->pluck('library_copy_id')->all();

            DB::table('library_issue_events')->whereIn('library_issue_id', $issueIds ?: [0])->delete();
            $removed += DB::table('library_issues')->whereIn('id', $issueIds ?: [0])->delete();

            // Copies of the school's own books go back on the shelf.
            DB::table('library_copies')->whereIn('id', $copyIds ?: [0])->whereNotIn('library_book_id', $bookIds ?: [0])
                ->update(['status' => LibraryCopy::STATUS_AVAILABLE, 'updated_at' => now()]);

            $usedBooks = DB::table('library_copies')->whereIn('library_book_id', $bookIds ?: [0])
                ->whereIn('id', DB::table('library_issues')->select('library_copy_id'))
                ->pluck('library_book_id')->map(fn ($id) => (int) $id)->all();
            $bookIds = array_values(array_diff($bookIds, $usedBooks));
            DB::table('library_copies')->whereIn('library_book_id', $bookIds ?: [0])->delete();
            $removed += DB::table('library_books')->whereIn('id', $bookIds ?: [0])->delete();

            $removed += DB::table('library_members')->whereIn('id', $memberIds ?: [0])
                ->whereNotIn('id', DB::table('library_issues')->select('library_member_id'))
                ->delete();

            foreach ($libraryIds as $id) {
                if (DB::table('library_books')->where('library_id', $id)->doesntExist()) {
                    DB::table('library_classes')->where('library_id', $id)->delete();
                    DB::table('library_staff')->where('library_id', $id)->delete();
                    DB::table('libraries')->where('id', $id)->delete();
                }
            }
        });

        foreach ([self::ISSUES, self::BOOKS, self::MEMBERS, self::LIBRARY] as $key) {
            $manifest->forget($key);
        }

        return $removed;
    }

    private function library(DemoManifest $manifest): Library
    {
        $library = Library::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->first();

        if ($library !== null) {
            return $library;
        }

        $library = $this->setup->save(null, ['name' => 'School Library', 'code' => 'L', ...Library::RULE_DEFAULTS, 'is_active' => true], [], []);
        $manifest->add(self::LIBRARY, [$library->id]);

        return $library;
    }

    /** @return array{created: int, skipped: int, note: string} */
    private function catalogue(Library $library, DemoManifest $manifest): array
    {
        $have = $library->books()->pluck('title')->map(fn ($t) => mb_strtolower((string) $t))->all();

        if (count($have) >= self::TITLES) {
            return ['created' => 0, 'skipped' => count($have), 'note' => $library->name.' has its own books'];
        }

        $made = [];
        $rack = 0;

        foreach ([...LibrarySeeder::primaryBooks(), ...LibrarySeeder::seniorBooks()] as [$title, $author, $category, $language, $price]) {
            if (count($have) + count($made) >= self::TITLES) {
                break;
            }

            if (in_array(mb_strtolower($title), $have, true)) {
                continue;
            }

            $book = $this->books->save(null, [
                'library_id' => $library->id,
                'title' => $title,
                'author' => $author,
                'category_code' => $category,
                'language_code' => $language,
                'rack' => 'R-'.(1 + intdiv($rack++, 10)),
                'price' => $price,
                'published_year' => 2000 + crc32($title) % 25,
            ]);

            $this->books->addCopies($book, 2, [], Carbon::parse('2025-06-01')->toDateString());
            $made[] = $book->id;
        }

        $manifest->add(self::BOOKS, $made);

        return ['created' => count($made), 'skipped' => count($have), 'note' => $library->name.', 2 copies each'];
    }

    /** @return array{created: int, skipped: int, note: string} */
    private function lending(Library $library, AcademicSession $session, DemoManifest $manifest, callable $warn): array
    {
        $today = Carbon::today();
        $start = Carbon::parse($session->starts_on)->startOfDay();
        $loan = max(1, (int) $library->loan_days);

        $borrowed = LibraryIssue::query()->where('library_issues.library_id', $library->id)
            ->join('library_members', 'library_members.id', '=', 'library_issues.library_member_id')
            ->whereNotNull('library_members.student_id')
            ->distinct()
            ->pluck('library_members.student_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $students = Student::query()
            ->whereIn('id', Enrollment::query()->where('academic_session_id', $session->id)->where('status', 'ACTIVE')->select('student_id'))
            ->where('status', 'ACTIVE')
            ->orderBy('id')
            ->get()
            ->filter(fn (Student $s) => crc32('library-'.$s->id) % 100 < 30)
            ->values();

        $skipped = $students->filter(fn (Student $s) => in_array($s->id, $borrowed, true))->count();
        $students = $students->reject(fn (Student $s) => in_array($s->id, $borrowed, true))->values();

        // What happens to each lending, and when it went out.
        $plans = $students->map(function (Student $student) use ($today, $start, $loan) {
            $roll = crc32('library-fate-'.$student->id) % 100;
            $h = intdiv(crc32('library-day-'.$student->id), 100);

            [$fate, $daysAgo, $keptFor] = match (true) {
                $roll < 50 => ['returned', $loan + 10 + $h % 120, $h % 100 < 80 ? 3 + $h % ($loan - 1 ?: 1) : $loan + 1 + $h % 10],
                $roll < 80 => ['out', $h % max(1, $loan - 1), null],
                default => ['overdue', $loan + 2 + $h % 30, null],
            };

            $issuedOn = $today->copy()->subDays($daysAgo)->max($start);

            return ['student' => $student, 'fate' => $fate, 'on' => $issuedOn, 'kept' => $keptFor];
        })->sortBy(fn (array $p) => $p['on']->timestamp)->values();

        // Copies for the books still out are kept apart from the ones that go and come back,
        // so no copy is with two people at once in the history.
        $copies = LibraryCopy::query()->where('library_id', $library->id)->where('status', LibraryCopy::STATUS_AVAILABLE)->orderBy('id')->pluck('id')->all();
        $open = $plans->where('fate', '!=', 'returned')->count();
        $forOpen = array_slice($copies, 0, $open);
        $forReturned = array_values(array_slice($copies, $open));
        $returnedAt = [];

        $made = [];
        $members = [];
        $counts = ['returned' => 0, 'out' => 0, 'overdue' => 0];
        $memberIdsBefore = LibraryMember::query()->where('library_id', $library->id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        foreach ($plans as $i => $plan) {
            $returned = $plan['fate'] === 'returned';
            $copyId = $returned ? $this->freeCopy($forReturned, $returnedAt, $plan['on']) : array_shift($forOpen);

            if ($copyId === null) {
                $warn('Library: not enough copies on the shelf for every borrower.');

                break;
            }

            try {
                Carbon::setTestNow($plan['on']->copy()->setTime(10, 15 + $i % 40));
                $member = $this->members->memberFor($library, $plan['student']);

                if ($member->status !== LibraryMember::STATUS_ACTIVE) {
                    continue;
                }

                $issue = $this->circulation->issue($member, [LibraryCopy::query()->findOrFail($copyId)])->first();
                $made[] = $issue->id;
                $members[] = $member->id;

                if ($returned) {
                    $back = $plan['on']->copy()->addDays((int) $plan['kept'])->min($today);
                    Carbon::setTestNow($back->copy()->setTime(14, 10 + $i % 40));
                    $this->circulation->return(LibraryCopy::query()->findOrFail($copyId));
                    $returnedAt[$copyId] = $back;
                }

                $counts[$plan['fate']]++;
            } catch (Throwable $e) {
                $warn("Library: {$plan['student']->fullName()}: {$e->getMessage()}");
            }
        }

        $manifest->add(self::ISSUES, $made);
        $manifest->add(self::MEMBERS, array_values(array_diff(array_unique($members), $memberIdsBefore)));

        return [
            'created' => count($made),
            'skipped' => $skipped,
            'note' => sprintf('%d returned, %d out (not due), %d overdue', $counts['returned'], $counts['out'], $counts['overdue']),
        ];
    }

    /**
     * A copy that is back on the shelf by the day: never lent, or returned before it.
     *
     * @param  list<int>  $pool
     * @param  array<int, Carbon>  $returnedAt
     */
    private function freeCopy(array $pool, array $returnedAt, Carbon $on): ?int
    {
        foreach ($pool as $id) {
            if (! isset($returnedAt[$id]) || $returnedAt[$id]->lt($on)) {
                return $id;
            }
        }

        return null;
    }
}
