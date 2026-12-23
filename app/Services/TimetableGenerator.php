<?php

namespace App\Services;

use App\Models\BellSchedule;
use App\Models\BellSlot;
use App\Models\ClassTeacher;
use App\Models\Room;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\TeacherLimit;
use App\Models\Timetable;
use App\Models\TimetableEntry;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Builds the routine (M04-12): every section's periods placed so that no
 * teacher, room or class is in two places at once.
 *
 * Rules that are never broken - a slot is simply not offered if it would
 * break one:
 *   - a class, a teacher and a room are in one place at a time. The check is
 *     on the clock, not on period numbers: the pre-primary wing runs a
 *     different bell, so its period 3 is not the main school's period 3, and
 *     a teacher shared between them must not be booked in both;
 *   - a teacher's own limits: never-free periods, periods a day, a week, and
 *     in a row;
 *   - a subject's weekly periods, its most-a-day, and a double sitting in two
 *     periods with no break between them;
 *   - a subject that needs a lab or the ground gets a free one of that kind.
 *
 * Rules it tries to keep, by scoring every free slot: the subject spread
 * across the week rather than bunched, Maths in the morning and Art after
 * lunch where asked, the class teacher in their section's first period, an
 * even day for each teacher, and as few idle gaps in a teacher's day as
 * possible.
 *
 * Order matters more than cleverness here: the scarce things go first. Every
 * period of the whole school is sorted hardest-first - doubles and the
 * periods that need a lab or the ground, then the teachers with the fullest
 * weeks - so a computer lab is not already full when Class IX asks for it.
 * When a period still will not fit, one already-placed period of whatever is
 * blocking it is moved out of the way if it can be; only then is it reported
 * as left over, with the reason.
 *
 * It runs in chunks so a screen can show progress and nothing times out.
 */
class TimetableGenerator
{
    /** Periods placed per step(), so one request stays short. */
    private const CHUNK = 220;

    private array $bells = [];

    private array $bellOf = [];

    private array $times = [];

    private array $rules = [];

    private array $homeRooms = [];

    private array $roomsByKind = [];

    private array $limits = [];

    private array $classTeachers = [];

    private bool $warm = false;

    public function __construct(
        private readonly TimetableSetupService $setup,
        private readonly SchoolContext $context,
    ) {}

    // ------------------------------------------------------------ readiness

    /**
     * Whether the school is ready for a timetable, and what is in the way.
     * Blockers stop a run; warnings do not.
     *
     * @return array{ready: bool, blockers: list<array{what: string, message: string}>, warnings: list<array{what: string, message: string}>, sections: int, periods: int}
     */
    public function readiness(): array
    {
        $blockers = [];
        $warnings = [];
        $periods = 0;
        $sections = 0;

        if (BellSchedule::query()->count() === 0) {
            return [
                'ready' => false,
                'blockers' => [['what' => __('Bell timings'), 'message' => __('Bell timing is not set, so the day has no periods yet.')]],
                'warnings' => [], 'sections' => 0, 'periods' => 0,
            ];
        }

        $roomCounts = Room::query()->where('is_active', true)->get()->countBy('kind');
        $kindDemand = [];

        $classes = SchoolClass::query()->where('is_active', true)->ordered()->get();
        $plans = $this->setup->classPlans($classes);

        foreach ($classes as $class) {
            $plan = $plans->get($class->id);

            if ($plan['planned'] === 0) {
                $warnings[] = ['what' => $class->name, 'message' => __('No periods are set for this class, so it gets no timetable.')];

                continue;
            }

            if ($plan['capacity'] === 0) {
                $blockers[] = ['what' => $class->name, 'message' => __('Its bell timing has no school days.')];

                continue;
            }

            if ($plan['planned'] > $plan['capacity']) {
                $blockers[] = ['what' => $class->name, 'message' => __('Needs :planned periods a week, but the week has only :capacity.', ['planned' => $plan['planned'], 'capacity' => $plan['capacity']])];
            } elseif ($plan['planned'] < $plan['capacity']) {
                $warnings[] = ['what' => $class->name, 'message' => trans_choice('{1}1 period a week stays free.|[2,*]:count periods a week stay free.', $plan['capacity'] - $plan['planned'], ['count' => $plan['capacity'] - $plan['planned']])];
            }

            foreach ($plan['sections'] as $sectionRow) {
                $sections++;
                $periods += $sectionRow['planned'];
                $label = $class->code.($sectionRow['section'] ? ' / '.$sectionRow['section']->name : '');

                // Only the section's own subjects: Biology is XI Science's,
                // not XI Arts'.
                foreach ($plan['subjects'] as $row) {
                    if ($row['periods'] === 0 || ! in_array($row['subject']->id, $sectionRow['subject_ids'], true)) {
                        continue;
                    }

                    if (($sectionRow['teachers'][$row['subject']->id] ?? null) === null) {
                        $blockers[] = ['what' => $label, 'message' => __('No teacher for :subject.', ['subject' => $row['subject']->name])];
                    }

                    if ($row['room_kind']) {
                        $kindDemand[$row['room_kind']] = ($kindDemand[$row['room_kind']] ?? 0) + $row['periods'];
                    }
                }

                if ($sectionRow['section'] && $sectionRow['room_id'] === null) {
                    $warnings[] = ['what' => $label, 'message' => __('No class room is set, so its periods show without a room.')];
                }
            }
        }

        $weekSlots = $this->setup->defaultSchedule()?->weekPeriods() ?? 0;

        foreach ($kindDemand as $kind => $demand) {
            $have = (int) ($roomCounts[$kind] ?? 0);
            $supply = $have * $weekSlots;
            $kindLabel = app(LookupCatalogue::class)->labelFor('room_kind', $kind) ?? $kind;

            if ($have === 0) {
                $blockers[] = ['what' => $kindLabel, 'message' => __('Some subjects need a :kind, but the school has none.', ['kind' => mb_strtolower($kindLabel)])];
            } elseif ($demand > $supply) {
                $blockers[] = ['what' => $kindLabel, 'message' => __(':demand periods a week need a :kind, but :have of them can take only :supply.', [
                    'demand' => $demand, 'kind' => mb_strtolower($kindLabel), 'have' => $have, 'supply' => $supply,
                ])];
            } elseif ($demand > $supply * 0.85) {
                $warnings[] = ['what' => $kindLabel, 'message' => __('Almost full: :demand periods a week for :supply places. Some may not fit.', ['demand' => $demand, 'supply' => $supply])];
            }
        }

        foreach ($this->setup->teacherLoads() as $load) {
            if ($load['over']) {
                $blockers[] = ['what' => $load['staff']->fullName(), 'message' => __('Has :n periods a week, but the limit is :max.', ['n' => $load['periods'], 'max' => $load['limits']['max_per_week']])];

                continue;
            }

            $free = max(0, min($weekSlots - count($load['limits']['unavailable'] ?? []), $load['limits']['max_per_week']));

            if ($load['periods'] > $free) {
                $blockers[] = ['what' => $load['staff']->fullName(), 'message' => __('Has :n periods a week, but is free for only :free.', ['n' => $load['periods'], 'free' => $free])];
            }
        }

        return ['ready' => $blockers === [], 'blockers' => $blockers, 'warnings' => $warnings, 'sections' => $sections, 'periods' => $periods];
    }

