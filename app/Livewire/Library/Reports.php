<?php

namespace App\Livewire\Library;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksACard;
use App\Models\FeeHead;
use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryFine;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Services\Library\LibraryFineService;
use App\Services\Library\LibraryReportService;
use App\Services\Library\LibraryStockCheckService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\LibraryScope;
use App\Support\Context\SessionDay;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Library → Reports (LIBRARY_PLAN.md §11, L-17): the book list, the issue and
 * return register, a borrower's history, a book's history and the lost and
 * damaged copies - each on screen, as Excel and printed.
 *
 * Always the library the switcher chose (LibraryScope::current()); an id in
 * the address from another library is dropped, never shown. Every row comes
 * from LibraryReportService, so the screen, the workbook and the paper agree.
 *
 * Printing renders every row (up to PRINT_LIMIT) instead of the page, then
 * asks the browser to print; the letterhead and the filters' summary come on
 * paper only (x-print-header).
 *
 * Wave 3 adds two tabs: Fines (L-21) - charged, paid, waived and owed, from
 * LibraryFineService's figures - and Stock check (L-22), where the librarian
 * scans the shelves (LibraryStockCheckService) and gets the not-found list.
 *
 * Figure tiles narrow the list below them (owner, 2026-12-13; PicksACard):
 * the register's four tiles and the fine report's Paid / Fine removed /
 * Still to pay, by the same condition the service counts the figure with.
 * On Lost and damaged books the Lost and Damaged tiles set the existing
 * "Show" filter ($kind) instead, so the dropdown and the tiles agree.
 */
class Reports extends Component
{
    use InteractsWithToasts;
    use PicksACard {
        cardLabel as private pickedCardLabel;
        clearCard as private clearPickedCard;
    }
    use WithPagination;

    /** Scans kept on screen under the box. */
    private const SCAN_LOG = 8;

    public const PER_PAGE = 50;

    /** The most rows a printed report carries; more goes to Excel. */
    public const PRINT_LIMIT = 1000;

    #[Url]
    public string $report = LibraryReportService::REPORT_BOOKS;

    // ------------------------------------------------------------ book list
    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $status = '';

    // ------------------------------------------------------------- register
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    #[Url]
    public string $borrower = '';

    // ------------------------------------------------------------ histories
    public string $memberSearch = '';

    #[Url]
    public ?int $member = null;

    public string $bookSearch = '';

    #[Url]
    public ?int $book = null;

    #[Url]
    public ?int $copy = null;

    // ---------------------------------------------------------------- lost
    #[Url]
    public string $kind = '';

    // --------------------------------------------------------------- fines
    /** One row per fine, or one per borrower. */
    #[Url(as: 'by')]
    public string $fineGroup = LibraryReportService::FINES_EACH;

    /** Renaming the fee head fines are billed on. */
    public ?string $headName = null;

    // ---------------------------------------------------------------- stock
    /** The last scans, newest first. @var list<array{no: string, text: string, tone: string}> */
    public array $scanLog = [];

    /** Finishing the check, waiting for the confirm: 'lost' (mark not-found lost) or 'keep'. */
    public ?string $finishing = null;

    /** Every row, not the page, while the browser prints. */
    public bool $printing = false;

    public function mount(): void
    {
        abort_unless(Gate::allows('library.reports'), 403);

        if (! in_array($this->report, LibraryReportService::REPORTS, true)) {
            $this->report = LibraryReportService::REPORT_BOOKS;
        }

        // This month so far: what a librarian asks for nine times in ten.
        $this->from = $this->validDate($this->from) ?? SessionDay::monthStart();
        $this->to = $this->validDate($this->to) ?? SessionDay::date();

        if (! in_array($this->status, LibraryCopy::STATUSES, true)) {
            $this->status = '';
        }

        if (! in_array($this->kind, [LibraryCopy::STATUS_LOST, LibraryCopy::STATUS_DAMAGED], true)) {
            $this->kind = '';
        }

        if (! in_array($this->fineGroup, [LibraryReportService::FINES_EACH, LibraryReportService::FINES_BY_BORROWER], true)) {
            $this->fineGroup = LibraryReportService::FINES_EACH;
        }

        $this->dropForeignSection();
    }

