<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\BellSlot;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Timetable as Routine;
use App\Models\TimetableEntry;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\Chatbot\ParentIntents;
use App\Services\Chatbot\Phrases;
use App\Services\TimetableService;
use App\Services\TimetableSetupService;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use App\Support\License\LicenseModules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Insidedigit\ErpLicence\License;

/**
 * The routine, asked in the chat: a teacher's own periods, a section's day,
 * what is on now or next, which teachers are free, and a parent's child's day.
 *
 * Always the published routine (TimetableService::current, or the upcoming
 * one for a day it already covers) - never a draft, the same rule as the app
 * (TimetableController). Any section is answered for a person with
 * Timetable: the Timetable page shows every section to them too.
 */
final class Timetable extends Topic
{
    /** The words that say "the routine". */
    private const ROUTINE = ['timetable', 'time table', 'routine', 'period', 'periods', 'lecture', 'lectures', 'schedule', 'class routine'];

    private const MINE = ['my', 'i', 'me', 'mine', 'myself'];

    private const DAYS = [
        'monday' => 1, 'mon' => 1, 'tuesday' => 2, 'tue' => 2, 'tues' => 2, 'wednesday' => 3, 'wed' => 3,
        'thursday' => 4, 'thu' => 4, 'thurs' => 4, 'friday' => 5, 'fri' => 5, 'saturday' => 6, 'sat' => 6, 'sunday' => 7, 'sun' => 7,
    ];

    private const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /** Words that name a day, a moment or a class - what turns "timetable" into a question about one. */
    private const WHEN_OR_CLASS = [
        'today', 'tomorrow', 'now', 'next', 'current', 'running', 'going', 'ongoing', 'day', 'week', 'class', 'section',
        ...self::WEEKDAYS,
        '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12',
        'ii', 'iii', 'iv', 'v', 'vi', 'vii', 'viii', 'ix', 'x', 'xi', 'xii', 'nursery', 'lkg', 'ukg', 'kg', 'prep',
    ];

    public function __construct(
        private readonly TimetableService $routines,
        private readonly TimetableSetupService $setup,
    ) {}

