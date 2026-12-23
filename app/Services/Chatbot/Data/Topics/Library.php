<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\Library\Library as LibraryModel;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Models\User;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\Library\LibraryDashboardService;
use App\Services\Library\LibraryOverdueService;
use App\Services\Library\LibraryReportService;
use App\Support\Access\LibraryScope;
use App\Support\Chatbot\ChatReply;
use App\Support\License\LicenseModules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Insidedigit\ErpLicence\License;

/**
 * The library's data questions (LIBRARY_PLAN.md): is a book on the shelf,
 * whose books are out, what is late or due back today, today's figures -
 * and, for a parent, the books each child has out.
 *
 * Desk questions read only the libraries the person works in
 * (LibraryScope), as every library page does. The book search and the
 * parent's question need no ability, like the app's /library endpoints
 * (Api\V1\LibraryController): being the parent, or a member of staff of a
 * library open to staff, is the permission - but the licence still decides.
 */
final class Library extends Topic
{
    private const BOOK = ['book', 'books', 'library', 'librarian'];

    /** Words of the question that are never part of a title or a name. */
    private const STOP = [
        'a', 'an', 'the', 'is', 'are', 'was', 'there', 'any', 'do', 'does', 'did', 'we', 'you', 'i', 'my', 'me', 'our',
        'of', 'in', 'on', 'at', 'to', 'for', 'from', 'by', 'with', 'and', 'or', 'it', 'its', 'this', 'that', 'has', 'have', 'had',
        'how', 'many', 'much', 'what', 'which', 'who', 'whom', 'whose', 'when', 'where', 'can', 'could', 'please', 'tell', 'show', 'list', 'check',
        'book', 'books', 'library', 'libraries', 'copy', 'copies', 'title', 'titles', 'called', 'named',
        'available', 'availability', 'shelf', 'free', 'now', 'right', 'currently', 'still', 'yet', 'out', 'in',
        'issued', 'issue', 'borrowed', 'borrow', 'taken', 'take', 'took', 'lent', 'given', 'got', 'holding', 'currently',
        'student', 'staff', 'teacher', 'member', 'name', 'by', 'all', 'get',
        'count', 'total', 'number', 'today', 'summary', 'returned', 'return', 'back', 'due',
    ];

