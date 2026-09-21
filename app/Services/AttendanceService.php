<?php

namespace App\Services;

use App\Events\AttendanceMarked;
use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Attendance, for students and staff: which days can be marked, who is on a
 * section's roll, saving a whole section in one go, and the numbers every
 * report reads.
 *
 * The one source of truth (G-3). The marking screens, the dashboard and the
 * register call this; the teacher app's API (M05-13) will call exactly the
 * same methods. Nothing else writes an attendance row.
 */
class AttendanceService
{
    /** Staff statuses that mean the person is still on the roll. */
    private const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    public function __construct(private readonly SchoolContext $context) {}

    // ------------------------------------------------------------ calendar

    /**
     * Why a date cannot be marked, or null when it can. Sunday, a declared
     * holiday, a day that has not happened yet, and a day outside the session
     * are all refused - here, not in the screen, so the API refuses them too.
     */
    public function markingRefusal(CarbonInterface $date): ?string
    {
        $date = CarbonImmutable::parse($date)->startOfDay();

        if ($date->isAfter(CarbonImmutable::today())) {
            return __('Attendance cannot be marked for a day that has not come yet.');
        }

        return $this->closedReason($date);
    }

    /** Why the school is shut that day - Sunday, a holiday, out of session - or null. */
    public function closedReason(CarbonInterface $date): ?string
    {
        $date = CarbonImmutable::parse($date)->startOfDay();
        $session = $this->context->session();

        if ($session && ($date->lt($session->starts_on) || $date->gt($session->ends_on))) {
            return __(':date is outside the :session session.', [
                'date' => $date->format('d/m/Y'),
                'session' => $session->name,
            ]);
        }

        if ($date->isSunday()) {
            return __('Sunday — the weekly holiday');
        }

        $holiday = Holiday::query()->whereDate('date', $date)->value('name');

        return $holiday ? __('Holiday: :name', ['name' => $holiday]) : null;
    }

    /**
     * Declare the school shut from $from to $to (one day when $to is null),
     * for every class and the staff alike. Sundays inside the range are
     * skipped - they are shut already.
     *
     * Refused when anybody was already marked on one of the days: the marks
     * would sit in the register on a day it says the school was closed.
     *
     * @return int how many new holiday days were added
     */
    public function declareHoliday(CarbonInterface $from, ?CarbonInterface $to, string $reason): int
    {
        $from = CarbonImmutable::parse($from)->startOfDay();
        $to = $to ? CarbonImmutable::parse($to)->startOfDay() : $from;
        $reason = trim($reason);
        $session = $this->context->session();

        if ($reason === '') {
            throw new DomainRefusal(__('Say why the school is shut — it prints on the register.'));
        }

        if ($to->lt($from)) {
            throw new DomainRefusal(__('The last day cannot be before the first.'));
        }

        if ($from->diffInDays($to) > 60) {
            throw new DomainRefusal(__('A holiday longer than 60 days is almost always a typo in the year.'));
        }

        if ($session && ($from->lt($session->starts_on) || $to->gt($session->ends_on))) {
            throw new DomainRefusal(__('Holidays go in the session they fall in — :session runs :start to :end.', [
                'session' => $session->name,
                'start' => $session->starts_on->format('d/m/Y'),
                'end' => $session->ends_on->format('d/m/Y'),
            ]));
        }

        $taken = collect([StudentAttendance::class, StaffAttendance::class])
            ->flatMap(fn ($model) => $model::query()
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                ->distinct()
                ->pluck('date'))
            ->map(fn ($d) => CarbonImmutable::parse($d)->format('d/m/Y'))
            ->unique()
            ->values();

        if ($taken->isNotEmpty()) {
            throw new DomainRefusal(__('Attendance has already been taken on :dates.', ['dates' => $taken->take(3)->implode(', ')]));
        }

        return DB::transaction(function () use ($from, $to, $reason) {
            $added = 0;

            for ($day = $from; $day->lte($to); $day = $day->addDay()) {
                if ($day->isSunday()) {
                    continue;
                }

                $holiday = Holiday::query()->firstOrCreate(
                    ['date' => $day->toDateString()],
                    ['name' => mb_substr($reason, 0, 80)],
                );

                $added += $holiday->wasRecentlyCreated ? 1 : 0;
            }

            return $added;
        });
    }

