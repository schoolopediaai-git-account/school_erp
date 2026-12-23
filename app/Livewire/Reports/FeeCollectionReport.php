<?php

namespace App\Livewire\Reports;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeLedgerEntry;
use App\Models\FeeReceipt;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCompanyService;
use App\Services\FeeEntryRemovalService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SessionDay;
use App\Support\Lists\PageSizes;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Fee collection: the receipts taken over a date range (the day book a
 * cashier hands over and the month an accountant closes) and, beside them,
 * the concessions and waive offs given over the same days - never counted as
 * money collected.
 *
 * Read-only, but for Delete on a line (fees.entry.delete,
 * FeeEntryRemovalService). Every figure - the rows, the totals, the Excel file - comes from
 * FeeCollectionReportService, so the screen and the download can never
 * disagree about what was collected.
 *
 * It rides on the Fee dues ability: somebody who may read who owes what may
 * read what came in.
 */
class FeeCollectionReport extends Component
{
    use InteractsWithToasts, WithPagination;

    /** The line Delete is asking about: "r-12" a receipt, "l-40" a relief entry; '' for none. */
    public string $removing = '';

    public string $removeReason = '';

    /** @var list<int|string> the receipt's fees ticked to delete (FeeEntryRemovalService::parts) */
    public array $removeParts = [];

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** A payment_mode lookup code, '' for every mode. */
    #[Url]
    public string $mode = '';

    /** Cancelled receipts are hidden by default: they are not money in the drawer. */
    #[Url]
    public bool $cancelled = false;

    /** Receipts, relief or both (FeeCollectionReportService::SHOWS). Both, as the owner asked. */
    #[Url]
    public string $show = FeeCollectionReportService::SHOW_BOTH;

    /** A student's name or admission number - receipts and relief alike. */
    #[Url]
    public string $search = '';

    /** The card, or line of By mode or By class, clicked above the list (FeeCollectionReportService::knowsCard), '' for none. */
    #[Url]
    public string $card = '';

    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    /**
     * The "School" filter (multi-company plan §4.4): an accounts company's
     * id, null for every school. Shown only with two or more companies.
     */
    #[Url]
    public ?int $company = null;

    public function mount(): void
    {
        $this->authorize($this->pageAbility());

        // Today is what the office asks for first (the session's last day when
        // an earlier session is picked in the top bar); a wider range is picked by hand.
        $this->from = $this->validDate($this->from) ?? SessionDay::date();
        $this->to = $this->validDate($this->to) ?? SessionDay::date();
        $this->perPage = $this->pageSize($this->perPage);
        $this->show = $this->validShow($this->show);
        $this->card = $this->validCard($this->card);

        // A section from a bookmark that the class does not run is dropped
        // rather than silently emptying the list.
        $this->dropForeignSection();
    }

    protected function pageAbility(): string
    {
        return 'fees.dues';
    }

    public function updated(string $property): void
    {
        if ($property === 'perPage') {
            $this->perPage = $this->pageSize($this->perPage);
        }

        // A date cleared or half-typed falls back rather than breaking the query.
        if ($property === 'from') {
            $this->from = $this->validDate($this->from) ?? SessionDay::date();
        }

        if ($property === 'to') {
            $this->to = $this->validDate($this->to) ?? SessionDay::date();
        }

        if ($property === 'show') {
            $this->show = $this->validShow($this->show);
            $this->card = '';
        }

        if ($property === 'card') {
            $this->card = $this->validCard($this->card);
        }

        if (in_array($property, ['from', 'to', 'class', 'section', 'mode', 'cancelled', 'show', 'search', 'perPage', 'company', 'card'], true)) {
            $this->resetPage();
        }
    }

    /** A new class brings its own sections; the old one's is always dropped. */
    public function updatedClass(): void
    {
        $this->section = null;

        // A By class line picked under the old class goes with it.
        if (str_starts_with($this->card, 'class:')) {
            $this->card = '';
        }
    }

    /** A card narrows the list below to what it counts; a second click shows everything again. */
    public function pickCard(string $card): void
    {
        $card = $this->validCard($card);
        $this->card = $this->card === $card ? '' : $card;
        $this->resetPage();

        if ($this->card !== '') {
            $this->js("document.getElementById('collection-list')?.scrollIntoView({ behavior: 'smooth', block: 'start' })");
        }
    }

    #[Can('fees.entry.delete')]
    public function askRemove(string $key): void
    {
        $this->removing = $key;
        $this->removeReason = '';
        $parts = array_keys($this->removingParts());
        // One fee is simply ticked; of several, the person picks.
        $this->removeParts = count($parts) === 1 ? [(string) $parts[0]] : [];
        $this->resetErrorBag(['removeReason', 'removeParts']);
    }

    /** @return array<int, array{label: string, amount: float}> the fees of the receipt Delete asks about */
    protected function removingParts(): array
    {
        $receipt = preg_match('/^r-(\d+)$/', $this->removing, $m) ? FeeReceipt::query()->find((int) $m[1]) : null;

        return $receipt ? app(FeeEntryRemovalService::class)->parts($receipt) : [];
    }

