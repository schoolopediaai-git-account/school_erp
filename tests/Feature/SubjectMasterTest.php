<?php

use App\Livewire\Settings\SubjectMaster;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\GradeScaleService;
use App\Services\PermissionService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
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
    app(PermissionService::class)->setMany(Role::find($role('coordinator')), ['subjects.manage:edit'], true);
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
        ->and($subject->decidesPass())->toBeTrue()
        ->and($subject->passLabel())->toBe('Pass marks set with each exam');
});

it('asks for no pass percentage - only whether the subject decides a pass', function () {
    // Pass marks are a number set with each exam's marks distribution.
    $component = Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->assertDontSee('Pass marks (%)')
        ->assertDontSee('Practical pass marks')
        ->assertSee('Decides pass or fail')
        ->assertDontSee('Theory max')
        ->assertDontSee('Internal max');

    expect($component->get('form'))->not->toHaveKey('pass_percent')
        ->toHaveKey('decides_pass')
        ->and($component->get('form.decides_pass'))->toBeTrue();
});

it('saves a subject that decides no pass, and changes it back', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm(['decides_pass' => false]))
        ->call('save')
        ->assertHasNoErrors();

    $subject = Subject::first();
    expect($subject->decidesPass())->toBeFalse()
        ->and($subject->passLabel())->toBe('No pass mark');

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('edit', $subject->id)
        ->assertSet('form.decides_pass', false)
        ->set('form.decides_pass', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($subject->fresh()->decidesPass())->toBeTrue();
});

it('opens the add form deciding a pass, with the result as marks', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->assertSet('form.decides_pass', true)
        ->assertSet('form.result_code', 'MARKS')
        ->assertSet('form.source_code', 'BOARD');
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

// ---------------------------------------------------- Number or Grade, scale

it('offers two result types from the list - Number and Grade - and no old ones', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->assertViewHas('results', fn (array $results) => $results === ['MARKS' => 'Number', 'MARKS_OR_GRADE' => 'Grade'])
        ->assertSee('Number')
        ->assertDontSee('Marks → grade')
        ->set('form', subjectForm(['code' => 'PE', 'name' => 'Physical Education', 'result_code' => 'MARKS_TO_GRADE']))
        ->call('save')
        ->assertHasErrors('form.result_code')
        ->set('form.result_code', 'GRADE')
        ->call('save')
        ->assertHasErrors('form.result_code');

    expect(Subject::count())->toBe(0);
});

it('grades a Grade subject with no pass mark asked', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm([
            'code' => 'ART', 'name' => 'Art Education',
            'kind_code' => 'CO_SCHOLASTIC', 'exam_type_code' => 'PRACTICAL', 'result_code' => 'MARKS_OR_GRADE',
        ]))
        ->assertSet('form.result_code', 'MARKS_OR_GRADE')
        ->assertDontSee('Theory pass marks')
        ->assertSee('Marks typed turn into this scale’s grades; letters are picked from it')
        ->call('save')
        ->assertHasNoErrors();

    $art = Subject::where('code', 'ART')->first();

    expect($art->marksOrGrade())->toBeTrue()
        ->and($art->resultLabel())->toBe('Grade');
});

it('shows an old Grade-only or Marks → grade subject as Grade', function () {
    $structure = app(AcademicStructureService::class);
    $old = $structure->saveSubject(['code' => 'PE', 'name' => 'Physical Education', 'result_as' => 'MARKS_TO_GRADE']);
    $graded = $structure->saveSubject(['code' => 'ART', 'name' => 'Art', 'result_as' => 'GRADE']);

    $page = Livewire::actingAs($this->principal)->test(SubjectMaster::class);

    foreach ([$old, $graded] as $subject) {
        $page->call('edit', $subject->id)->assertSet('form.result_code', 'MARKS_OR_GRADE');
    }

    // Saved as it stands, it becomes Grade.
    $page->call('edit', $old->id)->call('save')->assertHasNoErrors();

    expect($old->fresh()->result_as)->toBe('MARKS_OR_GRADE');
});

it('starts a new co-scholastic subject as Grade, and a scholastic one as Number', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form.kind_code', 'CO_SCHOLASTIC')
        ->assertSet('form.result_code', 'MARKS_OR_GRADE')
        ->set('form.kind_code', 'SCHOLASTIC')
        ->assertSet('form.result_code', 'MARKS');
});