    // ----------------------------------------------------------- generation

    /**
     * A fresh draft. Only one draft is kept: running the generator again
     * replaces it, which is what "generate again" means to the office.
     */
    public function startDraft(?string $name = null): Timetable
    {
        return DB::transaction(function () use ($name) {
            Timetable::query()->where('academic_session_id', $this->context->sessionId())->draft()->delete();

            return Timetable::create([
                'name' => $name ?: __('Made on :date', ['date' => now()->format('d M Y, H:i')]),
                'status' => Timetable::DRAFT,
                'generated_at' => now(),
                'stats' => ['placed' => 0, 'unplaced' => [], 'cursor' => 0, 'total' => 0, 'seconds' => 0, 'moved' => 0],
            ]);
        });
    }

    /**
     * Place the next chunk of periods and say where the run has got to.
     * Call until `done` comes back true.
     *
     * @return array{done: bool, placed: int, unplaced: int, progress: float, left: int, doing: ?string}
     */
    public function step(Timetable $timetable): array
    {
        $startedAt = microtime(true);
        $stats = $timetable->stats ?? [];
        $cursor = (int) ($stats['cursor'] ?? 0);

        $this->warmCaches();
        $units = $this->units();
        $occupancy = $this->occupancy($timetable);

        // Same school, same data, same timetable - same routine every time.
        mt_srand($timetable->id * 7919 + $cursor);

        $placed = 0;
        $unplaced = $stats['unplaced'] ?? [];
        $moved = (int) ($stats['moved'] ?? 0);
        $end = min(count($units), $cursor + self::CHUNK);
        $doing = null;

        for ($i = $cursor; $i < $end; $i++) {
            $unit = $units[$i];
            $doing = $unit['label'];
            $slot = $this->bestSlot($unit, $occupancy);

            if ($slot === null && $this->makeRoom($unit, $occupancy, $moved)) {
                $slot = $this->bestSlot($unit, $occupancy);
            }

            if ($slot === null) {
                $unplaced[] = [
                    'section' => $unit['label'],
                    'subject' => $unit['subject']->name,
                    'subject_tag' => $unit['subject']->tag(),
                    'periods' => $unit['size'],
                    'reason' => $this->reasonText($this->whyNot($unit, $occupancy)),
                ];

                continue;
            }

            $this->write($timetable, $unit, $slot, $occupancy);
            $placed += $unit['size'];
        }

        $stats = [
            'placed' => (int) ($stats['placed'] ?? 0) + $placed,
            'unplaced' => $unplaced,
            'cursor' => $end,
            'total' => count($units),
            'moved' => $moved,
            'seconds' => round(($stats['seconds'] ?? 0) + microtime(true) - $startedAt, 1),
        ];
        $timetable->update(['stats' => $stats]);

        return [
            'done' => $end >= count($units),
            'placed' => $stats['placed'],
            'unplaced' => count($unplaced),
            'progress' => count($units) ? $end / count($units) : 1.0,
            'left' => count($units) - $end,
            'doing' => $doing,
        ];
    }

