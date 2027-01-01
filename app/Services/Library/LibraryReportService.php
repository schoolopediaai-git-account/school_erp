<?php

namespace App\Services\Library;

use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryClass;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryFine;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Models\Student;
use App\Models\User;
use App\Support\Access\LibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every library report (LIBRARY_PLAN.md §11) and the parent app's reading of
 * the library (§12): one place that decides what a row says, so the screen,
 * the Excel file, the printed page and the phone can never disagree.
 *
 * It does not check LibraryScope - like every library service. The screen
 * passes the library the switcher chose (already allowed), the API passes the
 * libraries of the token's own children or staff record.
 *
 * Dates: issued_at / returned_at are stored and read in IST, the app's clock
 * (no UTC anywhere, owner 2026-11-17); a date range is the IST days from the
 * start of $from to the end of $to.
 */
class LibraryReportService
{
    public const REPORT_BOOKS = 'books';

    public const REPORT_REGISTER = 'register';

    public const REPORT_BORROWER = 'borrower';

    public const REPORT_BOOK = 'book';

    public const REPORT_LOST = 'lost';

    /** Fines charged, paid, waived and owed (L-21). */
    public const REPORT_FINES = 'fines';

    /** The year-end stock check (L-22) - LibraryStockCheckService does the work. */
    public const REPORT_STOCK = 'stock';

    public const REPORTS = [self::REPORT_BOOKS, self::REPORT_REGISTER, self::REPORT_BORROWER, self::REPORT_BOOK, self::REPORT_LOST, self::REPORT_FINES, self::REPORT_STOCK];

    /** Fine report: one row per fine, or one per borrower. */
    public const FINES_EACH = 'each';

    public const FINES_BY_BORROWER = 'borrower';

    /** The register's tiles that narrow its list: books given, returned, not back yet, late now. */
    public const REGISTER_CARDS = ['issued', 'returned', 'out', 'late'];

    /** The fine report's tiles that narrow its list: fines with something paid, removed, or still owed. */
    public const FINE_CARDS = ['paid', 'waived', 'owed'];

    /** The time zone the school reads its dates in. */
    public const TZ = 'Asia/Kolkata';

