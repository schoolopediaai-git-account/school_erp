<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\PicksACard;
use App\Services\StaffLocationReportService;
use App\Support\Context\SchoolContext;
use App\Support\Lists\PageSizes;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Reports -> Staff in / out (location) (staff-location-attendance-contract.md
 * §5): three reports on one screen, a tab each.
 *
 *   log     - In / out log: every in and out the staff apps sent, any result,
 *             with phone, IP, distance and "sent late"; days one login used
 *             two or more phones are flagged
 *   missing - Missing check-out: days closed by the auto check-out, by day
 *             or by month
 *   outside - Time outside school: minutes out between the first in and the
 *             last out, per person per day
 *
 * Print opens the printable view first (paper, orientation, Print, PDF,
 * Excel). Thin (ADR-002): every figure is StaffLocationReportService's.
 * Behind its own tick, nobody's by default.
 */
class StaffLocationReports extends Component
{
    use PicksACard;
    use WithPagination;

    public const ABILITY = 'reports.attendance.location-log';

    #[Url]
    public string $report = 'log';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public ?int $staff = null;

    /** Missing check-out: 'day' one row a day, 'month' one row a person a month. */
    #[Url]
    public string $group = 'day';

    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    public function mount(): void
    {
        $this->authorize(self::ABILITY);

        $this->applyFilters();
    }

    public function updated(string $property): void
    {
        $this->applyFilters();
        $this->resetPage();
    }

    public function show(string $report): void
    {
        // Each tab has its own figures: a tile picked on one means nothing on another.
        $this->card = $report === $this->report ? $this->card : '';
        $this->report = $report;
        $this->applyFilters();
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['staff', 'card']);
        [$this->from, $this->to] = $this->service()->defaultRange();
        $this->group = 'day';
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        [$from, $to] = $this->service()->defaultRange();

        return $this->staff !== null || $this->from !== $from || $this->to !== $to || $this->group !== 'day';
    }

    /** The report as the filters leave it, as a printable page first. */
    #[Can(self::ABILITY)]
    public function printReport(): void
    {
        $service = $this->service();
        $filters = $this->filters();

        $data = $this->reportData($filters, paginate: false);
        if ($data['count'] > StaffLocationReportService::PRINT_LIMIT) {
            $this->dispatch(
                'toast',
                message: __('That is more than :n lines to print. Pick fewer days or one staff member.', ['n' => number_format(StaffLocationReportService::PRINT_LIMIT)]),
                variant: 'error',
            );

            return;
        }

        $school = app(SchoolContext::class)->school();

        $pdf = Pdf::loadView('pdf.staff-location-report', $data + [
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            // The heading names a picked tile, so the paper says what it lists.
            'title' => $this->titles()[$filters['report']].($this->cardLabel() ? ' · '.__('Showing: :card', ['card' => $this->cardLabel()]) : ''),
            'filters' => $filters,
            'range' => $service->describe($filters),
        ])->setPaper('a4', $filters['report'] === 'log' ? 'landscape' : 'portrait');

        $this->redirect($pdf->printLater($this->fileName($filters).'.pdf'));
    }

    /**
     * The tiles that narrow the list: only the In / out log has them.
     *
     * @return array<string, string>
     */
    protected function cardLabels(): array
    {
        return $this->report === 'log'
            ? array_map(fn (string $label) => __($label), StaffLocationReportService::LOG_CARDS)
            : [];
    }

    /** @return array<string, string> */
    private function titles(): array
    {
        return [
            'log' => __('In / out log'),
            'missing' => __('Missing check-out'),
            'outside' => __('Time outside school'),
        ];
    }

    /**
     * The rows for the chosen report, paginated for the screen or whole for
     * the print view.
     *
     * @param  array{report: string, from: string, to: string, staff_id: ?int, group: string}  $filters
     * @return array<string, mixed>
     */
    private function reportData(array $filters, bool $paginate): array
    {
        $service = $this->service();

        if ($filters['report'] === 'log') {
            $query = $service->whereLogCard($service->logQuery($filters), $this->card, $filters);
            $rows = $paginate ? $query->paginate($this->perPage) : $query->get();

            return [
                'rows' => $rows,
                'count' => $paginate ? $rows->total() : $rows->count(),
                'summary' => $service->logSummary($filters),
                'multi' => $service->multiDeviceDays($filters),
            ];
        }

        $all = $filters['report'] === 'missing' ? $service->missing($filters) : $service->outside($filters);
        $rows = $paginate
            ? new LengthAwarePaginator(
                array_slice($all, ($this->getPage() - 1) * $this->perPage, $this->perPage),
                count($all), $this->perPage, $this->getPage(),
                ['path' => request()->url(), 'pageName' => 'page'],
            )
            : $all;

        return [
            'rows' => $rows,
            'count' => count($all),
            'totalMinutes' => $filters['report'] === 'outside' ? array_sum(array_column($all, 'minutes')) : 0,
            'people' => count(array_unique(array_column($all, 'staff'))),
        ];
    }

    /** @return array{report: string, from: string, to: string, staff_id: ?int, group: string} */
    private function filters(): array
    {
        return $this->service()->normalise([
            'report' => $this->report,
            'from' => $this->from,
            'to' => $this->to,
            'staff_id' => $this->staff,
            'group' => $this->group,
        ]);
    }

    /** Keep only what the service accepts, so the boxes show what is counted. */
    private function applyFilters(): void
    {
        $f = $this->filters();

        $this->report = $f['report'];
        $this->from = $f['from'];
        $this->to = $f['to'];
        $this->staff = $f['staff_id'];
        $this->group = $f['group'];
        $this->perPage = PageSizes::valid($this->perPage);
    }

    /** @param array{report: string, from: string, to: string} $filters */
    private function fileName(array $filters): string
    {
        return [
            'log' => 'staff-in-out-log',
            'missing' => 'staff-missing-check-out',
            'outside' => 'staff-time-outside',
        ][$filters['report']].'-'.$filters['from'].'-to-'.$filters['to'];
    }

    private function service(): StaffLocationReportService
    {
        return app(StaffLocationReportService::class);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $filters = $this->filters();

        return view('livewire.reports.staff-location-reports', $this->reportData($filters, paginate: true) + [
            'reportTabs' => [
                'log' => [__('In / out log'), __('Log')],
                'missing' => [__('Missing check-out'), __('Missing')],
                'outside' => [__('Time outside school'), __('Outside')],
            ],
            'title' => $this->titles()[$filters['report']],
            'staffOptions' => $this->service()->staffOptions(),
            'pageSizes' => PageSizes::labels(),
            'range' => $filters,
            'bounds' => $this->service()->sessionBounds(),
        ])->title($this->titles()[$filters['report']]);
    }
}