    /** Build the whole thing in one go - what a seeder and a test want. */
    public function generate(?string $name = null): Timetable
    {
        $timetable = $this->startDraft($name);

        do {
            $progress = $this->step($timetable);
        } while (! $progress['done']);

        return $timetable->fresh();
    }

    // --------------------------------------------------------------- units

    /**
     * Every period of the whole school as a thing to place, hardest first: a
     * double is one unit of two periods.
     *
     * @return list<array<string, mixed>>
     */
    private function units(): array
    {
        $units = [];

        $classes = SchoolClass::query()->where('is_active', true)->ordered()->get();
        $plans = $this->setup->classPlans($classes);

        foreach ($classes as $class) {
            $plan = $plans->get($class->id);

            foreach ($plan['sections'] as $sectionRow) {
                $key = $class->id.'-'.(int) $sectionRow['key'];
                $label = $class->code.($sectionRow['section'] ? ' / '.$sectionRow['section']->name : '');

                foreach ($plan['subjects'] as $row) {
                    // A section's week holds only its own subjects.
                    if ($row['periods'] === 0 || ! in_array($row['subject']->id, $sectionRow['subject_ids'], true)) {
                        continue;
                    }

                    $staff = $sectionRow['teachers'][$row['subject']->id] ?? null;
                    $base = [
                        'subject' => $row['subject'],
                        'staff_id' => $staff?->id,
                        'room_kind' => $row['room_kind'],
                        'max_per_day' => $row['max_per_day'],
                        'prefer' => $row['prefer'],
                        'weekly' => $row['periods'],
                        'class_id' => $class->id,
                        'section_id' => $sectionRow['section']?->id,
                        'key' => $key,
                        'label' => $label,
                    ];

                    for ($i = 0; $i < $row['double']; $i++) {
                        $units[] = $base + ['size' => 2];
                    }

                    for ($i = 0; $i < $row['periods'] - ($row['double'] * 2); $i++) {
                        $units[] = $base + ['size' => 1];
                    }
                }
            }
        }

        // The scarce things first: doubles, then anything needing a lab or the
        // ground, then the teachers whose weeks are fullest.
        usort($units, fn (array $a, array $b) => $this->weight($b) <=> $this->weight($a));

        return $units;
    }

    private function weight(array $unit): int
    {
        $limits = $this->limits[$unit['staff_id']] ?? [];
        $busyness = (int) (($limits['load'] ?? 0) / max(1, $limits['max_per_week'] ?? TeacherLimit::defaults()['max_per_week']) * 60);

        return ($unit['size'] === 2 ? 400 : 0)
            + ($unit['room_kind'] ? 200 : 0)
            + count($limits['unavailable'] ?? []) * 3
            + $busyness
            + $unit['weekly'];
    }

    // -------------------------------------------------------------- caches

    private function warmCaches(): void
    {
        if ($this->warm) {
            return;
        }

        $this->warm = true;

        $this->roomsByKind = Room::query()->where('is_active', true)->get()->groupBy('kind')
            ->map(fn ($rooms) => $rooms->pluck('id')->all())->all();

        foreach (DB::table('class_subject')->get() as $row) {
            $this->rules[$row->school_class_id][$row->subject_id] = [
                'max_per_day' => max(1, (int) $row->max_per_day),
                'room_kind' => app(LookupCatalogue::class)->code($row->room_kind_id),
                'prefer' => $row->prefer ?: 'ANY',
            ];
        }

        foreach (DB::table('school_class_section')->whereNotNull('room_id')->where('academic_session_id', $this->context->sessionId())->get() as $row) {
            $this->homeRooms[$row->school_class_id.'-'.$row->section_id] = (int) $row->room_id;
        }

        foreach ($this->setup->teacherLoads() as $load) {
            $this->limits[$load['staff']->id] = $load['limits'] + ['load' => $load['periods']];
        }

        $this->classTeachers = ClassTeacher::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->get()
            ->mapWithKeys(fn ($row) => [$row->school_class_id.'-'.(int) $row->section_id => (int) $row->staff_id])
            ->all();

        foreach (SchoolClass::query()->where('is_active', true)->get() as $class) {
            $this->bellFor($class);
        }
    }