    public function showReport(string $report): void
    {
        $this->report = in_array($report, LibraryReportService::REPORTS, true) ? $report : LibraryReportService::REPORT_BOOKS;
        $this->printing = false;
        // Each report has its own tiles; a pick never follows to another tab.
        $this->card = '';
        $this->resetPage();
    }

    /**
     * The tiles that narrow this report's list, key => the tile's label.
     *
     * @return array<string, string>
     */
    protected function cardLabels(): array
    {
        return match ($this->report) {
            LibraryReportService::REPORT_REGISTER => [
                'issued' => __('Books given'),
                'returned' => __('Books returned'),
                'out' => __('Not back yet'),
                'late' => __('Late now'),
            ],
            LibraryReportService::REPORT_FINES => [
                'paid' => __('Paid'),
                'waived' => __('Fine removed'),
                'owed' => __('Still to pay'),
            ],
            default => [],
        };
    }

    /** The chip's label: the picked tile, or on Lost and damaged books the Lost or Damaged filter. */
    public function cardLabel(): ?string
    {
        if ($this->report === LibraryReportService::REPORT_LOST) {
            return match ($this->kind) {
                LibraryCopy::STATUS_LOST => __('Lost'),
                LibraryCopy::STATUS_DAMAGED => __('Damaged'),
                default => null,
            };
        }

        return $this->pickedCardLabel();
    }

    public function clearCard(): void
    {
        if ($this->report === LibraryReportService::REPORT_LOST) {
            $this->kind = '';
        }

        $this->clearPickedCard();
    }

    /** Lost and damaged books: the Lost / Damaged tile sets the "Show" filter; a second click clears it. */
    public function pickKind(string $kind): void
    {
        $kind = in_array($kind, [LibraryCopy::STATUS_LOST, LibraryCopy::STATUS_DAMAGED], true) ? $kind : '';
        $this->kind = $this->kind === $kind ? '' : $kind;
        $this->resetPage();

        if ($this->kind !== '') {
            $this->js("document.getElementById('card-list')?.scrollIntoView({ behavior: 'smooth', block: 'start' })");
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'from') {
            $this->from = $this->validDate($this->from) ?? SessionDay::monthStart();
        }

        if ($property === 'to') {
            $this->to = $this->validDate($this->to) ?? SessionDay::date();
        }

        // A new class always starts with no section chosen.
        if ($property === 'class') {
            $this->section = null;
        }

        if ($property === 'fineGroup' && ! in_array($this->fineGroup, [LibraryReportService::FINES_EACH, LibraryReportService::FINES_BY_BORROWER], true)) {
            $this->fineGroup = LibraryReportService::FINES_EACH;
        }

        if (in_array($property, ['search', 'category', 'status', 'from', 'to', 'class', 'section', 'borrower', 'copy', 'kind', 'fineGroup'], true)) {
            $this->resetPage();
        }
    }

    public function pickMember(int $id): void
    {
        $this->member = $id;
        $this->memberSearch = '';
        $this->resetPage();
    }

    public function pickBook(int $id): void
    {
        $this->book = $id;
        $this->copy = null;
        $this->bookSearch = '';
        $this->resetPage();
    }

    public function clearMember(): void
    {
        $this->member = null;
        $this->resetPage();
    }

    public function clearBook(): void
    {
        $this->book = null;
        $this->copy = null;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        match ($this->report) {
            LibraryReportService::REPORT_BOOKS => $this->reset(['search', 'category', 'status']),
            LibraryReportService::REPORT_REGISTER, LibraryReportService::REPORT_FINES => $this->reset(['class', 'section', 'borrower']),
            LibraryReportService::REPORT_LOST => $this->reset(['kind']),
            default => null,
        };

        $this->card = '';

        if (in_array($this->report, [LibraryReportService::REPORT_REGISTER, LibraryReportService::REPORT_FINES], true)) {
            $this->from = SessionDay::monthStart();
            $this->to = SessionDay::date();
        }

        $this->resetPage();
    }

