<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\FeeCompanyService;
use App\Services\FeeDemandSlipService;
use App\Services\FeeDuesReportService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Lists\PageSizes;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Reports -> Fee dues report (owner, 2026-12-03), laid out like Fee
 * collection: filters, cards, totals by head and class, then every unpaid
 * instalment, those still to come too. FeeDefaultersReport is the same screen
 * over the late ones only. Read-only; every figure is FeeDuesReportService's.
 * Ticked dues print as a fee demand slip for the parent (owner, 2026-12-22,
 * FeeDemandSlipService), with a permission of its own.
 */
class FeeDuesReport extends Component
{
    use InteractsWithToasts;
    use WithPagination;

    public const SLIP = 'reports.fees.demand-slip';

    /** @var list<int|string> Bill line ids ticked; strings, as the checkboxes send them. */
    public array $picked = [];

    /** @var array<string, array{lines: Collection, defaulters: Collection, listed: Collection}> what rows() read, by its filters */
    private array $read = [];

    /**
     * The cards that narrow the list; beside them "head:ID" and "class:ID", a
     * line of By fee head or By class, and on Defaulters a band of
     * FeeReportService::BUCKETS.
     */
    public const CARDS = FeeDuesReportService::CARDS;

    /** Due dates; empty for no limit. */
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    #[Url]
    public ?int $company = null;

    #[Url]
    public string $card = '';

    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    public function mount(): void
    {
        $this->authorize($this->pageAbility());

        $this->tidy();

        if ($this->section && ! array_key_exists($this->section, app(ClassSectionOptions::class)->sections($this->class))) {
            $this->section = null;
        }
    }

    protected function pageAbility(): string
    {
        return 'reports.fees.dues';
    }

    /** Only instalments past their due date (Defaulters). */
    protected function lateOnly(): bool
    {
        return false;
    }

    protected function routeName(): string
    {
        return 'reports.fees.dues';
    }

    public function updated(string $property): void
    {
        // Ticking changes nothing on the list.
        if (str_starts_with($property, 'picked')) {
            return;
        }

        // Another list: a tick no longer on screen must not be printed or sent.
        if (! str_starts_with($property, 'paginators') && $property !== 'perPage') {
            $this->picked = [];
        }

        // A new class brings its own sections; the old one's is always dropped.
        // So is a By class line picked under the old one.
        if ($property === 'class') {
            $this->section = null;
            $this->card = str_starts_with($this->card, 'class:') ? '' : $this->card;
        }

        $this->tidy();

        if (! str_starts_with($property, 'paginators')) {
            $this->resetPage();
        }
    }

    /** A card narrows the list to what it counts; a second click, or the total's card, shows everything. */
    public function pickCard(string $card = ''): void
    {
        $this->picked = [];
        $this->card = $this->card === $card ? '' : $card;
        $this->tidy();
        $this->resetPage();
        $this->js("document.getElementById('dues-list')?.scrollIntoView({ behavior: 'smooth', block: 'start' })");
    }

    /**
     * Every row of the list as filtered, on all its pages (owner,
     * 2026-12-28): a student whose dues run over two pages gets them all on
     * one slip.
     */
    public function tickAll(): void
    {
        $this->picked = $this->rows()['listed']->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function clearFilters(): void
    {
        $this->reset(['from', 'to', 'search', 'class', 'section', 'company', 'card', 'picked']);
        $this->resetPage();
    }

    /** The list as on screen: the filters and the picked card, which the file names on its first row. */
    #[Can('reports.fees.dues')]
    public function export(): StreamedResponse
    {
        return app(FeeDuesReportService::class)->downloadPicked($this->filters(), $this->lateOnly(), $this->card);
    }

    /**
     * One page a student, three copies each: the address of its print view,
     * which the button opens in the new tab it opened on the click (owner,
     * 2026-12-22: a new tab, so the list and its ticks stay). Null, with the
     * reason shown, when there is nothing to print; the button closes the tab.
     */
    #[Can(self::SLIP)]
    #[Renderless]
    public function slipUrl(FeeDemandSlipService $service): ?string
    {
        $slips = $service->slips($this->pickedIds());

        if ($slips->isEmpty()) {
            $this->toastError(__('Select at least one due first.'));

            return null;
        }

        if ($slips->count() > FeeDemandSlipService::MAX_STUDENTS) {
            $this->toastError(__('You selected :count students. Print for at most :max at a time.', ['count' => $slips->count(), 'max' => FeeDemandSlipService::MAX_STUDENTS]));

            return null;
        }

        return $service->pdf($slips)->printLater('fee-demand-slips-'.today()->format('Y-m-d').'.pdf');
    }

    /** @return list<int> */
    protected function pickedIds(): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $this->picked))));
    }

    private function tidy(): void
    {
        $this->from = $this->validDate($this->from);
        $this->to = $this->validDate($this->to);
        $this->perPage = PageSizes::valid($this->perPage);
        $this->card = app(FeeDuesReportService::class)->validCard($this->card, $this->lateOnly());
    }

    /**
     * The filtered lines, their defaulters, and what the picked card leaves on
     * the list; read once a request while the filters stay the same.
     *
     * @return array{lines: Collection, defaulters: Collection, listed: Collection}
     */
    private function rows(): array
    {
        $key = serialize([$this->filters(), $this->card]);

        if (! isset($this->read[$key])) {
            $reports = app(FeeDuesReportService::class);
            $lines = $reports->lines($this->filters(), $this->lateOnly());
            $defaulters = $reports->defaulters($lines);

            $this->read = [$key => [
                'lines' => $lines,
                'defaulters' => $defaulters,
                'listed' => $reports->listed($lines, $defaulters, $this->card),
            ]];
        }

        return $this->read[$key];
    }

    /** @return array<string, mixed> */
    private function filters(): array
    {
        [$from, $to] = [$this->from ?: null, $this->to ?: null];

        // Dates the wrong way round are read the right way round.
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [
            'from' => $from,
            'to' => $to,
            'search' => $this->search,
            'class_id' => $this->class,
            'section_id' => $this->class ? $this->section : null,
            'company_id' => $this->company,
        ];
    }

    private function validDate(string $value): string
    {
        try {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value ? $value : '';
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * What the view needs for sending a notice; nothing here, dues are not sent.
     *
     * @return array<string, mixed>
     */
    protected function extra(): array
    {
        return ['canNotify' => false, 'drafts' => null];
    }

    #[Layout('components.layouts.app')]
    public function render(FeeDuesReportService $reports)
    {
        ['lines' => $lines, 'defaulters' => $defaulters, 'listed' => $listed] = $this->rows();

        $last = max(1, (int) ceil($listed->count() / $this->perPage));
        $page = min(max(1, (int) $this->getPage()), $last);

        return view('livewire.reports.fee-dues-report', $this->extra() + [
            'rows' => new LengthAwarePaginator($listed->forPage($page, $this->perPage)->values(), $listed->count(), $this->perPage, $page, ['path' => route($this->routeName()), 'pageName' => 'page']),
            'summary' => $reports->summary($lines, $defaulters),
            'totals' => $reports->totals($listed),
            'late' => $this->lateOnly(),
            'canCollect' => Gate::allows('fees.collect'),
            'canSlip' => Gate::allows(self::SLIP),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'companies' => app(FeeCompanyService::class)->filterOptions(),
            'pageSizes' => PageSizes::labels(),
            'cardLabel' => $reports->cardLabel($this->card, $listed),
        ]);
    }
}
