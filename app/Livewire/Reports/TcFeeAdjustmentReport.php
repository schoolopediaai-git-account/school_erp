<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Services\FeeCompanyService;
use App\Services\TcFeeAdjustmentReportService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Lists\PageSizes;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * TC fee adjustments: the dues closed because a student took a TC without
 * paying ("TC taken" on Collect fees) - what each student was assigned, what
 * was paid, what was closed and what the fees came to after the TC.
 *
 * Read-only. Every figure - the rows, the totals, the Excel file, the PDF -
 * comes from TcFeeAdjustmentReportService, so the screen and the downloads
 * can never disagree.
 *
 * It rides on the Fee dues ability, as Concessions and waivers does.
 */
class TcFeeAdjustmentReport extends Component
{
    use WithPagination;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    #[Url]
    public string $search = '';

    /** Undone adjustments are hidden by default: they no longer stand. */
    #[Url]
    public bool $undone = false;

    #[Url]
    public string $sort = 'date';

    #[Url]
    public string $dir = 'asc';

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
        $this->authorize('fees.dues');

        [$from, $to] = $this->report()->defaultRange();
        $this->from = $this->validDate($this->from) ?? $from;
        $this->to = $this->validDate($this->to) ?? $to;
        $this->perPage = $this->pageSize($this->perPage);
        $this->sort = in_array($this->sort, TcFeeAdjustmentReportService::SORTS, true) ? $this->sort : 'date';
        $this->dir = $this->dir === 'desc' ? 'desc' : 'asc';

        $this->dropForeignSection();
    }

    public function updated(string $property): void
    {
        if ($property === 'perPage') {
            $this->perPage = $this->pageSize($this->perPage);
        }

        [$from, $to] = $this->report()->defaultRange();

        if ($property === 'from') {
            $this->from = $this->validDate($this->from) ?? $from;
        }

        if ($property === 'to') {
            $this->to = $this->validDate($this->to) ?? $to;
        }

        $this->resetPage();
    }

    /** A new class brings its own sections; the old one's is always dropped. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function sortOn(string $column): void
    {
        if (! in_array($column, TcFeeAdjustmentReportService::SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'search', 'undone', 'company']);
        [$this->from, $this->to] = $this->report()->defaultRange();
        $this->resetPage();
    }

    /** Every matching adjustment and the summary, as one workbook. */
    #[Can('fees.dues')]
    public function export(): StreamedResponse
    {
        $filters = $this->filters();

        return $this->report()->download($filters, $this->fileName($filters).'.xlsx');
    }

    /** The list as the filters leave it, A4 on its side, to print or send. */
    #[Can('fees.dues')]
    public function printList(): ?StreamedResponse
    {
        $report = $this->report();
        $filters = $this->filters();
        $query = $report->query($filters);

        if ((clone $query)->count() > TcFeeAdjustmentReportService::PDF_LIMIT) {
            $this->dispatch(
                'toast',
                message: __('That is more than :n lines to print. Narrow the filters, or download the Excel file instead.', ['n' => number_format(TcFeeAdjustmentReportService::PDF_LIMIT)]),
                variant: 'error',
            );

            return null;
        }

        $school = app(SchoolContext::class)->school();

        $pdf = Pdf::loadView('pdf.fees.tc-adjustment-report', [
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            'rows' => $report->rowsFor($query->get()),
            'summary' => $report->summary($filters),
            'money' => TcFeeAdjustmentReportService::MONEY,
            'filters' => $report->describe($filters),
        ])->setPaper('a4', 'landscape');

        // Opens as a printable page first: paper, orientation, then Print or PDF.
        $this->redirect($pdf->printLater($this->fileName($filters).'.pdf'));

        return null;
    }

    /**
     * @return array{from: string, to: string, class_id: ?int, section_id: ?int, search: ?string, company_id: ?int, include_undone: bool, sort: string, dir: string}
     */
    private function filters(): array
    {
        return $this->report()->normalise([
            'from' => $this->from,
            'to' => $this->to,
            'class_id' => $this->class,
            'section_id' => $this->class ? $this->section : null,
            'search' => $this->search,
            'company_id' => $this->company,
            'include_undone' => $this->undone,
            'sort' => $this->sort,
            'dir' => $this->dir,
        ]);
    }

    /** @param array{from: string, to: string} $filters */
    private function fileName(array $filters): string
    {
        return 'tc-fee-adjustments-'.$filters['from'].'-to-'.$filters['to'];
    }

    private function report(): TcFeeAdjustmentReportService
    {
        return app(TcFeeAdjustmentReportService::class);
    }

    private function dropForeignSection(): void
    {
        if ($this->section && ! array_key_exists($this->section, app(ClassSectionOptions::class)->sections($this->class))) {
            $this->section = null;
        }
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
        $report = $this->report();
        $filters = $this->filters();

        $adjustments = $report->query($filters)->paginate($this->perPage);

        return view('livewire.reports.tc-fee-adjustment-report', [
            'adjustments' => $adjustments,
            'rows' => $report->rowsFor($adjustments->getCollection()),
            'summary' => $report->summary($filters),
            // The whole session, every student together (owner, 2026-11-19).
            'session' => $report->sessionTotals(),
            'money' => TcFeeAdjustmentReportService::MONEY,
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'companies' => app(FeeCompanyService::class)->filterOptions(),
            'pageSizes' => PageSizes::labels(),
            'range' => $filters,
        ]);
    }
}