    /**
     * A class's bell as the placer needs it: periods a day, which periods are
     * back to back (nothing between them), when the morning ends, and the
     * clock time of every period.
     */
    private function bellFor(SchoolClass $class): array
    {
        $key = $this->bellOf[$class->id] = 'b'.($class->bell_schedule_id ?? 0);

        if (isset($this->bells[$key])) {
            return $this->bells[$key];
        }

        $schedule = $this->setup->scheduleFor($class);
        $adjacent = [];
        $times = [];
        $previous = null;

        foreach ($schedule?->slots ?? [] as $slot) {
            if ($slot->kind !== BellSlot::PERIOD) {
                $previous = null;

                continue;
            }

            $times[$slot->period_no] = [
                $this->minutes($slot->starts_at),
                $this->minutes($slot->ends_at),
            ];

            if ($previous !== null && $previous === $slot->period_no - 1) {
                $adjacent[$previous] = true;
            }

            $previous = $slot->period_no;
        }

        $this->times[$key] = $times;
        $periods = $schedule?->periodCount() ?? 0;

        return $this->bells[$key] = [
            'days' => collect(range(1, 7))->mapWithKeys(fn ($d) => [$d => $schedule?->periodsOn($d) ?? 0])->all(),
            'adjacent' => $adjacent,
            'periods' => $periods,
            'morning' => (int) ceil($periods / 2),
        ];
    }

    /** Minutes past midnight, back as the time the database stores. */
    private function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function minutes(?string $time): int
    {
        return $time ? (int) Carbon::parse($time)->format('G') * 60 + (int) Carbon::parse($time)->format('i') : 0;
    }

    /** The clock window a unit would take, as [start, end] minutes. */
    private function window(array $unit, int $period): array
    {
        $times = $this->times[$this->bellOf[$unit['class_id']]] ?? [];
        $first = $times[$period] ?? [0, 0];
        $last = $times[$period + $unit['size'] - 1] ?? $first;

        return [$first[0], $last[1]];
    }

    // ---------------------------------------------------------- occupancy

    /** Who and what is busy in this draft, in memory for the run. */
    private function occupancy(Timetable $timetable): array
    {
        $occupancy = ['teacher' => [], 'room' => [], 'section' => [], 'subjectDay' => [], 'teacherDay' => [], 'teacherWeek' => [], 'entries' => []];

        foreach ($timetable->entries()->get() as $entry) {
            $unit = [
                'class_id' => $entry->school_class_id,
                'section_id' => $entry->section_id,
                'key' => $entry->school_class_id.'-'.(int) $entry->section_id,
                'subject' => null,
                'subject_id' => $entry->subject_id,
                'staff_id' => $entry->staff_id,
                'size' => 1,
            ];

            $this->occupy($occupancy, [
                'id' => $entry->id,
                'key' => $unit['key'],
                'class_id' => $entry->school_class_id,
                'section_id' => $entry->section_id,
                'subject_id' => $entry->subject_id,
                'staff_id' => $entry->staff_id,
                'room_id' => $entry->room_id,
                'weekday' => $entry->weekday,
                'period_no' => $entry->period_no,
                'is_double' => $entry->is_double,
                'is_locked' => $entry->is_locked,
                'window' => [$this->minutes($entry->starts_at), $this->minutes($entry->ends_at)],
            ]);
        }

        return $occupancy;
    }

    private function occupy(array &$occupancy, array $entry): void
    {
        $weekday = $entry['weekday'];

        $occupancy['entries'][$entry['id']] = $entry;
        $occupancy['section'][$entry['key']][$weekday][$entry['period_no']] = $entry['id'];
        $occupancy['subjectDay'][$entry['key']][$entry['subject_id']][$weekday] = ($occupancy['subjectDay'][$entry['key']][$entry['subject_id']][$weekday] ?? 0) + 1;

        if ($entry['staff_id']) {
            $occupancy['teacher'][$entry['staff_id']][$weekday][$entry['id']] = $entry['window'];
            $occupancy['teacherDay'][$entry['staff_id']][$weekday] = ($occupancy['teacherDay'][$entry['staff_id']][$weekday] ?? 0) + 1;
            $occupancy['teacherWeek'][$entry['staff_id']] = ($occupancy['teacherWeek'][$entry['staff_id']] ?? 0) + 1;
        }

        if ($entry['room_id']) {
            $occupancy['room'][$entry['room_id']][$weekday][$entry['id']] = $entry['window'];
        }
    }

    private function release(array &$occupancy, array $entry): void
    {
        $weekday = $entry['weekday'];

        unset(
            $occupancy['entries'][$entry['id']],
            $occupancy['section'][$entry['key']][$weekday][$entry['period_no']],
        );

        $occupancy['subjectDay'][$entry['key']][$entry['subject_id']][$weekday]--;

        if ($entry['staff_id']) {
            unset($occupancy['teacher'][$entry['staff_id']][$weekday][$entry['id']]);
            $occupancy['teacherDay'][$entry['staff_id']][$weekday]--;
            $occupancy['teacherWeek'][$entry['staff_id']]--;
        }

        if ($entry['room_id']) {
            unset($occupancy['room'][$entry['room_id']][$weekday][$entry['id']]);
        }
    }

