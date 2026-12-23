<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Services\StaffFaceReportService;
use App\Support\Context\SchoolContext;
use App\Support\Lists\PageSizes;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Reports -> Staff face attendance log (staff-face-kiosk-plan.md §6.5): two
 * tabs on one screen.
 *
 *   scans   - every face scan on a kiosk phone, any result, with the match
 *             score, the person who took it, the phone and the distance; the
 *             small photo opens in a drawer
 *   refused - every refused QR scan: somebody tried to start a kiosk and was
 *             turned down (no permission, old QR, too far ...)
 *
 * Print opens the printable view first (paper, orientation, Print, PDF,
 * Excel). Thin (ADR-002): every row is StaffFaceReportService's. Behind its
 * own tick, nobody's by default.
 */
class StaffFaceReports extends Component
{
    use WithPagination;

    public const ABILITY = 'reports.attendance.face-log';

    #[Url]
    public string $report = 'scans';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public ?int $taker = null;

    #[Url]
    public string $result = '';

    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    /** The scan whose photo is open in the drawer. */
    public ?int $photoScan = null;

    public function mount(): void
    {
        $this->authorize(self::ABILITY);

        $this->applyFilters();
    }

    public function updated(string $property): void
    {
        if ($property === 'photoScan') {
            return;
        }

        $this->applyFilters();
        $this->resetPage();
    }

    public function show(string $report): void
    {
        $this->report = $report;
        $this->photoScan = null;
        $this->applyFilters();
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['taker', 'result']);
        [$this->from, $this->to] = $this->service()->defaultRange();
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        [$from, $to] = $this->service()->defaultRange();

        return $this->taker !== null || $this->result !== '' || $this->from !== $from || $this->to !== $to;
    }

    #[Can(self::ABILITY)]
    public function openPhoto(int $scanId): void
    {
        $this->photoScan = $scanId;
    }

    public function closePhoto(): void
    {
        $this->photoScan = null;
    }

    /** The tab as the filters leave it, as a printable page first. */
    #[Can(self::ABILITY)]
    public function printReport(): void
    {
        $service = $this->service();
        $filters = $this->filters();

        $data = $this->reportData($filters, paginate: false);
        if ($data['count'] > StaffFaceReportService::PRINT_LIMIT) {
            $this->dispatch(
                'toast',
                message: __('That is more than :n lines to print. Pick fewer days.', ['n' => number_format(StaffFaceReportService::PRINT_LIMIT)]),
                variant: 'error',
            );

            return;
        }

        $school = app(SchoolContext::class)->school();

        $pdf = Pdf::loadView('pdf.staff-face-report', $data + [
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            'title' => $this->titles()[$filters['report']],
            'filters' => $filters,
            'range' => $service->describe($filters + ['result' => $filters['report'] === 'scans' ? $filters['result'] : '']),
        ])->setPaper('a4', $filters['report'] === 'scans' ? 'landscape' : 'portrait');

        $this->redirect($pdf->printLater($this->fileName($filters).'.pdf'));
    }

    /** @return array<string, string> */
    private function titles(): array
    {
        return [
            'scans' => __('Face scans'),
            'refused' => __('QR refused'),
        ];
    }

    /**
     * The rows for the tab, paginated for the screen or whole for the print view.
     *
     * @param  array{report: string, from: string, to: string, taker_id: ?int, result: string}  $filters
     * @return array<string, mixed>
     */
    private function reportData(array $filters, bool $paginate): array
    {
        $service = $this->service();

        $query = $filters['report'] === 'scans' ? $service->scansQuery($filters) : $service->refusedQuery($filters);
        $rows = $paginate ? $query->paginate($this->perPage) : $query->get();

        return [
            'rows' => $rows,
            'count' => $paginate ? $rows->total() : $rows->count(),
            'summary' => $filters['report'] === 'scans' ? $service->scanSummary($filters) : null,
        ];
    }

    /** @return array{report: string, from: string, to: string, taker_id: ?int, result: string} */
    private function filters(): array
    {
        return $this->service()->normalise([
            'report' => $this->report,
            'from' => $this->from,
            'to' => $this->to,
            'taker_id' => $this->taker,
            'result' => $this->result,
        ]);
    }

    /** Keep only what the service accepts, so the boxes show what is counted. */
    private function applyFilters(): void
    {
        $f = $this->filters();

        $this->report = $f['report'];
        $this->from = $f['from'];
        $this->to = $f['to'];
        $this->taker = $f['taker_id'];
        $this->result = $f['result'];
        $this->perPage = PageSizes::valid($this->perPage);
    }

    /** @param array{report: string, from: string, to: string} $filters */
    private function fileName(array $filters): string
    {
        return ($filters['report'] === 'scans' ? 'staff-face-scans' : 'staff-face-qr-refused')
            .'-'.$filters['from'].'-to-'.$filters['to'];
    }

    private function service(): StaffFaceReportService
    {
        return app(StaffFaceReportService::class);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $filters = $this->filters();

        return view('livewire.reports.staff-face-reports', $this->reportData($filters, paginate: true) + [
            'reportTabs' => [
                'scans' => [__('Scans'), __('Scans')],
                'refused' => [__('QR refused'), __('Refused')],
            ],
            'title' => $this->titles()[$filters['report']],
            'takerOptions' => $this->service()->takerOptions(),
            'resultOptions' => array_combine(
                StaffFaceReportService::RESULTS,
                array_map(fn (string $r) => StaffFaceReportService::resultLabel($r), StaffFaceReportService::RESULTS),
            ),
            'pageSizes' => PageSizes::labels(),
            'range' => $filters,
            'bounds' => $this->service()->sessionBounds(),
            'photo' => $this->photoScan ? $this->service()->scan($this->photoScan) : null,
        ])->title(__('Staff face attendance log'));
    }
}