    /** Make a declared holiday a working day again. Sundays stay shut. */
    public function removeHoliday(CarbonInterface $date): bool
    {
        // One by one, not a mass delete: the soft delete has to free the
        // date (SoftDeletesKeepingKeys), and only a model delete does that.
        return Holiday::query()->whereDate('date', $date)->get()
            ->each(fn (Holiday $holiday) => $holiday->delete())
            ->isNotEmpty();
    }

    /** The declared holiday on a day, or null - Sundays are not stored. */
    public function holidayOn(CarbonInterface $date): ?Holiday
    {
        return Holiday::query()->whereDate('date', $date)->first();
    }

    /**
     * Closed days around a date, for the date picker to paint: declared
     * holidays within the session, as Y-m-d => reason. Sundays the picker
     * works out for itself.
     *
     * @return array<string, string>
     */
    public function pickerHolidays(): array
    {
        $session = $this->context->session();

        return $session ? $this->holidaysBetween($session->starts_on, $session->ends_on) : [];
    }

    /** @return array<string, string> Y-m-d => holiday name */
    public function holidaysBetween(CarbonInterface $from, CarbonInterface $to): array
    {
        return Holiday::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get()
            ->mapWithKeys(fn (Holiday $h) => [$h->date->toDateString() => $h->name])
            ->all();
    }

    /**
     * The days of a month, each with the reason it is closed (or null), and
     * whether it has happened yet. The register's column headings.
     *
     * @return list<array{date: CarbonImmutable, closed: ?string, future: bool}>
     */
    public function monthDays(int $year, int $month): array
    {
        $first = CarbonImmutable::create($year, $month, 1);
        $last = $first->endOfMonth();
        $holidays = $this->holidaysBetween($first, $last);
        $session = $this->context->session();
        $today = CarbonImmutable::today();
        $days = [];

        for ($day = $first; $day->lte($last); $day = $day->addDay()) {
            $closed = match (true) {
                $session && ($day->lt($session->starts_on) || $day->gt($session->ends_on)) => __('Out of session'),
                $day->isSunday() => __('Sunday'),
                isset($holidays[$day->toDateString()]) => $holidays[$day->toDateString()],
                default => null,
            };

            $days[] = ['date' => $day, 'closed' => $closed, 'future' => $day->gt($today)];
        }

        return $days;
    }

    /**
     * The last $count days the school was open, up to and including $upTo,
     * oldest first. What the dashboard's attendance chart walks.
     *
     * @return list<CarbonImmutable>
     */
    public function recentWorkingDays(CarbonInterface $upTo, int $count): array
    {
        $day = CarbonImmutable::parse($upTo)->startOfDay();
        $holidays = $this->holidaysBetween($day->subDays($count * 3), $day);
        $days = [];

        for ($guard = 0; count($days) < $count && $guard < $count * 3; $guard++, $day = $day->subDay()) {
            if (! $day->isSunday() && ! isset($holidays[$day->toDateString()])) {
                $days[] = $day;
            }
        }

        return array_reverse($days);
    }

    // ------------------------------------------------------------ students

    /**
     * Everyone on a section's roll this session, in roll-number order, with
     * the mark they already have for the day (null when unmarked).
     *
     * @return Collection<int, array{enrollment: Enrollment, mark: ?StudentAttendance}>
     */
    public function sectionRoster(SchoolClass $class, ?Section $section, CarbonInterface $date): Collection
    {
        $enrollments = $this->enrollmentsFor($class, $section)
            ->with(['student.photo'])
            ->get()
            ->sortBy(fn (Enrollment $e) => [
                $e->roll_no === null ? 1 : 0,
                (int) $e->roll_no,
                $e->student?->first_name,
            ])
            ->values();

        $marks = StudentAttendance::query()
            ->whereDate('date', $date)
            ->whereIn('student_id', $enrollments->pluck('student_id'))
            ->get()
            ->keyBy('student_id');

        return $enrollments
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->map(fn (Enrollment $e) => ['enrollment' => $e, 'mark' => $marks->get($e->student_id)])
            ->values();
    }

