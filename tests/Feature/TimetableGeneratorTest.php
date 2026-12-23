<?php

use App\Livewire\Timetable\Routine;
use App\Livewire\Timetable\RoutineGenerator;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Timetable;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\TimetableGenerator;
use App\Services\TimetableService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Database\Seeders\SchoolSeeder;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Building the routine: every period placed without anybody being in two
| places at once, the limits held, what could not be placed explained, and
| publishing from a date that leaves the old routine readable.
|
| The little school here runs two bells on purpose - the pre-primary day
| starts later and its period 3 overlaps the main school's period 3 - so a
| teacher shared between them proves the clash check works on the clock and
| not on period numbers.
*/

beforeEach(function () {
    $this->seed(SchoolSeeder::class);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->setup = app(TimetableSetupService::class);
    $this->generator = app(TimetableGenerator::class);
    $this->routines = app(TimetableService::class);
    $structure = app(AcademicStructureService::class);

    $this->main = $this->setup->saveSchedule([
        'name' => 'Main school',
        'days' => [1 => 4, 2 => 4, 3 => 4, 4 => 4, 5 => 4],
        'slots' => [
            ['kind' => 'PERIOD', 'starts_at' => '08:00', 'ends_at' => '08:40'],
            ['kind' => 'PERIOD', 'starts_at' => '08:40', 'ends_at' => '09:20'],
            ['kind' => 'BREAK', 'label' => 'Break', 'starts_at' => '09:20', 'ends_at' => '09:40'],
            ['kind' => 'PERIOD', 'starts_at' => '09:40', 'ends_at' => '10:20'],
            ['kind' => 'PERIOD', 'starts_at' => '10:20', 'ends_at' => '11:00'],
        ],
    ]);

    $this->class = SchoolClass::create(['code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->nursery = SchoolClass::create(['code' => 'NUR', 'name' => 'Nursery', 'sequence' => 10]);
    $this->a = Section::create(['name' => 'A']);
    $this->b = Section::create(['name' => 'B']);

    $structure->assignSection($this->class, $this->a);
    $structure->assignSection($this->class, $this->b);
    $structure->assignSection($this->nursery, $this->a);

    // The pre-primary day starts later: its period 3 (10:00-10:30) runs into
    // the main school's period 3 (09:40-10:20).
    $this->pre = $this->setup->saveSchedule([
        'name' => 'Pre-primary',
        'days' => [1 => 3, 2 => 3, 3 => 3, 4 => 3, 5 => 3],
        'classes' => [$this->nursery->id],
        'slots' => [
            ['kind' => 'PERIOD', 'starts_at' => '09:00', 'ends_at' => '09:30'],
            ['kind' => 'PERIOD', 'starts_at' => '09:30', 'ends_at' => '10:00'],
            ['kind' => 'PERIOD', 'starts_at' => '10:00', 'ends_at' => '10:30'],
        ],
    ]);

    $this->maths = $structure->saveSubject(['code' => 'MATH', 'name' => 'Mathematics', 'type' => 'THEORY']);
    $this->english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
    $this->science = $structure->saveSubject(['code' => 'SCI', 'name' => 'Science', 'type' => 'BOTH']);

    foreach ([$this->maths, $this->english, $this->science] as $subject) {
        $structure->assignSubject($this->class, $subject);
    }

    foreach ([$this->maths, $this->english] as $subject) {
        $structure->assignSubject($this->nursery, $subject);
    }

    // Class VI: 18 of its 20 periods, so the week has a little slack in it
    // the way a real one does. Science comes as a double in the lab.
    $this->setup->setLoad($this->class, $this->maths, ['periods_per_week' => 8, 'max_per_day' => 2]);
    $this->setup->setLoad($this->class, $this->english, ['periods_per_week' => 4, 'max_per_day' => 2]);
    $this->setup->setLoad($this->class, $this->science, ['periods_per_week' => 6, 'double_periods' => 1, 'room_kind' => 'SCIENCE_LAB']);
    // Nursery: 13 of its 15, on its own shorter bell.
    $this->setup->setLoad($this->nursery, $this->english, ['periods_per_week' => 7, 'max_per_day' => 2]);
    $this->setup->setLoad($this->nursery, $this->maths, ['periods_per_week' => 6, 'max_per_day' => 2]);

    $rooms = collect(['Room 1', 'Room 2', 'Room 3'])->map(fn ($name) => $this->setup->saveRoom(['name' => $name]));
    $this->setup->setHomeRoom($this->class, $this->a, $rooms[0]);
    $this->setup->setHomeRoom($this->class, $this->b, $rooms[1]);
    $this->setup->setHomeRoom($this->nursery, $this->a, $rooms[2]);
    $this->lab = $this->setup->saveRoom(['name' => 'Science lab', 'kind' => 'SCIENCE_LAB']);

    $teacher = fn (string $first) => Staff::factory()->create(['first_name' => $first, 'status' => 'ACTIVE', 'is_teaching' => true]);
    $this->anita = $teacher('Anita');     // Maths, VI A
    $this->farah = $teacher('Farah');     // Maths, VI B
    $this->bala = $teacher('Bala');       // English in both schools - the shared one
    $this->gita = $teacher('Gita');       // English, VI B
    $this->chitra = $teacher('Chitra');   // Science, both sections
    $this->deepa = $teacher('Deepa');     // Maths, Nursery

    $this->setup->setSubjectTeacher($this->class, $this->a, $this->maths, $this->anita);
    $this->setup->setSubjectTeacher($this->class, $this->b, $this->maths, $this->farah);
    $this->setup->setSubjectTeacher($this->class, $this->a, $this->english, $this->bala);
    $this->setup->setSubjectTeacher($this->class, $this->b, $this->english, $this->gita);

    foreach ([$this->a, $this->b] as $section) {
        $this->setup->setSubjectTeacher($this->class, $section, $this->science, $this->chitra);
    }

    $this->setup->setSubjectTeacher($this->nursery, $this->a, $this->english, $this->bala);
    $this->setup->setSubjectTeacher($this->nursery, $this->a, $this->maths, $this->deepa);
    $this->setup->setClassTeacher($this->class, $this->a, $this->anita);

    foreach ([$this->anita, $this->farah, $this->bala, $this->gita, $this->chitra, $this->deepa] as $person) {
        $this->setup->setLimits($person, ['max_per_day' => 6, 'max_per_week' => 30, 'max_in_a_row' => 4]);
    }

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

/** Every entry of a timetable as [weekday, period] keyed rows. */
function entriesOf(Timetable $timetable)
{
    return TimetableEntry::where('timetable_id', $timetable->id)->get();
}

it('says the school is ready and counts what has to be placed', function () {
    $readiness = $this->generator->readiness();

    expect($readiness['ready'])->toBeTrue()
        ->and($readiness['sections'])->toBe(3)
        // Class VI twice over, and the nursery's shorter week.
        ->and($readiness['periods'])->toBe(49)
        ->and($readiness['blockers'])->toBeEmpty();
});

it('will not run while a subject has nobody to teach it', function () {
    $this->setup->setSubjectTeacher($this->class, $this->b, $this->maths, null);

    $readiness = $this->generator->readiness();

    expect($readiness['ready'])->toBeFalse()
        ->and(collect($readiness['blockers'])->pluck('message')->implode(' '))->toContain('No teacher for Mathematics');
});

it('places every period with nobody and no room in two places at once', function () {
    $timetable = $this->generator->generate();

    expect($timetable->stats['placed'])->toBe(49)
        ->and($timetable->unplaced())->toBeEmpty()
        ->and($this->generator->clashes($timetable))->toBe(['teacher' => 0, 'room' => 0, 'section' => 0])
        ->and(entriesOf($timetable))->toHaveCount(49);

    // Each section's week is full and no period sits outside its bell.
    $bySection = entriesOf($timetable)->groupBy(fn ($e) => $e->school_class_id.'-'.$e->section_id);

    expect($bySection)->toHaveCount(3);

    foreach ($bySection as $key => $rows) {
        $isNursery = str_starts_with($key, $this->nursery->id.'-');
        expect($rows)->toHaveCount($isNursery ? 13 : 18)
            ->and($rows->max('period_no'))->toBeLessThanOrEqual($isNursery ? 3 : 4)
            ->and($rows->pluck('weekday')->unique()->every(fn ($d) => $d >= 1 && $d <= 5))->toBeTrue();
    }
});

it('keeps the teacher shared between two bells out of overlapping periods', function () {
    $timetable = $this->generator->generate();

    // Bala teaches Class VI (period 3 is 09:40-10:20) and Nursery (period 3
    // is 10:00-10:30). Both in one day would be the same half hour.
    $balas = entriesOf($timetable)->where('staff_id', $this->bala->id);

    foreach ($balas->groupBy('weekday') as $day) {
        $windows = $day->map(fn ($e) => $e->school_class_id === $this->nursery->id
            ? [['09:00', '09:30'], ['09:30', '10:00'], ['10:00', '10:30']][$e->period_no - 1]
            : [['08:00', '08:40'], ['08:40', '09:20'], ['09:40', '10:20'], ['10:20', '11:00']][$e->period_no - 1]);

        foreach ($windows as $i => $one) {
            foreach ($windows as $j => $two) {
                if ($i !== $j) {
                    expect($one[0] < $two[1] && $two[0] < $one[1])->toBeFalse();
                }
            }
        }
    }

    expect($balas)->toHaveCount(11);
});

it('sits a double in two periods in a row with no break between them', function () {
    $timetable = $this->generator->generate();
    $doubles = entriesOf($timetable)->where('is_double', true)->where('subject_id', $this->science->id);

    expect($doubles)->toHaveCount(4); // one double in each of the two sections

    foreach ($doubles->groupBy(fn ($e) => $e->section_id.'-'.$e->weekday) as $pair) {
        $periods = $pair->pluck('period_no')->sort()->values()->all();

        expect($periods)->toHaveCount(2)
            ->and($periods[1] - $periods[0])->toBe(1)
            // Periods 2 and 3 have the break between them.
            ->and($periods)->not->toBe([2, 3])
            ->and($pair->pluck('room_id')->unique()->all())->toBe([$this->lab->id]);
    }
});

it('never uses a period a teacher is not free for, and keeps their limits', function () {
    $this->setup->setLimits($this->anita, [
        'max_per_day' => 2, 'max_per_week' => 30, 'max_in_a_row' => 1,
        'unavailable' => ['1-1', '1-2', '1-3', '1-4'],
    ]);

    $timetable = $this->generator->generate();
    $hers = entriesOf($timetable)->where('staff_id', $this->anita->id);

    expect($hers->where('weekday', 1))->toBeEmpty();

    foreach ($hers->groupBy('weekday') as $day) {
        $periods = $day->pluck('period_no')->sort()->values()->all();

        expect(count($periods))->toBeLessThanOrEqual(2)
            // One in a row: her periods cannot run into each other. Periods 2
            // and 3 have the break between them, so that pair is fine.
            ->and($periods)->not->toBe([1, 2])
            ->and($periods)->not->toBe([3, 4]);
    }

    // Her Mondays are gone, so most of her week still fits and nothing else broke.
    expect($hers->count())->toBeGreaterThanOrEqual(7)
        ->and($this->generator->clashes($timetable))->toBe(['teacher' => 0, 'room' => 0, 'section' => 0]);
});

it('leaves a period out and says why when it cannot fit', function () {
    // Chitra can take only four periods a week; Science needs twelve.
    $this->setup->setLimits($this->chitra, ['max_per_day' => 2, 'max_per_week' => 4, 'max_in_a_row' => 2]);

    $timetable = $this->generator->generate();

    expect($timetable->unplaced())->not->toBeEmpty()
        ->and(collect($timetable->unplaced())->pluck('subject')->unique()->all())->toBe(['Science'])
        ->and(collect($timetable->unplaced())->pluck('reason')->implode(' '))->toContain('reached the limit for the week')
        ->and($this->generator->clashes($timetable))->toBe(['teacher' => 0, 'room' => 0, 'section' => 0]);
});

it('publishes from a date, archiving the routine it replaces', function () {
    $first = $this->generator->generate('April routine');
    $this->routines->publish($first, Carbon::parse('2026-04-01'), $this->user->id);

    $second = $this->generator->generate('July routine');
    $this->routines->publish($second, Carbon::parse('2026-07-01'), $this->user->id);

    expect($first->fresh()->status)->toBe(Timetable::ARCHIVED)
        ->and($second->fresh()->status)->toBe(Timetable::PUBLISHED)
        // The old one keeps every period it ran.
        ->and(entriesOf($first->fresh()))->toHaveCount(49)
        ->and($this->routines->current()->id)->toBe($second->id)
        ->and(fn () => $this->routines->discard($second->fresh()))->toThrow(RuntimeException::class, 'cannot be thrown away');
});

it('builds and publishes from the screen', function () {
    $screen = Livewire::actingAs($this->user)
        ->test(RoutineGenerator::class)
        ->assertSee('Ready')
        ->call('start')
        ->assertSet('running', true);

    $guard = 0;

    while ($screen->get('running') && $guard++ < 20) {
        $screen->call('tick');
    }

    $screen->assertSet('running', false)
        ->assertSee('49')
        ->set('effectiveFrom', '2026-06-01')
        ->call('publish')
        ->assertHasNoErrors();

    expect($this->routines->current()?->effective_from->toDateString())->toBe('2026-06-01');
});

it('reads the routine by class and by teacher', function () {
    $timetable = $this->generator->generate();
    $this->routines->publish($timetable, today(), $this->user->id);

    Livewire::actingAs($this->user)
        ->withQueryParams(['for' => $this->class->id.'-'.$this->a->id])
        ->test(Routine::class)
        ->assertSee('Class VI')
        ->assertSee('Mathematics')
        ->assertSee('Anita')
        ->call('setMode', 'teacher')
        ->assertSet('mode', 'teacher')
        ->assertSee('Anita');
});

it('throws a draft away without touching what is running', function () {
    $running = $this->generator->generate('Running');
    $this->routines->publish($running, today(), $this->user->id);
    $draft = $this->generator->generate('Another try');

    Livewire::actingAs($this->user)
        ->test(RoutineGenerator::class)
        ->call('discard')
        ->assertDispatched('toast');

    expect(Timetable::find($draft->id))->toBeNull()
        ->and($this->routines->current()->id)->toBe($running->id)
        ->and(entriesOf($running->fresh()))->toHaveCount(49);
});

it('links what is in use, what is waiting and the new one, and nothing when there is none', function () {
    // Nothing built yet: "No timetable in use yet", no link to a timetable.
    Livewire::actingAs($this->user)->test(RoutineGenerator::class)
        ->assertSee('No timetable in use yet')
        ->assertSee('Make the timetable')
        ->assertDontSeeHtml('?v=')
        ->assertDontSeeHtml(e(route('timetable.generate', ['left' => 1])));

    // One routine waiting to start, and a draft that could not fit Science:
    // Chitra takes four periods a week, and Science needs twelve.
    $this->setup->setLimits($this->chitra, ['max_per_day' => 2, 'max_per_week' => 4, 'max_in_a_row' => 2]);
    $waiting = $this->generator->generate('Next month');
    $this->routines->publish($waiting, today()->addDays(10), $this->user->id);
    $draft = $this->generator->generate('Another try');

    Livewire::actingAs($this->user)->test(RoutineGenerator::class)
        ->assertSeeHtml(e(route('timetable.routine', ['v' => $draft->id])))
        ->assertSeeHtml(e(route('timetable.generate', ['left' => 1])))
        ->assertSeeHtml(e(route('timetable.routine', ['v' => $waiting->id])))
        ->assertSee('Next timetable starts on '.today()->addDays(10)->format('d/m/Y'))
        ->assertSee('New timetable — not in use yet')
        ->assertSee('could not fit');

    // ":n could not fit" opens on what was left over.
    Livewire::actingAs($this->user)->withQueryParams(['left' => 1])->test(RoutineGenerator::class)
        ->assertSet('showUnplaced', true)
        ->assertSee('reached the limit for the week');
});

it('links the timetable in use, and a new one that fitted to the routine itself', function () {
    $running = $this->generator->generate('Running');
    $this->routines->publish($running, today(), $this->user->id);

    Livewire::actingAs($this->user)->test(RoutineGenerator::class)
        ->assertSee('In use now: the timetable from '.today()->format('d/m/Y'))
        ->assertSeeHtml(e(route('timetable.routine', ['v' => $running->id])));

    $draft = $this->generator->generate('Everything fits');

    Livewire::actingAs($this->user)->test(RoutineGenerator::class)
        ->assertSeeHtml(e(route('timetable.routine', ['v' => $draft->id])))
        ->assertDontSeeHtml(e(route('timetable.generate', ['left' => 1])));
});

it('opens only a routine version of the session picked in the top bar', function () {
    // Session rule (owner, 2026-12-06): a stale ?v= from another session
    // falls back to this session's routine.
    $timetable = $this->generator->generate();
    $this->routines->publish($timetable, today(), $this->user->id);

    $other = AcademicSession::create([
        'school_id' => app(SchoolContext::class)->schoolId(), 'name' => '2030-31', 'starts_on' => '2030-04-01', 'ends_on' => '2031-03-31',
    ]);
    $stale = Timetable::query()->create([
        'school_id' => app(SchoolContext::class)->schoolId(), 'academic_session_id' => $other->id,
        'name' => 'Old routine', 'status' => 'DRAFT',
    ]);

    Livewire::actingAs($this->user)
        ->withQueryParams(['v' => $stale->id])
        ->test(Routine::class)
        ->assertViewHas('timetable', fn ($t) => $t?->id === $timetable->id);
});
