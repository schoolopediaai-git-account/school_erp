<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\BellSchedule;
use App\Models\BellSlot;
use App\Models\ClassTeacher;
use App\Models\Room;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\TeacherLimit;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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

    /** Which section is taught which subject (docs/design/subject-sections-plan.md). */
    private function structure(): AcademicStructureService
    {
        return app(AcademicStructureService::class);
    }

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
            // One room is one section's home in a year; another year may differ.
            $taken = DB::table('school_class_section')
                ->where('academic_session_id', SchoolClass::sectionSessionId())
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

    /**
     * One class's periods and their options, copied onto another: Class VII
     * set up like Class VI in one step. Only the subjects both classes have
     * are copied; the rest of the target class is left as it is.
     *
     * @return int how many subjects were copied
     */
    public function copyLoads(SchoolClass $from, SchoolClass $to): int
    {
        if ($from->is($to)) {
            return 0;
        }

        $source = $this->timetableSubjects($from)->keyBy(fn ($row) => $row['subject']->id);
        $copied = 0;

        DB::transaction(function () use ($source, $to, &$copied) {
            foreach ($this->timetableSubjects($to) as $row) {
                $match = $source->get($row['subject']->id);

                if ($match === null) {
                    continue;
                }

                $this->setLoad($to, $row['subject'], [
                    'periods_per_week' => $match['periods'],
                    'double_periods' => $match['double'],
                    'max_per_day' => $match['max_per_day'],
                    'room_kind' => $match['room_kind'],
                    'prefer' => $match['prefer'],
                ]);
                $copied++;
            }
        });

        return $copied;
    }

    /**
     * "Fill periods for me": the class's week shared evenly between its
     * timetable subjects - each gets intdiv(week, subjects), and the first
     * subjects in their order one more each until the week is used up (never
     * more than 20, as setLoad allows). Only the periods change; each
     * subject's double periods, most in a day, room and time of day stay.
     * Periods already set are replaced - the screen asks first.
     *
     * @return int how many subjects were given at least one period
     */
    public function fillLoads(SchoolClass $class): int
    {
        // The same week classPlan() reports as 'capacity'.
        $capacity = $this->scheduleFor($class)?->weekPeriods() ?? 0;

        if ($capacity <= 0) {
            throw new DomainRefusal(__('Set the bell timing first. Then the periods can be shared out.'));
        }

        $subjects = $this->timetableSubjects($class);

        if ($subjects->isEmpty()) {
            throw new DomainRefusal(__(':class has no subjects for the timetable yet. Add them on the Subjects page first.', ['class' => $class->name]));
        }

        // A subject taught in only some sections (Biology in Science, not in
        // Arts) shares the week with that section's subjects only. The week is
        // split by the section with the most subjects, and the odd periods go
        // first to the subjects every section has - so no section runs over.
        $sectionIds = $class->sections()->wherePivot('is_active', true)->pluck('sections.id')->map(fn ($id) => (int) $id);
        $everywhere = fn (array $row) => $sectionIds->every(fn (int $id) => $this->structure()->teaches($class->id, $id, $row['subject']->id));
        $widest = $sectionIds->isEmpty()
            ? $subjects->count()
            : $sectionIds->map(fn (int $id) => $subjects->filter(fn ($row) => $this->structure()->teaches($class->id, $id, $row['subject']->id))->count())->max();
        $widest = max(1, (int) $widest);
        $ordered = $subjects->filter($everywhere)->concat($subjects->reject($everywhere))->values();

        $base = intdiv($capacity, $widest);
        $extra = $capacity % $widest;
        $filled = 0;

        DB::transaction(function () use ($class, $ordered, $base, $extra, &$filled) {
            foreach ($ordered as $i => $row) {
                $periods = min(20, $base + ($i < $extra ? 1 : 0));

                $this->setLoad($class, $row['subject'], [
                    'periods_per_week' => $periods,
                    'double_periods' => $row['double'],
                    'max_per_day' => $row['max_per_day'],
                    'room_kind' => $row['room_kind'],
                    'prefer' => $row['prefer'],
                ]);

                $filled += $periods > 0 ? 1 : 0;
            }
        });

        return $filled;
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
     * A section's class teacher this session, or nobody. One section has one
     * class teacher; one teacher may be class teacher of as many sections as
     * the school allows (School::classTeacherLimit - 1 unless changed on
     * Class teachers -> Settings). The screen asks before giving a teacher a
     * second section; this only counts.
     */
    public function setClassTeacher(SchoolClass $class, ?Section $section, ?Staff $staff): void
    {
        $keys = $this->sectionKeys($class, $section);

        if ($staff === null) {
            ClassTeacher::query()->where($keys)->delete();
            // A query delete fires no model event; the teacher's classes changed.
            app(TeachingScope::class)->forget();

            return;
        }

        $this->assertTeaches($staff);

        $elsewhere = $this->classTeacherElsewhere($staff, $class, $section);
        $limit = $this->context->school()?->classTeacherLimit() ?? School::DEFAULT_CLASS_TEACHER_LIMIT;

        if ($elsewhere->count() >= $limit) {
            throw new DomainRefusal($limit === 1
                ? __(':name is already class teacher of :section. To let one teacher look after more sections, change the limit under Settings on this page.', [
                    'name' => $staff->fullName(),
                    'section' => $elsewhere->implode(', '),
                ])
                : __(':name is already class teacher of :count sections (:sections), the most the school allows. Change the limit under Settings on this page.', [
                    'name' => $staff->fullName(),
                    'count' => $elsewhere->count(),
                    'sections' => $elsewhere->implode(', '),
                ]));
        }

        ClassTeacher::query()->updateOrCreate($keys, ['staff_id' => $staff->id]);
    }

    /**
     * The other sections a teacher is class teacher of this session, as
     * "VI / A" - every one but this section.
     *
     * @return Collection<int, string>
     */
    public function classTeacherElsewhere(Staff $staff, SchoolClass $class, ?Section $section): Collection
    {
        return ClassTeacher::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('staff_id', $staff->id)
            ->with(['schoolClass', 'section'])
            ->get()
            ->reject(fn (ClassTeacher $row) => (int) $row->school_class_id === (int) $class->id
                && (int) $row->section_id === (int) $section?->id)
            ->sortBy(fn (ClassTeacher $row) => [(int) $row->schoolClass?->sequence, (string) $row->section?->name])
            ->map(fn (ClassTeacher $row) => self::sectionLabel($row))
            ->values();
    }

    /** "VI / A", or "VI" for a class without sections. */
    public static function sectionLabel(ClassTeacher $row): string
    {
        return $row->schoolClass?->code.($row->section ? ' / '.$row->section->name : '');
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
            // A query delete fires no model event; the teacher's classes changed.
            app(TeachingScope::class)->forget();

            return;
        }

        $this->assertTeaches($staff);

        // A subject the section is not taught (Biology in XI Arts) has no
        // teacher there. Taking one off (above) is always allowed.
        if ($section !== null && ! $this->structure()->teaches($class->id, $section->id, $subject->id)) {
            throw new DomainRefusal(__(':subject is not taught in :class :section. Tick the section for it on the Subjects page first.', [
                'subject' => $subject->name, 'class' => $class->name, 'section' => $section->name,
            ]));
        }

        DB::transaction(function () use ($keys, $staff, $subject) {
            SubjectTeacher::query()->updateOrCreate($keys, ['staff_id' => $staff->id]);
            $staff->canTeach()->syncWithoutDetaching([$subject->id => ['school_id' => $staff->school_id]]);
        });
    }

    /** @param  array{max_per_day?: int|string, max_per_week?: int|string, max_in_a_row?: int|string, unavailable?: list<string>}  $data */
    public function setLimits(Staff $staff, array $data): TeacherLimit
    {
        $defaults = TeacherLimit::defaults();
        $perDay = max(1, min(12, (int) ($data['max_per_day'] ?? $defaults['max_per_day'])));

        $unavailable = collect($data['unavailable'] ?? [])
            ->filter(fn ($slot) => is_string($slot) && preg_match('/^[1-7]-\d{1,2}$/', $slot))
            ->unique()->sort()->values()->all();

        return TeacherLimit::query()->updateOrCreate(['staff_id' => $staff->id], [
            'max_per_day' => $perDay,
            'max_per_week' => max($perDay, min(60, (int) ($data['max_per_week'] ?? $defaults['max_per_week']))),
            'max_in_a_row' => max(1, min($perDay, (int) ($data['max_in_a_row'] ?? $defaults['max_in_a_row']))),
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
            : TeacherLimit::defaults();
    }

    /**
     * The school's limits for a teacher with none of their own (School
     * details), kept in the same bounds as one teacher's. $everyTeacher also
     * writes them over the limits teachers already have; the periods each is
     * never free for stay as they are.
     *
     * @param  array{max_per_day?: int|string, max_per_week?: int|string, max_in_a_row?: int|string}  $data
     * @return array{max_per_day: int, max_per_week: int, max_in_a_row: int}
     */
    public function setDefaultLimits(School $school, array $data, bool $everyTeacher = false): array
    {
        $perDay = max(1, min(12, (int) ($data['max_per_day'] ?? TeacherLimit::DEFAULTS['max_per_day'])));
        $limits = [
            'max_per_day' => $perDay,
            'max_per_week' => max($perDay, min(60, (int) ($data['max_per_week'] ?? TeacherLimit::DEFAULTS['max_per_week']))),
            'max_in_a_row' => max(1, min($perDay, (int) ($data['max_in_a_row'] ?? TeacherLimit::DEFAULTS['max_in_a_row']))),
        ];

        DB::transaction(function () use ($school, $limits, $everyTeacher) {
            $school->update([
                'teacher_max_per_day' => $limits['max_per_day'],
                'teacher_max_per_week' => $limits['max_per_week'],
                'teacher_max_in_a_row' => $limits['max_in_a_row'],
            ]);

            if ($everyTeacher) {
                TeacherLimit::query()->update($limits);
            }
        });

        $this->context->forget();

        return $limits;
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
        return $this->classPlans(collect([$class]))->first();
    }

    /**
     * classPlan() for many classes at once, keyed by class id, in a handful
     * of queries instead of five a class (speed, owner 2026-12-04: no page
     * over a second). The classes passed in are not touched: their relations
     * are read on copies.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @return Collection<int, array>
     */
    public function classPlans(Collection $classes): Collection
    {
        if ($classes->isEmpty()) {
            return collect();
        }

        $sessionId = $this->context->sessionId();
        $ids = $classes->pluck('id')->all();

        $copies = new EloquentCollection($classes->map(fn (SchoolClass $c) => (clone $c)->setRelations([]))->all());
        $copies->load([
            'bellSchedule.slots',
            'sections' => fn ($q) => $q->wherePivot('is_active', true),
            'subjects' => fn ($q) => $q->wherePivot('is_active', true)->where('subjects.is_active', true),
        ]);
        $copies = $copies->keyBy('id');

        $classTeachers = ClassTeacher::query()->where('academic_session_id', $sessionId)
            ->whereIn('school_class_id', $ids)->with('staff')->get()->groupBy('school_class_id');
        $subjectTeachers = SubjectTeacher::query()->where('academic_session_id', $sessionId)
            ->whereIn('school_class_id', $ids)->with('staff')->get()->groupBy('school_class_id');

        $default = null;
        $defaultRead = false;

        return $classes->mapWithKeys(function (SchoolClass $class) use ($copies, $classTeachers, $subjectTeachers, $sessionId, &$default, &$defaultRead) {
            $copy = $copies->get($class->id);
            $schedule = $copy->bellSchedule;
            if ($schedule === null) {
                if (! $defaultRead) {
                    $default = $this->defaultSchedule();
                    $defaultRead = true;
                }
                $schedule = $default;
            }

            $subjects = $this->subjectLoads($copy->subjects);
            $ownClassTeachers = $classTeachers->get($class->id, collect())->keyBy(fn ($r) => (int) $r->section_id);
            $ownSubjectTeachers = $subjectTeachers->get($class->id, collect())->groupBy(fn ($r) => (int) $r->section_id);
            $sections = $copy->sections;

            $sectionRows = ($sections->isEmpty() ? collect([null]) : $sections)->map(function (?Section $section) use ($class, $ownClassTeachers, $ownSubjectTeachers, $subjects, $sessionId) {
                $key = (int) $section?->id;
                $teachers = $ownSubjectTeachers->get($key, collect())->keyBy('subject_id');
                // Only the subjects this section is taught: Biology is in XI
                // Science's week, never XI Arts'. A teacher saved for a subject the
                // section no longer has is kept, just not read.
                $own = $section === null
                    ? $subjects
                    : $subjects->filter(fn ($s) => $this->structure()->teaches($class->id, $section->id, $s['subject']->id, $sessionId))->values();
                $scheduled = $own->filter(fn ($s) => $s['periods'] > 0);

                return [
                    'section' => $section,
                    'key' => $key,
                    'room_id' => $section?->pivot?->room_id,
                    'class_teacher' => $ownClassTeachers->get($key)?->staff,
                    'subject_ids' => $own->map(fn ($s) => $s['subject']->id)->all(),
                    'planned' => (int) $own->sum('periods'),
                    'teachers' => $own->mapWithKeys(fn ($s) => [$s['subject']->id => $teachers->get($s['subject']->id)?->staff])->all(),
                    'missing' => $scheduled->filter(fn ($s) => $teachers->get($s['subject']->id) === null)->count(),
                ];
            })->values();

            return [$class->id => [
                'class' => $class,
                'schedule' => $schedule,
                'capacity' => $schedule?->weekPeriods() ?? 0,
                'subjects' => $subjects,
                // The fullest section's week: with every subject in every section
                // that is all the class's periods, as before.
                'planned' => (int) $sectionRows->max('planned'),
                'sections' => $sectionRows,
            ]];
        });
    }

    /**
     * The subjects on a class that belong in its timetable, with their load.
     *
     * @return Collection<int, array{subject: Subject, periods: int, double: int, max_per_day: int, room_kind: ?string, prefer: string}>
     */
    public function timetableSubjects(SchoolClass $class): Collection
    {
        return $this->subjectLoads($class->subjects()
            ->wherePivot('is_active', true)
            ->where('subjects.is_active', true)
            ->get());
    }

    /** @param  iterable<Subject>  $subjects  active class subjects, with their pivot */
    private function subjectLoads(iterable $subjects): Collection
    {
        return collect($subjects)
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
        $classes = SchoolClass::query()->where('is_active', true)->ordered()->get();
        $plans = $this->classPlans($classes);

        return $classes->map(function (SchoolClass $class) use ($plans) {
            $plan = $plans->get($class->id);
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

        // A teacher kept for a subject the section is no longer taught gives
        // no periods there.
        $assigned = $this->structure()->onTaught(
            SubjectTeacher::query()->where('academic_session_id', $sessionId),
            'subject_teachers.school_class_id', 'subject_teachers.section_id', 'subject_teachers.subject_id',
            $sessionId,
        )->with(['schoolClass', 'section', 'subject'])->get()->groupBy('staff_id');

        // A teacher may look after more than one section (School::classTeacherLimit).
        $classTeacherOf = ClassTeacher::query()->where('academic_session_id', $sessionId)
            ->with(['schoolClass', 'section'])->get()
            ->sortBy(fn (ClassTeacher $row) => [(int) $row->schoolClass?->sequence, (string) $row->section?->name])
            ->groupBy('staff_id')
            ->map(fn (Collection $rows) => $rows->map(fn (ClassTeacher $row) => self::sectionLabel($row))->implode(', '));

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

            return [
                'staff' => $staff,
                'periods' => $periods,
                'limits' => $limits,
                'over' => $periods > $limits['max_per_week'],
                'assignments' => $assignments->all(),
                'class_teacher_of' => $classTeacherOf->get($staff->id),
            ];
        });
    }

    /** "8:10" from a bell time, for a form. */
    public static function hm(?string $time): string
    {
        return $time ? Carbon::parse($time)->format('H:i') : '';
    }
}
