<?php

namespace App\Livewire\Reports;

use App\Livewire\Reports\Concerns\DownloadsCsv;
use App\Livewire\Reports\Concerns\ReportsTheMonth;
use App\Livewire\Reports\Concerns\ReportsTheYear;
use App\Services\AttendanceService;
use App\Support\Attendance\AttendanceStatus;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff attendance reports, a screen of their own: who reads the staff's
 * month is often not who reads the students' (M01-09 gives them apart).
 *
 *   month - the staff's month: people, calendar or sheet
 *   year  - the session month by month, April to March, one row a person
 *
 * Read-only. Every number comes from AttendanceService.
 */
class StaffAttendanceReports extends Component
{
    use DownloadsCsv;
    use ReportsTheMonth;
    use ReportsTheYear;

    public const REPORTS = ['month', 'year'];

    /** The route, and the ability that guards it (routes/web.php). */
    protected const ROUTE = 'reports.attendance.staff';

    #[Url(as: 'report')]
    public string $report = 'month';

    public function mount(): void
    {
        // No ability catalogue yet (M01-09); signed in is the gate for now.
        abort_unless(auth()->check(), 403);

        $this->report = in_array($this->report, self::REPORTS, true) ? $this->report : 'month';
        $this->settleMonth();
    }

    public function show(string $report): void
    {
        $this->report = in_array($report, self::REPORTS, true) ? $report : 'month';
    }

    /** The staff are one group: a link carries nothing more. */
    protected function linkContext(): array
    {
        return [];
    }

    private function register(AttendanceService $attendance): array
    {
        [$year, $month] = $this->yearAndMonth();

        return $attendance->staffRegister($year, $month);
    }

    public function export(AttendanceService $attendance): StreamedResponse
    {
        return $this->csv($this->report === 'year'
            ? $this->yearCsv($attendance->staffYear(), __('staff'))
            : $this->monthCsv($this->register($attendance), __('staff')));
    }

    #[Layout('components.layouts.app')]
    public function render(AttendanceService $attendance)
    {
        $data = ['reportTabs' => ['month' => __('Month report'), 'year' => __('Year summary')]];

        $data += $this->report === 'year'
            ? $this->yearData($attendance->staffYear())
            : $this->monthData($this->register($attendance), AttendanceStatus::forStaff());

        return view('livewire.reports.staff-attendance', $data);
    }
}
