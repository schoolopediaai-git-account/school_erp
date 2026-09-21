<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\BellSchedule;
use App\Models\BellSlot;
use App\Models\ClassTeacher;
use App\Models\Room;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\TeacherLimit;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything a timetable is built from: the bell, rooms, each subject's
 * weekly load in each class, the class and subject teachers, and what each
 * teacher can take (M04-03 to M04-07).
 *
 * The one writer for all of it (G-3): the setup screens, the seeder and -
 * later - the generator and the teacher app read and write through here, so
 * a rule like "a room is home to one section" holds everywhere.
 */
class TimetableSetupService
{
    /** When in the day a subject would rather be. */
    public const PREFERENCES = ['ANY', 'MORNING', 'AFTERNOON'];

    /** Staff statuses that mean the person is on the roll and can be given periods. */
    private const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    public function __construct(private readonly SchoolContext $context) {}

    /** @return array<string, string> */
    public static function preferences(): array
    {
        return [
            'ANY' => __('Any time'),
            'MORNING' => __('Morning'),
            'AFTERNOON' => __('After lunch'),
        ];
    }

    // ------------------------------------------------------------------ bell

    public function defaultSchedule(): ?BellSchedule
    {
        return BellSchedule::query()->with('slots')->orderByDesc('is_default')->orderBy('id')->first();
    }

    /** The bell a class runs on: its own, or the school default. */
    public function scheduleFor(SchoolClass $class): ?BellSchedule
    {
        return $class->bellSchedule()->with('slots')->first() ?? $this->defaultSchedule();
    }

    /**
     * Save a timing: its name, the periods each weekday runs, the bell
     * itself, and (for any but the default) the classes on it.
     *
     * The bell is replaced whole, not patched: its rows are numbered as a
     * set, and a period renumbered halfway through a save is a Tuesday
     * period 3 that points at the wrong time.
     *
     * @param  array{name: string, days: array<int|string, int|string|null>, slots: list<array{kind: string, label?: ?string, starts_at: string, ends_at: string}>, classes?: list<int>}  $data
     */
    public function saveSchedule(array $data, ?BellSchedule $schedule = null): BellSchedule
    {
        $slots = $this->checkedSlots($data['slots'] ?? []);
        $periods = count(array_filter($slots, fn ($s) => $s['kind'] === BellSlot::PERIOD));

        $days = [];
        foreach (range(1, 7) as $weekday) {
            $days[$weekday] = max(0, min($periods, (int) ($data['days'][$weekday] ?? $data['days'][(string) $weekday] ?? 0)));
        }

        if (array_sum($days) === 0) {
            throw new DomainRefusal(__('Give at least one day some periods - a timing with no working day cannot run a class.'));
        }

        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw new DomainRefusal(__('Give the timing a name, such as "Main school" or "Pre-primary".'));
        }

        $clash = BellSchedule::query()->where('name', $name)->when($schedule, fn ($q) => $q->whereKeyNot($schedule->id))->exists();

        if ($clash) {
            throw new DomainRefusal(__('There is already a timing called :name.', ['name' => $name]));
        }

