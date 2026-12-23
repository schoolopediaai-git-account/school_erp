<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ReadsOneStudent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StudentMonthRequest;
use App\Models\Student;
use App\Services\AttendanceService;
use App\Support\Access\Abilities;
use App\Support\Attendance\AttendanceStatus;
use Illuminate\Http\JsonResponse;

/**
 * One child's attendance month, for the parent app's calendar.
 *
 * Every day and every figure is AttendanceService::studentMonth's - the same
 * days the class register shows and the same percentage it prints (over the
 * days actually marked). This file only puts one word on each day.
 */
class StudentAttendanceController extends Controller
{
    use ReadsOneStudent;

    /** Mark code => the word a client branches on. */
    private const STATES = [
        AttendanceStatus::PRESENT => 'present',
        AttendanceStatus::ABSENT => 'absent',
        AttendanceStatus::LATE => 'late',
        AttendanceStatus::HALF_DAY => 'half_day',
        AttendanceStatus::LEAVE => 'leave',
        AttendanceStatus::PREP_LEAVE => 'prep_leave',
    ];

    /**
     * The word for each day with no mark, keyed by its `state` - so the
     * calendar's legend and a tapped day are worded here too, not on the
     * phone. A shut day's own `note` (the holiday's name) still comes first.
     *
     * @return array<string, string>
     */
    private static function dayLabels(): array
    {
        return [
            'holiday' => __('Holiday'),
            'sunday' => __('Sunday'),
            'out_of_session' => __('Outside the session'),
            'not_marked' => __('Not marked'),
            'future' => __('Not marked yet'),
        ];
    }

    /** GET /students/{student}/attendance?month=2026-09 */
    public function month(StudentMonthRequest $request, Student $student, AttendanceService $attendance): JsonResponse
    {
        $this->authorizeStudentRead($request, $student, __('Attendance'), ['attendance.mark', 'reports.attendance.students'], Abilities::CHILD_ATTENDANCE);

        $month = $request->month();
        $sheet = $attendance->studentMonth($student, $month->year, $month->month);

        $days = array_map(fn (array $day) => [
            'date' => $day['date']->toDateString(),
            'weekday' => $day['date']->isoWeekday(),
            'state' => self::state($day),
            // The register's code (P, A, L, H, LV, PL) when a mark was taken.
            'code' => $day['status'],
            'label' => $day['status'] !== null ? AttendanceStatus::label($day['status']) : null,
            // Why the school was shut - "Sunday", the holiday's name.
            'note' => $day['closed'],
        ], $sheet['days']);

        $counts = array_fill_keys(array_values(self::STATES), 0);
        foreach ($sheet['counts'] as $code => $n) {
            if (isset(self::STATES[$code])) {
                $counts[self::STATES[$code]] = $n;
            }
        }

        return response()->json([
            'data' => [
                'student' => ['id' => $student->id, 'name' => $student->fullName(), 'admission_no' => $student->admission_no],
                'month' => $month->format('Y-m'),
                'days' => $days,
                'totals' => [
                    ...$counts,
                    'working_days' => $sheet['working_days'],
                    'marked' => $sheet['marked'],
                    'not_marked' => count(array_filter($days, fn (array $d) => $d['state'] === 'not_marked')),
                    'holidays' => count(array_filter($days, fn (array $d) => $d['state'] === 'holiday')),
                    'attended' => $sheet['attended'],
                    // Over the days marked, as the register works it out;
                    // null when nothing was marked in the month.
                    'percent' => $sheet['percent'],
                ],
                'status_labels' => collect(self::STATES)->mapWithKeys(fn (string $word, string $code) => [$word => AttendanceStatus::label($code)])->all(),
                // The same for the days with no mark: holiday, sunday,
                // out_of_session, not_marked and future (not come yet).
                'day_labels' => self::dayLabels(),
            ],
        ]);
    }

    /**
     * One word for the day: the mark when there is one, otherwise why there
     * is none.
     *
     * @param  array{closed: ?string, kind: ?string, future: bool, status: ?string}  $day
     */
    private static function state(array $day): string
    {
        return match (true) {
            $day['status'] !== null => self::STATES[$day['status']] ?? strtolower($day['status']),
            $day['kind'] !== null => $day['kind'],
            $day['future'] => 'future',
            default => 'not_marked',
        };
    }
}
