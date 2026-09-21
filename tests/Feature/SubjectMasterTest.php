<?php

use App\Livewire\Settings\SubjectMaster;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Livewire\Livewire;

/*
| Subjects: what the school teaches, how each is examined, whether its result
| is marks, a grade or marks shown as a grade, the percentage it takes to pass,
| where it shows and which classes run it.
|
| No marks distribution - what each paper is out of is set with each exam
| (M11-02). The tests that mention the old marks columns only prove they are
| left alone for exam setup to import.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
    ]);

    $this->classX = SchoolClass::create([
        'school_id' => $this->school->id, 'code' => 'X', 'name' => 'Class X', 'sequence' => 100,
    ]);
    $this->classVI = SchoolClass::create([
        'school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60,
    ]);

    app(SchoolContext::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff'])->id;

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->principal = User::factory()->create(['role_id' => $role('principal')]);
    // Manages subjects, but deciding marks or grade is the admin's and the principal's.
    $this->coordinator = User::factory()->create(['role_id' => $role('coordinator')]);
});

/** @return array<string, mixed> */
function subjectForm(array $overrides = []): array
{
    return array_merge([
        'code' => 'SCI',
        'source_code' => 'BOARD',
        'name' => 'Science',
        'short_name' => 'Sci',
        'exam_type_code' => 'BOTH',
        'kind_code' => 'SCHOLASTIC',
        'result_code' => 'MARKS',
        'is_elective' => false,
        'is_active' => true,
        'pass_percent' => 33,
    ], $overrides);
}

// ------------------------------------------------------- how it is examined

it('records whether a subject is theory, practical or both, and what it takes to pass', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm())
        ->call('save')
        ->assertHasNoErrors();

    $subject = Subject::first();

    expect($subject->type)->toBe('BOTH')
        ->and($subject->hasTheory())->toBeTrue()
        ->and($subject->hasPractical())->toBeTrue()
        ->and($subject->result_as)->toBe('MARKS')
        ->and($subject->passMark())->toBe(33)
        ->and($subject->passLabel())->toBe('33% to pass');
});

it('asks for the pass mark only, never what each paper is out of', function () {
    $component = Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->assertSee('Pass marks (%)')
        ->assertDontSee('Theory max')
        ->assertDontSee('Practical pass')
        ->assertDontSee('Internal max');

    expect($component->get('form'))->toHaveKey('pass_percent')
        ->not->toHaveKey('theory_max')
        ->not->toHaveKey('practical_pass');
});

it('saves a subject with no pass mark at all', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm(['pass_percent' => '']))
        ->call('save')
        ->assertHasNoErrors();

    $subject = Subject::first();

    // Null, not a 0 that would read as "anybody passes".
    expect($subject->pass_percent)->toBeNull()
        ->and($subject->passLabel())->toBe('No pass mark');
});

it('opens the add form with the pass mark empty and the result as marks', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->assertSet('form.pass_percent', '')
        ->assertSet('form.result_code', 'MARKS')
        ->assertSet('form.source_code', 'BOARD');
});

it('refuses a pass mark above 100', function () {
    // A subject nobody can pass is not a validation edge case, it is a school
    // failing a whole class by typo.
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm(['pass_percent' => 120]))
        ->call('save')
        ->assertHasErrors(['form.pass_percent' => 'max']);

    expect(Subject::count())->toBe(0);
});

it('refuses a pass mark of zero, which is what an empty box is for', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm(['pass_percent' => 0]))
        ->call('save')
        ->assertHasErrors(['form.pass_percent' => 'min']);
});

it('changes a subject’s pass mark when it is edited', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('edit', $subject->id)
        ->assertSet('form.pass_percent', 33)
        ->set('form.pass_percent', 40)
        ->call('save')
        ->assertHasNoErrors();

    expect($subject->fresh()->pass_percent)->toBe(40);
});

it('leaves the old marks columns alone for exam setup to import', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    // What a school typed before the distribution moved to exam setup.
    Subject::query()->whereKey($subject->id)->update(['theory_max' => 80, 'theory_pass' => 26, 'practical_max' => 20]);

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('edit', $subject->id)
        ->set('form.name', 'General Science')
        ->call('save')
        ->assertHasNoErrors();

    $subject->refresh();

    expect($subject->name)->toBe('General Science')
        ->and($subject->theory_max)->toBe(80)
        ->and($subject->theory_pass)->toBe(26)
        ->and($subject->practical_max)->toBe(20);
});

// ----------------------------------------------- marks, grade, marks -> grade

it('grades a subject directly, with no pass mark read', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm([
            'code' => 'ART', 'name' => 'Art Education',
            'kind_code' => 'CO_SCHOLASTIC', 'exam_type_code' => 'PRACTICAL', 'result_code' => 'GRADE',
        ]))
        ->call('save')
        ->assertHasNoErrors();

    $art = Subject::where('code', 'ART')->first();

    expect($art->isGraded())->toBeTrue()
        ->and($art->entersMarks())->toBeFalse()
        ->and($art->showsGrade())->toBeTrue()
        ->and($art->passMark())->toBeNull()
        ->and($art->passLabel())->toBe('Graded');
});

it('enters marks and shows a grade for a marks-to-grade subject, keeping its pass mark', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm(['code' => 'PE', 'name' => 'Physical Education', 'result_code' => 'MARKS_TO_GRADE']))
        ->call('save')
        ->assertHasNoErrors();

    $pe = Subject::where('code', 'PE')->first();

    expect($pe->entersMarks())->toBeTrue()
        ->and($pe->showsGrade())->toBeTrue()
        ->and($pe->resultLabel())->toBe('Marks → grade')
        ->and($pe->passMark())->toBe(33);
});

