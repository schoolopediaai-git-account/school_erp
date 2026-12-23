<?php

namespace App\Livewire\FrontDesk;

use App\Livewire\Attributes\Can;
use App\Services\VisitorReportService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\ParentScope;
use App\Support\Lists\PageSizes;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Front desk -> Visitor report (gate visitor, owner 2026-11-11): every visit
 * between two dates, with the figures on top, to read on the screen and
 * download in Excel (owner 2026-11-11: no print).
 *
 * Thin (ADR-002): the rows, the totals and the Excel file are
 * VisitorReportService's.
 */
class VisitorReport extends Component
{
    use WithPagination;

    public const ABILITY = 'frontdesk.visitors.report';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** A visitor_type code. */
    #[Url]
    public string $type = '';

    /** A visit_purpose code. */
    #[Url]
    public string $purpose = '';

    #[Url]
    public ?int $staff = null;

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** '' every visit, 'inside' still inside, 'out' marked out. */
    #[Url]
    public string $status = '';

    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    public function mount(): void
    {
        abort_if(app(ParentScope::class)->isParent(auth()->user()), 403);
        abort_unless(Gate::allows(self::ABILITY), 403);

        $this->applyFilters();
    }

    public function updated(string $property): void
    {
        $this->applyFilters();
        $this->resetPage();
    }

    /** A new class brings its own sections; the old one's is always dropped. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function clearFilters(): void
    {
        $this->reset(['type', 'purpose', 'staff', 'class', 'section', 'status']);
        [$this->from, $this->to] = $this->report()->defaultRange();
        $this->resetPage();
    }

    /**
     * The "Still inside" tile (owner, 2026-12-13): the same switch as the
     * "Inside or out" filter, so the two always agree; a second click shows
     * every visit again.
     */
    public function pickInside(): void
    {
        $this->status = $this->status === VisitorReportService::INSIDE ? '' : VisitorReportService::INSIDE;
        $this->resetPage();

        if ($this->status !== '') {
            $this->js("document.getElementById('card-list')?.scrollIntoView({ behavior: 'smooth', block: 'start' })");
        }
    }

    /** The "Showing: …" label over the list - the picked tile's name, or null. */
    public function cardLabel(): ?string
    {
        return $this->status === VisitorReportService::INSIDE ? __('Still inside') : null;
    }

    /** "Show all" on that label. */
    public function clearCard(): void
    {
        $this->status = '';
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        [$from, $to] = $this->report()->defaultRange();

        return $this->type !== '' || $this->purpose !== '' || $this->staff !== null || $this->class !== null
            || $this->status !== '' || $this->from !== $from || $this->to !== $to;
    }

    #[Can(self::ABILITY)]
    public function export(): StreamedResponse
    {
        $filters = $this->filters();

        return $this->report()->download($filters, $this->fileName($filters).'.xlsx');
    }

    /** @return array{from: string, to: string, type: ?string, purpose: ?string, staff_id: ?int, class_id: ?int, section_id: ?int, status: ?string} */
    private function filters(): array
    {
        return $this->report()->normalise([
            'from' => $this->from,
            'to' => $this->to,
            'type' => $this->type,
            'purpose' => $this->purpose,
            'staff_id' => $this->staff,
            'class_id' => $this->class,
            'section_id' => $this->section,
            'status' => $this->status,
        ]);
    }

    /** Keep only what the service accepts, so the boxes show what is counted. */
    private function applyFilters(): void
    {
        $f = $this->filters();

        $this->from = $f['from'];
        $this->to = $f['to'];
        $this->type = (string) $f['type'];
        $this->purpose = (string) $f['purpose'];
        $this->status = (string) $f['status'];
        $this->perPage = PageSizes::valid($this->perPage);

        if ($this->section && ! array_key_exists($this->section, app(ClassSectionOptions::class)->sections($this->class))) {
            $this->section = null;
        }
    }

    /** @param  array{from: string, to: string}  $filters */
    private function fileName(array $filters): string
    {
        return 'visitor-report-'.$filters['from'].'-to-'.$filters['to'];
    }

    private function report(): VisitorReportService
    {
        return app(VisitorReportService::class);
    }

    #[Layout('components.layouts.app')]
    public function render(LookupCatalogue $lookups)
    {
        $report = $this->report();
        $filters = $this->filters();

        return view('livewire.front-desk.visitor-report', [
            'visits' => $report->query($filters)->paginate($this->perPage),
            'report' => $report,
            'summary' => $report->summary($filters),
            'visitorTypes' => $lookups->options('visitor_type'),
            'purposes' => $lookups->options('visit_purpose'),
            'staffOptions' => $report->staffOptions(),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'statuses' => [VisitorReportService::INSIDE => __('Still inside'), VisitorReportService::OUT => __('Marked out')],
            'pageSizes' => PageSizes::labels(),
            'range' => $filters,
            'guide' => [
                [
                    'target' => '[data-guide="report-filters"]',
                    'title' => __('Choose what to see'),
                    'body' => __('Pick the dates. Then, if you like, who the visitor is, why they came, whom they met, a class and section, or only those still inside.'),
                ],
                [
                    'target' => '[data-guide="report-figures"]',
                    'title' => __('The totals'),
                    'body' => __('How many visits, how many people came, how many are still inside, and how long a visit takes on average.'),
                ],
                [
                    'target' => '[data-guide="report-list"]',
                    'title' => __('Every visit'),
                    'body' => __('One line for each visit: photo, name, whom they met, the child for a parent, and the in and out time.'),
                ],
                [
                    'target' => '[data-guide="report-files"]',
                    'title' => __('Excel'),
                    'body' => __('Excel saves every visit in the table as a file.'),
                ],
            ],
        ])->title(__('Visitor report'));
    }
}