    public function questions(): array
    {
        $weekday = ['type' => 'string', 'description' => 'a weekday in English ("monday"), or "tomorrow"; leave out for today'];
        $when = ['type' => 'string', 'enum' => ['now', 'next'], 'description' => '"now" for the period going on, "next" for the one after; leave out for the whole day'];

        return [
            // Declared before timetable_section_day: "my periods today" holds
            // that question's words too, and the first of equals wins.
            'timetable_my_day' => [
                'label' => 'My periods today',
                'audience' => 'staff',
                'abilities' => ['timetable.view'],
                'words' => [self::MINE, self::ROUTINE],
                'examples' => ['My periods today', 'What is my timetable today', 'My timetable on Monday', 'What is my next period', 'Which lectures do I have today'],
                'description' => 'The asking teacher\'s own periods on a day (today unless a weekday is given), or only the period on now / next.',
                'properties' => ['weekday' => $weekday, 'when' => $when, 'date' => DataTopics::PROPERTIES['date']],
            ],
            'timetable_free_teachers' => [
                'label' => 'Which teachers are free now',
                'audience' => 'staff',
                'abilities' => ['timetable.teachers', 'timetable.setup'],
                'words' => [
                    ['free', 'vacant', 'available', 'idle', 'not busy', 'no class', 'khali'],
                    ['teacher', 'teachers', 'staff'],
                    ['now', 'period', 'periods', 'lecture', 'today', 'right now', 'current', ...self::WEEKDAYS],
                ],
                'examples' => ['Which teachers are free now', 'Free teachers in period 3', 'Teachers available in the 5th period today'],
                'description' => 'Teachers with no period at a time today: the period going on now, or a period number.',
                'properties' => ['period' => ['type' => 'integer', 'description' => 'the period number; leave out for the period going on now'], 'weekday' => $weekday],
            ],
            'timetable_section_day' => [
                'label' => 'Timetable of a class today',
                'audience' => 'staff',
                'abilities' => ['timetable.view'],
                'words' => [self::ROUTINE, self::WHEN_OR_CLASS],
                'examples' => ['Timetable of VI A today', 'Routine of class 7 B on Monday', 'Which period is going on now in VI A', 'What is the next period of 6 B'],
                'description' => 'One class-section\'s periods on a day - subject, teacher and time - or only the period on now / next.',
                'properties' => [
                    'class_id' => DataTopics::PROPERTIES['class_id'],
                    'section_id' => DataTopics::PROPERTIES['section_id'],
                    'weekday' => $weekday,
                    'when' => $when,
                    'date' => DataTopics::PROPERTIES['date'],
                ],
                'required' => ['class_id'],
            ],
            'timetable_child_day' => [
                'label' => 'My child\'s timetable today',
                'audience' => 'parent',
                'abilities' => [],
                'words' => [self::ROUTINE, ['my', 'student', 'son', 'daughter', 'child', 'children', 'kid', 'ward', 'today', 'tomorrow', 'now', 'next', ...self::WEEKDAYS]],
                'examples' => ['My child\'s timetable today', 'What periods does my son have tomorrow', 'My daughter\'s routine on Monday'],
                'description' => 'The parent\'s own child\'s periods on a day (today unless a weekday is given).',
                'properties' => ['child_name' => DataTopics::PROPERTIES['child_name'], 'weekday' => $weekday],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return match ($ask->question) {
            'timetable_my_day' => $this->myDay($ask),
            'timetable_free_teachers' => $this->freeTeachers($ask),
            'timetable_child_day' => $this->childDay($ask),
            default => $this->sectionDay($ask),
        };
    }

    // ------------------------------------------------------------ answers

    private function myDay(Ask $ask): ChatReply
    {
        $staff = $ask->user->staff;

        if (! $staff instanceof Staff) {
            return $this->answered($ask, 'Your login is not linked to a staff record, so you have no periods of your own.');
        }

        $day = $this->day($ask);
        $routine = $this->routineOn($day);

        if ($routine === null) {
            return $this->noRoutine($ask);
        }

        $entries = collect($this->routines->teacherGrid($routine, $staff)[$day->dayOfWeekIso] ?? [])->sortKeys()->values();
        $link = $this->link($ask->user, 'Open my week', 'timetable.routine', ['show' => 'teacher', 'for' => $staff->id, 'day' => $day->dayOfWeekIso], 'timetable.view');
        $when = $this->when($ask);

        if ($when !== null) {
            return $this->answered($ask, $this->nowOrNext($entries, $when, 'You', true), [$link]);
        }

        if ($entries->isEmpty()) {
            return $this->answered($ask, 'You have no periods on '.$this->dayName($day).'.', [$link]);
        }

        $lines = $entries->map(fn (TimetableEntry $e) => $this->line($e, withClass: true));

        return $this->answered($ask, 'Your periods on '.$this->dayName($day).' ('.$entries->count().'):'."\n".$lines->implode("\n"), [$link]);
    }

    private function sectionDay(Ask $ask): ChatReply
    {
        $picked = $this->section($ask);

        if ($picked instanceof ChatReply) {
            return $picked;
        }

        [$class, $section] = $picked;
        $day = $this->day($ask);
        $routine = $this->routineOn($day);

        if ($routine === null) {
            return $this->noRoutine($ask);
        }

        $label = $class->code.($section ? ' / '.$section->name : '');
        $link = $this->link($ask->user, 'Open the timetable', 'timetable.routine', ['show' => 'class', 'for' => $class->id.'-'.(int) $section?->id, 'day' => $day->dayOfWeekIso], 'timetable.view');
        $grid = $this->routines->sectionGrid($routine, $class, $section)[$day->dayOfWeekIso] ?? [];
        $when = $this->when($ask);

        if ($when !== null) {
            return $this->answered($ask, $this->nowOrNext(collect($grid)->sortKeys()->values(), $when, $label, false), [$link]);
        }

        return $this->answered($ask, $this->dayText($label, $class, $grid, $day), [$link]);
    }

    private function childDay(Ask $ask): ChatReply
    {
        if (LicenseModules::isOff('timetable.view', app(License::class)->current()->disabledModules())) {
            return $this->denied($ask, ParentIntents::say('module_off', Phrases::ENGLISH));
        }

        $children = $this->children($ask);

        if ($children->isEmpty()) {
            return $this->answered($ask, ParentIntents::say('no_children', Phrases::ENGLISH));
        }

        $day = $this->day($ask);
        $routine = $this->routineOn($day);

        if ($routine === null) {
            return $this->answered($ask, 'The school has not published a timetable yet.');
        }

        $blocks = $children->map(function (Student $child) use ($routine, $day) {
            $enrollment = $child->currentEnrollment;

            if ($enrollment === null || $enrollment->schoolClass === null) {
                return $child->first_name.' has no class this session.';
            }

            $grid = $this->routines->sectionGrid($routine, $enrollment->schoolClass, $enrollment->section)[$day->dayOfWeekIso] ?? [];

            return $this->dayText($child->first_name.' ('.$enrollment->schoolClass->code.($enrollment->section ? ' / '.$enrollment->section->name : '').')', $enrollment->schoolClass, $grid, $day);
        });

        return $this->answered($ask, $blocks->implode("\n\n"));
    }

    private function freeTeachers(Ask $ask): ChatReply
    {
        $day = $this->day($ask);
        $routine = $this->routineOn($day);

        if ($routine === null) {
            return $this->noRoutine($ask);
        }

        $period = $ask->int('period') ?? $this->periodNumber($ask);
        $bell = $this->setup->defaultSchedule();
        $entries = $routine->entries()->where('weekday', $day->dayOfWeekIso)->whereNotNull('staff_id')->get(['staff_id', 'period_no', 'starts_at', 'ends_at']);

        if ($period !== null) {
            $slot = $bell?->slots->first(fn (BellSlot $s) => $s->isPeriod() && $s->period_no === $period);
            // The period's own times on the main bell, so a teacher busy in
            // the pre-primary wing at that hour is not called free; without
            // a bell, the period number alone.
            $busy = $slot
                ? $entries->filter(fn ($e) => $this->hhmm($e->starts_at) < $this->hhmm($slot->ends_at) && $this->hhmm($e->ends_at) > $this->hhmm($slot->starts_at))
                : $entries->where('period_no', $period);
            $at = 'in period '.$period.' on '.$this->dayName($day).($slot ? ' ('.$slot->startLabel().' – '.$slot->endLabel().')' : '');
        } else {
            $now = $this->hhmm(Carbon::now()->format('H:i:s'));
            $busy = $entries->filter(fn ($e) => $this->hhmm($e->starts_at) <= $now && $this->hhmm($e->ends_at) > $now);
            // Between periods - a break, before or after school - nobody is
            // "free in a period"; the bell says so, or else the routine itself.
            $inPeriod = $bell
                ? $bell->dayPlan($day->dayOfWeekIso)->contains(fn (BellSlot $s) => $s->isPeriod() && $this->hhmm($s->starts_at) <= $now && $this->hhmm($s->ends_at) > $now)
                : $busy->isNotEmpty();

            if (! $inPeriod || ! $day->isToday()) {
                return $this->answered($ask, 'No period is going on right now ('.Carbon::now()->format('g:i a').'). Ask for a period by its number, for example "free teachers in period 3".');
            }

            $at = 'right now ('.Carbon::now()->format('g:i a').')';
        }

        $busyIds = $busy->pluck('staff_id')->map(fn ($id) => (int) $id)->unique()->all();
        $free = $this->setup->teachingStaff()->reject(fn (Staff $s) => in_array($s->id, $busyIds, true));
        $link = $this->link($ask->user, 'Open teacher loads', 'timetable.teachers', [], 'timetable.teachers');

        if ($free->isEmpty()) {
            return $this->answered($ask, 'No teacher is free '.$at.'.', [$link]);
        }

        return $this->answered($ask, $free->count().' teacher'.($free->count() === 1 ? ' is' : 's are').' free '.$at.': '.$this->names($free->map(fn (Staff $s) => $s->fullName())).'.', [$link]);
    }

    // ------------------------------------------------------------ reading

    /** The routine running on a day: the current one, or the upcoming one once it starts. */
    private function routineOn(CarbonImmutable $day): ?Routine
    {
        $upcoming = $this->routines->upcoming();

        if ($upcoming !== null && $upcoming->effective_from !== null && $day->greaterThanOrEqualTo(CarbonImmutable::parse($upcoming->effective_from)->startOfDay())) {
            return $upcoming;
        }

        return $this->routines->current();
    }

    /** @param  array<int, TimetableEntry>  $grid  period => entry */
    private function dayText(string $label, SchoolClass $class, array $grid, CarbonImmutable $day): string
    {
        $periods = $this->setup->scheduleFor($class)?->periodsOn($day->dayOfWeekIso) ?? 0;

        if ($grid === [] && $periods === 0) {
            return $label.' has no periods on '.$this->dayName($day).'.';
        }

        ksort($grid);
        $last = max($periods, $grid === [] ? 0 : (int) array_key_last($grid));
        $lines = [];

        for ($n = 1; $n <= $last; $n++) {
            $lines[] = isset($grid[$n]) ? $this->line($grid[$n], withClass: false) : $n.'. Free period';
        }

        return $label.' on '.$this->dayName($day).':'."\n".implode("\n", $lines);
    }

    /** @param  Collection<int, TimetableEntry>  $entries  one day's, in period order */
    private function nowOrNext(Collection $entries, string $when, string $who, bool $mine): string
    {
        $now = $this->hhmm(Carbon::now()->format('H:i:s'));
        $clock = Carbon::now()->format('g:i a');
        $current = $entries->first(fn (TimetableEntry $e) => $this->hhmm($e->starts_at) <= $now && $this->hhmm($e->ends_at) > $now);
        $next = $entries->first(fn (TimetableEntry $e) => $this->hhmm($e->starts_at) > $now);
        $has = $mine ? 'You have' : $who.' has';

        $nowText = $current
            ? 'Now ('.$clock.'): '.$this->line($current, withClass: $mine)
            : ($mine ? 'You have no period right now ('.$clock.').' : 'No period is going on in '.$who.' right now ('.$clock.').');
        $nextText = $next ? 'Next: '.$this->line($next, withClass: $mine) : $has.' no more periods today.';

        return $when === 'next' ? $nextText : $nowText."\n".$nextText;
    }

    /** "3. 9:20 am – 10:00 am Mathematics, Asha Rao (Room 4)" - with the section on a teacher's own list. */
    private function line(TimetableEntry $e, bool $withClass): string
    {
        $what = (string) ($e->subject?->name ?? 'Period');
        $who = $withClass ? $e->sectionLabel() : ($e->staff?->fullName() ?: 'no teacher');
        $room = $e->room?->name ? ' ('.$e->room->name.')' : '';

        return $e->period_no.'. '.Carbon::parse($e->starts_at)->format('g:i a').' – '.Carbon::parse($e->ends_at)->format('g:i a').' '.$what.', '.$who.$room;
    }

    private function noRoutine(Ask $ask): ChatReply
    {
        return $this->answered($ask, 'No timetable has been published yet.', [
            $this->link($ask->user, 'Open the timetable', 'timetable.routine', [], 'timetable.view'),
        ]);
    }

    // ------------------------------------------------------------ what was asked

    /**
     * The class and section asked about. A class with sections and none named
     * asks which; no class at all offers the person's own sections.
     *
     * @return array{0: SchoolClass, 1: ?Section}|ChatReply
     */
    private function section(Ask $ask): array|ChatReply
    {
        $keep = array_filter(['weekday' => $this->weekdayWord($ask), 'when' => $this->when($ask)]);
        $classId = $ask->classId();
        $class = $classId !== null ? SchoolClass::query()->find($classId) : null;

        if ($class === null) {
            $own = app(TeachingScope::class)->classTeacherSections($ask->user)
                ->map(fn (array $s) => [SchoolClass::query()->find($s['class']), $s['section'] ? Section::query()->find($s['section']) : null])
                ->filter(fn (array $pair) => $pair[0] !== null)
                ->map(fn (array $pair) => [
                    'key' => $ask->key().'?'.http_build_query(['class_id' => $pair[0]->id, 'section_id' => $pair[1]?->id] + $keep),
                    'label' => $pair[0]->code.($pair[1] ? ' / '.$pair[1]->name : ''),
                ])
                ->values()->all();

            return $this->clarify($ask, 'Which class and section? For example: "timetable of VI A today".', $own);
        }

        $sections = $class->sections()->wherePivot('is_active', true)->get();
        $sectionId = $ask->sectionId();

        if ($sectionId !== null) {
            $section = $sections->firstWhere('id', $sectionId);

            if ($section === null) {
                return $this->clarify($ask, 'Class '.$class->code.' has no such section.');
            }

            return [$class, $section];
        }

        if ($sections->isEmpty()) {
            return [$class, null];
        }

        if ($sections->count() === 1) {
            return [$class, $sections->first()];
        }

        return $this->clarify($ask, 'Which section of '.$class->code.'?', $sections->map(fn (Section $s) => [
            'key' => $ask->key().'?'.http_build_query(['class_id' => $class->id, 'section_id' => $s->id] + $keep),
            'label' => $class->code.' / '.$s->name,
        ])->values()->all());
    }

    /** The day asked about: a weekday named (this one or the next), tomorrow, a date, else today. */
    private function day(Ask $ask): CarbonImmutable
    {
        $today = CarbonImmutable::today();
        $word = $this->weekdayWord($ask);

        if ($word === 'tomorrow') {
            return $today->addDay();
        }

        if ($word !== null && isset(self::DAYS[$word])) {
            return $today->addDays((self::DAYS[$word] - $today->dayOfWeekIso + 7) % 7);
        }

        return $ask->date() ?? $today;
    }

    private function weekdayWord(Ask $ask): ?string
    {
        $given = $ask->string('weekday');

        if ($given !== null) {
            $given = mb_strtolower($given);

            return $given === 'tomorrow' || isset(self::DAYS[$given]) ? $given : null;
        }

        foreach ($this->tokens($ask) as $token) {
            if ($token === 'tomorrow') {
                return 'tomorrow';
            }

            if (isset(self::DAYS[$token]) && mb_strlen($token) > 3) {
                return $token;
            }
        }

        return null;
    }

    /** "now", "next" or null for the whole day. */
    private function when(Ask $ask): ?string
    {
        $given = $ask->string('when');

        if ($given === 'now' || $given === 'next') {
            return $given;
        }

        $tokens = $this->tokens($ask);

        return match (true) {
            in_array('next', $tokens, true) => 'next',
            array_intersect(['now', 'current', 'currently', 'ongoing', 'running', 'going'], $tokens) !== [] => 'now',
            default => null,
        };
    }

    /** "period 3", "3rd period" - the number typed beside the word. */
    private function periodNumber(Ask $ask): ?int
    {
        $tokens = $this->tokens($ask);
        $isPeriod = fn (?string $t) => in_array($t, ['period', 'periods', 'lecture', 'lectures'], true);

        foreach ($tokens as $i => $token) {
            if (preg_match('/^(\d{1,2})(?:st|nd|rd|th)?$/', $token, $m) === 1
                && ($isPeriod($tokens[$i - 1] ?? null) || $isPeriod($tokens[$i + 1] ?? null))) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /**
     * The question's words in order: as typed, or - for a learned way of
     * asking or a picked choice, which carry no text - its canonical words.
     *
     * @return list<string>
     */
    private function tokens(Ask $ask): array
    {
        if (trim($ask->text) === '') {
            return array_values(array_map(fn (string $w) => mb_strtolower($w), $ask->words));
        }

        return array_values(array_filter(preg_split('/[^a-z0-9]+/u', mb_strtolower($ask->text)) ?: []));
    }

    private function dayName(CarbonImmutable $day): string
    {
        $today = CarbonImmutable::today();

        return match (true) {
            $day->isSameDay($today) => 'today ('.$day->format('l').')',
            $day->isSameDay($today->addDay()) => 'tomorrow ('.$day->format('l').')',
            default => $day->format('l, d/m/Y'),
        };
    }

    /** "08:40:00" or "8:40" as "08:40", for comparing times as text. */
    private function hhmm(mixed $time): string
    {
        return Carbon::parse((string) $time)->format('H:i');
    }
}