it('starts a new co-scholastic subject as a grade, and a scholastic one as marks', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form.kind_code', 'CO_SCHOLASTIC')
        ->assertSet('form.result_code', 'GRADE')
        ->set('form.kind_code', 'SCHOLASTIC')
        ->assertSet('form.result_code', 'MARKS');
});

it('lets the principal set a subject’s result straight from the list', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->principal)
        ->test(SubjectMaster::class)
        ->call('setResult', $subject->id, 'MARKS_TO_GRADE')
        ->assertDispatched('toast', variant: 'success');

    expect($subject->fresh()->result_as)->toBe('MARKS_TO_GRADE');
});

it('keeps the pass mark when a subject is graded and then marked again', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    $list = Livewire::actingAs($this->principal)->test(SubjectMaster::class);

    $list->call('setResult', $subject->id, 'GRADE');
    expect($subject->fresh()->passMark())->toBeNull();

    // Nobody has to remember it was 33.
    $list->call('setResult', $subject->id, 'MARKS');
    expect($subject->fresh()->passMark())->toBe(33);
});

it('refuses a result that does not exist', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    Livewire::actingAs($this->principal)
        ->test(SubjectMaster::class)
        ->call('setResult', Subject::first()->id, 'PERCENTILE')
        ->assertDispatched('toast', variant: 'error');

    expect(Subject::first()->result_as)->toBe('MARKS');
});

it('will not let somebody who only manages subjects decide marks or grade', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    // Not from the list...
    Livewire::actingAs($this->coordinator)
        ->test(SubjectMaster::class)
        ->call('setResult', $subject->id, 'GRADE')
        ->assertForbidden();

    // ...and not by sending it with an edit either: the rest saves, the result stays.
    Livewire::actingAs($this->coordinator)
        ->test(SubjectMaster::class)
        ->call('edit', $subject->id)
        ->set('form.name', 'General Science')
        ->set('form.result_code', 'GRADE')
        ->call('save')
        ->assertHasNoErrors();

    expect($subject->fresh()->name)->toBe('General Science')
        ->and($subject->fresh()->result_as)->toBe('MARKS');
});

// ---------------------------------------------------------- where it shows

it('adds a school\'s own subject, kept off the transfer certificate by default', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form.name', 'Moral Science')
        ->set('form.code', 'MORAL')
        ->set('form.source_code', 'SCHOOL')
        ->assertSet('form.modules', Subject::defaultModules('SCHOOL'))
        ->call('save')
        ->assertHasNoErrors();

    $moral = Subject::where('code', 'MORAL')->first();

    expect($moral->isSchoolOwn())->toBeTrue()
        ->and($moral->isShownIn('timetable'))->toBeTrue()
        ->and($moral->isShownIn('report_card'))->toBeTrue()
        ->and($moral->isShownIn('tc'))->toBeFalse();
});

it('filters the list to the board\'s subjects or the school\'s own', function () {
    $component = Livewire::actingAs($this->user)->test(SubjectMaster::class);

    $component->call('startAdding')->set('form', subjectForm())->call('save');
    $component->call('startAdding')
        ->set('form', subjectForm(['code' => 'ABACUS', 'name' => 'Abacus', 'source_code' => 'SCHOOL']))
        ->call('save');

    $component->call('setFilter', 'SCHOOL')->assertSee('Abacus')->assertDontSee('Science');
    $component->call('setFilter', 'BOARD')->assertSee('Science')->assertDontSee('Abacus');
    $component->call('setFilter', 'nonsense')->assertSet('filter', 'all');
});

it('records where a subject is shown, and nothing it does not know', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm(['modules' => ['timetable', 'exams', 'report_card']]))
        ->call('save')
        ->assertHasNoErrors();

    $subject = Subject::first();

    expect($subject->modules)->toBe(['timetable', 'exams', 'report_card'])
        ->and(Subject::shownIn('timetable')->pluck('id')->all())->toBe([$subject->id])
        ->and(Subject::shownIn('study_material')->exists())->toBeFalse()
        ->and($subject->modulesSummary())->toBe('Only in Timetable, Exams and marks entry, Report card');

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('edit', $subject->id)
        ->set('form.modules', ['timetable', 'hostel'])
        ->call('save')
        ->assertHasErrors(['form.modules.1']);
});

it('ticks every module, or none, in one go', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->call('allModules', false)
        ->assertSet('form.modules', [])
        ->call('allModules', true)
        ->assertSet('form.modules', Subject::MODULES);
});

it('refuses two subjects with the same code', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm(['name' => 'General Science']))
        ->call('save')
        ->assertHasErrors(['form.code']);
});

// -------------------------------------------------------- classes that run it

it('puts a subject on a class and takes it off again', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    $component = Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('select', $subject->id)
        ->call('toggleClass', $this->classX->id)
        ->assertSee('Taught here')
        ->assertDontSee('Set own marks');

    expect($this->classX->subjects()->count())->toBe(1);

    $component->call('toggleClass', $this->classX->id);

    expect($this->classX->fresh()->subjects()->count())->toBe(0);
});

it('refuses to delete a subject a class still runs', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('select', $subject->id)
        ->call('toggleClass', $this->classX->id)
        ->set('confirmingDelete', $subject->id)
        ->call('delete');

    // Otherwise a marksheet silently loses a column.
    expect(Subject::find($subject->id))->not->toBeNull();
});

it('deletes a subject nobody teaches', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->set('confirmingDelete', $subject->id)
        ->call('delete');

    expect(Subject::find($subject->id))->toBeNull()
        // Soft deleted: a past marksheet may still need to resolve it.
        ->and(Subject::withTrashed()->find($subject->id))->not->toBeNull();
});