    /**
     * Save a whole section for one day, in one transaction.
     *
     * Every student on the roll gets a row. One the screen did not send is
     * marked present - the grid opens with everybody present, and a teacher
     * only touches the absentees. Ids that are not on this roll are ignored,
     * so a stale browser cannot mark a child into the wrong section.
     *
     * @param  array<int|string, array{status?: string, remark?: ?string}>  $marks  keyed by student id
     * @return array<string, int> status code => count
     */
    public function saveSection(SchoolClass $class, ?Section $section, CarbonInterface $date, array $marks, ?int $userId = null): array
    {
        $date = CarbonImmutable::parse($date)->startOfDay();

        if ($refusal = $this->markingRefusal($date)) {
            throw new DomainRefusal($refusal);
        }

        $roster = $this->enrollmentsFor($class, $section)->get();

        if ($roster->isEmpty()) {
            throw new DomainRefusal(__('Nobody is enrolled in :class this session.', ['class' => $this->label($class, $section)]));
        }

        $now = now();
        $rows = [];
        $counts = array_fill_keys(Status::forStudents(), 0);
        $absent = [];

        foreach ($roster as $enrollment) {
            $given = $marks[$enrollment->student_id] ?? [];
            $status = $given['status'] ?? Status::PRESENT;

            if (! in_array($status, Status::forStudents(), true)) {
                throw new InvalidArgumentException("Unknown attendance status [{$status}].");
            }

            $remark = trim((string) ($given['remark'] ?? ''));

            $rows[] = [
                'school_id' => $enrollment->school_id,
                'academic_session_id' => $enrollment->academic_session_id,
                'student_id' => $enrollment->student_id,
                'enrollment_id' => $enrollment->id,
                'school_class_id' => $class->id,
                'section_id' => $section?->id,
                'date' => $date->toDateString(),
                'status' => $status,
                'remark' => $remark !== '' ? mb_substr($remark, 0, 120) : null,
                'marked_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $counts[$status]++;

            if (Status::isAbsence($status)) {
                $absent[] = $enrollment->student_id;
            }
        }

        DB::transaction(fn () => StudentAttendance::upsert(
            $rows,
            ['student_id', 'date'],
            ['enrollment_id', 'school_class_id', 'section_id', 'status', 'remark', 'marked_by', 'updated_at'],
        ));

        AttendanceMarked::dispatch('students', $date->toDateString(), $class->id, $section?->id, $counts, $absent, $userId);

        return $counts;
    }

    /**
     * Every class-section with students on the roll, and where its marking
     * stands for the day. The attendance office's day sheet.
     *
     * @return Collection<int, array{class: SchoolClass, section: ?Section, total: int, marked: int, counts: array<string, int>, percent: ?float, updated_at: ?string}>
     */
    public function daySheet(CarbonInterface $date): Collection
    {
        $sessionId = $this->context->sessionId();

        $rolls = Enrollment::query()
            ->where('academic_session_id', $sessionId)
            ->where('status', 'ACTIVE')
            ->selectRaw('school_class_id, section_id, count(*) as total')
            ->groupBy('school_class_id', 'section_id')
            ->get();

        $marks = StudentAttendance::query()
            ->whereDate('date', $date)
            ->selectRaw('school_class_id, section_id, status, count(*) as n, max(updated_at) as last_at')
            ->groupBy('school_class_id', 'section_id', 'status')
            ->get()
            ->groupBy(fn ($r) => $r->school_class_id.'-'.($r->section_id ?? 0));

        $classes = SchoolClass::query()->whereIn('id', $rolls->pluck('school_class_id'))->get()->keyBy('id');
        $sections = Section::query()->whereIn('id', $rolls->pluck('section_id')->filter())->get()->keyBy('id');

        return $rolls
            ->map(function ($roll) use ($marks, $classes, $sections) {
                $rows = $marks->get($roll->school_class_id.'-'.($roll->section_id ?? 0), collect());
                $counts = array_fill_keys(Status::forStudents(), 0);

                foreach ($rows as $row) {
                    $counts[$row->status] = (int) $row->n;
                }

                $marked = array_sum($counts);
                $attended = $this->attended($counts);

                return [
                    'class' => $classes->get($roll->school_class_id),
                    'section' => $roll->section_id ? $sections->get($roll->section_id) : null,
                    'total' => (int) $roll->total,
                    'marked' => $marked,
                    'counts' => $counts,
                    'percent' => Status::percent($attended, $marked),
                    'updated_at' => $rows->max('last_at'),
                ];
            })
            ->filter(fn ($row) => $row['class'] !== null)
            ->sortBy(fn ($row) => [$row['class']->sequence, $row['class']->code, $row['section']?->name])
            ->values();
    }

    /**
     * Attendance for the whole school on each of the given days: how many were
     * marked and what share attended.
     *
     * @param  list<CarbonInterface>  $dates
     * @return list<array{date: CarbonImmutable, marked: int, present: int, absent: int, percent: ?float}>
     */
    public function schoolDailyTotals(array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $rows = StudentAttendance::query()
            ->whereIn('date', collect($dates)->map(fn ($d) => $d->toDateString()))
            ->selectRaw('date, status, count(*) as n')
            ->groupBy('date', 'status')
            ->get()
            ->groupBy(fn ($r) => CarbonImmutable::parse($r->date)->toDateString());

        return collect($dates)->map(function ($date) use ($rows) {
            $date = CarbonImmutable::parse($date);
            $counts = $rows->get($date->toDateString(), collect())->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
            $marked = array_sum($counts);
            $attended = $this->attended($counts);

            return [
                'date' => $date,
                'marked' => $marked,
                'present' => (int) round($attended),
                'absent' => $counts[Status::ABSENT] ?? 0,
                'percent' => Status::percent($attended, $marked),
            ];
        })->all();
    }

    // ------------------------------------------------------------ staff

    /**
     * The staff register on each of the given days, the way schoolDailyTotals
     * reads the students': how many were marked and what share attended.
     *
     * @param  list<CarbonInterface>  $dates
     * @return list<array{date: CarbonImmutable, marked: int, present: int, absent: int, percent: ?float}>
     */
    public function staffDailyTotals(array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $rows = StaffAttendance::query()
            ->whereIn('date', collect($dates)->map(fn ($d) => $d->toDateString()))
            ->selectRaw('date, status, count(*) as n')
            ->groupBy('date', 'status')
            ->get()
            ->groupBy(fn ($r) => CarbonImmutable::parse($r->date)->toDateString());

        return collect($dates)->map(function ($date) use ($rows) {
            $date = CarbonImmutable::parse($date);
            $counts = $rows->get($date->toDateString(), collect())->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
            $marked = array_sum($counts);
            $attended = $this->attended($counts);

            return [
                'date' => $date,
                'marked' => $marked,
                'present' => (int) round($attended),
                'absent' => $counts[Status::ABSENT] ?? 0,
                'percent' => Status::percent($attended, $marked),
            ];
        })->all();
    }

    /**
     * Everyone on the staff roll on that day, with any mark they have.
     * Somebody who left in June still appears on a May date.
     *
     * Anybody with approved leave covering the day carries it, so the screen
     * can say why they are away before it is marked.
     *
     * @return Collection<int, array{staff: Staff, mark: ?StaffAttendance, leave: ?LeaveRequest}>
     */
    public function staffRoster(CarbonInterface $date): Collection
    {
        $people = $this->staffOnRoll($date)->with('photo')->orderBy('first_name')->orderBy('last_name')->get();

        $marks = StaffAttendance::query()
            ->whereDate('date', $date)
            ->whereIn('staff_id', $people->pluck('id'))
            ->get()
            ->keyBy('staff_id');

        $leave = $this->approvedLeaveOn($date);

        return $people->map(fn (Staff $s) => [
            'staff' => $s,
            'mark' => $marks->get($s->id),
            'leave' => $leave[$s->id] ?? null,
        ]);
    }

    /**
     * Save the staff register for one day. Anyone not sent is marked present,
     * except somebody with approved leave for the day, or on long leave, who
     * defaults to leave.
     *
     * @param  array<int|string, array{status?: string, check_in?: ?string, check_out?: ?string, remark?: ?string}>  $marks
     * @return array<string, int>
     */
    public function saveStaff(CarbonInterface $date, array $marks, ?int $userId = null): array
    {
        $date = CarbonImmutable::parse($date)->startOfDay();

        if ($refusal = $this->markingRefusal($date)) {
            throw new DomainRefusal($refusal);
        }

        $people = $this->staffOnRoll($date)->get();
        $leave = $this->approvedLeaveOn($date);
        $sessionId = $this->context->sessionId();
        $now = now();
        $rows = [];
        $counts = array_fill_keys(Status::forStaff(), 0);
        $absent = [];

        foreach ($people as $person) {
            $given = $marks[$person->id] ?? [];
            $status = $given['status'] ?? $this->staffDefault($person, $leave[$person->id] ?? null);

            if (! in_array($status, Status::forStaff(), true)) {
                throw new InvalidArgumentException("Unknown attendance status [{$status}].");
            }

            $remark = trim((string) ($given['remark'] ?? ''));

            $rows[] = [
                'school_id' => $person->school_id,
                'academic_session_id' => $sessionId,
                'staff_id' => $person->id,
                'date' => $date->toDateString(),
                'status' => $status,
                'check_in' => $this->time($given['check_in'] ?? null),
                'check_out' => $this->time($given['check_out'] ?? null),
                'remark' => $remark !== '' ? mb_substr($remark, 0, 120) : null,
                'marked_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $counts[$status]++;

            if (Status::isAbsence($status)) {
                $absent[] = $person->id;
            }
        }

        DB::transaction(fn () => StaffAttendance::upsert(
            $rows,
            ['staff_id', 'date'],
            ['status', 'check_in', 'check_out', 'remark', 'marked_by', 'updated_at'],
        ));

        AttendanceMarked::dispatch('staff', $date->toDateString(), null, null, $counts, $absent, $userId);

        return $counts;
    }

    /**
     * Mark one person on one day, leaving everybody else alone. Approving a
     * leave that has already started calls this - saveStaff() would mark the
     * whole roll, so it is the wrong tool for one person.
     *
     * Times already recorded are kept: if somebody signed in that morning and
     * the leave was approved afterwards, the school still knows when they came.
     * No AttendanceMarked event - that announces a register being taken, and
     * this is one row.
     */
    public function markStaffDay(Staff $staff, CarbonInterface $date, string $status, ?string $remark = null, ?int $userId = null): StaffAttendance
    {
        $date = CarbonImmutable::parse($date)->startOfDay();

        if (! in_array($status, Status::forStaff(), true)) {
            throw new InvalidArgumentException("Unknown attendance status [{$status}].");
        }

        if ($reason = $this->closedReason($date)) {
            throw new DomainRefusal($reason);
        }

        $remark = trim((string) $remark);

        return StaffAttendance::query()->updateOrCreate(
            ['staff_id' => $staff->id, 'date' => $date->toDateString()],
            [
                'school_id' => $staff->school_id,
                'academic_session_id' => $this->context->sessionId(),
                'status' => $status,
                'remark' => $remark !== '' ? mb_substr($remark, 0, 120) : null,
                'marked_by' => $userId,
            ],
        );
    }

    /**
     * Approved leave covering a day, by staff id.
     *
     * Resolved from the container rather than injected: LeaveService writes
     * the register through this service, and two constructors asking for each
     * other would not build.
     *
     * @return array<int, LeaveRequest>
     */
    private function approvedLeaveOn(CarbonInterface $date): array
    {
        return app(LeaveService::class)->onLeaveOn($date);
    }

    /** What a staff member is marked as when the screen sends nothing for them. */
    private function staffDefault(Staff $person, ?LeaveRequest $leave): string
    {
        if ($leave) {
            return $leave->half_day ? Status::HALF_DAY : Status::LEAVE;
        }

        return $person->status === 'ON_LEAVE' ? Status::LEAVE : Status::PRESENT;
    }

    // ------------------------------------------------------------ registers

    /**
     * A section's month: every student on the roll, their mark on each day,
     * and their totals.
     *
     * The percentage is over the days the student was actually marked, not
     * every working day - a day nobody marked is a missing register page, not
     * a day every child was absent.
     *
     * @return array{days: list<array{date: CarbonImmutable, closed: ?string, future: bool}>, rows: list<array<string, mixed>>}
     */
    public function studentRegister(SchoolClass $class, ?Section $section, int $year, int $month): array
    {
        $days = $this->monthDays($year, $month);
        $enrollments = $this->enrollmentsFor($class, $section, activeOnly: false)
            ->with('student')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [$e->roll_no === null ? 1 : 0, (int) $e->roll_no, $e->student->first_name])
            ->values();

        $marks = StudentAttendance::query()
            ->whereIn('student_id', $enrollments->pluck('student_id'))
            ->whereYear('date', $year)
            ->whereMonth('date', $month)
            ->get(['student_id', 'date', 'status'])
            ->groupBy('student_id');

        $rows = $enrollments->map(fn (Enrollment $e) => $this->registerRow(
            ['roll' => $e->roll_no, 'name' => $e->student->fullName(), 'code' => $e->student->admission_no, 'id' => $e->student_id],
            $marks->get($e->student_id, collect()),
        ))->all();

        return ['days' => $days, 'rows' => $rows];
    }

    /** @return array{days: list<array{date: CarbonImmutable, closed: ?string, future: bool}>, rows: list<array<string, mixed>>} */
    public function staffRegister(int $year, int $month): array
    {
        $days = $this->monthDays($year, $month);
        $monthEnd = CarbonImmutable::create($year, $month, 1)->endOfMonth();
        $monthStart = $monthEnd->startOfMonth();

        // On the roll at any point in the month.
        $people = Staff::query()
            ->where(fn ($q) => $q->whereNull('joined_on')->orWhereDate('joined_on', '<=', $monthEnd))
            ->where(fn ($q) => $q->whereIn('status', self::ON_ROLL)->orWhereDate('left_on', '>=', $monthStart))
            ->orderBy('first_name')->orderBy('last_name')
            ->get();

        $marks = StaffAttendance::query()
            ->whereIn('staff_id', $people->pluck('id'))
            ->whereYear('date', $year)
            ->whereMonth('date', $month)
            ->get(['staff_id', 'date', 'status'])
            ->groupBy('staff_id');

        $rows = $people->map(fn (Staff $s) => $this->registerRow(
            ['roll' => null, 'name' => $s->fullName(), 'code' => $s->employee_code, 'id' => $s->id],
            $marks->get($s->id, collect()),
        ))->all();

        return ['days' => $days, 'rows' => $rows];
    }

    /**
     * Every student's totals over a date range - the defaulter list's source.
     * Narrowed to one class (and section) when given; the class is the one
     * the student was marked in, so a mid-year move does not smear.
     *
     * @return Collection<int, array{student: Student, class: string, counts: array<string, int>, marked: int, attended: float, percent: ?float}>
     */
    public function studentTotals(CarbonInterface $from, CarbonInterface $to, ?int $classId = null, ?int $sectionId = null): Collection
    {
        $rows = StudentAttendance::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->when($classId, fn ($q) => $q->where('school_class_id', $classId))
            ->when($classId && $sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->selectRaw('student_id, status, count(*) as n')
            ->groupBy('student_id', 'status')
            ->get()
            ->groupBy('student_id');

        $students = Student::query()
            ->whereIn('id', $rows->keys())
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])
            ->get()
            ->keyBy('id');

        return $rows->map(function ($statusRows, $studentId) use ($students) {
            $counts = $statusRows->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
            $marked = array_sum($counts);
            $attended = $this->attended($counts);

            return [
                'student' => $students->get($studentId),
                'class' => $students->get($studentId)?->currentEnrollment?->classLabel() ?? '—',
                'counts' => $counts,
                'marked' => $marked,
                'attended' => $attended,
                'percent' => Status::percent($attended, $marked),
            ];
        })->filter(fn ($row) => $row['student'] !== null)->values();
    }

