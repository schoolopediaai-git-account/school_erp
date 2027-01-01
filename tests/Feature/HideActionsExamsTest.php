<?php

use App\Livewire\Exams\ExamList;
use App\Livewire\Exams\ExamSubjects;
use App\Livewire\Exams\GradeScales;
use App\Livewire\Exams\MarkDistribution;
use App\Livewire\Exams\MarksEntry;
use App\Livewire\Exams\Results;
use App\Livewire\Exams\SeatPlan;
use App\Livewire\Timetable\RoutineGenerator;
use App\Livewire\Timetable\TeacherLoads;
use App\Livewire\Timetable\TimetableSetup;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\PermissionService;
use App\Services\ResultService;
use App\Services\SeatPlanService;
use App\Services\TimetableSetupService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

/*
| Whatever a person may not do, they do not see (owner, 2026-09-22). A role
| with View only on the exam and timetable pages gets them without a single
| Add, Edit or Delete control - grids and pickers read-only; admin gets all.
|
| Tuesday 15 September 2026: the Half Yearly (published) sat English on the
| 14th; Unit Test 2 is still a draft.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-15 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);

    $role = Role::where('code', 'vice_principal')->firstOrFail();
    app(PermissionService::class)->setMany($role, [
        'exams.setup', 'exams.papers', 'exams.grades', 'exams.marks', 'exam.marks.enter', 'exams.results',
        'exams.seating', 'timetable.setup', 'timetable.teachers',
        // Sees every class, and may manage results - but not add, edit or delete.
        'students.all', ResultService::MANAGE,
    ], true);
    // A head keeps entering marks by default; not this one.
    app(PermissionService::class)->setMany($role, ['exam.marks.enter:edit'], false);
    app(RoleAbilities::class)->forget();
    $this->viewer = User::factory()->create(['role_id' => $role->id]);

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $marks = app(MarkDistributionService::class);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $structure->assignSection($this->six, $this->a);
    $this->english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY', 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $structure->assignSubject($this->six, $this->english);

    $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Aarav', 'last_name' => 'Sharma']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'roll_no' => 1, 'status' => 'ACTIVE',
    ]);

    $this->exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'starts_on' => '2026-09-14', 'ends_on' => '2026-09-20', 'classes' => [$this->six->id]]);
    $marks->save($this->exam, [$this->six->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '80']]);
    $exams->savePaper($this->exam, $this->six, $this->english, ['exam_on' => '2026-09-14']);
    $exams->publish($this->exam);

    $this->draft = $exams->saveExam(['name' => 'Unit Test 2', 'kind' => 'UNIT_TEST', 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-10', 'classes' => [$this->six->id]]);
    $marks->save($this->draft, [$this->six->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '25']]);
    $exams->includePaper($this->draft, $this->six, $this->english);

    $setup = app(TimetableSetupService::class);
    $this->hall = $setup->saveRoom(['name' => 'Hall', 'kind' => 'HALL', 'capacity' => 12]);
    $seating = app(SeatPlanService::class);
    $plan = $seating->plan($this->exam, '2026-09-14');
    $seating->setRooms($plan, [$this->hall->id => ['rows' => 2, 'columns' => 2]]);
    $seating->generate($plan, 'MIX', $this->admin);

    $this->scale = app(GradeScaleService::class)->createFromTemplate('percentage-five');
    $this->result = app(ResultService::class)->save(['name' => 'Term 1', 'classes' => [$this->six->id], 'exams' => [$this->exam->id => '100']]);

    $setup->saveSchedule(['name' => 'Main school', 'days' => [1 => 2, 2 => 2, 3 => 2, 4 => 2, 5 => 2, 6 => 0, 7 => 0], 'slots' => [
        ['kind' => 'PERIOD', 'starts_at' => '08:00', 'ends_at' => '08:40'],
        ['kind' => 'PERIOD', 'starts_at' => '08:40', 'ends_at' => '09:20'],
    ]]);
    $setup->setLoad($this->six, $this->english, ['periods_per_week' => 2]);
    $this->anita = Staff::factory()->create(['first_name' => 'Anita', 'last_name' => 'Rao', 'status' => 'ACTIVE', 'is_teaching' => true]);
});

it('gives the viewer View but none of the actions', function () {
    foreach (['exams.setup', 'exams.papers', 'exams.grades', 'exams.marks', 'exam.marks.enter', 'exams.results', 'exams.seating', 'timetable.setup', 'timetable.teachers'] as $page) {
        expect(Gate::forUser($this->viewer)->allows($page))->toBeTrue()
            ->and(Gate::forUser($this->viewer)->any(["{$page}:add", "{$page}:edit", "{$page}:delete"]))->toBeFalse();
    }
});

// ------------------------------------------------------------------- exams

it('shows a viewer the exams without add, publish, change or remove', function () {
    Livewire::actingAs($this->viewer)->test(ExamList::class)
        ->assertSee('Half Yearly')
        ->assertSee('Unit Test 2')
        ->assertDontSee('Add exam')
        ->assertDontSee('Put the date sheet out')
        ->assertDontSee('wire:click="unpublish(', false)
        ->assertDontSee('wire:click="delete(', false)
        ->assertDontSee('wire:click="edit(', false);
});

it('shows admin every exam control, and no date sheet to put out', function () {
    Livewire::test(ExamList::class)
        ->assertSee('Add exam')
        ->assertDontSee('Put the date sheet out')
        ->assertDontSee('Set papers')
        ->assertDontSee('wire:click="unpublish(', false)
        ->assertSee('wire:click="delete(', false)
        ->assertSee('wire:click="edit(', false);
});

it('shows a viewer the papers read-only', function () {
    Livewire::actingAs($this->viewer)->withQueryParams(['exam' => $this->draft->id, 'for' => 'exam', 'class' => $this->six->id])->test(ExamSubjects::class)
        ->assertSee('English')
        ->assertDontSee('saveOrder(', false)
        ->assertDontSee('wire:click="toggle(', false)
        ->assertDontSee('wire:model="orders.', false);
});

it('shows admin the papers as a form', function () {
    Livewire::withQueryParams(['exam' => $this->draft->id, 'for' => 'exam', 'class' => $this->six->id])->test(ExamSubjects::class)
        ->assertSee('saveOrder(', false)
        ->assertSee('wire:click="toggle(', false)
        ->assertSee('wire:model="orders.', false);
});

it('shows a viewer grade scales without add, save or delete', function () {
    Livewire::actingAs($this->viewer)->test(GradeScales::class)
        ->assertSee($this->scale->name)
        ->assertDontSee('Start from a ready list')
        ->assertDontSee('wire:submit="saveGrade"', false)
        ->assertDontSee('wire:click="editGrade(', false)
        ->assertDontSee('wire:click="confirmRemoveGrade(', false)
        ->call('openTemplates')
        ->assertDontSee('Add this list')
        ->call('closeTemplates')
        ->call('settings', $this->scale->id)
        ->assertDontSee('Start new version')
        ->assertDontSee('Delete scale')
        ->assertDontSee('confirmingDelete', false)
        ->assertSeeHtml('<fieldset disabled');
});

it('shows admin every grade scale control', function () {
    Livewire::test(GradeScales::class)
        ->assertSee('Start from a ready list')
        ->assertSee('wire:submit="saveGrade"', false)
        ->assertSee('wire:click="editGrade(', false)
        ->assertSee('wire:click="confirmRemoveGrade(', false)
        ->call('settings', $this->scale->id)
        ->assertSee('Start new version')
        ->assertSee('Delete scale')
        ->assertSee('confirmingDelete', false)
        ->assertDontSeeHtml('<fieldset disabled');
});

it('shows a viewer the marks distribution as it is saved', function () {
    Livewire::actingAs($this->viewer)->withQueryParams(['exam' => $this->draft->id])->test(MarkDistribution::class)
        ->assertSee('Written')
        ->assertDontSee('wire:click="save"', false)
        ->assertDontSee('wire:click="clear(', false)
        ->assertDontSee('Save marks')
        ->assertDontSee('wire:model.blur="rows.', false);
});

it('shows admin the marks distribution form', function () {
    Livewire::withQueryParams(['exam' => $this->draft->id])->test(MarkDistribution::class)
        ->assertSee('wire:click="save"', false)
        ->assertSee('wire:click="clear(', false)
        ->assertSee('Save marks');
});

it('gives a viewer the marks grid read-only', function () {
    $params = ['exam' => $this->exam->id, 'class' => $this->six->id, 'section' => $this->a->id, 'subject' => $this->english->id];

    Livewire::actingAs($this->viewer)->withQueryParams($params)->test(MarksEntry::class)
        ->assertSee('You can see these marks but not change them.')
        ->assertSee('readOnly: true', false)
        ->assertDontSee('Fill empty boxes with')
        ->assertDontSee('Finalize and Submit');

    Livewire::actingAs($this->admin)->withQueryParams($params)->test(MarksEntry::class)
        ->assertSee('readOnly: false', false)
        ->assertSee('Fill empty boxes with')
        ->assertSee('Finalize and Submit')
        ->assertDontSee('You can see these marks but not change them.');
});

it('shows a viewer results without add, make, publish, edit, delete or remarks', function () {
    Livewire::actingAs($this->viewer)->test(Results::class)
        ->assertSee('Term 1')
        ->assertDontSee('Add result')
        ->assertDontSee('wire:click="generate(', false)
        ->assertDontSee('wire:click="edit(', false)
        ->assertDontSee('confirmingDelete', false);
});

it('shows admin every result control', function () {
    Livewire::test(Results::class)
        ->assertSee('Add result')
        ->assertSee('wire:click="generate(', false)
        ->assertSee('wire:click="edit(', false)
        ->assertSee('confirmingDelete', false);
});

it('shows a viewer the seat plan without saving, seating or swapping', function () {
    $page = Livewire::actingAs($this->viewer)->withQueryParams(['exam' => $this->exam->id])->test(SeatPlan::class)
        ->assertSee('Hall')
        ->assertDontSee('Save rooms')
        ->assertDontSee('Seat again')
        ->assertSeeHtml('<fieldset disabled');

    $page->call('setView', 'seats')
        ->assertSee('Aarav')
        ->assertDontSee('wire:click="pick(', false)
        ->assertDontSee('Click a seat, then another');
});

it('shows admin every seat plan control', function () {
    Livewire::withQueryParams(['exam' => $this->exam->id])->test(SeatPlan::class)
        ->assertSee('Save rooms')
        ->assertSee('Seat again')
        ->assertDontSeeHtml('<fieldset disabled')
        ->call('setView', 'seats')
        ->assertSee('wire:click="pick(', false);
});

// --------------------------------------------------------------- timetable

it('shows a viewer the timetable setup with every picker locked', function () {
    Livewire::actingAs($this->viewer)->withQueryParams(['class' => $this->six->id])->test(TimetableSetup::class)
        ->assertSee('English')
        ->assertDontSee('stepPeriods(', false)
        ->assertDontSee('Fill periods for me');

    Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->six->id])->test(TimetableSetup::class)
        ->assertSee('stepPeriods(', false)
        ->assertSee('Fill periods for me');
});

it('shows a viewer a teacher’s load without saving it', function () {
    Livewire::actingAs($this->viewer)->test(TeacherLoads::class)
        ->call('open', $this->anita->id)
        ->assertSee('Never free')
        ->assertDontSee('wire:click="save"', false)
        ->assertSeeHtml('<fieldset disabled');

    Livewire::actingAs($this->admin)->test(TeacherLoads::class)
        ->call('open', $this->anita->id)
        ->assertSee('wire:click="save"', false)
        ->assertDontSeeHtml('<fieldset disabled');
});

it('keeps Generate from a viewer', function () {
    Livewire::actingAs($this->viewer)->test(RoutineGenerator::class)
        ->assertDontSee('wire:click="start"', false);

    Livewire::actingAs($this->admin)->test(RoutineGenerator::class)
        ->assertSee('wire:click="start"', false);
});