        return DB::transaction(function () use ($data, $schedule, $slots, $days, $name) {
            $schedule ??= new BellSchedule(['is_default' => ! BellSchedule::query()->exists()]);
            $schedule->fill(['name' => $name, 'days' => $days])->save();

            $schedule->slots()->delete();
            $period = 0;

            foreach ($slots as $i => $slot) {
                $schedule->slots()->create([
                    'sequence' => ($i + 1) * 10,
                    'kind' => $slot['kind'],
                    'period_no' => $slot['kind'] === BellSlot::PERIOD ? ++$period : null,
                    'label' => $slot['label'],
                    'starts_at' => $slot['starts_at'],
                    'ends_at' => $slot['ends_at'],
                ]);
            }

            if (array_key_exists('classes', $data) && ! $schedule->is_default) {
                $ids = array_map('intval', $data['classes'] ?? []);
                SchoolClass::query()->where('bell_schedule_id', $schedule->id)->whereNotIn('id', $ids)->update(['bell_schedule_id' => null]);
                SchoolClass::query()->whereIn('id', $ids)->update(['bell_schedule_id' => $schedule->id]);
            }

            return $schedule->fresh('slots');
        });
    }

    /**
     * The bell's rows in time order, checked: times that parse, each row
     * ending after it starts, no two rows overlapping, and at least one
     * period.
     *
     * @return list<array{kind: string, label: ?string, starts_at: string, ends_at: string}>
     */
    private function checkedSlots(array $slots): array
    {
        $rows = [];

        foreach ($slots as $slot) {
            $start = $this->time($slot['starts_at'] ?? null);
            $end = $this->time($slot['ends_at'] ?? null);
            $kind = in_array($slot['kind'] ?? null, BellSlot::KINDS, true) ? $slot['kind'] : BellSlot::PERIOD;

            if ($start === null || $end === null) {
                throw new DomainRefusal(__('Every row needs a start and an end time.'));
            }

            if ($end <= $start) {
                throw new DomainRefusal(__('A row cannot end before it starts (:start – :end).', ['start' => $start, 'end' => $end]));
            }

            $rows[] = ['kind' => $kind, 'label' => trim((string) ($slot['label'] ?? '')) ?: null, 'starts_at' => $start, 'ends_at' => $end];
        }

        usort($rows, fn ($a, $b) => strcmp($a['starts_at'], $b['starts_at']));

        foreach ($rows as $i => $row) {
            if ($i > 0 && $row['starts_at'] < $rows[$i - 1]['ends_at']) {
                throw new DomainRefusal(__(':this starts at :start, before the row above it ends (:end).', [
                    'this' => $row['label'] ?? BellSlot::kinds()[$row['kind']],
                    'start' => $row['starts_at'],
                    'end' => $rows[$i - 1]['ends_at'],
                ]));
            }
        }

        if (! collect($rows)->contains('kind', BellSlot::PERIOD)) {
            throw new DomainRefusal(__('The timing needs at least one teaching period.'));
        }

        return $rows;
    }

    private function time(?string $value): ?string
    {
        $value = trim((string) $value);

        if (! preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(:\d\d)?$/', $value, $m)) {
            return null;
        }

        return sprintf('%02d:%s', (int) $m[1], $m[2]);
    }

    public function makeDefault(BellSchedule $schedule): void
    {
        DB::transaction(function () use ($schedule) {
            BellSchedule::query()->whereKeyNot($schedule->id)->update(['is_default' => false]);
            $schedule->update(['is_default' => true]);
            // The default is what classes without their own follow; a class
            // pointing at it explicitly would stay on it if it stopped being.
            SchoolClass::query()->where('bell_schedule_id', $schedule->id)->update(['bell_schedule_id' => null]);
        });
    }

    public function deleteSchedule(BellSchedule $schedule): void
    {
        if ($schedule->is_default) {
            throw new DomainRefusal(__('This is the school default. Make another timing the default first.'));
        }

        // Its classes fall back to the default (the foreign key nulls them).
        DB::transaction(fn () => $schedule->delete());
    }

    // ----------------------------------------------------------------- rooms

    /** @param  array{name: string, kind?: string, capacity?: int|string|null, is_active?: bool}  $data */
    public function saveRoom(array $data, ?Room $room = null): Room
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw new DomainRefusal(__('Give the room a name or number.'));
        }

        if (Room::query()->where('name', $name)->when($room, fn ($q) => $q->whereKeyNot($room->id))->exists()) {
            throw new DomainRefusal(__('There is already a room called :name.', ['name' => $name]));
        }

        $attributes = [
            'name' => $name,
            'kind' => in_array($data['kind'] ?? null, app(LookupCatalogue::class)->codes('room_kind'), true)
                ? $data['kind']
                : app(LookupCatalogue::class)->firstMappedTo('room_kind', 'CLASSROOM'),
            'capacity' => ($data['capacity'] ?? '') === '' || ($data['capacity'] ?? null) === null ? null : max(1, (int) $data['capacity']),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        if ($room) {
            $room->update($attributes);

            return $room;
        }

        return Room::create($attributes);
    }

    public function deleteRoom(Room $room): void
    {
        $home = DB::table('school_class_section')->where('room_id', $room->id)->count();

        if ($home > 0) {
            throw new DomainRefusal(trans_choice(
                '{1}:name is a section\'s home room. Give that section another room first.|[2,*]:name is home to :count sections. Give them other rooms first.',
                $home,
                ['name' => $room->name, 'count' => $home],
            ));
        }

        $room->delete();
    }

    /** A section's own room. One room is home to one section at a time. */
    public function setHomeRoom(SchoolClass $class, Section $section, ?Room $room): void
    {
        if ($room) {
            $taken = DB::table('school_class_section')
                ->where('room_id', $room->id)
                ->where(fn ($q) => $q->where('school_class_id', '!=', $class->id)->orWhere('section_id', '!=', $section->id))
                ->first();

            if ($taken) {
                $other = SchoolClass::find($taken->school_class_id)?->code.' / '.Section::find($taken->section_id)?->name;

                throw new DomainRefusal(__(':room is already home to :section.', ['room' => $room->name, 'section' => $other]));
            }
        }

        $class->sections()->updateExistingPivot($section->id, ['room_id' => $room?->id]);
    }

    // ----------------------------------------------------------------- loads

    /**
     * A subject's weekly load in a class and the rules for placing it.
     * Blank periods take it out of the timetable without taking it off the
     * class - it stays on the report card.
     *
     * @param  array{periods_per_week?: int|string|null, double_periods?: int|string|null, max_per_day?: int|string|null, room_kind?: ?string, prefer?: ?string}  $data
     */
    public function setLoad(SchoolClass $class, Subject $subject, array $data): void
    {
        $periods = ($data['periods_per_week'] ?? '') === '' || ($data['periods_per_week'] ?? null) === null
            ? null
            : max(0, min(20, (int) $data['periods_per_week']));

        $doubles = max(0, min(intdiv((int) $periods, 2), (int) ($data['double_periods'] ?? 0)));

        $values = [
            'periods_per_week' => $periods ?: null,
            // A double is two periods; there cannot be more than fit.
            'double_periods' => $doubles,
            // A double needs two periods on one day, whatever the rule says -
            // otherwise the generator is asked for something impossible.
            'max_per_day' => max($doubles > 0 ? 2 : 1, min(4, (int) ($data['max_per_day'] ?? 1))),
            // The kind of room the subject needs, from the school's list; none
            // is the section's own classroom.
            'room_kind_id' => app(LookupCatalogue::class)->find('room_kind', $data['room_kind'] ?? null),
            'prefer' => in_array($data['prefer'] ?? null, self::PREFERENCES, true) ? $data['prefer'] : 'ANY',
        ];

        if (! $class->subjects()->whereKey($subject->id)->exists()) {
            throw new DomainRefusal(__(':subject is not on :class. Add it to the class on the Subjects screen first.', ['subject' => $subject->name, 'class' => $class->name]));
        }

        $class->subjects()->updateExistingPivot($subject->id, $values);
    }

    // -------------------------------------------------------------- teachers

    /** Teachers on the roll, with what they can teach and their limits. */
    public function teachingStaff(): Collection
    {
        return Staff::query()
            ->where('is_teaching', true)
            ->whereIn('status', self::ON_ROLL)
            ->with(['canTeach', 'limit'])
            ->orderBy('first_name')->orderBy('last_name')
            ->get();
    }

    /**
     * A section's class teacher this session, or nobody. One teacher is class
     * teacher of one section.
     */
    public function setClassTeacher(SchoolClass $class, ?Section $section, ?Staff $staff): void
    {
        $keys = $this->sectionKeys($class, $section);

        if ($staff === null) {
            ClassTeacher::query()->where($keys)->delete();

            return;
        }

        $this->assertTeaches($staff);

        $elsewhere = ClassTeacher::query()
            ->where('academic_session_id', $keys['academic_session_id'])
            ->where('staff_id', $staff->id)
            ->where(fn ($q) => $q->where('school_class_id', '!=', $class->id)->orWhere('section_id', '!=', $section?->id))
            ->with(['schoolClass', 'section'])
            ->first();

        if ($elsewhere) {
            throw new DomainRefusal(__(':name is already class teacher of :section.', [
                'name' => $staff->fullName(),
                'section' => $elsewhere->schoolClass?->code.($elsewhere->section ? ' / '.$elsewhere->section->name : ''),
            ]));
        }

        ClassTeacher::query()->updateOrCreate($keys, ['staff_id' => $staff->id]);
    }

    /**
     * Who teaches a subject to a section this session, or nobody. Giving
     * someone a subject also records that they can teach it.
     */
    public function setSubjectTeacher(SchoolClass $class, ?Section $section, Subject $subject, ?Staff $staff): void
    {
        $keys = $this->sectionKeys($class, $section) + ['subject_id' => $subject->id];

        if ($staff === null) {
            SubjectTeacher::query()->where($keys)->delete();

            return;
        }

        $this->assertTeaches($staff);

        DB::transaction(function () use ($keys, $staff, $subject) {
            SubjectTeacher::query()->updateOrCreate($keys, ['staff_id' => $staff->id]);
            $staff->canTeach()->syncWithoutDetaching([$subject->id => ['school_id' => $staff->school_id]]);
        });
    }

    /** @param  array{max_per_day?: int|string, max_per_week?: int|string, max_in_a_row?: int|string, unavailable?: list<string>}  $data */
    public function setLimits(Staff $staff, array $data): TeacherLimit
    {
        $perDay = max(1, min(12, (int) ($data['max_per_day'] ?? TeacherLimit::DEFAULTS['max_per_day'])));

        $unavailable = collect($data['unavailable'] ?? [])
            ->filter(fn ($slot) => is_string($slot) && preg_match('/^[1-7]-\d{1,2}$/', $slot))
            ->unique()->sort()->values()->all();

        return TeacherLimit::query()->updateOrCreate(['staff_id' => $staff->id], [
            'max_per_day' => $perDay,
            'max_per_week' => max($perDay, min(60, (int) ($data['max_per_week'] ?? TeacherLimit::DEFAULTS['max_per_week']))),
            'max_in_a_row' => max(1, min($perDay, (int) ($data['max_in_a_row'] ?? TeacherLimit::DEFAULTS['max_in_a_row']))),
            'unavailable' => $unavailable,
        ]);
    }

    /** @param  list<int>  $subjectIds */
    public function setCapabilities(Staff $staff, array $subjectIds): void
    {
        $ids = Subject::query()->whereIn('id', $subjectIds)->pluck('id');

        $staff->canTeach()->sync($ids->mapWithKeys(fn ($id) => [$id => ['school_id' => $staff->school_id]])->all());
    }

    /** @return array{max_per_day: int, max_per_week: int, max_in_a_row: int, unavailable: list<string>} */
    public function limitsFor(Staff $staff): array
    {
        $limit = $staff->relationLoaded('limit') ? $staff->limit : $staff->limit()->first();

        return $limit
            ? ['max_per_day' => $limit->max_per_day, 'max_per_week' => $limit->max_per_week, 'max_in_a_row' => $limit->max_in_a_row, 'unavailable' => $limit->unavailable ?? []]
            : TeacherLimit::DEFAULTS;
    }

    private function assertTeaches(Staff $staff): void
    {
        if (! $staff->is_teaching || ! in_array($staff->status, self::ON_ROLL, true)) {
            throw new DomainRefusal(__(':name is not a teacher on the roll.', ['name' => $staff->fullName()]));
        }
    }

    /** @return array{academic_session_id: ?int, school_class_id: int, section_id: ?int} */
    private function sectionKeys(SchoolClass $class, ?Section $section): array
    {
        return [
            'academic_session_id' => $this->context->sessionId(),
            'school_class_id' => $class->id,
            'section_id' => $section?->id,
        ];
    }

    // ---------------------------------------------------------- read models

    /**
     * One class's setup, as the setup screen and the generator read it: the
     * bell it runs on and what that fits, each timetable subject's load, and
     * every section's class teacher, home room and subject teachers.
     */
    public function classPlan(SchoolClass $class): array
    {
        $schedule = $this->scheduleFor($class);
        $subjects = $this->timetableSubjects($class);
        $sessionId = $this->context->sessionId();

        $classTeachers = ClassTeacher::query()->where('academic_session_id', $sessionId)
            ->where('school_class_id', $class->id)->with('staff')->get()->keyBy(fn ($r) => (int) $r->section_id);
        $subjectTeachers = SubjectTeacher::query()->where('academic_session_id', $sessionId)
            ->where('school_class_id', $class->id)->with('staff')->get()->groupBy(fn ($r) => (int) $r->section_id);

        $sections = $class->sections()->wherePivot('is_active', true)->get();
        $sectionRows = ($sections->isEmpty() ? collect([null]) : $sections)->map(function (?Section $section) use ($classTeachers, $subjectTeachers, $subjects) {
            $key = (int) $section?->id;
            $teachers = $subjectTeachers->get($key, collect())->keyBy('subject_id');
            $scheduled = $subjects->filter(fn ($s) => $s['periods'] > 0);

            return [
                'section' => $section,
                'key' => $key,
                'room_id' => $section?->pivot?->room_id,
                'class_teacher' => $classTeachers->get($key)?->staff,
                'teachers' => $subjects->mapWithKeys(fn ($s) => [$s['subject']->id => $teachers->get($s['subject']->id)?->staff])->all(),
                'missing' => $scheduled->filter(fn ($s) => $teachers->get($s['subject']->id) === null)->count(),
            ];
        })->values();

        return [
            'class' => $class,
            'schedule' => $schedule,
            'capacity' => $schedule?->weekPeriods() ?? 0,
            'subjects' => $subjects,
            'planned' => $subjects->sum('periods'),
            'sections' => $sectionRows,
        ];
    }

    /**
     * The subjects on a class that belong in its timetable, with their load.
     *
     * @return Collection<int, array{subject: Subject, periods: int, double: int, max_per_day: int, room_kind: ?string, prefer: string}>
     */
    public function timetableSubjects(SchoolClass $class): Collection
    {
        return $class->subjects()
            ->wherePivot('is_active', true)
            ->where('subjects.is_active', true)
            ->get()
            ->filter(fn (Subject $s) => $s->isShownIn('timetable'))
            ->map(fn (Subject $s) => [
                'subject' => $s,
                'periods' => (int) $s->pivot->periods_per_week,
                'double' => (int) $s->pivot->double_periods,
                'max_per_day' => (int) ($s->pivot->max_per_day ?: 1),
                'room_kind' => app(LookupCatalogue::class)->code($s->pivot->room_kind_id),
                'prefer' => $s->pivot->prefer ?: 'ANY',
            ])
            ->values();
    }

    /**
     * Every class at a glance: what its week holds against what is planned,
     * and what is still missing. What the setup screen's class list shows,
     * and the first half of the generator's readiness check.
     *
     * @return Collection<int, array{class: SchoolClass, schedule: ?string, capacity: int, planned: int, sections: int, missing_teachers: int, missing_class_teachers: int, status: string}>
     */
    public function overview(): Collection
    {
        return SchoolClass::query()->where('is_active', true)->ordered()->get()->map(function (SchoolClass $class) {
            $plan = $this->classPlan($class);
            $missing = $plan['sections']->sum('missing');
            $noClassTeacher = $plan['sections']->filter(fn ($s) => $s['class_teacher'] === null)->count();

            $status = match (true) {
                $plan['planned'] === 0 => 'empty',
                $plan['planned'] > $plan['capacity'] => 'over',
                $missing > 0 || $noClassTeacher > 0 => 'incomplete',
                default => 'ready',
            };

            return [
                'class' => $class,
                'schedule' => $plan['schedule']?->name,
                'capacity' => $plan['capacity'],
                'planned' => $plan['planned'],
                'sections' => $plan['sections']->count(),
                'missing_teachers' => $missing,
                'missing_class_teachers' => $noClassTeacher,
                'status' => $status,
            ];
        });
    }

    /**
     * Every teacher's week as assigned: periods against their ceiling, which
     * sections and subjects make it up, and the section they are class
     * teacher of.
     *
     * @return Collection<int, array{staff: Staff, periods: int, limits: array<string, mixed>, over: bool, assignments: list<array{label: string, subject: string, periods: int}>, class_teacher_of: ?string}>
     */
    public function teacherLoads(): Collection
    {
        $sessionId = $this->context->sessionId();

        $loads = DB::table('class_subject')->get(['school_class_id', 'subject_id', 'periods_per_week'])
            ->keyBy(fn ($r) => $r->school_class_id.'-'.$r->subject_id);

        $assigned = SubjectTeacher::query()->where('academic_session_id', $sessionId)
            ->with(['schoolClass', 'section', 'subject'])->get()->groupBy('staff_id');

        $classTeacherOf = ClassTeacher::query()->where('academic_session_id', $sessionId)
            ->with(['schoolClass', 'section'])->get()->keyBy('staff_id');

        return $this->teachingStaff()->map(function (Staff $staff) use ($loads, $assigned, $classTeacherOf) {
            $assignments = $assigned->get($staff->id, collect())
                ->filter(fn ($a) => $a->schoolClass && $a->subject)
                ->map(fn ($a) => [
                    'label' => $a->schoolClass->code.($a->section ? ' / '.$a->section->name : ''),
                    'subject' => $a->subject->label(),
                    'periods' => (int) ($loads->get($a->school_class_id.'-'.$a->subject_id)?->periods_per_week ?? 0),
                    'sequence' => $a->schoolClass->sequence,
                ])
                ->sortBy(fn ($a) => [$a['sequence'], $a['label'], $a['subject']])
                ->values();

            $limits = $this->limitsFor($staff);
            $periods = $assignments->sum('periods');
            $ct = $classTeacherOf->get($staff->id);

            return [
                'staff' => $staff,
                'periods' => $periods,
                'limits' => $limits,
                'over' => $periods > $limits['max_per_week'],
                'assignments' => $assignments->all(),
                'class_teacher_of' => $ct ? $ct->schoolClass?->code.($ct->section ? ' / '.$ct->section->name : '') : null,
            ];
        });
    }

    /** "8:10" from a bell time, for a form. */
    public static function hm(?string $time): string
    {
        return $time ? Carbon::parse($time)->format('H:i') : '';
    }
}