it('lets the principal set a subject’s result straight from the list', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->principal)
        ->test(SubjectMaster::class)
        ->call('setResult', $subject->id, 'MARKS_OR_GRADE')
        ->assertDispatched('toast', variant: 'success');

    expect($subject->fresh()->result_as)->toBe('MARKS_OR_GRADE');
});

it('keeps the pass mark when a subject is graded and then a number again', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    $list = Livewire::actingAs($this->principal)->test(SubjectMaster::class);

    $list->call('setResult', $subject->id, 'MARKS_OR_GRADE');
    expect($subject->fresh()->result_as)->toBe('MARKS_OR_GRADE');

    // Nobody has to remember it was 33.
    $list->call('setResult', $subject->id, 'MARKS');
    expect($subject->fresh()->passMark())->toBe(33);
});

it('refuses a result that does not exist, or is no longer offered', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    foreach (['PERCENTILE', 'GRADE', 'MARKS_TO_GRADE'] as $result) {
        Livewire::actingAs($this->principal)
            ->test(SubjectMaster::class)
            ->call('setResult', Subject::first()->id, $result)
            ->assertDispatched('toast', variant: 'error');
    }

    expect(Subject::first()->result_as)->toBe('MARKS');
});

it('saves the subject’s grade scale, and None takes it off', function () {
    $grades = app(GradeScaleService::class);
    $three = $grades->createFromTemplate('three-grades-62-32');
    $off = $grades->createFromTemplate('cbse-coscholastic-3');
    $grades->rename($off, $off->name, false);

    $page = Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->assertViewHas('scaleOptions', fn (array $options) => $options === [(string) $three->id => 'A – C (3 grades, 62 % / 32 %)'])
        ->assertSee('Optional: the grade printed beside the marks. Empty: the total scale')
        ->set('form', subjectForm(['result_code' => 'MARKS_OR_GRADE', 'grade_scale_id' => (string) $three->id]))
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Scale: A – C (3 grades, 62 % / 32 %)');

    $subject = Subject::sole();
    expect($subject->grade_scale_id)->toBe($three->id);

    $page->call('edit', $subject->id)
        ->assertSet('form.grade_scale_id', (string) $three->id)
        ->set('form.grade_scale_id', '')
        ->call('save')
        ->assertHasNoErrors();

    expect($subject->fresh()->grade_scale_id)->toBeNull();

    // A subject on a scale switched off since still shows it, marked.
    $grades->setSubjectScale($subject, $off->id);
    $page->call('edit', $subject->id)
        ->assertViewHas('scaleOptions', fn (array $options) => str_contains($options[(string) $off->id] ?? '', '(inactive)'));

    // A scale that is not there is refused on its box.
    $page->set('form.grade_scale_id', '99999')
        ->call('save')
        ->assertHasErrors('form.grade_scale_id');

    expect($subject->fresh()->grade_scale_id)->toBe($off->id);
});

