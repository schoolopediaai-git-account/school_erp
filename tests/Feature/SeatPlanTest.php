<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\SeatPlan;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\ExamSeat;
use App\Models\ExamSeatPlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Services\SeatPlanService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Seat plan (M11-03, M11-08). Classes VI and VII, four students each, both
| sit English on 14 September. The Hall seats 12 in 3 rows of 4.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    $english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'pass_percent' => 33]);
    $this->students = [];

    foreach ([$this->six, $this->seven] as $class) {
        $structure->assignSubject($class, $english);

        foreach (range(1, 4) as $roll) {
            $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $class->code.'-'.$roll]);
            Enrollment::create([
                'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
                'school_class_id' => $class->id, 'section_id' => $this->a->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
            ]);
            $this->students[$class->code][] = $student;
        }
    }

    $this->exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'starts_on' => '2026-09-14', 'ends_on' => '2026-09-20', 'classes' => [$this->six->id, $this->seven->id]]);
    app(MarkDistributionService::class)->save($this->exam, [$this->six->id, $this->seven->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '80']]);
    $exams->savePaper($this->exam, $this->six, $english, ['exam_on' => '2026-09-14']);
    $exams->savePaper($this->exam, $this->seven, $english, ['exam_on' => '2026-09-14']);
    $exams->publish($this->exam);

    $this->hall = app(TimetableSetupService::class)->saveRoom(['name' => 'Hall', 'kind' => 'HALL', 'capacity' => 12]);
    $this->small = app(TimetableSetupService::class)->saveRoom(['name' => 'Room 1', 'capacity' => 4]);

    $this->seating = app(SeatPlanService::class);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

/** class id at each [row][col] of a room */
function seatGrid(ExamSeatPlan $plan): array
{
    $grid = [];
    foreach (ExamSeat::query()->where('exam_seat_plan_id', $plan->id)->get() as $seat) {
        $grid[$seat->exam_seat_plan_room_id][$seat->row][$seat->col] = $seat->school_class_id;
    }

    return $grid;
}

it('seats everybody sitting a paper that day, once each', function () {
    $plan = $this->seating->plan($this->exam, '2026-09-14');

    expect($this->seating->candidates($this->exam, '2026-09-14'))->toHaveCount(8)
        ->and(fn () => $this->seating->plan($this->exam, '2026-09-15'))->toThrow(DomainRefusal::class);

    expect(fn () => $this->seating->generate($plan, 'MIX', $this->admin))->toThrow(DomainRefusal::class, 'Pick the rooms');

    $this->seating->setRooms($plan, [$this->small->id => ['rows' => 2, 'columns' => 2]]);
    expect(fn () => $this->seating->generate($plan, 'MIX', $this->admin))->toThrow(DomainRefusal::class, '8 students need seats and the rooms hold 4');

    expect(fn () => $this->seating->setRooms($plan, [$this->hall->id => ['rows' => 0, 'columns' => 4]]))->toThrow(DomainRefusal::class);
});

it('keeps two of a class from sitting side by side or one behind the other', function () {
    $plan = $this->seating->plan($this->exam, '2026-09-14');
    $this->seating->setRooms($plan, [$this->hall->id => ['rows' => 3, 'columns' => 4]]);

    expect($this->seating->generate($plan, 'MIX', $this->admin))->toBe(8);

    $grid = seatGrid($plan)[$plan->rooms->first()->id];

    foreach ($grid as $r => $cols) {
        foreach ($cols as $c => $class) {
            expect($grid[$r][$c + 1] ?? null)->not->toBe($class)
                ->and($grid[$r + 1][$c] ?? null)->not->toBe($class);
        }
    }

    // Roll order kept within a class.
    $six = ExamSeat::query()->where('school_class_id', $this->six->id)->orderBy('row')->orderBy('col')->get();
    expect($six->map(fn ($s) => $s->student->first_name)->all())->toBe(['VI-1', 'VI-2', 'VI-3', 'VI-4']);
});