    /** Rows read at a time for a workbook. */
    private const CHUNK = 500;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
        private readonly LibraryFineService $fines,
    ) {}

    // ============================================================ book list

    /**
     * The library's books with the count of their copies in each state.
     *
     * @param  array{q?: ?string, category?: ?string, status?: ?string}  $filters
     * @return Builder<LibraryBook>
     */
    public function booksQuery(Library $library, array $filters = []): Builder
    {
        $query = LibraryBook::query()
            ->where('library_id', $library->id)
            ->search($filters['q'] ?? null)
            ->withCount(['copies as copies_total'])
            ->with(['copies' => fn ($q) => $q->orderBy('accession_no')])
            ->orderBy('title')
            ->orderBy('id');

        foreach (LibraryCopy::STATUSES as $status) {
            $query->withCount(['copies as copies_'.$status => fn ($q) => $q->where('status', $status)]);
        }

        $category = $filters['category'] ?? null;

        if (filled($category)) {
            $query->where('category_id', $this->lookups->id('library_category', $category) ?? 0);
        }

        $status = $filters['status'] ?? null;

        if (filled($status) && in_array($status, LibraryCopy::STATUSES, true)) {
            $query->whereHas('copies', fn ($q) => $q->where('status', $status));
        }

        return $query;
    }

    /**
     * @return array{title: string, author: string, category: string, language: string, rack: string, price: ?string, copies: int, available: int, issued: int, lost: int, damaged: int, withdrawn: int, numbers: string}
     */
    public function bookRow(LibraryBook $book): array
    {
        return [
            'title' => $book->title,
            'author' => (string) $book->author,
            'category' => (string) $this->lookups->label($book->category_id),
            'language' => (string) $this->lookups->label($book->language_id),
            'rack' => (string) $book->rack,
            'price' => $book->price !== null ? (string) $book->price : null,
            'copies' => (int) $book->getAttribute('copies_total'),
            'available' => (int) $book->getAttribute('copies_available'),
            'issued' => (int) $book->getAttribute('copies_issued'),
            'lost' => (int) $book->getAttribute('copies_lost'),
            'damaged' => (int) $book->getAttribute('copies_damaged'),
            'withdrawn' => (int) $book->getAttribute('copies_withdrawn'),
            'numbers' => $book->copies->pluck('accession_no')->implode(', '),
        ];
    }

    /**
     * Counts over the whole filtered list, not the page.
     *
     * @param  array{q?: ?string, category?: ?string, status?: ?string}  $filters
     * @return array{books: int, copies: int, available: int, issued: int, lost_damaged: int}
     */
    public function booksSummary(Library $library, array $filters = []): array
    {
        $bookIds = $this->booksQuery($library, $filters)->reorder()->select('library_books.id');

        $counts = LibraryCopy::query()
            ->whereIn('library_book_id', $bookIds)
            ->selectRaw('status, COUNT(*) AS n')
            ->groupBy('status')
            ->pluck('n', 'status');

        return [
            'books' => $this->booksQuery($library, $filters)->count(),
            'copies' => (int) $counts->sum(),
            'available' => (int) ($counts[LibraryCopy::STATUS_AVAILABLE] ?? 0),
            'issued' => (int) ($counts[LibraryCopy::STATUS_ISSUED] ?? 0),
            'lost_damaged' => (int) ($counts[LibraryCopy::STATUS_LOST] ?? 0) + (int) ($counts[LibraryCopy::STATUS_DAMAGED] ?? 0),
        ];
    }

    // ============================================================= register

    /**
     * Books lent or taken back between two dates (IST), newest first. A
     * lending cancelled as a mistake is not in it - it never happened.
     *
     * @param  array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string}  $filters
     * @return Builder<LibraryIssue>
     */
    public function registerQuery(Library $library, array $filters): Builder
    {
        [$from, $to] = $this->range($filters['from'], $filters['to']);

        $query = $this->issues()
            ->where('library_issues.library_id', $library->id)
            ->whereNull('library_issues.cancelled_at')
            ->where(function (Builder $q) use ($from, $to) {
                $q->whereBetween('library_issues.issued_at', [$from, $to])
                    ->orWhereBetween('library_issues.returned_at', [$from, $to]);
            })
            ->orderByDesc('library_issues.issued_at')
            ->orderByDesc('library_issues.id');

        $classId = $filters['class_id'] ?? null;
        $sectionId = $classId ? ($filters['section_id'] ?? null) : null;

        if ($classId) {
            // The class the student was in the session the book went out in.
            $query->whereExists(function (QueryBuilder $enrolment) use ($classId, $sectionId) {
                $enrolment->selectRaw('1')
                    ->from('enrollments')
                    ->join('library_members', 'library_members.student_id', '=', 'enrollments.student_id')
                    ->whereColumn('library_members.id', 'library_issues.library_member_id')
                    ->whereColumn('enrollments.academic_session_id', 'library_issues.academic_session_id')
                    ->whereColumn('enrollments.school_id', 'library_issues.school_id')
                    ->where('enrollments.school_class_id', $classId)
                    ->when($sectionId, fn (QueryBuilder $q) => $q->where('enrollments.section_id', $sectionId));
            });
        }

        $borrower = trim((string) ($filters['borrower'] ?? ''));

        if ($borrower !== '') {
            $query->whereHas('member', fn (Builder $m) => $this->matchMember($m, $borrower));
        }

        // A figure tile picked above the list (owner, 2026-12-13): only the
        // lendings that tile counts, by the very condition its figure uses.
        $card = (string) ($filters['card'] ?? '');

        if (in_array($card, self::REGISTER_CARDS, true)) {
            $this->registerCard($query, $card, $from, $to);
        }

        return $query;
    }

    /**
     * The condition behind one register tile - the same for its figure
     * (registerSummary) and for the list it narrows (registerQuery), so the
     * two can never drift.
     *
     * @param  Builder<LibraryIssue>  $query
     */
    public function registerCard(Builder $query, string $card, Carbon $from, Carbon $to): void
    {
        match ($card) {
            'issued' => $query->whereBetween('library_issues.issued_at', [$from, $to]),
            'returned' => $query->whereBetween('library_issues.returned_at', [$from, $to]),
            'out' => $query->whereNull('library_issues.returned_at'),
            'late' => $query->overdue(),
            default => null,
        };
    }

    /**
     * The tiles count every lending the filters match - never only the
     * picked tile's (a `card` in the filters is ignored here).
     *
     * @param  array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string, card?: ?string}  $filters
     * @return array{issued: int, returned: int, out: int, late: int}
     */
    public function registerSummary(Library $library, array $filters): array
    {
        unset($filters['card']);
        [$from, $to] = $this->range($filters['from'], $filters['to']);
        $count = function (string $card) use ($library, $filters, $from, $to): int {
            $query = $this->registerQuery($library, $filters)->reorder();
            $this->registerCard($query, $card, $from, $to);

            return $query->count();
        };

        return [
            'issued' => $count('issued'),
            'returned' => $count('returned'),
            'out' => $count('out'),
            'late' => $count('late'),
        ];
    }

    // ============================================================ histories

    /**
     * Members of the library whose name, admission number or employee code
     * matches - the people a history can be read for.
     *
     * @return Collection<int, LibraryMember>
     */
    public function findMembers(Library $library, string $term, int $limit = 8): Collection
    {
        $term = trim($term);

        if (mb_strlen($term) < 2) {
            return collect();
        }

        return LibraryMember::query()
            ->where('library_id', $library->id)
            ->where(fn (Builder $m) => $this->matchMember($m, $term))
            ->with(['student', 'staff'])
            ->withCount('issues')
            ->limit($limit)
            ->get();
    }

    public function member(Library $library, ?int $id): ?LibraryMember
    {
        return $id ? LibraryMember::query()->where('library_id', $library->id)->with(['student', 'staff'])->find($id) : null;
    }

    /**
     * Everything one member borrowed from this library, newest first.
     *
     * @return Builder<LibraryIssue>
     */
    public function memberHistoryQuery(LibraryMember $member): Builder
    {
        return $this->issues()
            ->where('library_issues.library_member_id', $member->id)
            ->whereNull('library_issues.cancelled_at')
            ->orderByDesc('library_issues.issued_at')
            ->orderByDesc('library_issues.id');
    }

    /**
     * Books of the library by title, author, ISBN or one of their book numbers.
     *
     * @return Collection<int, LibraryBook>
     */
    public function findBooks(Library $library, string $term, int $limit = 8): Collection
    {
        $term = trim($term);

        if (mb_strlen($term) < 2) {
            return collect();
        }

        // withTrashed on the copy: a removed copy's number still finds its book.
        $byNumber = LibraryCopy::withTrashed()->where('library_id', $library->id)->where('accession_no', $term)->value('library_book_id');

        return LibraryBook::query()
            ->where('library_id', $library->id)
            ->where(function (Builder $q) use ($term, $byNumber) {
                $q->search($term);

                if ($byNumber) {
                    $q->orWhere('id', $byNumber);
                }
            })
            ->withCount('copies')
            ->orderBy('title')
            ->limit($limit)
            ->get();
    }

    public function book(Library $library, ?int $id): ?LibraryBook
    {
        // A removed book still has a history.
        return $id ? LibraryBook::withTrashed()->where('library_id', $library->id)->find($id) : null;
    }

    /**
     * The book's copies (removed ones included) for the "which copy" choice.
     *
     * @return array<int, string> copy id => book number (with its state)
     */
    public function copyOptions(LibraryBook $book): array
    {
        return LibraryCopy::withTrashed()
            ->where('library_book_id', $book->id)
            ->orderBy('accession_no')
            ->get()
            ->mapWithKeys(fn (LibraryCopy $c) => [$c->id => $c->accession_no.' · '.($c->trashed() ? __('Removed') : LibraryCopy::statusLabel($c->status))])
            ->all();
    }

    /**
     * Who had the book (or one copy of it), newest first.
     *
     * @return Builder<LibraryIssue>
     */
    public function bookHistoryQuery(LibraryBook $book, ?int $copyId = null): Builder
    {
        $copies = LibraryCopy::withTrashed()->where('library_book_id', $book->id)->select('id');

        return $this->issues()
            ->where('library_issues.library_id', $book->library_id)
            ->whereIn('library_issues.library_copy_id', $copies)
            ->when($copyId, fn (Builder $q) => $q->where('library_issues.library_copy_id', $copyId))
            ->whereNull('library_issues.cancelled_at')
            ->orderByDesc('library_issues.issued_at')
            ->orderByDesc('library_issues.id');
    }

    // ======================================================== lost, damaged

    /**
     * Copies marked lost or damaged now, with the book's price.
     *
     * @param  array{status?: ?string}  $filters
     * @return Builder<LibraryCopy>
     */
    public function lostQuery(Library $library, array $filters = []): Builder
    {
        $status = $filters['status'] ?? null;
        $statuses = in_array($status, [LibraryCopy::STATUS_LOST, LibraryCopy::STATUS_DAMAGED], true)
            ? [$status]
            : [LibraryCopy::STATUS_LOST, LibraryCopy::STATUS_DAMAGED];

        return LibraryCopy::query()
            ->where('library_copies.library_id', $library->id)
            ->whereIn('library_copies.status', $statuses)
            ->with([
                'book' => fn ($q) => $q->withTrashed(),
                // The lending it came back from (or was lost on), if any.
                'issues' => fn ($q) => $q->whereNull('cancelled_at')->latest('issued_at')->latest('id')->with(['member.student', 'member.staff']),
            ])
            ->orderBy('library_copies.accession_no');
    }

    /**
     * @return array{book_no: string, title: string, author: string, status: string, status_label: string, price: ?string, last_with: string, last_member_id: ?string, reported_on: ?Carbon}
     */
    public function lostRow(LibraryCopy $copy): array
    {
        /** @var LibraryIssue|null $last */
        $last = $copy->issues->first();
        $member = $last?->member;

        return [
            'book_no' => $copy->accession_no,
            'title' => (string) $copy->book?->title,
            'author' => (string) $copy->book?->author,
            'status' => $copy->status,
            'status_label' => LibraryCopy::statusLabel($copy->status),
            'price' => $copy->book?->price !== null ? (string) $copy->book->price : null,
            'last_with' => $member ? $member->name() : '',
            'last_member_id' => $member?->memberId(),
            // Returned lost / damaged at the counter, or marked so on the Books page.
            'reported_on' => $last?->returned_at && in_array($last->return_condition, [LibraryIssue::CONDITION_LOST, LibraryIssue::CONDITION_DAMAGED], true)
                ? $last->returned_at->copy()->timezone(self::TZ)
                : $copy->updated_at?->copy()->timezone(self::TZ),
        ];
    }

    /**
     * @param  array{status?: ?string}  $filters
     * @return array{copies: int, lost: int, damaged: int, value: string, unpriced: int}
     */
    public function lostSummary(Library $library, array $filters = []): array
    {
        $rows = $this->lostQuery($library, $filters)
            ->setEagerLoads([])
            ->reorder()
            ->leftJoin('library_books', 'library_books.id', '=', 'library_copies.library_book_id')
            ->selectRaw('library_copies.status, COUNT(*) AS n, COALESCE(SUM(library_books.price), 0) AS value, SUM(library_books.price IS NULL) AS unpriced')
            ->groupBy('library_copies.status')
            ->toBase()
            ->get();

        $value = '0.00';

        foreach ($rows as $row) {
            $value = bcadd($value, (string) $row->value, 2);
        }

        return [
            'copies' => (int) $rows->sum('n'),
            'lost' => (int) ($rows->firstWhere('status', LibraryCopy::STATUS_LOST)->n ?? 0),
            'damaged' => (int) ($rows->firstWhere('status', LibraryCopy::STATUS_DAMAGED)->n ?? 0),
            'value' => $value,
            'unpriced' => (int) $rows->sum('unpriced'),
        ];
    }

    // ======================================================= one lending row

    /**
     * What a lending says in the register and the histories.
     *
     * @param  array<int, string>  $classes  issue id => "VI / A" (classLabels())
     * @return array{issued_on: Carbon, book_no: string, title: string, borrower: string, member_id: string, class: string, due_on: Carbon, returned_on: ?Carbon, days_late: int, state: string, state_label: string, note: string}
     */
    public function issueRow(LibraryIssue $issue, array $classes = []): array
    {
        $member = $issue->member;
        $returned = $issue->returned_at?->copy()->timezone(self::TZ);
        $daysLate = $returned
            // Calendar days, compared as dates: the due date has no time zone.
            ? max(0, (int) Carbon::parse($issue->due_on->toDateString())->diffInDays(Carbon::parse($returned->toDateString()), false))
            : $issue->daysLate($this->today());

        $state = match (true) {
            $returned === null && $daysLate > 0 => 'late',
            $returned === null => 'out',
            $issue->return_condition === LibraryIssue::CONDITION_LOST => 'lost',
            $issue->return_condition === LibraryIssue::CONDITION_DAMAGED => 'damaged',
            $daysLate > 0 => 'returned_late',
            default => 'returned',
        };

        return [
            'issued_on' => $issue->issued_at->copy()->timezone(self::TZ),
            'book_no' => (string) $issue->copy?->accession_no,
            'title' => (string) $issue->copy?->book?->title,
            'borrower' => $member ? $member->name() : '',
            'member_id' => (string) $member?->memberId(),
            'class' => $member?->isStudent() ? ($classes[$issue->id] ?? '—') : __('Staff'),
            'due_on' => $issue->due_on,
            'returned_on' => $returned,
            'days_late' => $daysLate,
            'state' => $state,
            'state_label' => self::stateLabel($state),
            'note' => (string) $issue->return_note,
        ];
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            'late' => __('Late'),
            'out' => __('Given out'),
            'lost' => __('Lost'),
            'damaged' => __('Damaged'),
            'returned_late' => __('Returned late'),
            default => __('Returned'),
        };
    }

    /**
     * The class and section each student borrower was in, in the session the
     * book went out in - one query for a page of lendings.
     *
     * @param  iterable<LibraryIssue>  $issues
     * @return array<int, string> issue id => "VI / A"
     */
    public function classLabels(iterable $issues): array
    {
        $wanted = collect($issues)
            ->filter(fn (LibraryIssue $i) => $i->member?->student_id !== null)
            ->map(fn (LibraryIssue $i) => ['issue' => $i->id, 'student' => (int) $i->member->student_id, 'session' => (int) $i->academic_session_id]);

        if ($wanted->isEmpty()) {
            return [];
        }

        // The query builder, not Enrollment: the lending's own session is
        // asked for, which is often not the current one.
        $labels = DB::table('enrollments')
            ->leftJoin('school_classes', 'school_classes.id', '=', 'enrollments.school_class_id')
            ->leftJoin('sections', 'sections.id', '=', 'enrollments.section_id')
            ->where('enrollments.school_id', $this->context->schoolId())
            ->whereIn('enrollments.student_id', $wanted->pluck('student')->unique()->values())
            ->whereIn('enrollments.academic_session_id', $wanted->pluck('session')->unique()->values())
            ->get(['enrollments.student_id', 'enrollments.academic_session_id', 'school_classes.code', 'sections.name'])
            ->mapWithKeys(fn ($e) => [$e->student_id.'-'.$e->academic_session_id => $e->name ? "{$e->code} / {$e->name}" : (string) $e->code]);

        return $wanted
            ->mapWithKeys(fn (array $w) => [$w['issue'] => $labels[$w['student'].'-'.$w['session']] ?? '—'])
            ->all();
    }

    // ============================================================== fines

    /**
     * Fines charged between two dates (IST), newest first.
     *
     * @param  array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string}  $filters
     * @return Builder<LibraryFine>
     */
    public function finesQuery(Library $library, array $filters): Builder
    {
        [$from, $to] = $this->range($filters['from'], $filters['to']);

        $query = LibraryFine::query()
            ->where('library_fines.library_id', $library->id)
            ->whereBetween('library_fines.created_at', [$from, $to])
            ->with([
                'issue' => fn ($q) => $q->with(['copy.book' => fn ($b) => $b->withTrashed(), 'member.student', 'member.staff']),
                'member.student',
                'member.staff',
            ])
            ->orderByDesc('library_fines.created_at')
            ->orderByDesc('library_fines.id');

        $classId = $filters['class_id'] ?? null;
        $sectionId = $classId ? ($filters['section_id'] ?? null) : null;

        if ($classId) {
            // The class the student was in the session the book went out in.
            $query->whereExists(function (QueryBuilder $enrolment) use ($classId, $sectionId) {
                $enrolment->selectRaw('1')
                    ->from('enrollments')
                    ->join('library_members', 'library_members.student_id', '=', 'enrollments.student_id')
                    ->join('library_issues', 'library_issues.library_member_id', '=', 'library_members.id')
                    ->whereColumn('library_issues.id', 'library_fines.library_issue_id')
                    ->whereColumn('enrollments.academic_session_id', 'library_issues.academic_session_id')
                    ->whereColumn('enrollments.school_id', 'library_fines.school_id')
                    ->where('enrollments.school_class_id', $classId)
                    ->when($sectionId, fn (QueryBuilder $q) => $q->where('enrollments.section_id', $sectionId));
            });
        }

        $borrower = trim((string) ($filters['borrower'] ?? ''));

        if ($borrower !== '') {
            $query->whereHas('member', fn (Builder $m) => $this->matchMember($m, $borrower));
        }

        // A figure tile picked above the list (owner, 2026-12-13). Paid,
        // removed and owed come from the fee ledger (LibraryFineService::
        // figures), not a column, so the fines are read once and the ones
        // with that amount above zero kept - the same figures the tile adds.
        $card = (string) ($filters['card'] ?? '');

        if (in_array($card, self::FINE_CARDS, true)) {
            $query->whereIn('library_fines.id', $this->fineIdsFor($library, $filters, $card));
        }

        return $query;
    }

    /**
     * The fines the filters match whose paid ('paid'), removed ('waived') or
     * still-owed ('owed') amount is above zero.
     *
     * @param  array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string, card?: ?string}  $filters
     * @return list<int>
     */
    public function fineIdsFor(Library $library, array $filters, string $card): array
    {
        unset($filters['card']);
        $figure = match ($card) {
            'paid' => 'paid',
            'waived' => 'waived',
            default => 'outstanding',
        };
        $ids = [];

        foreach ($this->finesQuery($library, $filters)->setEagerLoads([])->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            foreach ($this->fines->figures($chunk) as $id => $f) {
                if ($f[$figure] > 0.004) {
                    $ids[] = (int) $id;
                }
            }
        }

        return $ids;
    }

    /**
     * A workbook's sheet name with the picked tile in it, kept to Excel's 31
     * characters: "Fines — Outstanding", or the tile's name alone.
     */
    public static function sheetTitle(string $title, ?string $card): string
    {
        if (blank($card)) {
            return mb_substr($title, 0, 31);
        }

        $both = $title.' — '.$card;

        return mb_strlen($both) <= 31 ? $both : mb_substr((string) $card, 0, 31);
    }

    /**
     * What one fine says in the report.
     *
     * @param  array{charged: float, paid: float, waived: float, outstanding: float, state: string}  $figures
     * @param  array<int, string>  $classes  issue id => "VI / A"
     * @return array<string, mixed>
     */
    public function fineRow(LibraryFine $fine, array $figures, array $classes = []): array
    {
        $member = $fine->member;

        return [
            'charged_on' => $fine->created_at->copy()->timezone(self::TZ),
            'borrower' => $member ? $member->name() : '',
            'member_id' => (string) $member?->memberId(),
            'class' => $member?->isStudent() ? ($classes[$fine->library_issue_id] ?? '—') : __('Staff'),
            'book_no' => (string) $fine->issue?->copy?->accession_no,
            'title' => (string) $fine->issue?->copy?->book?->title,
            'kind' => $fine->kind,
            'kind_label' => LibraryFine::kindLabel($fine->kind),
            'days_late' => $fine->days_late,
            'in_fees' => $fine->inFees(),
            'through' => $fine->inFees() ? __('Fee bill') : __('Cash at library'),
            ...$figures,
            'state_label' => LibraryFineService::stateLabel($figures['state']),
            'waive_reason' => $fine->waive_reason,
        ];
    }

    /**
     * The totals of every fine the filters match.
     *
     * @param  array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string}  $filters
     * @return array{fines: int, charged: float, paid: float, waived: float, outstanding: float, borrowers: int}
     */
    public function finesSummary(Library $library, array $filters): array
    {
        $totals = ['fines' => 0, 'charged' => 0.0, 'paid' => 0.0, 'waived' => 0.0, 'outstanding' => 0.0, 'borrowers' => 0];
        $borrowers = [];

        foreach ($this->finesQuery($library, $filters)->setEagerLoads([])->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            foreach ($this->fines->figures($chunk) as $id => $f) {
                $totals['fines']++;
                $totals['charged'] += $f['charged'];
                $totals['paid'] += $f['paid'];
                $totals['waived'] += $f['waived'];
                $totals['outstanding'] += $f['outstanding'];
            }

            foreach ($chunk as $fine) {
                $borrowers[$fine->library_member_id] = true;
            }
        }

        foreach (['charged', 'paid', 'waived', 'outstanding'] as $key) {
            $totals[$key] = round($totals[$key], 2);
        }

        $totals['borrowers'] = count($borrowers);

        return $totals;
    }

    /**
     * One row per borrower: their fines in the range added up, the most owed first.
     *
     * @param  array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string}  $filters
     * @return list<array{member_id: int, borrower: string, member_no: string, class: string, fines: int, charged: float, paid: float, waived: float, outstanding: float}>
     */
    public function fineBorrowerRows(Library $library, array $filters): array
    {
        $rows = [];

        foreach ($this->finesQuery($library, $filters)->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            $figures = $this->fines->figures($chunk);
            $classes = $this->classLabels($chunk->map(fn (LibraryFine $f) => $f->issue)->filter());

            foreach ($chunk as $fine) {
                $key = (int) $fine->library_member_id;
                $member = $fine->member;

                $rows[$key] ??= [
                    'member_id' => $key,
                    'borrower' => $member ? $member->name() : '',
                    'member_no' => (string) $member?->memberId(),
                    // The newest fine's class: the list is newest first.
                    'class' => $member?->isStudent() ? ($classes[$fine->library_issue_id] ?? '—') : __('Staff'),
                    'fines' => 0, 'charged' => 0.0, 'paid' => 0.0, 'waived' => 0.0, 'outstanding' => 0.0,
                ];

                $rows[$key]['fines']++;

                foreach (['charged', 'paid', 'waived', 'outstanding'] as $f) {
                    $rows[$key][$f] = round($rows[$key][$f] + $figures[$fine->id][$f], 2);
                }
            }
        }

        $rows = array_values($rows);
        usort($rows, fn (array $a, array $b) => [$b['outstanding'], $a['borrower']] <=> [$a['outstanding'], $b['borrower']]);

        return $rows;
    }

    /**
     * A page of the per-borrower rows.
     *
     * @param  array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function fineBorrowerPage(Library $library, array $filters, int $perPage, int $page): LengthAwarePaginator
    {
        $rows = $this->fineBorrowerRows($library, $filters);

        return new LengthAwarePaginator(
            array_slice($rows, ($page - 1) * $perPage, $perPage),
            count($rows),
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'page'],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, list<string|int|float|null>>
     */
    private function fineLines(Library $library, array $filters): \Generator
    {
        /** @var array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string} $filters */
        $totals = ['charged' => 0.0, 'paid' => 0.0, 'waived' => 0.0, 'outstanding' => 0.0];

        foreach ($this->finesQuery($library, $filters)->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            $figures = $this->fines->figures($chunk);
            $classes = $this->classLabels($chunk->map(fn (LibraryFine $f) => $f->issue)->filter());

            foreach ($chunk as $fine) {
                $row = $this->fineRow($fine, $figures[$fine->id], $classes);

                foreach ($totals as $key => $sum) {
                    $totals[$key] = round($sum + $row[$key], 2);
                }

                yield [
                    $row['charged_on']->format('d/m/Y'), $row['borrower'], $row['member_id'], $row['class'], $row['book_no'], $row['title'],
                    $row['kind_label'], $row['days_late'], $row['charged'], $row['paid'], $row['waived'], $row['outstanding'],
                    $row['state_label'], $row['through'],
                ];
            }
        }

        yield [];
        yield [__('Total'), null, null, null, null, null, null, null, $totals['charged'], $totals['paid'], $totals['waived'], $totals['outstanding'], null, null];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, list<string|int|float|null>>
     */
    private function fineBorrowerLines(Library $library, array $filters): \Generator
    {
        /** @var array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string} $filters */
        $totals = ['fines' => 0, 'charged' => 0.0, 'paid' => 0.0, 'waived' => 0.0, 'outstanding' => 0.0];

        foreach ($this->fineBorrowerRows($library, $filters) as $row) {
            foreach ($totals as $key => $sum) {
                $totals[$key] = round($sum + $row[$key], 2);
            }

            yield [$row['borrower'], $row['member_no'], $row['class'], $row['fines'], $row['charged'], $row['paid'], $row['waived'], $row['outstanding']];
        }

        yield [];
        yield [__('Total'), null, null, (int) $totals['fines'], $totals['charged'], $totals['paid'], $totals['waived'], $totals['outstanding']];
    }

    // ============================================================== excel

    /**
     * A report as an Excel workbook: every row, not the page on the screen.
     *
     * @param  array<string, mixed>  $filters
     */
    public function download(string $report, Library $library, array $filters, string $fileName): StreamedResponse
    {
        [$sheet, $headings, $rows] = $this->workbook($report, $library, $filters);

        return Sheet::download($fileName, $sheet, $headings, $rows, letterhead: true);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: list<string>, 2: \Generator<int, list<string|int|float|null>>}
     */
    public function workbook(string $report, Library $library, array $filters): array
    {
        return match ($report) {
            self::REPORT_BOOKS => [__('Books'), [
                __('Title'), __('Author'), __('Category'), __('Language'), __('Shelf'), __('Price'),
                __('Copies'), __('On the shelf'), __('Given out'), __('Lost'), __('Damaged'), __('Removed from library'), __('Book numbers'),
            ], $this->bookLines($library, $filters)],
            self::REPORT_REGISTER, self::REPORT_BORROWER, self::REPORT_BOOK => [match ($report) {
                self::REPORT_REGISTER => self::sheetTitle(__('Who took which book'), $filters['card_label'] ?? null),
                self::REPORT_BORROWER => __('One student’s books'),
                default => __('Who had this book'),
            }, [
                __('Given on'), __('Book number'), __('Title'), __('Student or staff'), __('Admission / employee no.'), __('Class'),
                __('Return by'), __('Returned on'), __('Days late'), __('Status'), __('Note'),
            ], $this->issueLines($this->issueQueryFor($report, $library, $filters))],
            self::REPORT_LOST => [self::sheetTitle(__('Lost and damaged books'), $filters['card_label'] ?? null), [
                __('Book number'), __('Title'), __('Author'), __('Status'), __('Price'), __('Last with'), __('Admission / employee no.'), __('Reported on'),
            ], $this->lostLines($library, $filters)],
            self::REPORT_FINES => ($filters['group'] ?? self::FINES_EACH) === self::FINES_BY_BORROWER
                ? [self::sheetTitle(__('Fines by person'), $filters['card_label'] ?? null), [
                    __('Student or staff'), __('Admission / employee no.'), __('Class'), __('How many'), __('Fine amount'), __('Paid'), __('Fine removed'), __('Outstanding'),
                ], $this->fineBorrowerLines($library, $filters)]
                : [self::sheetTitle(__('Fines'), $filters['card_label'] ?? null), [
                    __('Fine date'), __('Student or staff'), __('Admission / employee no.'), __('Class'), __('Book number'), __('Title'), __('Fine for'), __('Days late'),
                    __('Fine amount'), __('Paid'), __('Fine removed'), __('Outstanding'), __('Status'), __('Paid through'),
                ], $this->fineLines($library, $filters)],
            default => throw new InvalidArgumentException("Unknown library report [{$report}]."),
        };
    }

    /**
     * The lendings a register or history report reads.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<LibraryIssue>
     */
    public function issueQueryFor(string $report, Library $library, array $filters): Builder
    {
        if ($report === self::REPORT_REGISTER) {
            /** @var array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string} $filters */
            return $this->registerQuery($library, $filters);
        }

        if ($report === self::REPORT_BORROWER) {
            $member = $this->member($library, isset($filters['member_id']) ? (int) $filters['member_id'] : null);

            return $member ? $this->memberHistoryQuery($member) : LibraryIssue::query()->whereRaw('1 = 0');
        }

        $book = $this->book($library, isset($filters['book_id']) ? (int) $filters['book_id'] : null);

        return $book
            ? $this->bookHistoryQuery($book, isset($filters['copy_id']) ? (int) $filters['copy_id'] : null)
            : LibraryIssue::query()->whereRaw('1 = 0');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, list<string|int|float|null>>
     */
    private function bookLines(Library $library, array $filters): \Generator
    {
        $totals = ['copies' => 0, 'available' => 0, 'issued' => 0, 'lost' => 0, 'damaged' => 0, 'withdrawn' => 0];

        foreach ($this->booksQuery($library, $filters)->lazy(self::CHUNK) as $book) {
            $row = $this->bookRow($book);

            foreach ($totals as $key => $sum) {
                $totals[$key] = $sum + $row[$key];
            }

            yield [
                $row['title'], $row['author'], $row['category'], $row['language'], $row['rack'],
                $row['price'] !== null ? (float) $row['price'] : null,
                $row['copies'], $row['available'], $row['issued'], $row['lost'], $row['damaged'], $row['withdrawn'], $row['numbers'],
            ];
        }

        yield [];
        yield [__('Total'), null, null, null, null, null, ...array_values($totals), null];
    }

    /**
     * @param  Builder<LibraryIssue>  $query
     * @return \Generator<int, list<string|int|float|null>>
     */
    private function issueLines(Builder $query): \Generator
    {
        foreach ($query->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            $classes = $this->classLabels($chunk);

            foreach ($chunk as $issue) {
                $row = $this->issueRow($issue, $classes);

                yield [
                    $row['issued_on']->format('d/m/Y'), $row['book_no'], $row['title'], $row['borrower'], $row['member_id'],
                    $row['class'], $row['due_on']->format('d/m/Y'), $row['returned_on']?->format('d/m/Y'),
                    $row['days_late'] ?: null, $row['state_label'], $row['note'] !== '' ? $row['note'] : null,
                ];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, list<string|int|float|null>>
     */
    private function lostLines(Library $library, array $filters): \Generator
    {
        $total = '0.00';

        foreach ($this->lostQuery($library, $filters)->lazy(self::CHUNK) as $copy) {
            $row = $this->lostRow($copy);
            $total = bcadd($total, $row['price'] ?? '0', 2);

            yield [
                $row['book_no'], $row['title'], $row['author'], $row['status_label'],
                $row['price'] !== null ? (float) $row['price'] : null,
                $row['last_with'], $row['last_member_id'], $row['reported_on']?->format('d/m/Y'),
            ];
        }

        yield [];
        yield [__('Total'), null, null, null, (float) $total, null, null, null];
    }

    // ===================================================== the parent app

    /**
     * The libraries this login may read the catalogue of: a parent's, those
     * serving their children's classes; staff, every library open to staff
     * and any they run. Null when the login is neither.
     *
     * @return Collection<int, Library>|null
     */
    public function readerLibraries(User $user): ?Collection
    {
        $parents = app(ParentScope::class);

        if ($parents->isParent($user)) {
            $classIds = $this->childClasses($user)->pluck('class')->unique()->values()->all();

            return Library::query()
                ->where('is_active', true)
                ->whereIn('id', LibraryClass::query()->whereIn('school_class_id', $classIds ?: [0])->select('library_id'))
                ->ordered()
                ->get();
        }

        if ($user->staff === null) {
            return null;
        }

        $runs = app(LibraryScope::class)->ids($user);

        return Library::query()
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q->where('staff_allowed', true)->orWhereIn('id', $runs ?: [0]))
            ->ordered()
            ->get();
    }

    /**
     * The books still out with each of a parent's children, or with the
     * staff member themself. Each borrower once, with or without books.
     * Null when the login is neither a parent nor staff.
     *
     * @return Collection<int, array{type: string, id: int, name: string, member_id: ?string, class: ?string, is_member: bool, issues: Collection<int, LibraryIssue>}>|null
     */
    public function openIssuesFor(User $user): ?Collection
    {
        $parents = app(ParentScope::class);
        $membership = app(LibraryMembershipService::class);

        if ($parents->isParent($user)) {
            $classes = $this->childClasses($user)->keyBy('student');
            $children = Student::query()->whereKey($parents->childIds($user) ?: [0])->orderBy('first_name')->get();
            $issues = $this->openIssuesQuery()
                ->whereHas('member', fn (Builder $m) => $m->whereIn('student_id', $children->modelKeys() ?: [0]))
                ->get()
                ->groupBy(fn (LibraryIssue $i) => (int) $i->member->student_id);

            return $children->map(fn (Student $child) => [
                'type' => LibraryMember::TYPE_STUDENT,
                'id' => (int) $child->id,
                'name' => $child->fullName(),
                'member_id' => $child->admission_no,
                'class' => $classes->get($child->id)['label'] ?? null,
                'is_member' => $membership->isMemberAnywhere($child),
                'issues' => $issues->get($child->id, collect())->values(),
            ])->values();
        }

        $staff = $user->staff;

        if ($staff === null) {
            return null;
        }

        return collect([[
            'type' => LibraryMember::TYPE_STAFF,
            'id' => (int) $staff->id,
            'name' => $staff->fullName(),
            'member_id' => $staff->employee_code,
            'class' => null,
            'is_member' => $membership->isMemberAnywhere($staff),
            'issues' => $this->openIssuesQuery()
                ->whereHas('member', fn (Builder $m) => $m->where('staff_id', $staff->id))
                ->get(),
        ]]);
    }

    /**
     * The catalogue of these libraries, searched like the Books page.
     *
     * @param  list<int>  $libraryIds
     * @return Builder<LibraryBook>
     */
    public function catalogueQuery(array $libraryIds, ?string $term): Builder
    {
        return LibraryBook::query()
            ->whereIn('library_id', $libraryIds ?: [0])
            ->search($term)
            ->with('library')
            // Copies the library still owns: lost and withdrawn ones are gone.
            ->withCount([
                'copies as copies_held' => fn ($q) => $q->whereIn('status', [LibraryCopy::STATUS_AVAILABLE, LibraryCopy::STATUS_ISSUED, LibraryCopy::STATUS_DAMAGED]),
                'copies as copies_available' => fn ($q) => $q->where('status', LibraryCopy::STATUS_AVAILABLE),
            ])
            ->orderBy('title')
            ->orderBy('id');
    }

    // ============================================================ internal

    /** @return Builder<LibraryIssue> */
    private function issues(): Builder
    {
        return LibraryIssue::query()->with(['copy.book' => fn ($q) => $q->withTrashed(), 'member.student', 'member.staff']);
    }

    /** @return Builder<LibraryIssue> */
    private function openIssuesQuery(): Builder
    {
        return LibraryIssue::query()
            ->open()
            ->whereHas('library', fn (Builder $l) => $l->where('is_active', true))
            ->with(['copy.book' => fn ($q) => $q->withTrashed(), 'library', 'member'])
            ->orderBy('due_on')
            ->orderBy('id');
    }

    /**
     * Each child's class this session.
     *
     * @return Collection<int, array{student: int, class: int, label: string}>
     */
    private function childClasses(User $user): Collection
    {
        $childIds = app(ParentScope::class)->childIds($user) ?: [0];

        return DB::table('enrollments')
            ->leftJoin('school_classes', 'school_classes.id', '=', 'enrollments.school_class_id')
            ->leftJoin('sections', 'sections.id', '=', 'enrollments.section_id')
            ->where('enrollments.school_id', $this->context->schoolId())
            ->where('enrollments.academic_session_id', $this->context->sessionId() ?? 0)
            ->whereIn('enrollments.student_id', $childIds)
            ->get(['enrollments.student_id', 'enrollments.school_class_id', 'school_classes.code', 'sections.name'])
            ->map(fn ($e) => [
                'student' => (int) $e->student_id,
                'class' => (int) $e->school_class_id,
                'label' => $e->name ? "{$e->code} / {$e->name}" : (string) $e->code,
            ]);
    }

    /** @param Builder<LibraryMember> $member */
    private function matchMember(Builder $member, string $term): void
    {
        $like = '%'.$term.'%';

        $member->where(function (Builder $q) use ($like, $term) {
            $q->whereHas('student', fn (Builder $s) => $s
                ->where('admission_no', $term)
                ->orWhereRaw("CONCAT_WS(' ', first_name, middle_name, last_name) LIKE ?", [$like]))
                ->orWhereHas('staff', fn (Builder $s) => $s
                    ->where('employee_code', $term)
                    ->orWhereRaw("CONCAT_WS(' ', first_name, middle_name, last_name) LIKE ?", [$like]));
        });
    }

    /**
     * The times that bound the IST days from $from to $to; the right
     * way round whichever came first.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function range(string $from, string $to): array
    {
        [$from, $to] = $from <= $to ? [$from, $to] : [$to, $from];

        return [
            Carbon::parse($from, self::TZ)->startOfDay(),
            Carbon::parse($to, self::TZ)->endOfDay(),
        ];
    }

    private function today(): Carbon
    {
        return today();
    }
}