it('will not let somebody who only manages subjects decide marks or grade', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    // Not from the list...
    Livewire::actingAs($this->coordinator)
        ->test(SubjectMaster::class)
        ->call('setResult', $subject->id, 'MARKS_OR_GRADE')
        ->assertForbidden();

    // ...and not by sending it with an edit either: the rest saves, the result stays.
    Livewire::actingAs($this->coordinator)
        ->test(SubjectMaster::class)
        ->call('edit', $subject->id)
        ->set('form.name', 'General Science')
        ->set('form.result_code', 'MARKS_OR_GRADE')
        ->set('form.grade_scale_id', (string) app(GradeScaleService::class)->createFromTemplate('percentage-five')->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($subject->fresh()->name)->toBe('General Science')
        ->and($subject->fresh()->result_as)->toBe('MARKS')
        ->and($subject->fresh()->grade_scale_id)->toBeNull();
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
        ->assertSee('1 of '.SchoolClass::count().' classes')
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

it('asks for the pass marks "Examined as" calls for, as numbers', function () {
    $lists = app(LookupCatalogue::class);
    $code = fn (string $type) => $lists->firstMappedTo('subject_exam_type', $type);

    $form = Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        // Theory only: the theory's box, named as such.
        ->set('form.exam_type_code', $code('THEORY'))
        ->assertSee('Theory pass marks')
        ->assertDontSee('Practical pass marks')
        // Both: a box for each part.
        ->set('form.exam_type_code', $code('BOTH'))
        ->assertSee('Theory pass marks')
        ->assertSee('Practical pass marks')
        // Practical only: the practical's box alone.
        ->set('form.exam_type_code', $code('PRACTICAL'))
        ->assertSee('Practical pass marks')
        ->assertDontSee('Theory pass marks')
        ->assertSeeHtml('name="form.practical_pass_marks"')
        ->assertDontSeeHtml('name="form.theory_pass_marks"')
        // Not ticked to decide a pass: no boxes at all.
        ->set('form.decides_pass', false)
        ->assertDontSeeHtml('name="form.practical_pass_marks"');

    // Saved as numbers.
    $form->set('form', subjectForm(['exam_type_code' => $code('BOTH'), 'decides_pass' => true, 'theory_pass_marks' => '23', 'practical_pass_marks' => '10']))
        ->call('save')
        ->assertHasNoErrors();

    $subject = Subject::first();
    expect($subject->theoryPassMarks())->toBe(23)
        ->and($subject->practicalPassMark())->toBe(10)
        ->and($subject->passesPartsSeparately())->toBeTrue()
        ->and($subject->subjectPassMarks())->toBe(33)
        ->and($subject->passLabel())->toBe('Theory 23 · Practical 10 to pass');
});

it('finds a subject by its name, short name or code', function () {
    $structure = app(AcademicStructureService::class);
    $structure->saveSubject(['code' => 'ENG', 'name' => 'English']);
    $structure->saveSubject(['code' => 'SOC_SCI', 'name' => 'Social Studies', 'short_name' => 'SSt']);
    $structure->saveSubject(['code' => 'MATH', 'name' => 'Mathematics']);

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->set('search', 'eng')
        ->assertSee('English')->assertDontSee('Mathematics')
        // By code, any case.
        ->set('search', 'soc_sci')
        ->assertSee('Social Studies')->assertDontSee('English')
        // By short name.
        ->set('search', 'sst')
        ->assertSee('Social Studies')
        ->set('search', 'zzz')
        ->assertSee('No match')
        ->set('search', '')
        ->assertSee('English')->assertSee('Mathematics');
});

it('opens a subject’s classes from its class count, and puts it on every class or none', function () {
    $second = SchoolClass::create(['school_id' => $this->classX->school_id, 'code' => 'Y', 'name' => 'Class Y', 'sequence' => 99]);
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');
    $subject = Subject::first();

    $screen = Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        // The count is a button that opens the drawer.
        ->assertSeeHtml('wire:click="select('.$subject->id.')"')
        ->call('select', $subject->id)
        ->assertSee('Classes that run')
        ->call('allClassesFor', true);

    expect($subject->schoolClasses()->count())->toBe(SchoolClass::count());

    $screen->call('allClassesFor', false);
    expect($subject->schoolClasses()->count())->toBe(0);

    $screen->call('closeClasses')->assertSet('subjectId', null);
    expect($second->exists)->toBeTrue();
});

it('shows who teaches each subject this session, with their class-sections', function () {
    $science = Subject::create(['school_id' => $this->school->id, 'code' => 'SCI', 'name' => 'Science', 'category' => 'SCHOLASTIC']);
    Subject::create(['school_id' => $this->school->id, 'code' => 'ART', 'name' => 'Art', 'category' => 'SCHOLASTIC']);
    $section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $teacher = Staff::factory()->create(['first_name' => 'Ravi', 'last_name' => 'Kumar']);

    SubjectTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => app(SchoolContext::class)->sessionId(),
        'school_class_id' => $this->classVI->id, 'section_id' => $section->id,
        'subject_id' => $science->id, 'staff_id' => $teacher->id,
    ]);

    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->assertSee('Teachers')
        ->assertSee('Not assigned')
        // Only the count is in the table; the popup names them.
        ->assertDontSee('Ravi Kumar')
        ->call('showTeachers', $science->id)
        ->assertSee('Teachers of Science')
        ->assertSee('Ravi Kumar')
        ->assertSee('Class VI A')
        ->call('closeTeachers')
        ->assertDontSee('Ravi Kumar')
        // A teacher's name finds the subjects they teach.
        ->set('search', 'ravi')
        ->assertSee('Science')->assertDontSee('Art')
        ->set('search', 'art')
        ->assertSee('Art')->assertDontSee('Ravi Kumar');
});