    /** Every row of the report on screen as an Excel workbook. */
    #[Can('library.reports')]
    public function export(): ?StreamedResponse
    {
        $library = $this->library();

        if ($library === null) {
            return null;
        }

        if ($this->report === LibraryReportService::REPORT_STOCK) {
            $check = app(LibraryStockCheckService::class)->current($library);

            return $check ? app(LibraryStockCheckService::class)->download($check, $this->fileName($library)) : null;
        }

        return app(LibraryReportService::class)->download(
            $this->report,
            $library,
            $this->filters($library),
            $this->fileName($library),
        );
    }

    /** Render every row, then print (the view's script calls window.print()). */
    #[Can('library.reports')]
    public function preparePrint(): void
    {
        $this->printing = true;
        $this->js('setTimeout(() => window.print(), 50)');
    }

    public function donePrinting(): void
    {
        $this->printing = false;
    }

    // ------------------------------------------------------- fine fee head

    public function editHeadName(): void
    {
        if ($this->denies('library.setup:edit')) {
            return;
        }

        $this->headName = app(LibraryFineService::class)->feeHead()->name;
        $this->resetValidation('headName');
    }

    public function cancelHeadName(): void
    {
        $this->headName = null;
        $this->resetValidation('headName');
    }

    /** Rename the fee head library fines are billed on - what parents read on the bill. */
    #[Can('library.setup:edit')]
    public function saveHeadName(LibraryFineService $fines): void
    {
        try {
            $head = $fines->renameHead((string) $this->headName);
        } catch (DomainRefusal $refusal) {
            $this->addError('headName', $refusal->getMessage());

            return;
        }

        $this->headName = null;
        $this->toast(__('Library fines now show on the fee bill as “:name”.', ['name' => $head->name]));
    }

    // --------------------------------------------------------- stock check

    /** Start the library's stock check, or carry on with the open one. */
    #[Can('library.books:edit')]
    public function startCheck(LibraryStockCheckService $stock): void
    {
        $library = $this->library();

        if ($library === null) {
            return;
        }

        $stock->start($library);
        $this->scanLog = [];
        $this->resetPage();
        $this->dispatch('stock-focus');
    }

