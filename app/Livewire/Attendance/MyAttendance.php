<?php

namespace App\Livewire\Attendance;

use App\Models\StaffAttendance;
use App\Services\StaffLocation\StaffLocationEventService;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Staff -> My attendance (owner, 2026-12-15): a staff member's own month on
 * the website, the same figures the mobile app shows (attendance.own,
 * StaffLocationEventService::month). Read only, and only the login's own
 * staff record - there is no staff picker. Months stay inside the session
 * open in the top bar.
 */
class MyAttendance extends Component
{
    public const ABILITY = 'attendance.own';

    /** The month shown, Y-m. */
    #[Url(as: 'month', except: '')]
    public string $month = '';

    public function mount(): void
    {
        $this->authorize(self::ABILITY);
        $this->month = $this->clamp($this->month)->format('Y-m');
    }

    public function updatedMonth(): void
    {
        $this->month = $this->clamp($this->month)->format('Y-m');
    }

    public function previous(): void
    {
        $this->month = $this->clamp($this->parse($this->month)->subMonth()->format('Y-m'))->format('Y-m');
    }

    public function next(): void
    {
        $this->month = $this->clamp($this->parse($this->month)->addMonth()->format('Y-m'))->format('Y-m');
    }

    /** First and last month of the session open in the top bar (this month without one). */
    private function range(): array
    {
        $session = app(SchoolContext::class)->session();
        $first = $session ? CarbonImmutable::parse($session->starts_on)->startOfMonth() : CarbonImmutable::today()->startOfMonth();
        $last = $session ? CarbonImmutable::parse($session->ends_on)->startOfMonth() : CarbonImmutable::today()->startOfMonth();

        return [$first, $last];
    }

    private function parse(string $month): CarbonImmutable
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1
            ? CarbonImmutable::createFromFormat('Y-m-d', $month.'-01')->startOfDay()
            : CarbonImmutable::today()->startOfMonth();
    }

    /** A month inside the session; an empty or odd one is this month (or the session's nearest). */
    private function clamp(string $month): CarbonImmutable
    {
        [$first, $last] = $this->range();
        $wanted = $this->parse($month);

        return $wanted->lt($first) ? $first : ($wanted->gt($last) ? $last : $wanted);
    }

    #[Layout('components.layouts.app')]
    public function render(StaffLocationEventService $service)
    {
        $staff = auth()->user()?->staff;
        [$first, $last] = $this->range();
        $shown = $this->clamp($this->month);

        $data = $staff ? $service->month($staff, $shown) : null;
        $totals = $data['totals'] ?? [];

        return view('livewire.attendance.my-attendance', [
            'staff' => $staff,
            'data' => $data,
            'shown' => $shown,
            'first' => $first,
            'last' => $last,
            'cards' => [
                ['label' => __('Present'), 'value' => ($totals[Status::PRESENT] ?? 0) + ($totals[Status::ON_DUTY] ?? 0), 'accent' => 'copper', 'note' => __('Days marked present, on duty counted in.')],
                ['label' => __('Late'), 'value' => $totals[Status::LATE] ?? 0, 'accent' => 'amber', 'note' => __('Days marked in after the late time.')],
                ['label' => __('Half day'), 'value' => $totals[Status::HALF_DAY] ?? 0, 'accent' => 'amber', 'note' => __('Days counted as half a day.')],
                ['label' => __('Leave'), 'value' => ($totals[Status::LEAVE] ?? 0) + ($totals[Status::PREP_LEAVE] ?? 0), 'accent' => 'ink', 'note' => __('Days on approved leave.')],
                ['label' => __('Absent'), 'value' => $totals[Status::ABSENT] ?? 0, 'accent' => 'stone', 'note' => __('Days marked absent.')],
            ],
            'sources' => [
                StaffAttendance::SOURCE_FACE => __('Face'),
                StaffAttendance::SOURCE_LOCATION => __('Location'),
                StaffAttendance::SOURCE_MANUAL => __('Register'),
                StaffAttendance::SOURCE_IMPORT => __('Excel'),
                StaffAttendance::SOURCE_BIOMETRIC => __('Biometric'),
            ],
        ])->title(__('My attendance'));
    }
}
