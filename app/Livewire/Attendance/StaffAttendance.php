<?php

namespace App\Livewire\Attendance;

use App\Livewire\Attendance\Concerns\PicksADay;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\AttendanceService;
use App\Support\Attendance\AttendanceStatus;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * The staff register for one day: everybody on the roll, a status each, and
 * optionally the time they came and went. Same shape as a section - marks in
 * the browser, one save.
 */
class StaffAttendance extends Component
{
    use InteractsWithToasts, PicksADay;

    #[Url(as: 'date')]
    public string $date = '';

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->normaliseDate();
    }

    /**
     * Called by the grid a moment after every change, not by a button, so
     * it is renderless: the list on screen is already right (the browser
     * holds the marks), and re-rendering it on every autosave would make
     * rows jump under a teacher's thumb. The toast still goes out. Each
     * autosave re-fires AttendanceMarked, so its listeners must be
     * idempotent (they are specified that way - M05-08).
     *
     * @param  array<int|string, string>  $marks  staff id => status code
     * @param  array<int|string, array{remark?: ?string, check_in?: ?string, check_out?: ?string}>  $notes
     */
    #[Renderless]
    public function save(array $marks, array $notes = []): bool
    {
        $payload = [];

        foreach ($marks as $staffId => $status) {
            if (! in_array($status, AttendanceStatus::forStaff(), true)) {
                $this->toastError(__('Something on the sheet is not a status this screen knows. Reload and try again.'));

                return false;
            }

            $note = $notes[$staffId] ?? [];
            $in = $note['check_in'] ?? null;
            $out = $note['check_out'] ?? null;

            // Leaving before arriving is a typo; say which person, not just "invalid".
            if ($in && $out && $out < $in) {
                $this->toastError(__('Check-out is before check-in for one of the staff. Correct it and save again.'));

                return false;
            }

            $payload[(int) $staffId] = [
                'status' => $status,
                'check_in' => $in,
                'check_out' => $out,
                'remark' => $note['remark'] ?? null,
            ];
        }

        try {
            $counts = app(AttendanceService::class)->saveStaff($this->day(), $payload, auth()->id());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return false;
        }

        $this->toast(__('Staff register saved for :date — :present present, :absent absent.', [
            'date' => $this->day()->format('d/m/Y'),
            'present' => $counts[AttendanceStatus::PRESENT] + $counts[AttendanceStatus::LATE] + $counts[AttendanceStatus::ON_DUTY],
            'absent' => $counts[AttendanceStatus::ABSENT],
        ]));

        return true;
    }

    #[Layout('components.layouts.app')]
    public function render(AttendanceService $attendance)
    {
        $day = $this->day();

        return view('livewire.attendance.staff-attendance', [
            'day' => $day,
            'refusal' => $attendance->markingRefusal($day),
            'holiday' => $attendance->holidayOn($day),
            'closedDays' => $attendance->pickerHolidays(),
            'roster' => $attendance->staffRoster($day),
            'codes' => AttendanceStatus::forStaff(),
        ]);
    }
}
