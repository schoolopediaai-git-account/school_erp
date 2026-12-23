<?php

namespace App\Livewire\Inventory;

use App\Livewire\Concerns\PicksACard;
use App\Livewire\Concerns\PicksRowsPerPage;
use App\Services\Accounts\FinancialYearService;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockReportExport;
use App\Services\Inventory\StockReportService;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Store reports (inventory-module.md §7, M19-13): one screen, a report
 * picker on top, the dates (today, this month, last month, any month, this
 * year, or From-To), the store and category, then the report's tiles and
 * table. A row or a total opens a drawer with the entries behind it.
 *
 * Thin (ADR-002): every figure is StockReportService's, the files are
 * StockReportExport's. The choice lives in the URL so the back button and a
 * bookmark ("Bought, this month, Main store") both work.
 *
 * Money shows only with `inventory.reports` (§3): a store keeper sees the
 * same reports with quantities only - on the screen, the PDF and the Excel.
 *
 * A tile that is a part of the table ("Nothing left" on Running low, "Late"
 * on Still out with staff) narrows the table to its rows (PicksACard,
 * StockReportService::cards); the files follow it.
 */
class Reports extends Component
{
    use PicksACard;
    use PicksRowsPerPage, WithPagination;

    /** Rows per page on the screen; the files carry all of them. */
    #[Url(as: 'report')]
    public string $report = 'stock';

    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'to')]
    public string $to = '';

    /** Store id, '' for every store - a string, as a select sends it. */
    #[Url(as: 'store')]
    public string $store = '';

    #[Url(as: 'category')]
    public string $category = '';

    /** One item's story: the item, and one of its sizes ('' for all sizes). */
    #[Url(as: 'item')]
    public string $item = '';

    #[Url(as: 'size')]
    public string $size = '';

    /** Not moved in how many days. */
    #[Url(as: 'days')]
    public int $days = 90;

    /** "Any month": '2026-08', or '' when the dates were set another way. */
    public string $month = '';

    /**
     * The figure open in the drawer - a row's drill, as StockReportService
     * made it. Sent back by the browser, so the service trusts none of it.
     *
     * @var array<string, mixed>|null
     */
    public ?array $drill = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('inventory.view'), 403);

        $this->report = array_key_exists($this->report, StockReportService::REPORTS) ? $this->report : 'stock';
        $today = CarbonImmutable::today();
        $this->from = $this->validDate($this->from) ?? $today->startOfMonth()->toDateString();
        $this->to = $this->validDate($this->to) ?? $today->toDateString();
        $this->days = in_array($this->days, StockReportService::IDLE_DAYS, true) ? $this->days : StockReportService::IDLE_DAYS[0];
    }

    public function show(string $report): void
    {
        if (! array_key_exists($report, StockReportService::REPORTS)) {
            return;
        }

        $this->report = $report;
        $this->drill = null;
        // Each report has its own tiles; a pick never follows to another one.
        $this->card = '';
        $this->resetPage();
    }

    /** @return array<string, string> */
    protected function cardLabels(): array
    {
        return StockReportService::cards($this->report);
    }

    /** Today, this month, last month, this year (April to March). */
    public function quick(string $pick): void
    {
        $today = CarbonImmutable::today();
        [$yearStart] = FinancialYearService::bounds($today);

        [$from, $to] = match ($pick) {
            'today' => [$today, $today],
            'last-month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'year' => [CarbonImmutable::parse($yearStart), $today],
            default => [$today->startOfMonth(), $today],
        };

        $this->from = $from->toDateString();
        $this->to = $to->toDateString();
        $this->month = '';
        $this->resetPage();
    }

    public function updated(string $property): void
    {
        if ($property === 'month' && preg_match('/^\d{4}-\d{2}$/', $this->month) === 1) {
            $start = CarbonImmutable::parse($this->month.'-01');
            $this->from = $start->toDateString();
            $this->to = $start->endOfMonth()->toDateString();
        }

        if (in_array($property, ['from', 'to'], true)) {
            $this->month = '';
            $this->from = $this->validDate($this->from) ?? CarbonImmutable::today()->startOfMonth()->toDateString();
            $this->to = $this->validDate($this->to) ?? CarbonImmutable::today()->toDateString();
            // Dates typed the wrong way round still mean the days between them.
            if ($this->from > $this->to) {
                [$this->from, $this->to] = [$this->to, $this->from];
            }
        }

        if ($property === 'days' && ! in_array((int) $this->days, StockReportService::IDLE_DAYS, true)) {
            $this->days = StockReportService::IDLE_DAYS[0];
        }

        // Another item has other sizes.
        if ($property === 'item') {
            $this->size = '';
        }

        if (in_array($property, ['from', 'to', 'month', 'store', 'category', 'item', 'size', 'days'], true)) {
            $this->drill = null;
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['store', 'category', 'card']);
        $this->drill = null;
        $this->resetPage();
    }

    /** @param array<string, mixed> $drill */
    public function openDrill(array $drill): void
    {
        $this->drill = $drill;
    }

    public function closeDrill(): void
    {
        $this->drill = null;
    }

    public function downloadExcel(StockReportService $reports, StockReportExport $export): StreamedResponse
    {
        abort_unless(Gate::allows('inventory.view'), 403);

        return $export->excel($this->table($reports), $this->fileName().'.xlsx');
    }

    public function downloadPdf(StockReportService $reports, StockReportExport $export): void
    {
        abort_unless(Gate::allows('inventory.view'), 403);

        $this->redirect($export->pdf($this->table($reports), app(SchoolContext::class)->school(), $this->fileName().'.pdf'));
    }

    #[Layout('components.layouts.app')]
    public function render(StockReportService $reports, InventoryMasterService $masters)
    {
        $table = $this->table($reports);
        $canSeeValue = Gate::allows('inventory.reports');

        // The screen pages the body; the totals at the foot stay on every page.
        $rows = $table['rows'];
        $foot = [];
        while ($rows !== [] && end($rows)['kind'] === 'total') {
            array_unshift($foot, array_pop($rows));
        }
        $page = max(1, $this->getPage());
        $size = $this->rowsPerPage();
        $lines = new LengthAwarePaginator(array_slice($rows, ($page - 1) * $size, $size), count($rows), $size, $page, ['path' => route('inventory.reports'), 'pageName' => 'page']);
        $table['rows'] = array_merge($lines->items(), $foot);

        $stores = $masters->storeOptions();

        return view('livewire.inventory.reports', [
            'reportTabs' => array_map(fn (array $labels) => [__($labels[0]), __($labels[1])], StockReportService::REPORTS),
            'table' => $table,
            'lines' => $lines,
            'canSeeValue' => $canSeeValue,
            'stores' => $stores,
            'categories' => $masters->categoryOptions(),
            'items' => $this->report === 'item' ? $reports->itemOptions() : [],
            'sizes' => $this->report === 'item' ? $reports->sizeOptions($this->toId($this->item)) : [],
            'months' => $this->months(),
            'dayOptions' => collect(StockReportService::IDLE_DAYS)->mapWithKeys(fn (int $d) => [$d => __(':days days', ['days' => $d])])->all(),
            'asOn' => in_array($this->report, StockReportService::AS_ON, true),
            'todayOnly' => in_array($this->report, StockReportService::TODAY_ONLY, true),
            'usesCategory' => $this->report !== 'item',
            'behind' => $this->drill !== null ? $reports->behind($this->drill, $this->filters(), $canSeeValue) : null,
            'hasFilters' => $this->store !== '' || $this->category !== '',
        ]);
    }

    /** @return array<string, mixed> */
    private function table(StockReportService $reports): array
    {
        return $reports->report($this->report, $this->filters(), Gate::allows('inventory.reports'));
    }

    /** @return array{from: string, to: string, store: ?int, category: ?int, item: ?int, variant: ?int, days: int, card: string} */
    private function filters(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'store' => $this->toId($this->store),
            'category' => $this->report === 'item' ? null : $this->toId($this->category),
            'item' => $this->toId($this->item),
            'variant' => $this->toId($this->size),
            'days' => $this->days,
            'card' => $this->card,
        ];
    }

    private function fileName(): string
    {
        // A picked tile names the file too: "...-late".
        return StockReportExport::baseName($this->report, $this->from, $this->to).($this->cardLabel() !== null ? '-'.$this->card : '');
    }

    /** @return array<string, string> the last 24 months, newest first: '2026-10' => 'October 2026' */
    private function months(): array
    {
        $months = [];
        $at = CarbonImmutable::today()->startOfMonth();
        for ($i = 0; $i < 24; $i++) {
            $months[$at->format('Y-m')] = $at->translatedFormat('F Y');
            $at = $at->subMonthNoOverflow();
        }

        return $months;
    }

    private function toId(string $value): ?int
    {
        return ctype_digit($value) ? (int) $value : null;
    }

    private function validDate(string $value): ?string
    {
        try {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? CarbonImmutable::parse($value)->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