    /**
     * Every class-section's totals over a date range: who is on the roll, how
     * many days were marked, the average, and how many absences.
     *
     * @return Collection<int, array{class: SchoolClass, section: ?Section, roll: int, days: int, marked: int, absences: int, percent: ?float}>
     */
    public function sectionTotals(CarbonInterface $from, CarbonInterface $to): Collection
    {
        $range = [$from->toDateString(), $to->toDateString()];

        $marks = StudentAttendance::query()
            ->whereBetween('date', $range)
            ->selectRaw('school_class_id, section_id, status, count(*) as n')
            ->groupBy('school_class_id', 'section_id', 'status')
            ->get()
            ->groupBy(fn ($r) => $r->school_class_id.'-'.($r->section_id ?? 0));

        $days = StudentAttendance::query()
            ->whereBetween('date', $range)
            ->selectRaw('school_class_id, section_id, count(distinct date) as d')
            ->groupBy('school_class_id', 'section_id')
            ->get()
            ->keyBy(fn ($r) => $r->school_class_id.'-'.($r->section_id ?? 0));

        return $this->daySheet(CarbonImmutable::parse($to))
            ->map(function ($row) use ($marks, $days) {
                $key = $row['class']->id.'-'.($row['section']?->id ?? 0);
                $counts = $marks->get($key, collect())->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
                $marked = array_sum($counts);

                return [
                    'class' => $row['class'],
                    'section' => $row['section'],
                    'roll' => $row['total'],
                    'days' => (int) ($days->get($key)?->d ?? 0),
                    'marked' => $marked,
                    'absences' => $counts[Status::ABSENT] ?? 0,
                    'percent' => Status::percent($this->attended($counts), $marked),
                ];
            })
            ->values();
    }

