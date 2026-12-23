<?php

namespace App\Livewire\Attendance;

use App\Livewire\Attendance\Concerns\PicksADay;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Holiday;
use App\Models\StaffLocationSetting;
use App\Services\AttendanceService;
use App\Services\StaffLocationReportService;
use App\Support\Attendance\AttendanceStatus;
use Illuminate\Support\Facades\Gate;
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
    #[Can('attendance.staff.mark:edit')]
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
            'refusal' => $attendance->markingRefusal($day, Holiday::APPLIES_STAFF),
            'holiday' => $attendance->holidayOn($day, Holiday::APPLIES_STAFF),
            'closedDays' => $attendance->pickerHolidays(Holiday::APPLIES_STAFF),
            'roster' => $attendance->staffRoster($day),
            // How many ins and outs each person's app sent that day, for the
            // In / out button (attendance by location).
            'eventCounts' => app(StaffLocationReportService::class)->eventCountsOn($day->toDateString()),
            'timings' => StaffLocationSetting::current(),
            'codes' => AttendanceStatus::forStaff(),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The "Show me how" walk-through. Each balloon names a real thing on the
     * page (`data-guide`); one that is not on screen - the register on a
     * holiday, Not a holiday on a working day - is skipped by x-guide, and a
     * button somebody's role does not have is left out here. With View alone
     * it shows how to read the register, not how to mark it.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $canMark = Gate::allows('attendance.staff.mark:edit');

        return [
            [
                'title' => __('Staff attendance'),
                'body' => $canMark
                    ? __('Each day, mark which staff came to school. Everybody starts as Present, so you only change the people who are not in.')
                    : __('See which staff came to school, day by day.'),
            ],
            [
                'target' => '[data-guide="day"]',
                'title' => __('Pick the day'),
                'body' => __('Today is picked for you. Type a date, or use Prev, Next and Today, to see another day. Sundays and holidays are shaded in the calendar.'),
            ],
            ...(Gate::allows('settings.holidays:add') ? [[
                'target' => '[data-guide="declare-holiday"]',
                'title' => __('Declare holiday'),
                'body' => __('School shut for rain or an election? Press Declare holiday, type the reason and press Make it a holiday. Nobody is marked on it.'),
            ]] : []),
            ...(Gate::allows('settings.holidays:delete') ? [[
                'target' => '[data-guide="not-holiday"]',
                'title' => __('Not a holiday'),
                'body' => __('Press Not a holiday to make the day a working day again, so it can be marked.'),
            ]] : []),
            [
                'target' => '[data-guide="tally"]',
                'title' => __('Counts and Find'),
                'body' => __('Each box counts one mark. Press a box, like Absent, to see only those people below; press it again to see everybody. Type a name or an employee code in Find to find one person.'),
            ],
            ...($canMark ? [
                [
                    'target' => '[data-guide="all-present"]',
                    'title' => __('All present or all absent'),
                    'body' => __('Press All present to mark everybody present in one tap. All absent marks everybody absent.'),
                ],
                [
                    'target' => '[data-guide="register"]',
                    'title' => __('Tap who is absent'),
                    'body' => __('Tap a name to switch it between Present and Absent. A reason box opens for anyone not present.'),
                ],
                [
                    'target' => '[data-guide="status"]',
                    'title' => __('Other marks'),
                    'body' => __('These buttons give one person a mark, like P for present, A for absent, L for late and OD for on duty. People on approved leave start on leave.'),
                ],
                [
                    'target' => '[data-guide="same-times"]',
                    'title' => __('Same time for everyone'),
                    'body' => __('Type the usual In and Out time and press Fill empty. Only empty time boxes are filled, so a late arrival keeps their own time.'),
                ],
                [
                    'target' => '[data-guide="save-bar"]',
                    'title' => __('It saves by itself'),
                    'body' => __('Every change saves a moment after you tap. If everybody is present, press Save the register as shown. If saving fails, press Retry.'),
                ],
            ] : [
                [
                    'target' => '[data-guide="not-present"]',
                    'title' => __('Not present'),
                    'body' => __('Press Not present to see only the people who are not marked present. Press it again to see everybody.'),
                ],
                [
                    'target' => '[data-guide="register"]',
                    'title' => __('One row a person'),
                    'body' => __('Each row is one person with their mark for the day and the time they came and went. A red edge means absent.'),
                ],
            ]),
        ];
    }
}
