<?php

use App\Livewire\Timetable\BellTimings;
use App\Livewire\Timetable\RoomList;
use App\Livewire\Timetable\TeacherLoads;
use App\Livewire\Timetable\TimetableSetup;
use App\Models\BellSchedule;
use App\Models\BellSlot;
use App\Models\Role;
use App\Models\Room;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Database\Seeders\AcademicStructureSeeder;
use Database\Seeders\SchoolSeeder;
use Database\Seeders\StaffSeeder;
use Database\Seeders\TimetableSeeder;
use Livewire\Livewire;

/*
| What a timetable is built from: the bell, rooms, each subject's weekly load
| in a class, the class and subject teachers, and each teacher's limits - and
| the demo school the seeder sets up with them.
*/

beforeEach(function () {
    $this->seed(SchoolSeeder::class);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->setup = app(TimetableSetupService::class);
    $this->structure = app(AcademicStructureService::class);

    $this->class = SchoolClass::create(['code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->sectionA = Section::create(['name' => 'A']);
    $this->sectionB = Section::create(['name' => 'B']);
    $this->structure->assignSection($this->class, $this->sectionA);
    $this->structure->assignSection($this->class, $this->sectionB);

    $this->maths = $this->structure->saveSubject(['code' => 'MATH', 'name' => 'Mathematics', 'type' => 'THEORY']);
    $this->structure->assignSubject($this->class, $this->maths);

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

function mainBell(array $days = [1 => 8, 2 => 8, 3 => 8, 4 => 8, 5 => 8, 6 => 5, 7 => 0]): array
{
    $slots = [['kind' => 'ASSEMBLY', 'starts_at' => '07:50', 'ends_at' => '08:10']];
    $start = 8 * 60 + 10;

    foreach (range(1, 8) as $n) {
        if ($n === 5) {
            $slots[] = ['kind' => 'BREAK', 'label' => 'Lunch', 'starts_at' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60), 'ends_at' => sprintf('%02d:%02d', intdiv($start + 30, 60), ($start + 30) % 60)];
            $start += 30;
        }

        $slots[] = ['kind' => 'PERIOD', 'starts_at' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60), 'ends_at' => sprintf('%02d:%02d', intdiv($start + 40, 60), ($start + 40) % 60)];
        $start += 40;
    }

    return ['name' => 'Main school', 'days' => $days, 'slots' => $slots];
}

function teacher(array $attributes = []): Staff
{
    return Staff::factory()->create($attributes + ['status' => 'ACTIVE', 'is_teaching' => true]);
}

// ------------------------------------------------------------------- bell

it('numbers the periods of a bell and runs a short Saturday on it', function () {
    $bell = $this->setup->saveSchedule(mainBell());

    expect($bell->is_default)->toBeTrue()
        ->and($bell->periodCount())->toBe(8)
        ->and($bell->slots->where('kind', 'PERIOD')->pluck('period_no')->all())->toBe([1, 2, 3, 4, 5, 6, 7, 8])
        ->and($bell->weekPeriods())->toBe(45)
        ->and($bell->workingDays())->toBe([1, 2, 3, 4, 5, 6])
        // Saturday stops after period 5 - the afternoon and nothing after it.
        ->and($bell->dayPlan(6)->last()->period_no)->toBe(5)
        ->and($bell->daySpan(1))->toBe('7:50 am – 2:00 pm')
        ->and($bell->dayPlan(7))->toBeEmpty();
});

it('sorts the rows by time and refuses a bell that does not add up', function (array $slots, string $message) {
    expect(fn () => $this->setup->saveSchedule(['name' => 'Bad', 'days' => [1 => 2], 'slots' => $slots]))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'overlap' => [[['kind' => 'PERIOD', 'starts_at' => '08:00', 'ends_at' => '08:40'], ['kind' => 'PERIOD', 'starts_at' => '08:30', 'ends_at' => '09:10']], 'before the row above it ends'],
    'backwards' => [[['kind' => 'PERIOD', 'starts_at' => '09:00', 'ends_at' => '08:40']], 'cannot end before it starts'],
    'no period' => [[['kind' => 'BREAK', 'starts_at' => '10:00', 'ends_at' => '10:20']], 'at least one teaching period'],
    'no time' => [[['kind' => 'PERIOD', 'starts_at' => '', 'ends_at' => '08:40']], 'start and an end'],
]);

it('puts classes on a second timing and back on the default when it goes', function () {
    $main = $this->setup->saveSchedule(mainBell());
    $pre = $this->setup->saveSchedule(['name' => 'Pre-primary', 'days' => [1 => 2, 2 => 2], 'classes' => [$this->class->id], 'slots' => [
        ['kind' => 'PERIOD', 'starts_at' => '08:45', 'ends_at' => '09:15'],
        ['kind' => 'PERIOD', 'starts_at' => '09:15', 'ends_at' => '09:45'],
    ]]);

    expect($pre->is_default)->toBeFalse()
        ->and($this->setup->scheduleFor($this->class->fresh())->id)->toBe($pre->id)
        ->and(fn () => $this->setup->deleteSchedule($main))->toThrow(RuntimeException::class, 'school default');

    $this->setup->deleteSchedule($pre);

    expect($this->setup->scheduleFor($this->class->fresh())->id)->toBe($main->id);
});

// ------------------------------------------------------------------ rooms

it('gives a room to one section at a time and will not delete a home room', function () {
    $room = $this->setup->saveRoom(['name' => 'Room 201', 'kind' => 'CLASSROOM', 'capacity' => 40]);
    $this->setup->setHomeRoom($this->class, $this->sectionA, $room);

    expect(fn () => $this->setup->setHomeRoom($this->class, $this->sectionB, $room))->toThrow(RuntimeException::class, 'already home to VI / A')
        ->and(fn () => $this->setup->deleteRoom($room))->toThrow(RuntimeException::class, 'home room')
        ->and(fn () => $this->setup->saveRoom(['name' => 'Room 201']))->toThrow(RuntimeException::class, 'already a room');
});

// ------------------------------------------------------------------ loads

it('keeps a weekly load sensible and reads where each class stands', function () {
    $this->setup->saveSchedule(mainBell());

    // A double is two periods: three doubles do not fit in five.
    $this->setup->setLoad($this->class, $this->maths, ['periods_per_week' => 5, 'double_periods' => 3, 'max_per_day' => 9, 'room_kind' => 'NOWHERE', 'prefer' => 'MORNING']);
    $row = $this->setup->timetableSubjects($this->class)->first();

    expect($row['periods'])->toBe(5)
        ->and($row['double'])->toBe(2)
        ->and($row['max_per_day'])->toBe(4)
        ->and($row['room_kind'])->toBeNull()
        ->and($row['prefer'])->toBe('MORNING')
        // Nobody teaches it yet.
        ->and($this->setup->overview()->first()['status'])->toBe('incomplete');

    $this->setup->setLoad($this->class, $this->maths, ['periods_per_week' => 46]);
    expect($this->setup->overview()->first()['planned'])->toBe(20);

    $other = $this->structure->saveSubject(['code' => 'ART', 'name' => 'Art', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);
    expect(fn () => $this->setup->setLoad($this->class, $other, ['periods_per_week' => 2]))->toThrow(RuntimeException::class, 'not on Class VI');
});

// --------------------------------------------------------------- teachers

it('makes a teacher class teacher of one section, and records what they teach', function () {
    $this->setup->saveSchedule(mainBell());
    $this->setup->setLoad($this->class, $this->maths, ['periods_per_week' => 8]);
    $anita = teacher(['first_name' => 'Anita', 'last_name' => 'Rao']);

    $this->setup->setClassTeacher($this->class, $this->sectionA, $anita);
    $this->setup->setSubjectTeacher($this->class, $this->sectionA, $this->maths, $anita);
    $this->setup->setSubjectTeacher($this->class, $this->sectionB, $this->maths, $anita);

    expect(fn () => $this->setup->setClassTeacher($this->class, $this->sectionB, $anita))->toThrow(RuntimeException::class, 'already class teacher of VI / A')
        ->and($anita->canTeach()->pluck('code')->all())->toBe(['MATH']);

    $load = $this->setup->teacherLoads()->first(fn ($r) => $r['staff']->id === $anita->id);

    expect($load['periods'])->toBe(16)
        ->and($load['over'])->toBeFalse()
        ->and($load['class_teacher_of'])->toBe('VI / A');

    $this->setup->setLimits($anita, ['max_per_day' => 5, 'max_per_week' => 12, 'max_in_a_row' => 9, 'unavailable' => ['1-1', 'junk', '1-1', '6-2']]);
    $load = $this->setup->teacherLoads()->first(fn ($r) => $r['staff']->id === $anita->id);

    expect($load['over'])->toBeTrue()
        ->and($load['limits']['max_in_a_row'])->toBe(5)
        ->and($load['limits']['unavailable'])->toBe(['1-1', '6-2']);
});

it('will not give periods to somebody who does not teach', function () {
    $clerk = teacher(['is_teaching' => false]);

    expect(fn () => $this->setup->setSubjectTeacher($this->class, $this->sectionA, $this->maths, $clerk))
        ->toThrow(RuntimeException::class, 'not a teacher on the roll');
});

// ---------------------------------------------------------------- screens

it('builds a bell on screen: add a row, and save', function () {
    Livewire::actingAs($this->user)
        ->test(BellTimings::class)
        ->assertSet('scheduleId', null)
        ->assertSee('Main school')
        ->call('addRow', 'PERIOD')
        ->assertCount('form.slots', 11)
        ->call('stepDay', 6, -1)
        ->assertSet('form.days.6', 4)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast');

    $bell = BellSchedule::with('slots')->sole();

    expect($bell->periodCount())->toBe(9)
        ->and($bell->periodsOn(6))->toBe(4)
        ->and($bell->slots->last()->starts_at)->toStartWith('14:00');
});

it('shows a bell error on screen instead of saving', function () {
    Livewire::actingAs($this->user)
        ->test(BellTimings::class)
        ->set('form.slots.1.ends_at', '08:00')
        ->call('save')
        ->assertHasErrors('form');

    expect(BellSchedule::count())->toBe(0);
});

it('sets up a class on screen: periods, a teacher, a class teacher and a room', function () {
    $this->setup->saveSchedule(mainBell());
    $anita = teacher(['first_name' => 'Anita', 'last_name' => 'Rao']);
    $room = $this->setup->saveRoom(['name' => 'Room 201']);

    Livewire::actingAs($this->user)
        ->withQueryParams(['class' => $this->class->id])
        ->test(TimetableSetup::class)
        ->assertSee('Class VI')
        ->call('stepPeriods', $this->maths->id, 1)
        ->call('stepPeriods', $this->maths->id, 1)
        ->call('setRule', $this->maths->id, 'prefer', 'MORNING')
        ->set('allTeachers', true)
        ->assertSee('Anita Rao')
        ->call('setTeacher', $this->sectionA->id, $this->maths->id, (string) $anita->id)
        ->call('setClassTeacher', $this->sectionA->id, (string) $anita->id)
        ->call('setHomeRoom', $this->sectionA->id, (string) $room->id)
        ->call('setClassTeacher', $this->sectionB->id, (string) $anita->id)
        ->assertDispatched('toast', variant: 'error');

    expect($this->setup->timetableSubjects($this->class)->first())->toMatchArray(['periods' => 2, 'prefer' => 'MORNING'])
        ->and(SubjectTeacher::sole()->staff_id)->toBe($anita->id)
        ->and($this->class->sections()->find($this->sectionA->id)->pivot->room_id)->toBe($room->id);
});

it('opens a teacher, blocks their first period on Monday and saves', function () {
    $this->setup->saveSchedule(mainBell());
    $anita = teacher(['first_name' => 'Anita', 'last_name' => 'Rao']);

    Livewire::actingAs($this->user)
        ->test(TeacherLoads::class)
        ->assertSee('Anita Rao')
        ->call('open', $anita->id)
        ->assertSee('Never free')
        ->call('toggleSlot', '1-1')
        ->call('toggleDay', 6, 5)
        ->set('limits.max_per_week', 20)
        ->set('limits.subjects', [(string) $this->maths->id])
        ->call('save')
        ->assertHasNoErrors();

    $limits = $this->setup->limitsFor($anita->fresh());

    expect($limits['max_per_week'])->toBe(20)
        ->and($limits['unavailable'])->toBe(['1-1', '6-1', '6-2', '6-3', '6-4', '6-5'])
        ->and($anita->canTeach()->pluck('code')->all())->toBe(['MATH']);
});

it('adds, renames and removes a room on screen', function () {
    $screen = Livewire::actingAs($this->user)
        ->test(RoomList::class)
        ->set('form.name', 'Physics lab')
        ->set('form.kind', 'SCIENCE_LAB')
        ->set('form.capacity', '30')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Physics lab');

    $room = Room::sole();

    $screen->call('edit', $room->id)->set('form.name', 'Physics lab 1')->call('save')
        ->set('confirmingDelete', $room->id)->call('delete');

    expect(Room::count())->toBe(0);
});

it('lists the set-up screens as their own menu entries', function () {
    $this->actingAs($this->user)
        ->get(route('timetable.setup'))
        ->assertOk()
        ->assertSee(route('timetable.teachers'))
        ->assertSee(route('settings.bell-timings'))
        ->assertSee(route('settings.rooms'));

    $this->actingAs($this->user)->get(route('settings.bell-timings'))->assertOk();
    $this->actingAs($this->user)->get(route('settings.rooms'))->assertOk();
    $this->actingAs($this->user)->get(route('timetable.teachers'))->assertOk();
});

// ----------------------------------------------------------------- seeder

it('seeds a whole school that is ready for a timetable', function () {
    Section::query()->delete();
    SchoolClass::query()->delete();
    Subject::query()->forceDelete();

    $this->seed([AcademicStructureSeeder::class, StaffSeeder::class, TimetableSeeder::class]);

    $overview = $this->setup->overview();
    $loads = $this->setup->teacherLoads();

    expect($overview)->toHaveCount(15)
        ->and($overview->pluck('status')->unique()->values()->all())->toBe(['ready'])
        ->and($overview->firstWhere(fn ($r) => $r['class']->code === 'NUR')['schedule'])->toBe('Pre-primary')
        ->and($loads->where('over', true))->toBeEmpty()
        ->and($loads->max('periods'))->toBeLessThanOrEqual(30)
        // The principal teaches a little; the vice principal is kept out of the first two periods.
        ->and($loads->first(fn ($r) => $r['staff']->designation_code === 'PRINCIPAL')['periods'])->toBe(6)
        ->and($loads->first(fn ($r) => $r['staff']->designation_code === 'VICE_PRINCIPAL')['limits']['unavailable'])->toContain('1-1', '6-2')
        ->and(BellSlot::count())->toBeGreaterThan(0)
        ->and(Room::all()->filter->isClassroom()->count())->toBe(SchoolClass::query()->withCount('sections')->get()->sum('sections_count'));
});