    // ------------------------------------------------------------ the year

    /**
     * The session's months - April to March for an Indian session, the same
     * as the financial year - each with its working days so far: Sundays,
     * holidays and days still to come left out. The year summary's columns.
     *
     * @return list<array{key: string, start: CarbonImmutable, end: CarbonImmutable, working: int, future: bool}>
     */
    public function sessionMonths(): array
    {
        [$from, $to] = $this->sessionRange();
        $holidays = $this->holidaysBetween($from, $to);
        $today = CarbonImmutable::today();
        $months = [];

        for ($month = $from->startOfMonth(); $month->lte($to); $month = $month->addMonth()) {
            $start = $month->max($from);
            $end = $month->endOfMonth()->startOfDay()->min($to);
            $working = 0;

            for ($day = $start; $day->lte($end) && $day->lte($today); $day = $day->addDay()) {
                if (! $day->isSunday() && ! isset($holidays[$day->toDateString()])) {
                    $working++;
                }
            }

            $months[] = ['key' => $month->format('Y-m'), 'start' => $start, 'end' => $end, 'working' => $working, 'future' => $start->gt($today)];
        }

        return $months;
    }

    /**
     * One section's year: every student on its roll this session, month by
     * month. Only the days marked in this section count, so a student who
     * moved section mid-year is not double-counted in either.
     *
     * @return array{months: list<array<string, mixed>>, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    public function studentYear(SchoolClass $class, ?Section $section): array
    {
        [$from, $to] = $this->sessionRange();

        $people = $this->enrollmentsFor($class, $section, activeOnly: false)
            ->with('student')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [$e->roll_no === null ? 1 : 0, (int) $e->roll_no, $e->student->first_name])
            ->map(fn (Enrollment $e) => ['roll' => $e->roll_no, 'name' => $e->student->fullName(), 'code' => $e->student->admission_no, 'id' => (string) $e->student_id])
            ->values();

        $counts = StudentAttendance::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id), fn ($q) => $q->whereNull('section_id'))
            ->selectRaw("student_id as who, date_format(date, '%Y-%m') as ym, status, count(*) as n")
            ->groupBy('who', 'ym', 'status')
            ->get();

        return $this->yearTable($people, $counts);
    }

    /**
     * Every class-section's year, month by month: the school's attendance at
     * a glance, one row a section.
     *
     * @return array{months: list<array<string, mixed>>, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    public function sectionYear(): array
    {
        [$from, $to] = $this->sessionRange();

        $people = $this->daySheet(CarbonImmutable::today()->min($to))
            ->map(fn ($row) => [
                'roll' => null,
                'name' => $row['class']->name.($row['section'] ? ' · '.$row['section']->name : ''),
                'code' => trans_choice('{0}nobody on the roll|{1}1 on the roll|[2,*]:count on the roll', $row['total'], ['count' => $row['total']]),
                'id' => $row['class']->id.'-'.($row['section']?->id ?? 0),
            ]);

        $counts = StudentAttendance::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw("concat(school_class_id, '-', coalesce(section_id, 0)) as who, date_format(date, '%Y-%m') as ym, status, count(*) as n")
            ->groupBy('who', 'ym', 'status')
            ->get();

        return $this->yearTable($people, $counts);
    }

    /**
     * The staff's year, month by month: everybody on the roll at any point in
     * the session.
     *
     * @return array{months: list<array<string, mixed>>, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    public function staffYear(): array
    {
        [$from, $to] = $this->sessionRange();

        $people = Staff::query()
            ->where(fn ($q) => $q->whereNull('joined_on')->orWhereDate('joined_on', '<=', $to))
            ->where(fn ($q) => $q->whereIn('status', self::ON_ROLL)->orWhereDate('left_on', '>=', $from))
            ->orderBy('first_name')->orderBy('last_name')
            ->get()
            ->map(fn (Staff $s) => ['roll' => null, 'name' => $s->fullName(), 'code' => $s->employee_code, 'id' => (string) $s->id]);

        $counts = StaffAttendance::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('staff_id', $people->pluck('id'))
            ->selectRaw("staff_id as who, date_format(date, '%Y-%m') as ym, status, count(*) as n")
            ->groupBy('who', 'ym', 'status')
            ->get();

        return $this->yearTable($people, $counts);
    }

    /**
     * People against months, from counts per (person, month, status): each
     * cell a tally, each row its year, each month its total, and the whole.
     *
     * @param  Collection<int, array{roll: mixed, name: string, code: ?string, id: string}>  $people
     * @param  Collection<int, object{who: mixed, ym: string, status: string, n: int}>  $counts
     */
    private function yearTable(Collection $people, Collection $counts): array
    {
        $months = $this->sessionMonths();
        $keys = array_column($months, 'key');
        $grid = [];

        foreach ($counts as $row) {
            $grid[(string) $row->who][$row->ym][$row->status] = (int) $row->n;
        }

        $monthCounts = array_fill_keys($keys, []);
        $allCounts = [];
        $rows = [];

        foreach ($people as $person) {
            $cells = [];
            $yearCounts = [];

            foreach ($keys as $key) {
                $cell = $grid[$person['id']][$key] ?? [];
                $cells[$key] = $this->tally($cell);

                foreach ($cell as $code => $n) {
                    $yearCounts[$code] = ($yearCounts[$code] ?? 0) + $n;
                    $monthCounts[$key][$code] = ($monthCounts[$key][$code] ?? 0) + $n;
                    $allCounts[$code] = ($allCounts[$code] ?? 0) + $n;
                }
            }

            $rows[] = $person + ['months' => $cells, 'year' => $this->tally($yearCounts)];
        }

        return [
            'months' => $months,
            'rows' => $rows,
            'totals' => array_map(fn (array $c) => $this->tally($c), $monthCounts),
            'total' => $this->tally($allCounts),
        ];
    }