it('takes a dot or a hyphen in a subject code, and refuses any other symbol (owner 2026-11-12)', function () {
    $test = Livewire::actingAs($this->user)->test(SubjectMaster::class)->call('startAdding')
        ->set('form.name', 'Work Experience');

    foreach (['W/E', 'W E', 'W&E', 'W#E'] as $bad) {
        $test->set('form.code', $bad)->call('save')
            ->assertHasErrors(['form.code' => 'regex'])
            ->assertSee('A subject code is letters, digits, _ . and - only');
    }

    $test->set('form.code', 'W.E.')->call('save')->assertHasNoErrors();
    expect(Subject::where('code', 'W.E.')->exists())->toBeTrue();

    Livewire::actingAs($this->user)->test(SubjectMaster::class)->call('startAdding')
        ->set('form.name', 'Information Technology')
        ->set('form.code', 'IT-TH')
        ->call('save')
        ->assertHasNoErrors();
    expect(Subject::where('code', 'IT-TH')->exists())->toBeTrue();
});

it('keeps who may enter a subject’s marks, ticked in the Teachers popup', function () {
    $science = Subject::create(['school_id' => $this->school->id, 'code' => 'SCI', 'name' => 'Science', 'category' => 'SCHOLASTIC']);
    $section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $ravi = Staff::factory()->create(['first_name' => 'Ravi', 'last_name' => 'Kumar']);
    $stranger = Staff::factory()->create();
    SubjectTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => app(SchoolContext::class)->sessionId(),
        'school_class_id' => $this->classVI->id, 'section_id' => $section->id,
        'subject_id' => $science->id, 'staff_id' => $ravi->id,
    ]);
    $ticked = fn () => $science->markStaff()->pluck('staff.id')->all();

    $screen = Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('showTeachers', $science->id)
        ->assertSet('markStaff', [])
        // Only a teacher of the subject can be ticked.
        ->set('markStaff', [(string) $ravi->id, (string) $stranger->id])
        ->call('saveMarkStaff')
        ->assertSet('teachersId', null);
    expect($ticked())->toBe([$ravi->id]);

    // Cancel keeps nothing.
    $screen->call('showTeachers', $science->id)
        ->assertSet('markStaff', [(string) $ravi->id])
        ->set('markStaff', [])->call('closeTeachers');
    expect($ticked())->toBe([$ravi->id]);

    $screen->call('showTeachers', $science->id)->set('markStaff', [])->call('saveMarkStaff');
    expect($ticked())->toBe([]);

    // View only: the ticks show, saving is refused.
    $viewer = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'mark_viewer'], ['name' => 'Viewer', 'scope' => 'staff'])->id]);
    app(PermissionService::class)->setMany($viewer->role, ['subjects.manage'], true);
    Livewire::actingAs($viewer)->test(SubjectMaster::class)
        ->call('showTeachers', $science->id)
        ->assertSee('Ravi Kumar')->assertDontSee('save-mark-staff', false)
        ->set('markStaff', [(string) $ravi->id])->call('saveMarkStaff');
    expect($ticked())->toBe([]);
});