    /** @param  array<int, array{0: int, 1: int}>  $windows */
    private function free(array $windows, array $window, ?int $ignore = null): bool
    {
        foreach ($windows as $entryId => $busy) {
            if ($entryId === $ignore) {
                continue;
            }

            if ($window[0] < $busy[1] && $busy[0] < $window[1]) {
                return false;
            }
        }

        return true;
    }

    // ----------------------------------------------------------- placement

    /** The best slot for one unit, or null when there is none. */
    private function bestSlot(array $unit, array $occupancy): ?array
    {
        $bell = $this->bells[$this->bellOf[$unit['class_id']]];
        $best = null;
        $bestScore = PHP_INT_MAX;

        foreach ($bell['days'] as $weekday => $count) {
            for ($period = 1; $period + $unit['size'] - 1 <= $count; $period++) {
                $room = $this->fits($unit, $weekday, $period, $bell, $occupancy);

                if ($room === false) {
                    continue;
                }

                $score = $this->score($unit, $weekday, $period, $bell, $occupancy);

                if ($score < $bestScore) {
                    $bestScore = $score;
                    $best = ['weekday' => $weekday, 'period' => $period, 'room_id' => $room];
                }
            }
        }

        return $best;
    }

    /**
     * Can this unit sit here? Gives back the room it would use (an id, or
     * null when it stays in its own classroom), or false when it cannot.
     *
     * @return int|null|false
     */
    private function fits(array $unit, int $weekday, int $period, array $bell, array $occupancy, ?int $ignore = null)
    {
        if ($unit['size'] === 2 && ! ($bell['adjacent'][$period] ?? false)) {
            return false;
        }

        foreach (range($period, $period + $unit['size'] - 1) as $p) {
            $taken = $occupancy['section'][$unit['key']][$weekday][$p] ?? null;

            if ($taken !== null && $taken !== $ignore) {
                return false;
            }
        }

        $onDay = $occupancy['subjectDay'][$unit['key']][$unit['subject']->id][$weekday] ?? 0;

        if ($onDay + $unit['size'] > $unit['max_per_day']) {
            return false;
        }

        $window = $this->window($unit, $period);

        if ($unit['staff_id'] && ! $this->teacherFits($unit, $weekday, $period, $window, $occupancy, $ignore)) {
            return false;
        }

        return $this->roomFor($unit, $weekday, $window, $occupancy, $ignore);
    }

    private function teacherFits(array $unit, int $weekday, int $period, array $window, array $occupancy, ?int $ignore = null): bool
    {
        $staffId = $unit['staff_id'];
        $limits = $this->limits[$staffId] ?? TeacherLimit::defaults();
        $busy = $occupancy['teacher'][$staffId][$weekday] ?? [];

        if (! $this->free($busy, $window, $ignore)) {
            return false;
        }

        foreach (range($period, $period + $unit['size'] - 1) as $p) {
            if (in_array("{$weekday}-{$p}", $limits['unavailable'] ?? [], true)) {
                return false;
            }
        }

        $already = $occupancy['teacherDay'][$staffId][$weekday] ?? 0;
        $week = $occupancy['teacherWeek'][$staffId] ?? 0;

        if ($ignore !== null && isset($occupancy['entries'][$ignore])) {
            $already--;
            $week--;
        }

        if ($already + $unit['size'] > $limits['max_per_day'] || $week + $unit['size'] > $limits['max_per_week']) {
            return false;
        }

        return $this->inARow($busy, $window, $unit['size'], $ignore) <= $limits['max_in_a_row'];
    }

    /** How many periods in a row the teacher would then teach. */
    private function inARow(array $busy, array $window, int $size, ?int $ignore): int
    {
        $windows = [];

        foreach ($busy as $entryId => $slot) {
            if ($entryId !== $ignore) {
                $windows[] = $slot;
            }
        }

        $windows[] = $window;
        usort($windows, fn ($a, $b) => $a[0] <=> $b[0]);

        $longest = 0;
        $run = 0;
        $previousEnd = null;
        $count = 0;

        foreach ($windows as $slot) {
            // Two periods with nothing between them count as one run; a break
            // of more than five minutes ends it.
            $periods = max(1, (int) round(($slot[1] - $slot[0]) / 30));
            $count = $periods;
            $run = ($previousEnd !== null && $slot[0] - $previousEnd <= 5) ? $run + $count : $count;
            $previousEnd = $slot[1];
            $longest = max($longest, $run);
        }

        return $longest;
    }

    /** @return int|null|false */
    private function roomFor(array $unit, int $weekday, array $window, array $occupancy, ?int $ignore = null)
    {
        if ($unit['room_kind'] === null) {
            $home = $this->homeRooms[$unit['key']] ?? null;

            if ($home === null) {
                return null;
            }

            return $this->free($occupancy['room'][$home][$weekday] ?? [], $window, $ignore) ? $home : false;
        }

        foreach ($this->roomsByKind[$unit['room_kind']] ?? [] as $roomId) {
            if ($this->free($occupancy['room'][$roomId][$weekday] ?? [], $window, $ignore)) {
                return $roomId;
            }
        }

        return false;
    }