    /**
     * Counts per status, and what they add up to.
     *
     * @param  array<string, int>  $counts
     * @return array{counts: array<string, int>, marked: int, attended: float, absent: int, percent: ?float}
     */
    private function tally(array $counts): array
    {
        $marked = array_sum($counts);
        $attended = $this->attended($counts);

        return [
            'counts' => $counts,
            'marked' => $marked,
            'attended' => $attended,
            'absent' => $counts[Status::ABSENT] ?? 0,
            'percent' => Status::percent($attended, $marked),
        ];
    }

    /**
     * The session's first and last day; with no session set up yet, the
     * financial year today falls in (April to March).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function sessionRange(): array
    {
        $session = $this->context->session();

        if ($session?->starts_on && $session->ends_on) {
            return [CarbonImmutable::parse($session->starts_on)->startOfDay(), CarbonImmutable::parse($session->ends_on)->startOfDay()];
        }

        $today = CarbonImmutable::today();
        $start = CarbonImmutable::create($today->month >= 4 ? $today->year : $today->year - 1, 4, 1);

        return [$start, $start->addYear()->subDay()];
    }

    // ------------------------------------------------------------ internals

    /**
     * Days attended from a count per status: late counts whole, half day half.
     * A loop, not Collection::sum - its callback never sees the key, which is
     * the status code the weight depends on.
     *
     * @param  array<string, int>  $counts
     */
    private function attended(array $counts): float
    {
        $total = 0.0;

        foreach ($counts as $code => $n) {
            $total += $n * Status::weight((string) $code);
        }

        return $total;
    }