    public function cancelRemove(): void
    {
        $this->reset(['removing', 'removeReason', 'removeParts']);
        $this->resetErrorBag(['removeReason', 'removeParts']);
    }

    #[Can('fees.entry.delete')]
    public function remove(FeeEntryRemovalService $removal): void
    {
        if (! preg_match('/^([rl])-(\d+)$/', $this->removing, $m)) {
            return;
        }

        try {
            if ($m[1] === 'r') {
                $removal->receipt(FeeReceipt::query()->find((int) $m[2]) ?? throw new DomainRefusal(__('That receipt is already deleted.')), $this->removeReason, auth()->user(), array_map('intval', $this->removeParts));
            } else {
                $removal->relief(FeeLedgerEntry::query()->findOrFail((int) $m[2]), $this->removeReason, auth()->user());
            }
        } catch (DomainRefusal $e) {
            $this->addError($e->field === 'parts' ? 'removeParts' : 'removeReason', $e->getMessage());

            return;
        }

        $this->cancelRemove();
        $this->toast(__('Entry deleted.'));
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'mode', 'cancelled', 'show', 'search', 'company', 'card']);
        $this->from = SessionDay::date();
        $this->to = SessionDay::date();
        $this->resetPage();
    }

    /**
     * Every matching line as a spreadsheet, not just the page on screen -
     * the same filters, through the same service the table reads.
     */
    #[Can('fees.dues')]
    public function export(): StreamedResponse
    {
        $filters = $this->filters();

        return app(FeeCollectionReportService::class)->download(
            $filters,
            'fee-collection-'.$filters['from'].'-to-'.$filters['to'].'.xlsx',
        );
    }

    /**
     * The filters in the shape the service takes. Dates entered the wrong way
     * round are read the right way round - nobody means "from the 31st to
     * the 1st".
     *
     * @return array{from: string, to: string, class_id: ?int, section_id: ?int, mode_code: ?string, include_cancelled: bool, show: string, search: string, company_id: ?int, card: ?string}
     */
    protected function filters(): array
    {
        [$from, $to] = $this->from <= $this->to ? [$this->from, $this->to] : [$this->to, $this->from];

        return [
            'from' => $from,
            'to' => $to,
            'class_id' => $this->class,
            // A section only means something under its class.
            'section_id' => $this->class ? $this->section : null,
            'mode_code' => $this->mode !== '' ? $this->mode : null,
            'include_cancelled' => $this->cancelled,
            'show' => $this->show,
            'search' => $this->search,
            'company_id' => app(FeeCompanyService::class)->validFilter($this->company),
            'card' => $this->card !== '' ? $this->card : null,
        ];
    }

    private function dropForeignSection(): void
    {
        if ($this->section && ! array_key_exists($this->section, app(ClassSectionOptions::class)->sections($this->class))) {
            $this->section = null;
        }
    }

    private function validShow(string $show): string
    {
        return array_key_exists($show, FeeCollectionReportService::SHOWS) ? $show : FeeCollectionReportService::SHOW_BOTH;
    }

    private function validCard(string $card): string
    {
        return FeeCollectionReportService::validCard($card, $this->show);
    }

    private function pageSize(int $size): int
    {
        return PageSizes::valid($size);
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

    #[Layout('components.layouts.app')]
    public function render()
    {
        $reports = app(FeeCollectionReportService::class);
        $filters = $this->filters();

        $lines = $reports->lines($filters)->paginate($this->perPage);

        return view('livewire.reports.fee-collection-report', [
            'lines' => $lines,
            // The service's own reading of each line, so a column means the
            // same here as in the Excel file.
            'rows' => $rows = $reports->linesFor($lines->getCollection(), $filters),
            'canDelete' => Gate::allows(FeeEntryRemovalService::ABILITY),
            'removingParts' => $this->removingParts(),
            'removingRow' => $this->removing !== '' ? collect($rows)->firstWhere('key', $this->removing) : null,
            'summary' => $reports->summary($filters),
            'totals' => $reports->listTotals($filters),
            'cardLabel' => $this->card !== '' ? $reports->cardLabel($this->card) : null,
            'relief' => $this->show !== FeeCollectionReportService::SHOW_RECEIPTS ? $reports->reliefSummary($filters) : null,
            'shows' => array_map(fn (string $label) => __($label), FeeCollectionReportService::SHOWS),
            'types' => FeeCollectionReportService::TYPES,
            // The concessions report over the same days and class.
            'reliefReport' => route('reports.fees.concessions', array_filter([
                'from' => $filters['from'], 'to' => $filters['to'],
                'class' => $filters['class_id'], 'section' => $filters['section_id'],
            ])),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'modes' => app(LookupCatalogue::class)->options('payment_mode'),
            'companies' => app(FeeCompanyService::class)->filterOptions(),
            'pageSizes' => PageSizes::labels(),
            'range' => $filters,
        ]);
    }
}