    /** Lower is better. */
    private function score(array $unit, int $weekday, int $period, array $bell, array $occupancy): int
    {
        $score = mt_rand(0, 4) + $period;
        $staffId = $unit['staff_id'];

        // Spread across the week: a second period of a subject on one day is
        // a last resort.
        $score += 60 * ($occupancy['subjectDay'][$unit['key']][$unit['subject']->id][$weekday] ?? 0);

        // Two periods of a subject on one day should sit apart, unless they
        // were asked for as a double.
        if ($unit['size'] === 1) {
            foreach ([$period - 1, $period + 1] as $near) {
                $neighbour = $occupancy['section'][$unit['key']][$weekday][$near] ?? null;

                if ($neighbour !== null && ($occupancy['entries'][$neighbour]['subject_id'] ?? null) === $unit['subject']->id) {
                    $score += 20;
                }
            }
        }

        if ($unit['prefer'] === 'MORNING' && $period > $bell['morning']) {
            $score += 25;
        }

        if ($unit['prefer'] === 'AFTERNOON' && $period <= $bell['morning']) {
            $score += 25;
        }

        if ($staffId) {
            $score += 4 * ($occupancy['teacherDay'][$staffId][$weekday] ?? 0);
            $score += 8 * $this->gapsAdded($staffId, $weekday, $this->window($unit, $period), $occupancy);

            if ($period === 1 && ($this->classTeachers[$unit['key']] ?? null) === $staffId) {
                $score -= 25;
            }
        }

        return $score;
    }

    /** Idle time this would leave in the teacher's day, in periods. */
    private function gapsAdded(int $staffId, int $weekday, array $window, array $occupancy): int
    {
        $busy = $occupancy['teacher'][$staffId][$weekday] ?? [];

        if ($busy === []) {
            return 0;
        }

        $starts = array_column($busy, 0);
        $ends = array_column($busy, 1);
        $taught = array_sum(array_map(fn ($s, $e) => $e - $s, $starts, $ends));
        $before = (max($ends) - min($starts)) - $taught;
        $after = (max([...$ends, $window[1]]) - min([...$starts, $window[0]])) - ($taught + $window[1] - $window[0]);

        return (int) max(0, round(($after - $before) / 40));
    }

