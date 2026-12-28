<?php

namespace App\Services;

use App\Events\AttendanceMarked;
use App\Exceptions\DomainRefusal;
use App\Models\ChildLeaveRequest;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffAttendanceChange;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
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

    /*
     * Who a calendar question is asked for (payroll design §5.3). A holiday
     * row says who it shuts the school for - students, staff or both - so
     * the calendar methods take an audience:
     *
     *   Holiday::APPLIES_STUDENTS  holidays for students or both
     *   Holiday::APPLIES_STAFF     holidays for staff or both
     *   null                       any holiday at all (the calendar as a whole)
     */

    /**
     * Why a date cannot be marked, or null when it can. Sunday, a declared
     * holiday, a day that has not happened yet, and a day outside the session
     * are all refused - here, not in the screen, so the API refuses them too.
     *
     * @param  string|null  $for  Holiday::APPLIES_STUDENTS|APPLIES_STAFF, null for any holiday
     */
    public function markingRefusal(CarbonInterface $date, ?string $for = null): ?string
    {
        $date = CarbonImmutable::parse($date)->startOfDay();

        if ($date->isAfter(CarbonImmutable::today())) {
            return __('Attendance cannot be marked for a day that has not come yet.');
        }

        return $this->closedReason($date, $for);
    }

    /**
     * Why the school is shut that day - Sunday, a holiday, out of session - or null.
     *
     * @param  string|null  $for  Holiday::APPLIES_STUDENTS|APPLIES_STAFF, null for any holiday
     */
    public function closedReason(CarbonInterface $date, ?string $for = null): ?string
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

        $holiday = $this->holidays($for)->whereDate('date', $date)->value('name');

        return $holiday ? __('Holiday: :name', ['name' => $holiday]) : null;
    }

    /**
     * Holidays that shut the school for an audience.
     *
     * @param  string|null  $for  Holiday::APPLIES_STUDENTS|APPLIES_STAFF, null for any holiday
     * @return Builder<Holiday>
     */
    private function holidays(?string $for): Builder
    {
        return Holiday::query()->when(
            $for !== null,
            fn (Builder $q) => $q->whereIn('applies_to', [$for, Holiday::APPLIES_BOTH]),
        );
    }

    /**
     * Declare the school shut from $from to $to (one day when $to is null),
     * for students, staff or both (Holiday::APPLIES_*). Sundays inside the
     * range are skipped - they are shut already.
     *
     * Refused when anybody it shuts for was already marked on one of the
     * days: the marks would sit in the register on a day it says was closed.
     * A day already declared for the other audience becomes a holiday for
     * both.
     *
     * @return int how many holiday days were added (or widened to both)
     */
    public function declareHoliday(CarbonInterface $from, ?CarbonInterface $to, string $reason, string $appliesTo = Holiday::APPLIES_BOTH): int
    {
        $from = CarbonImmutable::parse($from)->startOfDay();
        $to = $to ? CarbonImmutable::parse($to)->startOfDay() : $from;
        $reason = trim($reason);
        $session = $this->context->session();

        if ($reason === '') {
            throw new DomainRefusal(__('Say why the school is shut — it prints on the register.'));
        }

        if (! in_array($appliesTo, Holiday::APPLIES_TO, true)) {
            throw new InvalidArgumentException("Unknown holiday audience [{$appliesTo}].");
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

        $registers = match ($appliesTo) {
            Holiday::APPLIES_STUDENTS => [StudentAttendance::class],
            Holiday::APPLIES_STAFF => [StaffAttendance::class],
            default => [StudentAttendance::class, StaffAttendance::class],
        };

        $taken = collect($registers)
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

        return DB::transaction(function () use ($from, $to, $reason, $appliesTo) {
            $added = 0;

            for ($day = $from; $day->lte($to); $day = $day->addDay()) {
                if ($day->isSunday()) {
                    continue;
                }

                $holiday = Holiday::query()->firstOrCreate(
                    ['date' => $day->toDateString()],
                    ['name' => mb_substr($reason, 0, 80), 'applies_to' => $appliesTo],
                );

                if ($holiday->wasRecentlyCreated) {
                    $added++;
                } elseif ($holiday->applies_to !== $appliesTo && $holiday->applies_to !== Holiday::APPLIES_BOTH) {
                    // Already shut for the other audience: now it is shut for both.
                    $holiday->update(['applies_to' => Holiday::APPLIES_BOTH]);
                    $added++;
                }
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

    /**
     * The declared holiday on a day, or null - Sundays are not stored.
     *
     * @param  string|null  $for  Holiday::APPLIES_STUDENTS|APPLIES_STAFF, null for any holiday
     */
    public function holidayOn(CarbonInterface $date, ?string $for = null): ?Holiday
    {
        return $this->holidays($for)->whereDate('date', $date)->first();
    }

    /**
     * Closed days around a date, for the date picker to paint: declared
     * holidays within the session, as Y-m-d => reason. Sundays the picker
     * works out for itself.
     *
     * @param  string|null  $for  Holiday::APPLIES_STUDENTS|APPLIES_STAFF, null for any holiday
     * @return array<string, string>
     */
    public function pickerHolidays(?string $for = null): array
    {
        $session = $this->context->session();

        return $session ? $this->holidaysBetween($session->starts_on, $session->ends_on, $for) : [];
    }

    /**
     * @param  string|null  $for  Holiday::APPLIES_STUDENTS|APPLIES_STAFF, null for any holiday
     * @return array<string, string> Y-m-d => holiday name
     */
    public function holidaysBetween(CarbonInterface $from, CarbonInterface $to, ?string $for = null): array
    {
        return $this->holidays($for)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get()
            ->mapWithKeys(fn (Holiday $h) => [$h->date->toDateString() => $h->name])
            ->all();
    }

    /**
     * The days of a month, each with the reason it is closed (or null), and
     * whether it has happened yet. The register's column headings.
     *
     * @param  string|null  $for  Holiday::APPLIES_STUDENTS|APPLIES_STAFF, null for any holiday
     * @return list<array{date: CarbonImmutable, closed: ?string, future: bool}>
     */
    public function monthDays(int $year, int $month, ?string $for = null): array
    {
        $first = CarbonImmutable::create($year, $month, 1);
        $last = $first->endOfMonth();
        $holidays = $this->holidaysBetween($first, $last, $for);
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
     * @param  string|null  $for  Holiday::APPLIES_STUDENTS|APPLIES_STAFF, null for any holiday
     * @return list<CarbonImmutable>
     */
    public function recentWorkingDays(CarbonInterface $upTo, int $count, ?string $for = null): array
    {
        $day = CarbonImmutable::parse($upTo)->startOfDay();
        $holidays = $this->holidaysBetween($day->subDays($count * 3), $day, $for);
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
     * `leave` is the parent's approved leave note covering the day, if any
     * (ChildLeaveService) - what an unmarked child defaults to.
     *
     * @return Collection<int, array{enrollment: Enrollment, mark: ?StudentAttendance, leave: ?ChildLeaveRequest}>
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

        // A plain DATE column: compared as it is, so the (school, date)
        // index is used - whereDate() wraps it in DATE() and reads every row.
        $marks = StudentAttendance::query()
            ->where('date', $date->toDateString())
            ->whereIn('student_id', $enrollments->pluck('student_id'))
            ->get()
            ->keyBy('student_id');

        $leave = $this->approvedChildLeaveOn($date, $enrollments->pluck('student_id')->map(fn ($id) => (int) $id)->all());

        return $enrollments
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->map(fn (Enrollment $e) => ['enrollment' => $e, 'mark' => $marks->get($e->student_id), 'leave' => $leave[$e->student_id] ?? null])
            ->values();
    }

    /**
     * What a child is marked as when the screen sends nothing for them:
     * present, or leave when their parent's leave note is approved for the
     * day. Public for the same reason as staffDefault(): a client has to show
     * the default before anybody touches the register.
     */
    public function studentDefault(?ChildLeaveRequest $leave): string
    {
        return $leave ? Status::LEAVE : Status::PRESENT;
    }

    /**
     * Approved leave notes covering a day, by student id. Resolved from the
     * container: ChildLeaveService writes the register through this service.
     *
     * @param  list<int>  $studentIds
     * @return array<int, ChildLeaveRequest>
     */
    private function approvedChildLeaveOn(CarbonInterface $date, array $studentIds): array
    {
        return app(ChildLeaveService::class)->approvedOn($date, $studentIds);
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

        if ($refusal = $this->markingRefusal($date, Holiday::APPLIES_STUDENTS)) {
            throw new DomainRefusal($refusal);
        }

        $roster = $this->enrollmentsFor($class, $section)->get();

        if ($roster->isEmpty()) {
            throw new DomainRefusal(__('Nobody is enrolled in :class this session.', ['class' => $this->label($class, $section)]));
        }

        // A child on an approved leave note is on leave unless the sheet says otherwise.
        $onLeave = $this->approvedChildLeaveOn($date, $roster->pluck('student_id')->map(fn ($id) => (int) $id)->all());

        $now = now();
        $rows = [];
        $counts = array_fill_keys(Status::forStudents(), 0);
        $absent = [];
        // What the parents' phones are told (AttendancePushService) - all
        // but a Leave the leave note wrote: its decision was pushed already.
        $pushes = [];

        foreach ($roster as $enrollment) {
            $given = $marks[$enrollment->student_id] ?? [];
            $leave = $onLeave[$enrollment->student_id] ?? null;
            $status = $given['status'] ?? $this->studentDefault($leave);

            if (! in_array($status, Status::forStudents(), true)) {
                throw new InvalidArgumentException("Unknown attendance status [{$status}].");
            }

            $remark = trim((string) ($given['remark'] ?? ''));

            if ($remark === '' && ! isset($given['status']) && $leave) {
                $remark = __('Leave note from parent');
            }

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

            if (! ($leave && $status === Status::LEAVE)) {
                $pushes[(int) $enrollment->student_id] = $status;
            }
        }

        DB::transaction(fn () => StudentAttendance::upsert(
            $rows,
            ['student_id', 'date'],
            ['enrollment_id', 'school_class_id', 'section_id', 'status', 'remark', 'marked_by', 'updated_at'],
        ));

        AttendanceMarked::dispatch('students', $date->toDateString(), $class->id, $section?->id, $counts, $absent, $userId);

        app(AttendancePushService::class)->registerSaved($date, $pushes);

        return $counts;
    }

    /**
     * Every class-section with students on the roll, and where its marking
     * stands for the day. The attendance office's day sheet.
     *
     * Given a person, only the class-sections they may see - a teacher's own
     * (TeachingScope). Without one, the whole school.
     *
     * @return Collection<int, array{class: SchoolClass, section: ?Section, total: int, marked: int, counts: array<string, int>, percent: ?float, updated_at: ?string}>
     */
    public function daySheet(CarbonInterface $date, ?User $for = null): Collection
    {
        $sessionId = $this->context->sessionId();

        // On the roll only (owner, 2026-11-24): a removed, LWTC or TC-taken
        // child is not in "X on the roll" or still-to-mark.
        $rolls = Enrollment::query()
            ->onRoll($sessionId)
            ->when($for, fn ($q) => app(TeachingScope::class)->onEnrollments($q, $for, $sessionId))
            ->selectRaw('school_class_id, section_id, count(*) as total')
            ->groupBy('school_class_id', 'section_id')
            ->get();

        $marks = StudentAttendance::query()
            ->where('date', $date->toDateString())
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
     * How many children are on the roll this session - the whole school, or
     * only the classes this person teaches (TeachingScope).
     *
     * It is the denominator of "40 of 78 marked", which the calendar, the
     * dashboard and the register all quote, so it is counted in one place.
     */
    public function rollSize(?User $for = null): int
    {
        $sessionId = $this->context->sessionId();

        // The same on-roll rule as every other count (owner, 2026-11-24).
        return Enrollment::query()
            ->onRoll($sessionId)
            ->when($for, fn ($q) => app(TeachingScope::class)->onEnrollments($q, $for, $sessionId))
            ->count();
    }

    /** How many members of staff were on the roll on a day. */
    public function staffRollSize(CarbonInterface $date): int
    {
        return $this->staffOnRoll($date)->count();
    }

    /**
     * Attendance for the whole school on each of the given days: how many were
     * marked and what share attended.
     *
     * @param  list<CarbonInterface>  $dates
     * @return list<array{date: CarbonImmutable, marked: int, present: int, absent: int, percent: ?float, counts: array<string, int>}>
     */
    public function schoolDailyTotals(array $dates, ?User $for = null): array
    {
        if ($dates === []) {
            return [];
        }

        $rows = StudentAttendance::query()
            ->whereIn('date', collect($dates)->map(fn ($d) => $d->toDateString()))
            ->when($for, fn ($q) => app(TeachingScope::class)->onEnrollments($q, $for))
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
                'counts' => $counts,
            ];
        })->all();
    }

    // ------------------------------------------------------------ staff

    /**
     * The staff register on each of the given days, the way schoolDailyTotals
     * reads the students': how many were marked and what share attended.
     *
     * @param  list<CarbonInterface>  $dates
     * @return list<array{date: CarbonImmutable, marked: int, present: int, absent: int, percent: ?float, counts: array<string, int>}>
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
                'counts' => $counts,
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
            ->where('date', $date->toDateString())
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

        if ($refusal = $this->markingRefusal($date, Holiday::APPLIES_STAFF)) {
            throw new DomainRefusal($refusal);
        }

        $people = $this->staffOnRoll($date)->get();
        $leave = $this->approvedLeaveOn($date);
        $sessionId = $this->context->sessionId();
        $now = now();
        $rows = [];
        // The day as it stands, to keep a history of what a save changes and
        // to leave a location day alone when the save changes nothing on it.
        $existing = StaffAttendance::query()
            ->where('date', $date->toDateString())
            ->whereIn('staff_id', $people->pluck('id'))
            ->get()
            ->keyBy('staff_id');
        $changes = [];
        $counts = array_fill_keys(Status::forStaff(), 0);
        $absent = [];

        foreach ($people as $person) {
            $given = $marks[$person->id] ?? [];
            $status = $given['status'] ?? $this->staffDefault($person, $leave[$person->id] ?? null);

            if (! in_array($status, Status::forStaff(), true)) {
                throw new InvalidArgumentException("Unknown attendance status [{$status}].");
            }

            $remark = trim((string) ($given['remark'] ?? ''));

            if ($remark === '' && ! isset($given['status']) && $leave) {
                $remark = __('Leave note from parent');
            }

            $values = [
                'status' => $status,
                'check_in' => $this->time($given['check_in'] ?? null),
                'check_out' => $this->time($given['check_out'] ?? null),
                'remark' => $remark !== '' ? mb_substr($remark, 0, 120) : null,
            ];
            $was = $existing->get($person->id);
            $diff = $was ? $this->staffDayDiff($was, $values) : [];

            if ($was && $diff !== []) {
                $changes[$was->id] = $diff;
            }

            $rows[] = [
                'school_id' => $person->school_id,
                'academic_session_id' => $sessionId,
                'staff_id' => $person->id,
                'date' => $date->toDateString(),
                ...$values,
                ...$this->staffDayMarks($was, $diff),
                'marked_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $counts[$status]++;

            if (Status::isAbsence($status)) {
                $absent[] = $person->id;
            }
        }

        DB::transaction(function () use ($rows, $changes, $userId) {
            StaffAttendance::upsert(
                $rows,
                ['staff_id', 'date'],
                ['status', 'check_in', 'check_out', 'remark', 'source', 'check_out_auto', 'check_in_sent_late', 'check_out_sent_late', 'marked_by', 'updated_at'],
            );

            foreach ($changes as $dayId => $diff) {
                $this->logStaffDayChanges($dayId, $diff, $userId);
            }
        });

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
     * $checkIn / $checkOut ("HH:MM"), when given, set the day's times - the
     * Excel import passes the sheet's (StaffAttendanceImportService).
     * No AttendanceMarked event - that announces a register being taken, and
     * this is one row.
     *
     * The day becomes $source (manual by default, import for the Excel
     * import), so attendance by location never rebuilds it again, and what
     * changed on a day that was already there goes into its history
     * (staff_attendance_changes).
     */
    public function markStaffDay(Staff $staff, CarbonInterface $date, string $status, ?string $remark = null, ?int $userId = null, ?string $checkIn = null, ?string $checkOut = null, string $source = StaffAttendance::SOURCE_MANUAL): StaffAttendance
    {
        $date = CarbonImmutable::parse($date)->startOfDay();

        if (! in_array($status, Status::forStaff(), true)) {
            throw new InvalidArgumentException("Unknown attendance status [{$status}].");
        }

        if ($reason = $this->closedReason($date, Holiday::APPLIES_STAFF)) {
            throw new DomainRefusal($reason);
        }

        $remark = trim((string) $remark);

        return DB::transaction(function () use ($staff, $date, $status, $remark, $userId, $checkIn, $checkOut, $source) {
            $was = StaffAttendance::query()
                ->where('staff_id', $staff->id)
                ->where('date', $date->toDateString())
                ->lockForUpdate()
                ->first();

            $values = [
                'status' => $status,
                'remark' => $remark !== '' ? mb_substr($remark, 0, 120) : null,
                // A time given (HH:MM) is set; one not given keeps what the day has.
                'check_in' => $this->time($checkIn) ?? $was?->check_in,
                'check_out' => $this->time($checkOut) ?? $was?->check_out,
            ];
            $diff = $was ? $this->staffDayDiff($was, $values) : [];

            $day = StaffAttendance::query()->updateOrCreate(
                ['staff_id' => $staff->id, 'date' => $date->toDateString()],
                [
                    'school_id' => $staff->school_id,
                    'academic_session_id' => $this->context->sessionId(),
                    'status' => $status,
                    'remark' => $values['remark'],
                    'marked_by' => $userId,
                    ...($this->time($checkIn) !== null ? ['check_in' => $this->time($checkIn)] : []),
                    ...($this->time($checkOut) !== null ? ['check_out' => $this->time($checkOut)] : []),
                    ...$this->staffDayMarks($was, $diff),
                    'source' => $source,
                ],
            );

            if ($was && $diff !== []) {
                $this->logStaffDayChanges($day->id, $diff, $userId);
            }

            return $day;
        });
    }

    /**
     * What a manual save changes on a staff day: field => [old, new], times
     * compared as "HH:MM".
     *
     * @param  array{status: string, check_in: ?string, check_out: ?string, remark: ?string}  $new
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    private function staffDayDiff(StaffAttendance $was, array $new): array
    {
        $norm = fn (string $field, mixed $value): ?string => $value === null || $value === ''
            ? null
            : (in_array($field, ['check_in', 'check_out'], true) ? substr((string) $value, 0, 5) : (string) $value);

        $diff = [];
        foreach ($new as $field => $value) {
            $old = $norm($field, $was->getAttribute($field));
            $value = $norm($field, $value);

            if ($old !== $value) {
                $diff[$field] = [$old, $value];
            }
        }

        return $diff;
    }

    /**
     * The source and the location marks a manual save leaves on a day. A
     * day the save does not change keeps what it had - a location day stays
     * a location day. A changed day becomes manual; a changed time loses its
     * "auto" and "sent late" marks.
     *
     * @param  array<string, array{0: ?string, 1: ?string}>  $diff
     * @return array{source: string, check_out_auto: bool, check_in_sent_late: bool, check_out_sent_late: bool}
     */
    private function staffDayMarks(?StaffAttendance $was, array $diff): array
    {
        if ($was !== null && $diff === []) {
            return [
                'source' => $was->source ?? StaffAttendance::SOURCE_MANUAL,
                'check_out_auto' => (bool) $was->check_out_auto,
                'check_in_sent_late' => (bool) $was->check_in_sent_late,
                'check_out_sent_late' => (bool) $was->check_out_sent_late,
            ];
        }

        return [
            'source' => StaffAttendance::SOURCE_MANUAL,
            'check_out_auto' => $was !== null && ! isset($diff['check_out']) && (bool) $was->check_out_auto,
            'check_in_sent_late' => $was !== null && ! isset($diff['check_in']) && (bool) $was->check_in_sent_late,
            'check_out_sent_late' => $was !== null && ! isset($diff['check_out']) && (bool) $was->check_out_sent_late,
        ];
    }

    /** @param  array<string, array{0: ?string, 1: ?string}>  $diff */
    private function logStaffDayChanges(int $dayId, array $diff, ?int $userId): void
    {
        $now = now();

        foreach ($diff as $field => [$old, $new]) {
            StaffAttendanceChange::query()->create([
                'staff_attendance_id' => $dayId,
                'field' => $field,
                'old_value' => $old !== null ? mb_substr($old, 0, 40) : null,
                'new_value' => $new !== null ? mb_substr($new, 0, 40) : null,
                'changed_by' => $userId,
                'changed_at' => $now,
            ]);
        }
    }

    /**
     * Mark one child on one day, leaving the rest of the section alone - what
     * approving a parent's leave note calls (ChildLeaveService). Whether the
     * day may be overwritten is the caller's rule; this only refuses a day the
     * school was shut or that has not come yet. No AttendanceMarked event:
     * that announces a register being taken, and this is one row.
     */
    public function markStudentDay(Enrollment $enrollment, CarbonInterface $date, string $status, ?string $remark = null, ?int $userId = null): StudentAttendance
    {
        $date = CarbonImmutable::parse($date)->startOfDay();

        if (! in_array($status, Status::forStudents(), true)) {
            throw new InvalidArgumentException("Unknown attendance status [{$status}].");
        }

        if ($reason = $this->markingRefusal($date, Holiday::APPLIES_STUDENTS)) {
            throw new DomainRefusal($reason);
        }

        $remark = trim((string) $remark);

        return StudentAttendance::query()->updateOrCreate(
            ['student_id' => $enrollment->student_id, 'date' => $date->toDateString()],
            [
                'school_id' => $enrollment->school_id,
                'academic_session_id' => $enrollment->academic_session_id,
                'enrollment_id' => $enrollment->id,
                'school_class_id' => $enrollment->school_class_id,
                'section_id' => $enrollment->section_id,
                'status' => $status,
                'remark' => $remark !== '' ? mb_substr($remark, 0, 120) : null,
                'marked_by' => $userId,
            ],
        );
    }

    /**
     * Whether a section's register was taken on a day - any child of it
     * carries a mark. Approving a leave note writes into a register that
     * exists and never starts one: one row in an untaken register would show
     * the section as "1 of 40 marked".
     */
    public function sectionMarkedOn(int $classId, ?int $sectionId, CarbonInterface $date): bool
    {
        return StudentAttendance::query()
            ->whereDate('date', CarbonImmutable::parse($date)->toDateString())
            ->where('school_class_id', $classId)
            ->where('section_id', $sectionId)
            ->exists();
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

    /**
     * What a staff member is marked as when the screen sends nothing for them.
     *
     * Public because a client has to **show** that default before anybody
     * touches the register - a phone that drew everybody as present would be
     * lying about the person whose leave was approved last week - and the one
     * thing worse than a rule in a client is the same rule in two of them.
     */
    public function staffDefault(Staff $person, ?LeaveRequest $leave): string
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
        $days = $this->monthDays($year, $month, Holiday::APPLIES_STUDENTS);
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

    /**
     * One student's month - the parent app's attendance calendar. The same
     * days and the same arithmetic as the class register (studentRegister):
     * each day with the reason it is shut, if it is, and the mark taken for
     * this student, if one was; then the counts and the percentage over the
     * days actually marked.
     *
     * `kind` says why a day is shut without a client reading the sentence:
     * `sunday`, `holiday` (a students' or everybody's holiday) or
     * `out_of_session`; null on a day the school was open.
     *
     * @return array{days: list<array{date: CarbonImmutable, closed: ?string, kind: ?string, future: bool, status: ?string}>, counts: array<string, int>, working_days: int, marked: int, attended: float, percent: ?float}
     */
    public function studentMonth(Student $student, int $year, int $month): array
    {
        $session = $this->context->session();

        $marks = StudentAttendance::query()
            ->where('student_id', $student->id)
            ->whereYear('date', $year)
            ->whereMonth('date', $month)
            ->get(['student_id', 'date', 'status']);

        $row = $this->registerRow(['id' => $student->id], $marks);

        $days = array_map(function (array $day) use ($session, $row) {
            $kind = match (true) {
                $day['closed'] === null => null,
                $session && ($day['date']->lt($session->starts_on) || $day['date']->gt($session->ends_on)) => 'out_of_session',
                $day['date']->isSunday() => 'sunday',
                default => 'holiday',
            };

            return $day + ['kind' => $kind, 'status' => $row['marks'][$day['date']->toDateString()] ?? null];
        }, $this->monthDays($year, $month, Holiday::APPLIES_STUDENTS));

        return [
            'days' => $days,
            'counts' => $row['counts'],
            // Days the school was open up to today - what a register could
            // have been taken on, marked or not.
            'working_days' => count(array_filter($days, fn (array $d) => $d['closed'] === null && ! $d['future'])),
            'marked' => $row['marked'],
            'attended' => $row['attended'],
            'percent' => $row['percent'],
        ];
    }

    /** @return array{days: list<array{date: CarbonImmutable, closed: ?string, future: bool}>, rows: list<array<string, mixed>>} */
    public function staffRegister(int $year, int $month): array
    {
        $days = $this->monthDays($year, $month, Holiday::APPLIES_STAFF);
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
    public function studentTotals(CarbonInterface $from, CarbonInterface $to, ?int $classId = null, ?int $sectionId = null, ?User $for = null): Collection
    {
        $rows = StudentAttendance::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->when($for, fn ($q) => app(TeachingScope::class)->onEnrollments($q, $for))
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
    public function sectionTotals(CarbonInterface $from, CarbonInterface $to, ?User $for = null): Collection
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

        return $this->daySheet(CarbonImmutable::parse($to), $for)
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
     * @param  string|null  $for  Holiday::APPLIES_STUDENTS|APPLIES_STAFF, null for any holiday
     * @return list<array{key: string, start: CarbonImmutable, end: CarbonImmutable, working: int, future: bool}>
     */
    public function sessionMonths(?string $for = null): array
    {
        [$from, $to] = $this->sessionRange();
        $holidays = $this->holidaysBetween($from, $to, $for);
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

        return $this->yearTable($people, $counts, Holiday::APPLIES_STUDENTS);
    }

    /**
     * Every class-section's year, month by month: the school's attendance at
     * a glance, one row a section.
     *
     * @return array{months: list<array<string, mixed>>, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    public function sectionYear(?User $for = null): array
    {
        [$from, $to] = $this->sessionRange();

        $people = $this->daySheet(CarbonImmutable::today()->min($to), $for)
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

        return $this->yearTable($people, $counts, Holiday::APPLIES_STUDENTS);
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

        return $this->yearTable($people, $counts, Holiday::APPLIES_STAFF);
    }

    /**
     * People against months, from counts per (person, month, status): each
     * cell a tally, each row its year, each month its total, and the whole.
     *
     * @param  Collection<int, array{roll: mixed, name: string, code: ?string, id: string}>  $people
     * @param  Collection<int, object{who: mixed, ym: string, status: string, n: int}>  $counts
     * @param  string|null  $for  whose holidays come off the working days
     */
    private function yearTable(Collection $people, Collection $counts, ?string $for = null): array
    {
        $months = $this->sessionMonths($for);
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
            // The roster to mark is the on-roll list (owner, 2026-11-24): a
            // removed, LWTC or TC-taken child is never shown or marked.
            ->when($activeOnly, fn ($q) => $q->onRoll());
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
