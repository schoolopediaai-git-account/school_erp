<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\PicksACard;
use App\Services\FeeCompanyService;
use App\Services\FeeConcessionReportService;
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
 * Concessions and waivers: what the school let students off over a date
 * range - concessions from its list and at the counter, fees and late fees
 * waived off.
 *
 * Read-only. Every figure - the rows, the totals, the Excel file, the PDF -
 * comes from FeeConcessionReportService, so the screen and the downloads can
 * never disagree.
 *
 * It rides on the Fee dues ability, as Fee collection does.
 */
class FeeConcessionReport extends Component
{
    use PicksACard;
    use WithPagination;

    public const VIEWS = ['entries', 'students'];

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** A FeeConcessionReportService::KINDS code, '' for every kind. */
    #[Url]
    public string $type = '';

    #[Url]
    public ?int $head = null;

    #[Url]
    public ?int $by = null;

    #[Url]
    public string $search = '';

    /** Reversed entries are hidden by default: they no longer stand. */
    #[Url]
    public bool $reversed = false;

    /** One line an entry, or one line a student. */
    #[Url]
    public string $view = 'entries';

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
        $this->view = in_array($this->view, self::VIEWS, true) ? $this->view : 'entries';
        $this->sort = in_array($this->sort, FeeConcessionReportService::SORTS, true) ? $this->sort : 'date';
        $this->dir = $this->dir === 'desc' ? 'desc' : 'asc';

        if ($this->type !== '' && ! array_key_exists($this->type, FeeConcessionReportService::KINDS)) {
            $this->type = '';
        }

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

        if ($property === 'view' && ! in_array($this->view, self::VIEWS, true)) {
            $this->view = 'entries';
        }

        if ($property === 'type' && $this->type !== '' && ! array_key_exists($this->type, FeeConcessionReportService::KINDS)) {
            $this->type = '';
        }

        // A new Type says which kind to list, so a picked tile gives way to it.
        if ($property === 'type') {
            $this->card = '';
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
        if (! in_array($column, FeeConcessionReportService::SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'type', 'head', 'by', 'search', 'reversed', 'company', 'card']);
        [$this->from, $this->to] = $this->report()->defaultRange();
        $this->resetPage();
    }

    /** Every matching entry, a line a student and the summary, as one workbook. */
    #[Can('fees.dues')]
    public function export(): StreamedResponse
    {
        $filters = $this->listFilters();

        return $this->report()->download($filters, $this->fileName($filters).'.xlsx');
    }

    /** The list as the filters leave it, A4 on its side, to print or send. */
    #[Can('fees.dues')]
    public function printList(): ?StreamedResponse
    {
        $report = $this->report();
        $filters = $this->listFilters();
        $query = $report->query($filters);

        if ((clone $query)->count() > FeeConcessionReportService::PDF_LIMIT) {
            $this->dispatch(
                'toast',
                message: __('That is more than :n lines to print. Narrow the filters, or download the Excel file instead.', ['n' => number_format(FeeConcessionReportService::PDF_LIMIT)]),
                variant: 'error',
            );

            return null;
        }

        $entries = $query->get();
        $school = app(SchoolContext::class)->school();

        $pdf = Pdf::loadView('pdf.fees.concession-report', [
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            'entries' => $entries,
            'rows' => $report->rowsFor($entries),
            // The figures cover everything the filters match; the "Total (all
            // pages)" line adds up the list, so under a picked tile it is that
            // tile's kind alone ($filters here are already the list's).
            'summary' => $summary = $report->summary($this->filters()),
            'listSummary' => $this->card !== '' ? $report->summary($filters) : $summary,
            'kinds' => FeeConcessionReportService::KINDS,
            'filters' => $report->describe($filters),
        ])->setPaper('a4', 'landscape');

        // Opens as a printable page first: paper, orientation, then Print or PDF.
        $this->redirect($pdf->printLater($this->fileName($filters).'.pdf'));

        return null;
    }

    /**
     * @return array{from: string, to: string, class_id: ?int, section_id: ?int, kind: ?string, head_id: ?int, given_by: ?int, search: ?string, student_id: ?int, company_id: ?int, include_reversed: bool, sort: string, dir: string}
     */
    private function filters(): array
    {
        return $this->report()->normalise([
            'from' => $this->from,
            'to' => $this->to,
            'class_id' => $this->class,
            'section_id' => $this->class ? $this->section : null,
            'kind' => $this->type,
            'head_id' => $this->head,
            'given_by' => $this->by,
            'search' => $this->search,
            'company_id' => $this->company,
            'include_reversed' => $this->reversed,
            'sort' => $this->sort,
            'dir' => $this->dir,
        ]);
    }

    /**
     * The filters the list, the Excel file and the PDF use: the page's
     * filters, narrowed to the kind of the tile picked above the list. The
     * tiles themselves keep using filters(), so each still shows its figure.
     *
     * @return array{from: string, to: string, class_id: ?int, section_id: ?int, kind: ?string, head_id: ?int, given_by: ?int, search: ?string, student_id: ?int, company_id: ?int, include_reversed: bool, sort: string, dir: string}
     */
    private function listFilters(): array
    {
        $filters = $this->filters();

        if ($this->card === '') {
            return $filters;
        }

        // Under a Type that is another kind, nothing can match - and the
        // list says so, rather than quietly ignoring one of the two.
        if ($filters['kind'] !== null && $filters['kind'] !== $this->card) {
            $filters['kind'] = $this->card;
            $filters['student_id'] = 0; // no student has id 0: an empty list

            return $filters;
        }

        $filters['kind'] = $this->card;

        return $filters;
    }

    /**
     * The tiles that narrow the list: each kind of relief.
     *
     * @return array<string, string>
     */
    protected function cardLabels(): array
    {
        return array_map(fn (string $label) => __($label), FeeConcessionReportService::KINDS);
    }

    /** @param array{from: string, to: string} $filters */
    private function fileName(array $filters): string
    {
        return 'concessions-and-waivers-'.$filters['from'].'-to-'.$filters['to'];
    }

    private function report(): FeeConcessionReportService
    {
        return app(FeeConcessionReportService::class);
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
        $listFilters = $this->listFilters();

        $entries = null;
        $students = null;
        $rows = [];
        $studentRows = [];

        if ($this->view === 'students') {
            $students = $report->byStudentQuery($listFilters)->paginate($this->perPage);
            $enrollments = $report->enrollmentsFor($students->items());

            foreach ($students->items() as $line) {
                $studentRows[] = $report->studentRow($line, $enrollments->get((int) $line->student_id));
            }
        } else {
            $entries = $report->query($listFilters)->paginate($this->perPage);
            $rows = $report->rowsFor($entries->getCollection());
        }

        return view('livewire.reports.fee-concession-report', [
            'entries' => $entries,
            'students' => $students,
            'rows' => $rows,
            'studentRows' => $studentRows,
            'summary' => $summary = $report->summary($filters),
            // "Total (all pages)" adds up the list, so under a picked tile it
            // is that tile's kind alone; the tiles keep the whole figure.
            'listSummary' => $this->card !== '' ? $report->summary($listFilters) : $summary,
            'kinds' => FeeConcessionReportService::KINDS,
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'heads' => $report->heads(),
            'givers' => $report->givers(),
            'companies' => app(FeeCompanyService::class)->filterOptions(),
            'pageSizes' => PageSizes::labels(),
            'range' => $filters,
        ]);
    }
}
