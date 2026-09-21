<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\MarkSectionRequest;
use App\Http\Requests\Api\MarkStaffRequest;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\AttendanceService;
use App\Support\Attendance\AttendanceStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Attendance over the wire - the teacher app's core endpoint (M05-13).
 *
 * Every rule here is AttendanceService's: which days may be marked, who is on
 * a roll that day, what an unsent student defaults to, and that somebody with
 * approved leave starts on leave. This controller chooses nothing. Mark a
 * Sunday through the API and you get the same refusal, in the same words, as
 * the teacher who tried it on the screen - because it is the same sentence in
 * the same method (G-3).
 */
class AttendanceController extends Controller
{
    /**
     * Which days can be marked this month, and why not for the rest. What a
     * phone needs to draw its date strip before anybody taps a name.
     */
    public function calendar(Request $request, AttendanceService $attendance): JsonResponse
    {
        $month = CarbonImmutable::parse($request->query('month', now()->toDateString()));

        return response()->json([
            'data' => [
                'month' => $month->format('Y-m'),
                'days' => array_map(fn (array $day) => [
                    'date' => $day['date']->toDateString(),
                    'closed' => $day['closed'],
                    'future' => $day['future'],
                ], $attendance->monthDays($month->year, $month->month)),
                'holidays' => $attendance->pickerHolidays(),
            ],
        ]);
    }

    /** One section on one day: the roll, and each child's mark if taken. */
    public function section(Request $request, AttendanceService $attendance): JsonResponse
    {
        [$class, $section, $date] = $this->target($request);

        $roster = $attendance->sectionRoster($class, $section, $date)->map(fn (array $row) => [
            'student' => [
                'id' => $row['enrollment']->student_id,
                'name' => $row['enrollment']->student?->fullName(),
                'admission_no' => $row['enrollment']->student?->admission_no,
                'roll_no' => $row['enrollment']->roll_no,
            ],
            'status' => $row['mark']?->status,
            'remark' => $row['mark']?->remark,
        ])->all();

        return response()->json([
            'data' => [
                'class' => $class->code,
                'section' => $section?->name,
                'date' => $date->toDateString(),
                // Null means it can be marked. A sentence means it cannot, and
                // the sentence is the one to show.
                'refusal' => $attendance->markingRefusal($date),
                'statuses' => AttendanceStatus::forStudents(),
                'marked' => collect($roster)->whereNotNull('status')->count(),
                'roster' => $roster,
            ],
        ]);
    }

    /**
     * Mark a section. The same call the screen makes: send only the children
     * who are not plainly present, and the rest are marked present.
     */
    public function saveSection(MarkSectionRequest $request, AttendanceService $attendance): JsonResponse
    {
        [$class, $section, $date] = $this->target($request);

        $counts = $attendance->saveSection($class, $section, $date, $request->marks(), $request->user()->id);

        return response()->json([
            'message' => __('Attendance saved.'),
            'data' => ['date' => $date->toDateString(), 'counts' => $counts],
        ]);
    }

    public function staff(Request $request, AttendanceService $attendance): JsonResponse
    {
        $date = CarbonImmutable::parse($request->query('date', now()->toDateString()));

        $roster = $attendance->staffRoster($date)->map(fn (array $row) => [
            'staff' => [
                'id' => $row['staff']->id,
                'name' => $row['staff']->fullName(),
                'employee_code' => $row['staff']->employee_code,
                'post' => $row['staff']->postLabel(),
            ],
            'status' => $row['mark']?->status,
            'check_in' => $row['mark']?->checkIn(),
            'check_out' => $row['mark']?->checkOut(),
            'remark' => $row['mark']?->remark,
            // Approved leave for the day, so the app can say why before it is
            // marked rather than after.
            'on_leave' => $row['leave'] ? [
                'type' => $row['leave']->leaveType?->name,
                'half_day' => $row['leave']->half_day,
            ] : null,
        ])->all();

        return response()->json([
            'data' => [
                'date' => $date->toDateString(),
                'refusal' => $attendance->markingRefusal($date),
                'statuses' => AttendanceStatus::forStaff(),
                'roster' => $roster,
            ],
        ]);
    }

    public function saveStaff(MarkStaffRequest $request, AttendanceService $attendance): JsonResponse
    {
        $date = CarbonImmutable::parse($request->input('date', now()->toDateString()));

        $counts = $attendance->saveStaff($date, $request->marks(), $request->user()->id);

        return response()->json([
            'message' => __('Staff attendance saved.'),
            'data' => ['date' => $date->toDateString(), 'counts' => $counts],
        ]);
    }

    /**
     * Which class, which section, which day - read the same way whether the
     * request is a GET with a query string or a POST with a body.
     *
     * @return array{0: SchoolClass, 1: ?Section, 2: CarbonImmutable}
     */
    private function target(Request $request): array
    {
        $class = SchoolClass::query()->where('code', $request->input('class'))->firstOrFail();
        $section = $request->filled('section')
            ? Section::query()->where('name', $request->input('section'))->firstOrFail()
            : null;

        return [$class, $section, CarbonImmutable::parse($request->input('date', now()->toDateString()))];
    }
}