it('makes a subject normal or optional, and asks before its classes change', function () {
    $structure = app(AcademicStructureService::class);
    $optionalIn = fn (Subject $s, SchoolClass $c) => (bool) DB::table('class_subject')
        ->where('subject_id', $s->id)->where('school_class_id', $c->id)->value('is_optional');

    $form = Livewire::actingAs($this->user)->test(SubjectMaster::class)->call('startAdding')
        ->assertSee('Normal subject')->assertSee('Optional subject')->assertSet('form.is_elective', '0')
        ->set('form.name', 'Sanskrit')->set('form.code', 'SANS')->set('form.is_elective', '1')
        ->call('save')->assertHasNoErrors();
    $sanskrit = Subject::where('code', 'SANS')->firstOrFail();
    expect($sanskrit->is_elective)->toBeTrue();

    // A class it is put on gets it as a choice.
    $structure->assignSubject($this->classVI, $sanskrit);
    expect($optionalIn($sanskrit, $this->classVI))->toBeTrue();

    // To normal: asked first; Cancel changes nothing.
    $form->call('edit', $sanskrit->id)->assertSet('form.is_elective', '1')
        ->set('form.is_elective', '0')->call('save')
        ->assertSee('Make Sanskrit a normal subject?')
        ->call('cancelSave');
    expect($sanskrit->refresh()->is_elective)->toBeTrue()->and($optionalIn($sanskrit, $this->classVI))->toBeTrue();

    $form->call('save')->call('confirmSave')->assertHasNoErrors()->assertSet('showForm', false);
    expect($sanskrit->refresh()->is_elective)->toBeFalse()->and($optionalIn($sanskrit, $this->classVI))->toBeFalse();

    // And back; putting it on a class again does not undo what the class has.
    $form->call('edit', $sanskrit->id)->set('form.is_elective', '1')->call('save')
        ->assertSee('Make Sanskrit optional?')->call('confirmSave');
    expect($optionalIn($sanskrit, $this->classVI))->toBeTrue();

    app(StudentSubjectService::class)->setOptional($this->classVI, $sanskrit, false);
    $structure->assignSubject($this->classVI, $sanskrit);
    expect($optionalIn($sanskrit, $this->classVI))->toBeFalse();

    // A yes nobody was asked for does nothing.
    $form->call('edit', $sanskrit->id)->set('form.name', 'Changed')->call('confirmSave');
    expect($sanskrit->refresh()->name)->toBe('Sanskrit');
});

it('filters the list by how a subject is examined, and normal or optional', function () {
    $make = fn (string $code, string $name, string $type, bool $optional) => Subject::create([
        'school_id' => $this->school->id, 'code' => $code, 'name' => $name, 'category' => 'SCHOLASTIC', 'type' => $type, 'is_elective' => $optional,
    ]);
    $make('T1', 'Theoria', 'THEORY', false);
    $make('P1', 'Practica', 'PRACTICAL', true);
    $make('B1', 'Bothia', 'BOTH', true);
    $names = fn ($screen) => $screen->viewData('subjects')->pluck('name')->all();

    $screen = Livewire::actingAs($this->user)->test(SubjectMaster::class);
    expect($names($screen->set('examined', 'PRACTICAL')))->toBe(['Practica'])
        ->and($names($screen->set('examined', 'BOTH')))->toBe(['Bothia'])
        ->and($names($screen->set('subjectType', 'normal')))->toBe([]);
    $screen->assertSee('No subject fits these filters.')->call('clearFilters');
    expect($names($screen))->toHaveCount(3)
        ->and($names($screen->set('subjectType', 'optional')))->toBe(['Bothia', 'Practica'])
        ->and($names($screen->set('subjectType', 'nonsense')))->toHaveCount(3);
});

it('filters the list by result, Number or Grade, an old type as the one it shows as', function () {
    $make = fn (string $code, string $name, string $as) => Subject::create([
        'school_id' => $this->school->id, 'code' => $code, 'name' => $name, 'category' => 'SCHOLASTIC', 'type' => 'THEORY', 'result_as' => $as,
    ]);
    $make('N1', 'Numeria', 'MARKS');
    $make('G1', 'Gradia', 'MARKS_OR_GRADE');
    $make('G2', 'Oldgrade', 'GRADE');
    $names = fn ($screen) => $screen->viewData('subjects')->pluck('name')->sort()->values()->all();
    $codes = app(\App\Support\Exams\ResultTypes::class);
    $number = $codes->codeFor(null, 'MARKS');
    $grade = $codes->codeFor(null, 'MARKS_OR_GRADE');

    $screen = Livewire::actingAs($this->user)->test(SubjectMaster::class);
    expect($names($screen->set('resultFilter', $number)))->toBe(['Numeria'])
        ->and($names($screen->set('resultFilter', $grade)))->toBe(['Gradia', 'Oldgrade'])
        ->and($names($screen->set('resultFilter', 'nonsense')))->toHaveCount(3);
    $screen->set('resultFilter', $number)->call('clearFilters')->assertSet('resultFilter', '');
});