it('seats class by class when asked, filling rooms in order', function () {
    $plan = $this->seating->plan($this->exam, '2026-09-14');
    $this->seating->setRooms($plan, [
        $this->small->id => ['rows' => 2, 'columns' => 2],
        $this->hall->id => ['rows' => 3, 'columns' => 4],
    ]);

    $this->seating->generate($plan, 'CLASS', $this->admin);

    $small = $plan->rooms()->where('room_id', $this->small->id)->first();
    expect(ExamSeat::query()->where('exam_seat_plan_room_id', $small->id)->pluck('school_class_id')->unique()->all())->toBe([$this->six->id])
        ->and($plan->fresh()->mode)->toBe('CLASS');

    expect($this->seating->byClass($plan)->map(fn ($g) => [$g['label'], $g['rooms']->map(fn ($r) => $r['room'].' '.$r['from'].'-'.$r['to'])->all()])->all())
        ->toBe([
            ['Class VI A', ['Room 1 A1-B2']],
            ['Class VII A', ['Hall A1-A4']],
        ]);
});

it('swaps two seats, moves a student to an empty one, and drops seats a smaller room loses', function () {
    $plan = $this->seating->plan($this->exam, '2026-09-14');
    $this->seating->setRooms($plan, [$this->hall->id => ['rows' => 3, 'columns' => 4]]);
    $this->seating->generate($plan, 'CLASS', $this->admin);
    $room = $plan->rooms()->first();

    $at = fn (int $r, int $c) => ExamSeat::query()->where(['exam_seat_plan_room_id' => $room->id, 'row' => $r, 'col' => $c])->first()?->student->first_name;

    $this->seating->swap($plan, $room->id, 1, 1, $room->id, 2, 4);
    expect($at(1, 1))->toBe('VII-4')->and($at(2, 4))->toBe('VI-1');

    $this->seating->swap($plan, $room->id, 1, 2, $room->id, 3, 3);
    expect($at(1, 2))->toBeNull()->and($at(3, 3))->toBe('VI-2');

    expect(fn () => $this->seating->swap($plan, $room->id, 9, 1, $room->id, 1, 1))->toThrow(DomainRefusal::class);

    // Two rows now: the student in row 3 loses the seat and shows as unseated.
    $this->seating->setRooms($plan, [$this->hall->id => ['rows' => 2, 'columns' => 4]]);
    $layout = $this->seating->layout($plan);

    expect($layout['seated'])->toBe(7)
        ->and($layout['unseated']->pluck('student_id')->all())->toBe([$this->students['VI'][1]->id]);
});

it('plans the seats on screen', function () {
    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(SeatPlan::class)
        ->assertSet('day', '2026-09-14')
        ->assertSee('Hall')
        ->set("roomsForm.{$this->hall->id}.on", true)
        ->set("roomsForm.{$this->hall->id}.rows", '3')
        ->set("roomsForm.{$this->hall->id}.columns", '4')
        ->assertSee('12 seats for 8 students')
        ->call('generate')
        ->assertHasNoErrors()
        ->assertSet('view', 'seats')
        ->assertSee('VI-1')
        ->assertSee('Front — board and invigilator');

    $room = ExamSeatPlan::sole()->rooms->first();

    $screen->call('pick', $room->id, 1, 1)
        ->assertSee('Now click the seat to swap with')
        ->call('pick', $room->id, 3, 4)
        ->assertSet('picked', null)
        ->call('setView', 'classes')
        ->assertSee('Where each class sits')
        ->assertSee('Class VII A');

    expect(ExamSeat::query()->where(['row' => 3, 'col' => 4])->exists())->toBeTrue();

    $teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);
    $this->actingAs($teacher)->get('/exams/seating')->assertForbidden();
    $this->actingAs($this->admin)->get('/exams/seating')->assertOk();
});