    /** @param  Collection<int, StudentAttendance|StaffAttendance>  $marks */
    private function registerRow(array $person, Collection $marks): array
    {
        $byDay = $marks->mapWithKeys(fn ($m) => [$m->date->toDateString() => $m->status])->all();
        $counts = collect($byDay)->countBy()->all();
        $attended = $this->attended($counts);

        return $person + [
            'marks' => $byDay,
            'counts' => $counts,
            'marked' => count($byDay),
            'attended' => $attended,
            'percent' => Status::percent($attended, count($byDay)),
        ];
    }

    private function enrollmentsFor(SchoolClass $class, ?Section $section, bool $activeOnly = true)
    {
        return Enrollment::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id), fn ($q) => $q->whereNull('section_id'))
            ->when($activeOnly, fn ($q) => $q->where('status', 'ACTIVE'));
    }

    private function staffOnRoll(CarbonInterface $date)
    {
        return Staff::query()
            ->where(fn ($q) => $q->whereNull('joined_on')->orWhereDate('joined_on', '<=', $date))
            ->where(fn ($q) => $q->whereIn('status', self::ON_ROLL)->orWhereDate('left_on', '>=', $date));
    }

    private function time(?string $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : null;
    }

    public function label(SchoolClass $class, ?Section $section): string
    {
        return $section ? "{$class->code} / {$section->name}" : $class->code;
    }
}