    public function questions(): array
    {
        return [
            'library_book_available' => [
                'label' => 'Is a book available in the library?',
                'audience' => 'all',
                'abilities' => [],
                'words' => [['book', 'books', 'copy', 'copies', 'copie', 'title'], ['available', 'availability', 'shelf', 'copies', 'copie']],
                'examples' => ['Is Godan available?', 'Is the book Wings of Fire on the shelf?', 'How many copies of Panchatantra are available?'],
                'description' => 'Whether a library book is on the shelf: copies held and copies free, by title or author, in the libraries the person may read.',
                'properties' => ['name' => ['type' => 'string', 'description' => 'the book title or author the person typed']],
                'required' => ['name'],
            ],
            'library_overdue' => [
                'label' => 'Which library books are late?',
                'abilities' => ['library.overdue'],
                'words' => [self::BOOK, ['overdue', 'late', 'not returned', 'past due', 'pending']],
                'examples' => ['Which library books are overdue?', 'How many books are late?', 'Late books of class VI'],
                'description' => 'The library books past their return date in the person\'s libraries: how many, and who has them. Optional class and section.',
                'properties' => ['class_id' => DataTopics::PROPERTIES['class_id'], 'section_id' => DataTopics::PROPERTIES['section_id']],
            ],
            'library_due_today' => [
                'label' => 'Which library books are due back today?',
                'abilities' => ['library.counter', 'library.overdue'],
                'words' => [self::BOOK, ['due', 'return', 'returned', 'back'], ['today', 'tomorrow']],
                'examples' => ['Which books are due back today?', 'Library books due today', 'Books to be returned tomorrow'],
                'description' => 'The library books due back on a day (today unless another date is given), and who has them.',
                'properties' => ['date' => DataTopics::PROPERTIES['date']],
            ],
            'library_member_books' => [
                'label' => 'Which library books does a student have?',
                'abilities' => ['library.counter', 'library.members', 'library.reports'],
                'words' => [self::BOOK, ['issued', 'borrowed', 'taken', 'lent', 'has', 'have', 'holding']],
                'examples' => ['Books issued to a student', 'Which books has the student borrowed?', 'Library books with a student'],
                'description' => 'The library books a student or a member of staff has out now, with their return dates. Searches the person\'s libraries by name or admission number.',
                'properties' => ['name' => ['type' => 'string', 'description' => 'the borrower\'s name or admission number as typed']],
                'required' => ['name'],
            ],
            'library_summary' => [
                'label' => 'How is the library today?',
                'abilities' => ['library.counter', 'library.books', 'library.reports'],
                'words' => [self::BOOK, ['count', 'total', 'summary', 'today', 'figures', 'stats']],
                'examples' => ['How many books are in the library?', 'Books issued today', 'Library summary'],
                'description' => 'Today\'s library figures for each of the person\'s libraries: books and copies, given out and taken back today, out now and late.',
                'properties' => [],
            ],
            'library_child_books' => [
                'label' => 'Which library books does my child have?',
                'audience' => 'parent',
                'abilities' => [],
                'words' => [self::BOOK, ['borrowed', 'issued', 'taken', 'has', 'have', 'due', 'return', 'back', 'out']],
                'examples' => ['Which library books does my child have?', 'When is the library book due back?', 'Books my son borrowed'],
                'description' => 'The library books each of the parent\'s children has out now, and when each is due back.',
                'properties' => ['child_name' => DataTopics::PROPERTIES['child_name']],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        if (LicenseModules::isOff('library.counter', app(License::class)->current()->disabledModules())) {
            return $this->denied($ask, 'The library is not part of this school’s licence.');
        }

        return match ($ask->question) {
            'library_book_available' => $this->available($ask),
            'library_overdue' => $this->overdue($ask),
            'library_due_today' => $this->dueOn($ask),
            'library_member_books' => $this->memberBooks($ask),
            'library_summary' => $this->summary($ask),
            'library_child_books' => $this->childBooks($ask),
            default => $this->denied($ask),
        };
    }

    // ------------------------------------------------------------ answers

    private function available(Ask $ask): ChatReply
    {
        $term = $this->rest($ask);

        if ($term === '') {
            return $this->clarify($ask, 'Which book? Type its title, for example: is Godan available?');
        }

        $libraries = $this->readable($ask->user, $ask->isParent);

        if ($libraries->isEmpty()) {
            return $this->answered($ask, 'You have no library to search.');
        }

        $report = app(LibraryReportService::class);
        $books = $report->catalogueQuery($libraries->modelKeys(), $term)->limit(6)->get();

        if ($books->isEmpty()) {
            // Every word somewhere in the title: "harry potter stone" finds the whole title.
            $words = array_values(array_filter(explode(' ', $term), fn (string $w) => mb_strlen($w) >= 3));
            $books = $words === [] ? collect() : $report->catalogueQuery($libraries->modelKeys(), null)
                ->where(function ($q) use ($words) {
                    foreach ($words as $w) {
                        $q->where('title', 'like', '%'.addcslashes($w, '%_\\').'%');
                    }
                })
                ->limit(6)->get();
        }

        if ($books->isEmpty()) {
            return $this->answered($ask, "I could not find a book called “{$term}” in the library.");
        }

        $several = $books->pluck('library_id')->unique()->count() > 1;
        $lines = $books->map(function (LibraryBook $book) use ($several) {
            $held = (int) $book->getAttribute('copies_held');
            $free = (int) $book->getAttribute('copies_available');
            $where = $several ? ' ('.$book->library->name.')' : '';
            $title = $book->title.($book->author ? ' by '.$book->author : '').$where;

            if ($held === 0) {
                return "{$title}: the library has no copies now.";
            }

            if ($free > 0) {
                return "{$title}: yes - {$free} of {$held} ".($held === 1 ? 'copy' : 'copies').' on the shelf.';
            }

            $next = LibraryIssue::query()->open()
                ->whereIn('library_copy_id', LibraryCopy::query()->where('library_book_id', $book->id)->select('id'))
                ->min('due_on');

            return "{$title}: not now - all {$held} ".($held === 1 ? 'copy is' : 'copies are').' given out'
                .($next ? ', the first is due back on '.Carbon::parse($next)->format('d/m/Y') : '').'.';
        });

        return $this->answered($ask, $lines->implode("\n"), [
            $this->link($ask->user, 'Open Books', 'library.books', ['search' => $term], 'library.books'),
        ]);
    }

    private function overdue(Ask $ask): ChatReply
    {
        $libraries = $this->desk($ask->user);

        if ($libraries->isEmpty()) {
            return $this->answered($ask, 'You do not work in any library yet.');
        }

        $service = app(LibraryOverdueService::class);
        $filters = ['class' => $ask->classId(), 'section' => $ask->sectionId()];
        $parts = [];
        $total = 0;

        foreach ($libraries as $library) {
            $query = $service->lateList($library, $filters);
            $count = (clone $query)->count();
            $total += $count;

            if ($count === 0) {
                continue;
            }

            $rows = $query->limit((int) config('chatbot.max_names', 30))->get()->map(fn (LibraryIssue $i) => $this->borrowerLine($i, $service)
                .' - '.($i->copy?->book?->title ?? '—').', '.$this->days($i->daysLate()).' late');

            $parts[] = ($libraries->count() > 1 ? $library->name.': ' : '')
                .$count.' '.($count === 1 ? 'book is' : 'books are')." late.\n".$this->names($rows).($count > $rows->count() ? ' and '.($count - $rows->count()).' more' : '');
        }

        $text = $total === 0 ? 'No library books are late.' : implode("\n\n", $parts);

        return $this->answered($ask, $text, [
            $this->link($ask->user, 'Open Late books', 'library.overdue', $libraries->count() === 1 ? ['library' => $libraries->first()->id] : [], 'library.overdue'),
        ]);
    }

    private function dueOn(Ask $ask): ChatReply
    {
        $libraries = $this->desk($ask->user);

        if ($libraries->isEmpty()) {
            return $this->answered($ask, 'You do not work in any library yet.');
        }

        $day = $ask->date() ?? (str_contains(mb_strtolower($ask->text), 'tomorrow') ? Carbon::tomorrow()->toImmutable() : null);
        $on = Carbon::parse(($day ?? Carbon::today())->toDateString());
        $label = $on->isToday() ? 'today' : 'on '.$on->format('d/m/Y');
        $service = app(LibraryOverdueService::class);
        $parts = [];

        foreach ($libraries as $library) {
            $issues = $service->dueToday($library, $on)->get();

            if ($issues->isEmpty()) {
                continue;
            }

            $parts[] = ($libraries->count() > 1 ? $library->name.': ' : '').$issues->count().' '.($issues->count() === 1 ? 'book' : 'books')." due back {$label}.\n"
                .$this->names($issues->map(fn (LibraryIssue $i) => $this->borrowerLine($i, $service).' - '.($i->copy?->book?->title ?? '—')));
        }

        return $this->answered($ask, $parts === [] ? "No library books are due back {$label}." : implode("\n\n", $parts), [
            $this->link($ask->user, 'Open the counter', 'library.counter', [], 'library.counter'),
        ]);
    }

    private function memberBooks(Ask $ask): ChatReply
    {
        $libraries = $this->desk($ask->user);

        if ($libraries->isEmpty()) {
            return $this->answered($ask, 'You do not work in any library yet.');
        }

        $report = app(LibraryReportService::class);
        $picked = $ask->int('member');

        if ($picked !== null) {
            $members = app(LibraryScope::class)->onLibraries(LibraryMember::query()->whereKey($picked), $ask->user)->with(['student', 'staff'])->get();

            if ($members->isEmpty()) {
                return $this->denied($ask);
            }
        } else {
            $term = $this->rest($ask);

            if ($term === '') {
                // "Books issued today": typed, but no name - the day's figures.
                return $ask->text !== '' && ! $ask->has('how')
                    ? $this->summary($ask)
                    : $this->clarify($ask, 'Whose library books? Type the name of the student or staff member, for example: books issued to Rahul Sharma.');
            }

            $members = $libraries->flatMap(fn (LibraryModel $l) => $report->findMembers($l, $term))->values();

            if ($members->isEmpty()) {
                return $this->answered($ask, "I could not find “{$term}” among the members of your ".($libraries->count() > 1 ? 'libraries' : 'library').', or they have never borrowed a book.');
            }

            // One person may be a member of two libraries - still one person.
            $people = $members->groupBy(fn (LibraryMember $m) => $m->member_type.':'.($m->student_id ?? $m->staff_id));

            if ($people->count() > 1) {
                return $this->clarify($ask, "Which “{$term}”?", $people->take(8)->map(fn (Collection $rows) => [
                    'key' => $ask->key().'?'.http_build_query(['member' => $rows->first()->id]),
                    'label' => $this->memberLabel($rows->first()),
                ])->values()->all());
            }

            $members = $people->first();
        }

        /** @var LibraryMember $first */
        $first = $members->first();
        $issues = LibraryIssue::query()->open()
            ->whereIn('library_member_id', $this->sameperson($first, $ask->user))
            ->with(['copy.book', 'library'])
            ->orderBy('due_on')->get();

        $who = $this->memberLabel($first);

        if ($issues->isEmpty()) {
            return $this->answered($ask, "{$who} has no library books out now.");
        }

        $several = $issues->pluck('library_id')->unique()->count() > 1;
        $lines = $issues->map(fn (LibraryIssue $i) => ($i->copy?->book?->title ?? '—').($several ? ' ('.$i->library->name.')' : '').' - '.$this->dueText($i));

        return $this->answered($ask, "{$who} has ".$issues->count().' library '.($issues->count() === 1 ? 'book' : 'books').":\n".$lines->implode("\n"), [
            $this->link($ask->user, 'Open the counter', 'library.counter', [], 'library.counter'),
        ]);
    }

    private function summary(Ask $ask): ChatReply
    {
        $libraries = $this->desk($ask->user);

        if ($libraries->isEmpty()) {
            return $this->answered($ask, 'You do not work in any library yet.');
        }

        $figures = app(LibraryDashboardService::class)->figuresFor($libraries);
        $parts = $libraries->map(function (LibraryModel $library) use ($figures) {
            $f = $figures[$library->id];

            return $library->name.': '.$f['books'].' '.($f['books'] === 1 ? 'book' : 'books').' ('.$f['copies'].' '.($f['copies'] === 1 ? 'copy' : 'copies').').'
                ."\nToday: {$f['issued_today']} given out, {$f['returned_today']} taken back."
                ."\nOut now: {$f['out_now']}, of which {$f['past_due']} past the return date.";
        });

        return $this->answered($ask, $parts->implode("\n\n"), [
            $this->link($ask->user, 'Open the counter', 'library.counter', [], 'library.counter'),
            $this->link($ask->user, 'Open Library reports', 'library.reports', [], 'library.reports'),
        ]);
    }

    private function childBooks(Ask $ask): ChatReply
    {
        $borrowers = app(LibraryReportService::class)->openIssuesFor($ask->user);
        $wanted = $this->children($ask)->modelKeys();

        if ($borrowers === null || $wanted === []) {
            return $this->answered($ask, 'Your login is not linked to a child, so there are no library books to show.');
        }

        $lines = $borrowers->filter(fn (array $b) => in_array($b['id'], $wanted, true))->map(function (array $b) {
            $first = explode(' ', $b['name'])[0];
            /** @var Collection<int, LibraryIssue> $issues */
            $issues = $b['issues'];

            if ($issues->isEmpty()) {
                return "{$first} has no library books out.";
            }

            return "{$first} has ".$issues->count().' library '.($issues->count() === 1 ? 'book' : 'books').":\n"
                .$issues->map(fn (LibraryIssue $i) => ($i->copy?->book?->title ?? '—').' - '.$this->dueText($i))->implode("\n");
        });

        return $this->answered($ask, $lines->implode("\n\n"));
    }

    // ------------------------------------------------------------ helpers

    /** The libraries this person works in - the library pages' own scope. */
    private function desk(User $user): Collection
    {
        return app(LibraryScope::class)->libraries($user);
    }

    /**
     * The libraries whose catalogue this person may read: a parent's
     * children's, a member of staff's open-to-staff ones, and any they work in.
     */
    private function readable(User $user, bool $isParent): Collection
    {
        $reader = app(LibraryReportService::class)->readerLibraries($user) ?? collect();

        if ($isParent) {
            return $reader;
        }

        return $this->desk($user)->concat($reader)->unique('id')->values();
    }

    /** The open issues of the same person in every library this person works in. */
    private function sameperson(LibraryMember $member, User $user): Collection
    {
        $query = LibraryMember::query()->where('member_type', $member->member_type)
            ->where($member->isStudent() ? 'student_id' : 'staff_id', $member->isStudent() ? $member->student_id : $member->staff_id);

        return app(LibraryScope::class)->onLibraries($query, $user)->pluck('id');
    }

    private function memberLabel(LibraryMember $member): string
    {
        $detail = $member->isStudent()
            ? $member->student?->currentEnrollment?->classLabel()
            : 'staff';
        $id = $member->memberId();

        return $member->name().($detail ? " ({$detail}".($id ? ", {$id}" : '').')' : '');
    }

    private function borrowerLine(LibraryIssue $issue, LibraryOverdueService $service): string
    {
        $class = $service->classOf($issue);

        return ($issue->member?->name() ?: '—').($class ? " ({$class})" : '');
    }

    private function dueText(LibraryIssue $issue): string
    {
        $late = $issue->daysLate();

        return $late > 0
            ? 'was due on '.$issue->due_on->format('d/m/Y').', '.$this->days($late).' late'
            : 'due back on '.$issue->due_on->format('d/m/Y');
    }

    private function days(int $n): string
    {
        return $n.' '.($n === 1 ? 'day' : 'days');
    }

    /**
     * What the question names besides its own words - a title, an author, a
     * borrower: the AI's `name`, else the typed words that are not question words.
     */
    private function rest(Ask $ask): string
    {
        $typed = $ask->string('name') ?? $ask->string('child_name');

        if ($typed !== null) {
            return mb_substr($typed, 0, 100);
        }

        // Asked through a picked choice or a learned question there is no
        // typed text - the parser's name words then.
        $words = $ask->text !== ''
            ? preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($ask->text)) ?: []
            : array_map(fn (string $w) => mb_strtolower($w), $ask->nameWords());
        $words = array_filter($words, fn (string $w) => $w !== '' && ! in_array($w, self::STOP, true)
            && ! in_array($w, ['overdue', 'late', 'tomorrow', 'yesterday', 'mine', 'his', 'her', 'their', 'son', 'daughter', 'child'], true));

        return mb_substr(implode(' ', $words), 0, 100);
    }
}