    /** One book number from the box - typed, or the scanner's code and Enter. */
    #[Can('library.books:edit')]
    public function scan(string $bookNo, LibraryStockCheckService $stock): void
    {
        $library = $this->library();
        $check = $library ? $stock->current($library) : null;
        $bookNo = mb_substr(trim($bookNo), 0, 40);

        if ($check === null || $bookNo === '') {
            return;
        }

        try {
            $answer = $stock->scan($check, $bookNo);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        [$text, $tone] = match ($answer['result']) {
            'found' => [__(':no is on the shelf — :title', ['no' => $answer['no'], 'title' => $answer['title']]), 'ok'],
            'again' => [__(':no was already counted — :title', ['no' => $answer['no'], 'title' => $answer['title']]), 'info'],
            'was_lost' => [__(':no is marked lost, but it is here — :title. Put it back on the shelf from the Books page.', ['no' => $answer['no'], 'title' => $answer['title']]), 'warning'],
            'out' => [__(':no shows as given out, but it is on the shelf — :title. Take it back on the Give / take back books page.', ['no' => $answer['no'], 'title' => $answer['title']]), 'warning'],
            'not_expected' => [__(':no is marked removed from library — :title.', ['no' => $answer['no'], 'title' => $answer['title']]), 'warning'],
            'other_library' => [__(':no belongs to :library, not this one.', ['no' => $answer['no'], 'library' => $answer['library'] ?? __('another library')]), 'error'],
            'removed' => [__(':no was deleted from the library — :title.', ['no' => $answer['no'], 'title' => $answer['title']]), 'error'],
            default => [__('There is no book with number “:no” in this school.', ['no' => $answer['no']]), 'error'],
        };

        array_unshift($this->scanLog, ['no' => $answer['no'], 'text' => $text, 'tone' => $tone]);
        $this->scanLog = array_slice($this->scanLog, 0, self::SCAN_LOG);
    }

    public function askFinish(string $how): void
    {
        if ($this->denies('library.books:edit')) {
            return;
        }

        $this->finishing = $how === 'lost' ? 'lost' : 'keep';
    }

    public function cancelFinish(): void
    {
        $this->finishing = null;
    }

    #[Can('library.books:edit')]
    public function finishCheck(LibraryStockCheckService $stock): void
    {
        $library = $this->library();
        $check = $library ? $stock->current($library) : null;
        $markLost = $this->finishing === 'lost';
        $this->finishing = null;

        if ($check === null) {
            return;
        }

        try {
            $done = $stock->finish($check, $markLost);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->scanLog = [];
        $this->resetPage();
        $this->toast($markLost
            ? trans_choice('{0}Book count finished. No book was missing.|{1}Book count finished. 1 book not found on the shelf is now marked lost.|[2,*]Book count finished. :count books not found on the shelf are now marked lost.', $done->marked_lost, ['count' => $done->marked_lost])
            : __('Book count finished.'));
    }

    // ------------------------------------------------------------- internal

    private function library(): ?Library
    {
        return app(LibraryScope::class)->current();
    }

    /**
     * The filters in the shape the service takes.
     *
     * @return array<string, mixed>
     */
    private function filters(Library $library): array
    {
        $reports = app(LibraryReportService::class);

        return match ($this->report) {
            LibraryReportService::REPORT_BOOKS => ['q' => $this->search, 'category' => $this->category, 'status' => $this->status],
            LibraryReportService::REPORT_REGISTER => [
                'from' => min($this->from, $this->to), 'to' => max($this->from, $this->to),
                'class_id' => $this->class, 'section_id' => $this->class ? $this->section : null, 'borrower' => $this->borrower,
                'card' => $this->card !== '' ? $this->card : null, 'card_label' => $this->pickedCardLabel(),
            ],
            LibraryReportService::REPORT_BORROWER => ['member_id' => $reports->member($library, $this->member)?->id],
            LibraryReportService::REPORT_BOOK => [
                'book_id' => $reports->book($library, $this->book)?->id,
                'copy_id' => $this->copy,
            ],
            LibraryReportService::REPORT_FINES => [
                'from' => min($this->from, $this->to), 'to' => max($this->from, $this->to),
                'class_id' => $this->class, 'section_id' => $this->class ? $this->section : null, 'borrower' => $this->borrower,
                'group' => $this->fineGroup,
                'card' => $this->card !== '' ? $this->card : null, 'card_label' => $this->pickedCardLabel(),
            ],
            LibraryReportService::REPORT_STOCK => [],
            default => ['status' => $this->kind, 'card_label' => $this->cardLabel()],
        };
    }

    private function fileName(Library $library): string
    {
        $code = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', $library->code)) ?: 'library';

        // The picked tile names the file too: "...-register-...-late.xlsx".
        $card = $this->card !== '' && $this->pickedCardLabel() !== null ? '-'.$this->card : '';

        return 'library-'.$code.'-'.match ($this->report) {
            LibraryReportService::REPORT_BOOKS => 'books',
            LibraryReportService::REPORT_REGISTER => 'register-'.min($this->from, $this->to).'-to-'.max($this->from, $this->to),
            LibraryReportService::REPORT_BORROWER => 'borrower-history',
            LibraryReportService::REPORT_BOOK => 'book-history',
            LibraryReportService::REPORT_FINES => 'fines-'.min($this->from, $this->to).'-to-'.max($this->from, $this->to),
            LibraryReportService::REPORT_STOCK => 'stock-check-not-found',
            default => 'lost-damaged'.($this->kind !== '' ? '-'.$this->kind : ''),
        }.$card.'.xlsx';
    }

    private function dropForeignSection(): void
    {
        if ($this->section && ! array_key_exists($this->section, app(ClassSectionOptions::class)->sections($this->class))) {
            $this->section = null;
        }
    }

    /**
     * The classes this library serves, in school order.
     *
     * @return array<int, string>
     */
    private function classOptions(Library $library): array
    {
        return array_intersect_key(
            app(ClassSectionOptions::class)->classes(),
            array_flip($library->classes()->pluck('school_classes.id')->all()),
        );
    }

    private function validDate(string $value): ?string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A page of the query, or every row (to the print limit) while printing.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return LengthAwarePaginator<int, TModel>
     */
    private function rows(Builder $query): LengthAwarePaginator
    {
        return $this->printing
            ? $query->paginate(self::PRINT_LIMIT, ['*'], 'page', 1)
            : $query->paginate(self::PER_PAGE);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $library = $this->library();
        $data = [
            'library' => $library,
            'reportTabs' => [
                LibraryReportService::REPORT_BOOKS => __('Book list'),
                LibraryReportService::REPORT_REGISTER => __('Who took which book'),
                LibraryReportService::REPORT_BORROWER => __('One student’s books'),
                LibraryReportService::REPORT_BOOK => __('Who had this book'),
                LibraryReportService::REPORT_LOST => __('Lost and damaged books'),
                LibraryReportService::REPORT_FINES => __('Fines'),
                LibraryReportService::REPORT_STOCK => __('Count the books (stock check)'),
            ],
            'printLimit' => self::PRINT_LIMIT,
        ];

        if ($library === null) {
            return view('livewire.library.reports', $data);
        }

        $reports = app(LibraryReportService::class);
        $filters = $this->filters($library);

        $data += match ($this->report) {
            LibraryReportService::REPORT_BOOKS => $this->bookListData($reports, $library, $filters),
            LibraryReportService::REPORT_REGISTER => $this->registerData($reports, $library, $filters),
            LibraryReportService::REPORT_BORROWER => $this->borrowerData($reports, $library),
            LibraryReportService::REPORT_BOOK => $this->bookData($reports, $library),
            LibraryReportService::REPORT_FINES => $this->finesData($reports, $library, $filters),
            LibraryReportService::REPORT_STOCK => $this->stockData($library),
            default => $this->lostData($reports, $library, $filters),
        };

        return view('livewire.library.reports', $data);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function bookListData(LibraryReportService $reports, Library $library, array $filters): array
    {
        $books = $this->rows($reports->booksQuery($library, $filters));

        return [
            'paged' => $books,
            'bookRows' => $books->getCollection()->mapWithKeys(fn (LibraryBook $b) => [$b->id => $reports->bookRow($b)]),
            'summary' => $reports->booksSummary($library, $filters),
            'categories' => app(LookupCatalogue::class)->options('library_category'),
            'statuses' => collect(LibraryCopy::STATUSES)->mapWithKeys(fn (string $s) => [$s => LibraryCopy::statusLabel($s)])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function registerData(LibraryReportService $reports, Library $library, array $filters): array
    {
        /** @var array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string} $filters */
        $issues = $this->rows($reports->registerQuery($library, $filters));

        return [
            'paged' => $issues,
            'issueRows' => $this->issueRows($reports, $issues),
            // The tiles count every lending the filters match, a pick or not.
            'summary' => $reports->registerSummary($library, $filters),
            'classes' => $this->classOptions($library),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'range' => $filters,
        ];
    }

    /** @return array<string, mixed> */
    private function borrowerData(LibraryReportService $reports, Library $library): array
    {
        $member = $reports->member($library, $this->member);

        if ($this->member && $member === null) {
            $this->member = null;
        }

        $issues = $member ? $this->rows($reports->memberHistoryQuery($member)) : null;

        return [
            'chosenMember' => $member,
            'memberMatches' => $member ? collect() : $reports->findMembers($library, $this->memberSearch),
            'memberClass' => $member?->student?->currentEnrollment?->classLabel(),
            'paged' => $issues,
            'issueRows' => $issues ? $this->issueRows($reports, $issues) : collect(),
            'stillOut' => $member ? $member->openIssues()->count() : 0,
        ];
    }

    /** @return array<string, mixed> */
    private function bookData(LibraryReportService $reports, Library $library): array
    {
        $book = $reports->book($library, $this->book);

        if ($this->book && $book === null) {
            $this->book = null;
            $this->copy = null;
        }

        $copies = $book ? $reports->copyOptions($book) : [];

        if ($this->copy && ! array_key_exists($this->copy, $copies)) {
            $this->copy = null;
        }

        $issues = $book ? $this->rows($reports->bookHistoryQuery($book, $this->copy)) : null;

        return [
            'chosenBook' => $book,
            'bookMatches' => $book ? collect() : $reports->findBooks($library, $this->bookSearch),
            'copyOptions' => $copies,
            'paged' => $issues,
            'issueRows' => $issues ? $this->issueRows($reports, $issues) : collect(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function lostData(LibraryReportService $reports, Library $library, array $filters): array
    {
        $copies = $this->rows($reports->lostQuery($library, $filters));

        return [
            'paged' => $copies,
            'lostRows' => $copies->getCollection()->mapWithKeys(fn (LibraryCopy $c) => [$c->id => $reports->lostRow($c)]),
            'summary' => $reports->lostSummary($library, $filters),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function finesData(LibraryReportService $reports, Library $library, array $filters): array
    {
        /** @var array{from: string, to: string, class_id?: ?int, section_id?: ?int, borrower?: ?string, group?: string} $filters */
        // The tiles add up every fine the filters match; with a tile picked,
        // the list's own total row adds up only the fines it shows.
        $summary = $reports->finesSummary($library, array_merge($filters, ['card' => null]));
        $data = [
            'summary' => $summary,
            'listTotals' => $this->card !== '' ? $reports->finesSummary($library, $filters) : $summary,
            'classes' => $this->classOptions($library),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'range' => $filters,
            'feeHead' => FeeHead::query()->where('system_key', FeeHead::SYSTEM_LIBRARY_FINE)->value('name') ?? __('Library fine'),
            'fineEnabled' => (bool) $library->fine_enabled,
        ];

        if ($this->fineGroup === LibraryReportService::FINES_BY_BORROWER) {
            $paged = $reports->fineBorrowerPage($library, $filters, $this->printing ? self::PRINT_LIMIT : self::PER_PAGE, $this->printing ? 1 : $this->getPage());

            return $data + ['paged' => $paged, 'fineRows' => collect()];
        }

        $paged = $this->rows($reports->finesQuery($library, $filters));
        $figures = app(LibraryFineService::class)->figures($paged->getCollection());
        $classes = $reports->classLabels($paged->getCollection()->map(fn (LibraryFine $f) => $f->issue)->filter());

        return $data + [
            'paged' => $paged,
            'fineRows' => $paged->getCollection()->mapWithKeys(fn (LibraryFine $f) => [$f->id => $reports->fineRow($f, $figures[$f->id], $classes)]),
        ];
    }

    /** @return array<string, mixed> */
    private function stockData(Library $library): array
    {
        $stock = app(LibraryStockCheckService::class);
        $check = $stock->current($library);

        return [
            'check' => $check,
            'lastCheck' => $check ? null : $stock->lastFinished($library),
            'progress' => $check ? $stock->progress($check) : null,
            'paged' => $check ? $this->rows($stock->missingQuery($check)) : null,
            'canCheck' => Gate::allows('library.books:edit'),
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, LibraryIssue>  $issues
     * @return Collection<int, array<string, mixed>>
     */
    private function issueRows(LibraryReportService $reports, LengthAwarePaginator $issues): Collection
    {
        $classes = $reports->classLabels($issues->getCollection());

        return $issues->getCollection()->mapWithKeys(fn (LibraryIssue $i) => [$i->id => $reports->issueRow($i, $classes)]);
    }

    /** Used by the view for a member's line in the picker. */
    public static function memberDetail(LibraryMember $member): string
    {
        return $member->isStudent()
            ? (string) ($member->student?->currentEnrollment?->classLabel() ?? __('Student'))
            : __('Staff');
    }
}
