<?php

namespace App\Services\Library;

use App\Models\Enrollment;
use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryClass;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The library on the dashboard (LIBRARY_PLAN.md §10, L-16): today's figures,
 * the month's lending day by day, the top books and classes.
 *
 * Every figure is a count or a grouped count - one query per kind of figure
 * for all the libraries asked about together, never one per row - so the
 * dashboard stays as quick with two libraries as with one.
 *
 * Nothing here checks LibraryScope: the dashboard passes only the libraries
 * the person works in.
 */
class LibraryDashboardService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly LibraryOverdueService $overdue,
    ) {}

    /**
     * Today's figures of one library.
     *
     * @return array{issued_today: int, returned_today: int, out_now: int, past_due: int, late: int, alert_days: int, books: int, copies: int, students: int, staff: int, members: int}
     */
    public function figures(Library $library, ?Carbon $on = null): array
    {
        return $this->figuresFor(collect([$library]), $on)[$library->id];
    }

    /**
     * Today's figures of several libraries, keyed by library id.
     *
     * @param  Collection<int, Library>  $libraries
     * @return array<int, array{issued_today: int, returned_today: int, out_now: int, past_due: int, late: int, alert_days: int, books: int, copies: int, students: int, staff: int, members: int}>
     */
    public function figuresFor(Collection $libraries, ?Carbon $on = null): array
    {
        if ($libraries->isEmpty()) {
            return [];
        }

        $on = ($on ?? today())->copy()->startOfDay();
        $ids = $libraries->pluck('id')->all();
        $from = $on->toDateTimeString();
        $to = $on->copy()->addDay()->toDateTimeString();
        $today = $on->toDateString();

        // Every circulation figure in one pass over the open and today's
        // issues. The late band joins the library for its own alert days,
        // which differ library to library. Conditional sums are plain SQL.
        $issues = LibraryIssue::query()
            ->join('libraries', 'libraries.id', '=', 'library_issues.library_id')
            ->whereIn('library_issues.library_id', $ids)
            ->whereNull('library_issues.cancelled_at')
            ->where(fn ($q) => $q
                ->whereNull('library_issues.returned_at')
                ->orWhere('library_issues.returned_at', '>=', $from)
                ->orWhere('library_issues.issued_at', '>=', $from))
            ->groupBy('library_issues.library_id')
            ->selectRaw('library_issues.library_id as library_id')
            ->selectRaw('sum(case when library_issues.issued_at >= ? and library_issues.issued_at < ? then 1 else 0 end) as issued_today', [$from, $to])
            ->selectRaw('sum(case when library_issues.returned_at >= ? and library_issues.returned_at < ? then 1 else 0 end) as returned_today', [$from, $to])
            ->selectRaw('sum(case when library_issues.returned_at is null then 1 else 0 end) as out_now')
            ->selectRaw('sum(case when library_issues.returned_at is null and library_issues.due_on < ? then 1 else 0 end) as past_due', [$today])
            ->selectRaw('sum(case when library_issues.returned_at is null and datediff(?, library_issues.due_on) >= greatest(libraries.due_alert_days, 1) then 1 else 0 end) as late', [$today])
            ->get()
            ->keyBy('library_id');

        $books = LibraryBook::query()->whereIn('library_id', $ids)
            ->groupBy('library_id')->selectRaw('library_id, count(*) as n')->pluck('n', 'library_id');

        // A withdrawn copy has left the shelves for good; lost and damaged
        // ones still count until the librarian withdraws them.
        $copies = LibraryCopy::query()->whereIn('library_id', $ids)
            ->where('status', '!=', LibraryCopy::STATUS_WITHDRAWN)
            ->groupBy('library_id')->selectRaw('library_id, count(*) as n')->pluck('n', 'library_id');

        $students = $this->studentMembers($libraries);
        $activeStaff = $libraries->contains('staff_allowed', true) ? Staff::query()->active()->count() : 0;
        // Where staff are added by hand, only the ones added.
        $addedStaff = LibraryMember::query()->whereIn('library_id', $ids)
            ->whereIn('staff_id', Staff::query()->active()->select('id'))
            ->groupBy('library_id')->selectRaw('library_id, count(*) as n')->pluck('n', 'library_id');

        return $libraries->mapWithKeys(function (Library $library) use ($issues, $books, $copies, $students, $activeStaff, $addedStaff) {
            $row = $issues->get($library->id);
            $staff = match (true) {
                ! $library->staff_allowed => 0,
                $library->auto_membership => $activeStaff,
                default => (int) ($addedStaff[$library->id] ?? 0),
            };
            $pupils = (int) ($students[$library->id] ?? 0);

            return [$library->id => [
                'issued_today' => (int) ($row->issued_today ?? 0),
                'returned_today' => (int) ($row->returned_today ?? 0),
                'out_now' => (int) ($row->out_now ?? 0),
                'past_due' => (int) ($row->past_due ?? 0),
                'late' => (int) ($row->late ?? 0),
                'alert_days' => $this->overdue->alertDays($library),
                'books' => (int) ($books[$library->id] ?? 0),
                'copies' => (int) ($copies[$library->id] ?? 0),
                'students' => $pupils,
                'staff' => $staff,
                'members' => $pupils + $staff,
            ]];
        })->all();
    }

    /**
     * Books lent and taken back on each day of this month so far.
     *
     * @return list<array{date: string, day: int, issued: int, returned: int}>
     */
    public function month(Library $library, ?Carbon $on = null): array
    {
        $on = ($on ?? today())->copy()->startOfDay();
        $start = $on->copy()->startOfMonth();
        $end = $on->copy()->addDay();

        $issued = LibraryIssue::query()
            ->where('library_id', $library->id)
            ->whereNull('cancelled_at')
            ->where('issued_at', '>=', $start)->where('issued_at', '<', $end)
            ->groupByRaw('date(issued_at)')
            ->selectRaw('date(issued_at) as d, count(*) as n')
            ->pluck('n', 'd');

        $returned = LibraryIssue::query()
            ->where('library_id', $library->id)
            ->whereNull('cancelled_at')
            ->where('returned_at', '>=', $start)->where('returned_at', '<', $end)
            ->groupByRaw('date(returned_at)')
            ->selectRaw('date(returned_at) as d, count(*) as n')
            ->pluck('n', 'd');

        $days = [];

        for ($day = $start->copy(); $day->lte($on); $day->addDay()) {
            $key = $day->toDateString();
            $days[] = [
                'date' => $key,
                'day' => $day->day,
                'issued' => (int) ($issued[$key] ?? 0),
                'returned' => (int) ($returned[$key] ?? 0),
            ];
        }

        return $days;
    }

    /**
     * The five books lent most this session.
     *
     * @return list<array{title: string, author: ?string, count: int}>
     */
    public function topBooks(Library $library, int $limit = 5): array
    {
        $sessionId = $this->context->sessionId() ?? 0;

        $counts = LibraryIssue::query()
            ->join('library_copies', 'library_copies.id', '=', 'library_issues.library_copy_id')
            ->where('library_issues.library_id', $library->id)
            ->where('library_issues.academic_session_id', $sessionId)
            ->whereNull('library_issues.cancelled_at')
            ->groupBy('library_copies.library_book_id')
            ->selectRaw('library_copies.library_book_id as book_id, count(*) as n')
            ->orderByDesc('n')
            ->orderBy('book_id')
            ->limit($limit)
            ->pluck('n', 'book_id');

        // A removed book still names what was read.
        $books = LibraryBook::withTrashed()->whereKey($counts->keys()->all())->get(['id', 'title', 'author'])->keyBy('id');

        return $counts->map(fn ($n, $id) => [
            'title' => (string) ($books->get($id)?->title ?? '—'),
            'author' => $books->get($id)?->author,
            'count' => (int) $n,
        ])->values()->all();
    }

    /**
     * The five classes that borrowed most this session - their students'
     * books, by the class each student is in this session.
     *
     * @return list<array{class: string, count: int}>
     */
    public function topClasses(Library $library, int $limit = 5): array
    {
        $sessionId = $this->context->sessionId() ?? 0;

        $counts = LibraryIssue::query()
            ->join('library_members', 'library_members.id', '=', 'library_issues.library_member_id')
            ->join('enrollments', fn ($j) => $j
                ->on('enrollments.student_id', '=', 'library_members.student_id')
                ->where('enrollments.academic_session_id', '=', $sessionId))
            ->where('library_issues.library_id', $library->id)
            ->where('library_issues.academic_session_id', $sessionId)
            ->where('library_members.member_type', LibraryMember::TYPE_STUDENT)
            ->whereNull('library_issues.cancelled_at')
            ->groupBy('enrollments.school_class_id')
            ->selectRaw('enrollments.school_class_id as class_id, count(*) as n')
            ->orderByDesc('n')
            ->orderBy('class_id')
            ->limit($limit)
            ->pluck('n', 'class_id');

        $classes = SchoolClass::query()->whereKey($counts->keys()->all())->get(['id', 'code', 'name'])->keyBy('id');

        return $counts->map(fn ($n, $id) => [
            'class' => (string) ($classes->get($id)?->name ?? $classes->get($id)?->code ?? '—'),
            'count' => (int) $n,
        ])->values()->all();
    }

    /**
     * Students who are members, per library: with auto-membership on, every
     * student enrolled this session in the library's classes; otherwise the
     * ones made members (library_members rows).
     *
     * @param  Collection<int, Library>  $libraries
     * @return array<int, int>
     */
    private function studentMembers(Collection $libraries): array
    {
        $sessionId = $this->context->sessionId() ?? 0;
        $auto = $libraries->where('auto_membership', true)->pluck('id')->all();
        $chosen = $libraries->where('auto_membership', false)->pluck('id')->all();
        $counts = [];

        if ($auto !== []) {
            $counts += LibraryClass::query()
                ->join('enrollments', 'enrollments.school_class_id', '=', 'library_classes.school_class_id')
                ->whereIn('library_classes.library_id', $auto)
                // On the roll only (owner, 2026-11-24): a removed, LWTC or
                // TC-taken child is no auto member.
                ->whereIn('enrollments.id', Enrollment::query()->onRoll($sessionId)->select('enrollments.id'))
                ->groupBy('library_classes.library_id')
                ->selectRaw('library_classes.library_id as library_id, count(*) as n')
                ->pluck('n', 'library_id')
                ->all();
        }

        if ($chosen !== []) {
            $counts += LibraryMember::query()
                ->whereIn('library_id', $chosen)
                ->where('member_type', LibraryMember::TYPE_STUDENT)
                ->groupBy('library_id')
                ->selectRaw('library_id, count(*) as n')
                ->pluck('n', 'library_id')
                ->all();
        }

        return array_map('intval', $counts);
    }
}
