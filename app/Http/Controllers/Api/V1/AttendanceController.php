<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\MarkSectionRequest;
use App\Http\Requests\Api\MarkStaffRequest;
use App\Models\Holiday;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffLocationSetting;
use App\Services\AttendanceService;
use App\Support\Access\TeachingScope;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Staff\StaffPhotoUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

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
     * The month: which days can be marked, why not for the rest, and **how
     * far each one has got**.
     *
     * A phone picks the day on this calendar before it picks a class, so the
     * calendar has to be able to say "that Tuesday is done and this one is
     * half done" - otherwise finding the register nobody took means opening
     * twenty days one at a time.
     *
     * `?register=staff` reads the staff register instead, and needs the
     * ability that owns it. Everything else about the two is the same, which
     * is why it is one endpoint.
     */
    public function calendar(Request $request, AttendanceService $attendance): JsonResponse
    {
        $month = CarbonImmutable::parse($request->query('month', now()->toDateString()));
        $staff = $request->query('register') === 'staff';

        abort_if(
            $staff && ! $request->user()->tokenCan('attendance.staff.mark'),
            403,
            __('This token may not read the staff register.'),
        );

        $audience = $staff ? Holiday::APPLIES_STAFF : Holiday::APPLIES_STUDENTS;
        $days = $attendance->monthDays($month->year, $month->month, $audience);

        // Only the days that could have been marked are asked about; a Sunday
        // and a day still to come have nothing to count.
        $open = array_values(array_filter(
            $days,
            fn (array $day) => $day['closed'] === null && ! $day['future'],
        ));
        $dates = array_column($open, 'date');

        $totals = $staff
            ? $attendance->staffDailyTotals($dates)
            : $attendance->schoolDailyTotals($dates, $request->user());
        $marked = collect($totals)->keyBy(fn (array $row) => $row['date']->toDateString());

        // The roll it is measured against. One figure for the month rather
        // than one a day: a child who joined on the 12th would otherwise make
        // the 11th look under-marked for ever.
        $roll = $staff
            ? $attendance->staffRollSize($month->endOfMonth())
            : $attendance->rollSize($request->user());

        $rows = array_map(function (array $day) use ($marked, $roll) {
            $on = $marked->get($day['date']->toDateString());

            return [
                'date' => $day['date']->toDateString(),
                'closed' => $day['closed'],
                'future' => $day['future'],
                // How many of the roll carry a mark for that day, and
                // the one word for it the app paints the square with.
                'marked' => $on['marked'] ?? 0,
                'state' => self::state($on['marked'] ?? 0, $roll, $day),
                // How many carry each mark, by code. Always an object, so an
                // unmarked day is `{}` and never `[]`.
                'counts' => (object) ($on['counts'] ?? []),
            ];
        }, $days);

        $statuses = $staff ? AttendanceStatus::forStaff() : AttendanceStatus::forStudents();

        return response()->json([
            'data' => [
                'month' => $month->format('Y-m'),
                'register' => $staff ? 'staff' : 'students',
                // The school's today - the day monthDays() measured `future`
                // against - so a phone with a wrong clock still rings the
                // right square.
                'today' => CarbonImmutable::today()->toDateString(),
                'roll' => $roll,
                // The days still to take: open, happened, and nothing or not
                // everything marked. Counted here so no client sums it.
                'pending' => count(array_filter($rows, fn (array $row) => in_array($row['state'], ['none', 'part'], true))),
                // The marks this register offers, in the web's order, and how
                // many of each the whole month has.
                'statuses' => $statuses,
                'status_labels' => self::labels($statuses),
                'totals' => collect($statuses)
                    ->mapWithKeys(fn (string $code) => [$code => $marked->sum(fn (array $row) => $row['counts'][$code] ?? 0)]),
                'days' => $rows,
                'holidays' => $attendance->pickerHolidays($audience),
            ],
        ]);
    }

    /**
     * One word for how a day stands: `closed`, `future`, `none`, `part` or
     * `done`. Decided here rather than in a client, so every client paints
     * the same square the same colour.
     *
     * @param  array{closed: ?string, future: bool}  $day
     */
    private static function state(int $marked, int $roll, array $day): string
    {
        return match (true) {
            $day['closed'] !== null => 'closed',
            $day['future'] => 'future',
            $marked <= 0 => 'none',
            $roll > 0 && $marked >= $roll => 'done',
            default => 'part',
        };
    }

    /**
     * The registers this person may take on one day: each class they teach -
     * or the whole school, for the office - with the sections it actually
     * runs and how far each one has got.
     *
     * It is `AttendanceService::daySheet`, which is also what the dashboard's
     * "still to mark" reads, so the list a phone offers and the count on its
     * home screen cannot disagree.
     */
    public function registers(Request $request, AttendanceService $attendance): JsonResponse
    {
        $date = CarbonImmutable::parse($request->query('date', now()->toDateString()));

        $classes = $attendance->daySheet($date, $request->user())
            ->groupBy(fn (array $row) => $row['class']->id)
            ->map(fn (Collection $rows) => [
                'id' => $rows->first()['class']->id,
                'code' => $rows->first()['class']->code,
                'name' => $rows->first()['class']->name,
                'registers' => $rows->map(fn (array $row) => [
                    // Null where the class is not split: there is one
                    // register and no section to pick.
                    'section_id' => $row['section']?->id,
                    'section' => $row['section']?->name,
                    'total' => $row['total'],
                    'marked' => $row['marked'],
                    'percent' => $row['percent'],
                    'marked_at' => $row['marked'] >= $row['total'] && $row['updated_at']
                        ? CarbonImmutable::parse($row['updated_at'])->format('H:i')
                        : null,
                ])->values()->all(),
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'date' => $date->toDateString(),
                // The same sentence the roll refuses with, so a client can
                // say why before it offers a class to open.
                'refusal' => $attendance->markingRefusal($date, Holiday::APPLIES_STUDENTS),
                'classes' => $classes,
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
            // What the child counts as if nobody says otherwise: present, or
            // leave when a parent's leave note is approved for the day - the
            // same answer saveSection() uses (AttendanceService::studentDefault).
            'defaults_to' => $attendance->studentDefault($row['leave']),
            'leave_note' => $row['leave'] ? [
                'id' => $row['leave']->id,
                'from_date' => $row['leave']->from_date->toDateString(),
                'to_date' => $row['leave']->to_date->toDateString(),
                'reason' => $row['leave']->reason,
            ] : null,
        ])->all();

        return response()->json([
            'data' => [
                'class' => $class->code,
                'section' => $section?->name,
                'date' => $date->toDateString(),
                // Null means it can be marked. A sentence means it cannot, and
                // the sentence is the one to show.
                'refusal' => $attendance->markingRefusal($date, Holiday::APPLIES_STUDENTS),
                'statuses' => AttendanceStatus::forStudents(),
                // The words for those codes, so a client shows "Half day"
                // without a dictionary of its own that drifts from ours.
                'status_labels' => self::labels(AttendanceStatus::forStudents()),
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

        $timings = StaffLocationSetting::current();
        $roster = $attendance->staffRoster($date)->map(fn (array $row) => [
            'staff' => [
                'id' => $row['staff']->id,
                'name' => $row['staff']->fullName(),
                'employee_code' => $row['staff']->employee_code,
                'post' => $row['staff']->postLabel(),
                'photo_url' => StaffPhotoUrl::for($row['staff'], $request->user()),
            ],
            'status' => $row['mark']?->status,
            // What this person counts as if nobody says otherwise - present,
            // or leave for somebody whose leave is approved or who is away
            // long term. AttendanceService's own answer, the same one
            // saveStaff() will use, so a client shows the register it is
            // about to save rather than one it guessed.
            'defaults_to' => $attendance->staffDefault($row['staff'], $row['leave']),
            'check_in' => $row['mark']?->checkIn(),
            'check_out' => $row['mark']?->checkOut(),
            // Against the school timings: Early in, Early out, Late out.
            ...$timings->timeBadges($row['mark']),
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
                'refusal' => $attendance->markingRefusal($date, Holiday::APPLIES_STAFF),
                'statuses' => AttendanceStatus::forStaff(),
                'status_labels' => self::labels(AttendanceStatus::forStaff()),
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
     * Code => the word for it, in the reader's language.
     *
     * @param  list<string>  $codes
     * @return array<string, string>
     */
    private static function labels(array $codes): array
    {
        return collect($codes)->mapWithKeys(fn (string $code) => [$code => AttendanceStatus::label($code)])->all();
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

        // A teacher reads and marks only the classes they teach.
        abort_unless(app(TeachingScope::class)->allowsSection($request->user(), $class->id, $section?->id), 403, __('This is not a class you teach.'));

        return [$class, $section, CarbonImmutable::parse($request->input('date', now()->toDateString()))];
    }
}