    /**
     * Nothing fits: move one already-placed period out of the way - the
     * teacher's, or the one holding the room - if its own section can take it
     * somewhere else. Never a locked period, never half a double.
     */
    private function makeRoom(array $unit, array &$occupancy, int &$moved): bool
    {
        $bell = $this->bells[$this->bellOf[$unit['class_id']]];

        foreach ($bell['days'] as $weekday => $count) {
            for ($period = 1; $period + $unit['size'] - 1 <= $count; $period++) {
                if (isset($occupancy['section'][$unit['key']][$weekday][$period])) {
                    continue;
                }

                $window = $this->window($unit, $period);

                foreach ($this->blockers($unit, $weekday, $window, $occupancy) as $entryId) {
                    $entry = $occupancy['entries'][$entryId] ?? null;

                    if ($entry === null || $entry['is_locked'] || $entry['is_double']) {
                        continue;
                    }

                    if ($this->moveElsewhere($entry, $occupancy) || $this->swapWithin($entry, $occupancy)) {
                        $moved++;

                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** The entries standing in the way of this unit at this time. */
    private function blockers(array $unit, int $weekday, array $window, array $occupancy): array
    {
        $ids = [];

        foreach ($occupancy['teacher'][$unit['staff_id']][$weekday] ?? [] as $entryId => $busy) {
            if ($window[0] < $busy[1] && $busy[0] < $window[1]) {
                $ids[] = $entryId;
            }
        }

        if ($unit['room_kind'] !== null) {
            foreach ($this->roomsByKind[$unit['room_kind']] ?? [] as $roomId) {
                foreach ($occupancy['room'][$roomId][$weekday] ?? [] as $entryId => $busy) {
                    if ($window[0] < $busy[1] && $busy[0] < $window[1]) {
                        $ids[] = $entryId;
                    }
                }
            }
        }

        return array_unique($ids);
    }

    /** Move one placed period to another slot of its own section. */
    private function moveElsewhere(array $entry, array &$occupancy): bool
    {
        $subject = Subject::find($entry['subject_id']);
        $class = SchoolClass::find($entry['class_id']);

        if ($subject === null || $class === null) {
            return false;
        }

        $bell = $this->bells[$this->bellOf[$entry['class_id']]];
        $unit = $this->unitOf($entry);

        $this->release($occupancy, $entry);

        foreach ($bell['days'] as $weekday => $count) {
            for ($period = 1; $period <= $count; $period++) {
                if ($weekday === $entry['weekday'] && $period === $entry['period_no']) {
                    continue;
                }

                $room = $this->fits($unit, $weekday, $period, $bell, $occupancy);

                if ($room === false) {
                    continue;
                }

                $this->place($entry, $weekday, $period, $room, $unit, $occupancy);

                return true;
            }
        }

        $this->occupy($occupancy, $entry);

        return false;
    }

    /**
     * The blocking period has nowhere free of its own: trade it with another
     * period of its own section, if both can live in the other's slot.
     */
    private function swapWithin(array $entry, array &$occupancy): bool
    {
        $mine = $this->unitOf($entry);

        if ($mine === null) {
            return false;
        }

        foreach ($occupancy['section'][$entry['key']] ?? [] as $weekday => $periods) {
            foreach ($periods as $period => $otherId) {
                $other = $occupancy['entries'][$otherId] ?? null;

                if ($other === null || $other['id'] === $entry['id'] || $other['is_locked'] || $other['is_double']) {
                    continue;
                }

                $theirs = $this->unitOf($other);

                if ($theirs === null) {
                    continue;
                }

                $this->release($occupancy, $entry);
                $this->release($occupancy, $other);

                $mineRoom = $this->fits($mine, $other['weekday'], $other['period_no'], $this->bells[$this->bellOf[$entry['class_id']]], $occupancy);
                $theirsRoom = $mineRoom === false
                    ? false
                    : $this->fits($theirs, $entry['weekday'], $entry['period_no'], $this->bells[$this->bellOf[$other['class_id']]], $occupancy);

                if ($mineRoom === false || $theirsRoom === false) {
                    $this->occupy($occupancy, $entry);
                    $this->occupy($occupancy, $other);

                    continue;
                }

                // Both rows move at once, and one is parked outside the week
                // while they cross: the unique key on a section's slot is
                // real, and two rows cannot share it even for a moment.
                $mineWindow = $this->window($mine, $other['period_no']);
                $theirsWindow = $this->window($theirs, $entry['period_no']);

                DB::transaction(function () use ($entry, $other, $mineRoom, $theirsRoom, $mineWindow, $theirsWindow) {
                    TimetableEntry::whereKey($other['id'])->update(['weekday' => 0, 'period_no' => 0, 'starts_at' => '00:00', 'ends_at' => '00:01']);
                    TimetableEntry::whereKey($entry['id'])->update([
                        'weekday' => $other['weekday'], 'period_no' => $other['period_no'], 'room_id' => $mineRoom,
                        'starts_at' => $this->clock($mineWindow[0]), 'ends_at' => $this->clock($mineWindow[1]),
                    ]);
                    TimetableEntry::whereKey($other['id'])->update([
                        'weekday' => $entry['weekday'], 'period_no' => $entry['period_no'], 'room_id' => $theirsRoom,
                        'starts_at' => $this->clock($theirsWindow[0]), 'ends_at' => $this->clock($theirsWindow[1]),
                    ]);
                });

                $this->place($entry, $other['weekday'], $other['period_no'], $mineRoom, $mine, $occupancy, false);
                $this->place($other, $entry['weekday'], $entry['period_no'], $theirsRoom, $theirs, $occupancy, false);

                return true;
            }
        }

        return false;
    }

    /** Move one entry to a slot and record it, in the draft and in memory. */
    private function place(array $entry, int $weekday, int $period, ?int $roomId, array $unit, array &$occupancy, bool $write = true): void
    {
        $window = $this->window($unit, $period);

        if ($write) {
            TimetableEntry::whereKey($entry['id'])->update([
                'weekday' => $weekday,
                'period_no' => $period,
                'room_id' => $roomId,
                'starts_at' => $this->clock($window[0]),
                'ends_at' => $this->clock($window[1]),
            ]);
        }

        $this->occupy($occupancy, array_merge($entry, [
            'weekday' => $weekday,
            'period_no' => $period,
            'room_id' => $roomId,
            'window' => $window,
        ]));
    }

    /** One placed period read back as something the placer understands. */
    private function unitOf(array $entry): ?array
    {
        $subject = Subject::find($entry['subject_id']);

        if ($subject === null) {
            return null;
        }

        $rules = $this->rules[$entry['class_id']][$entry['subject_id']] ?? ['max_per_day' => 1, 'room_kind' => null, 'prefer' => 'ANY'];

        return [
            'subject' => $subject,
            'staff_id' => $entry['staff_id'],
            'room_kind' => $rules['room_kind'],
            'max_per_day' => $rules['max_per_day'],
            'prefer' => $rules['prefer'],
            'weekly' => 0,
            'size' => 1,
            'class_id' => $entry['class_id'],
            'section_id' => $entry['section_id'],
            'key' => $entry['key'],
            'label' => '',
        ];
    }

    /** Why a period could not be placed, in the words the review screen shows. */
    private function reasonText(string $why): string
    {
        return match ($why) {
            'no-teacher' => __('No teacher is set for it in this class'),
            'teacher-busy' => __('Its teacher is busy in another class at every free time'),
            'teacher-full' => __('Its teacher has reached the limit for the week'),
            'no-room' => __('No free room of the right kind'),
            'no-pair' => __('No two free periods side by side for a double period'),
            'per-day' => __('Every free day already has the most periods of this subject allowed'),
            default => __('This class has no free period left'),
        };
    }

    /** Why a unit found nowhere to go - what the review screen shows. */
    private function whyNot(array $unit, array $occupancy): string
    {
        if (! $unit['staff_id']) {
            return 'no-teacher';
        }

        $bell = $this->bells[$this->bellOf[$unit['class_id']]];
        $limits = $this->limits[$unit['staff_id']] ?? [];
        $sectionFree = false;
        $pairFree = false;
        $roomBlocked = false;
        $teacherBlocked = false;
        $perDayBlocked = false;

        foreach ($bell['days'] as $weekday => $count) {
            for ($period = 1; $period + $unit['size'] - 1 <= $count; $period++) {
                $free = true;

                foreach (range($period, $period + $unit['size'] - 1) as $p) {
                    $free = $free && ! isset($occupancy['section'][$unit['key']][$weekday][$p]);
                }

                if (! $free) {
                    continue;
                }

                $sectionFree = true;

                if ($unit['size'] === 2 && ! ($bell['adjacent'][$period] ?? false)) {
                    continue;
                }

                $pairFree = true;

                if (($occupancy['subjectDay'][$unit['key']][$unit['subject']->id][$weekday] ?? 0) + $unit['size'] > $unit['max_per_day']) {
                    $perDayBlocked = true;

                    continue;
                }

                $window = $this->window($unit, $period);

                if (! $this->teacherFits($unit, $weekday, $period, $window, $occupancy)) {
                    $teacherBlocked = true;

                    continue;
                }

                if ($this->roomFor($unit, $weekday, $window, $occupancy) === false) {
                    $roomBlocked = true;
                }
            }
        }

        return match (true) {
            ! $sectionFree => 'no-slot',
            $unit['size'] === 2 && ! $pairFree => 'no-pair',
            $perDayBlocked && ! $roomBlocked && ! $teacherBlocked => 'per-day',
            $roomBlocked => 'no-room',
            $teacherBlocked => ($occupancy['teacherWeek'][$unit['staff_id']] ?? 0) >= ($limits['max_per_week'] ?? TeacherLimit::defaults()['max_per_week']) ? 'teacher-full' : 'teacher-busy',
            default => 'no-slot',
        };
    }

    private function write(Timetable $timetable, array $unit, array $slot, array &$occupancy): void
    {
        foreach (range(0, $unit['size'] - 1) as $offset) {
            $period = $slot['period'] + $offset;
            $window = $this->window(array_merge($unit, ['size' => 1]), $period);

            $entry = TimetableEntry::create([
                'timetable_id' => $timetable->id,
                'school_class_id' => $unit['class_id'],
                'section_id' => $unit['section_id'],
                'subject_id' => $unit['subject']->id,
                'staff_id' => $unit['staff_id'],
                'room_id' => $slot['room_id'],
                'weekday' => $slot['weekday'],
                'period_no' => $period,
                'starts_at' => $this->clock($window[0]),
                'ends_at' => $this->clock($window[1]),
                'is_double' => $unit['size'] === 2,
            ]);

            $this->occupy($occupancy, [
                'id' => $entry->id,
                'key' => $unit['key'],
                'class_id' => $unit['class_id'],
                'section_id' => $unit['section_id'],
                'subject_id' => $unit['subject']->id,
                'staff_id' => $unit['staff_id'],
                'room_id' => $slot['room_id'],
                'weekday' => $slot['weekday'],
                'period_no' => $period,
                'is_double' => $unit['size'] === 2,
                'is_locked' => false,
                'window' => $window,
            ]);
        }
    }

    /**
     * A check anyone can run on a finished timetable: nobody and no room in
     * two places at once, on the clock rather than by period number.
     *
     * @return array{teacher: int, room: int, section: int}
     */
    public function clashes(Timetable $timetable): array
    {
        $found = ['teacher' => 0, 'room' => 0, 'section' => 0];
        $seen = ['teacher' => [], 'room' => [], 'section' => []];

        foreach ($timetable->entries()->get() as $entry) {
            $window = [$this->minutes($entry->starts_at), $this->minutes($entry->ends_at)];

            $keys = [
                'teacher' => $entry->staff_id,
                'room' => $entry->room_id,
                'section' => $entry->school_class_id.'-'.(int) $entry->section_id,
            ];

            foreach ($keys as $what => $who) {
                if ($who === null) {
                    continue;
                }

                foreach ($seen[$what][$who][$entry->weekday] ?? [] as $busy) {
                    if ($window[0] < $busy[1] && $busy[0] < $window[1]) {
                        $found[$what]++;
                    }
                }

                $seen[$what][$who][$entry->weekday][] = $window;
            }
        }

        return $found;
    }
}
