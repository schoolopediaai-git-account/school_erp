<?php

use App\Livewire\Academics\OptionalSubjects;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamMark;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentDroppedSubject;
use App\Models\StudentSubject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\PermissionService;
use App\Services\StudentSubjectService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Database\Seeders\SchoolSeeder;
use Livewire\Livewire;

/*
| Optional subjects: what a class offers, what each student chose, and the two
| rules that hold it together - a student only chooses what their own class
| offers, and one subject from each group.
*/

beforeEach(function () {
    $this->seed(SchoolSeeder::class);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->picker = app(StudentSubjectService::class);
    $structure = app(AcademicStructureService::class);

    $this->class = SchoolClass::create(['code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->other = SchoolClass::create(['code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->a = Section::create(['name' => 'A']);
    $this->b = Section::create(['name' => 'B']);
    $structure->assignSection($this->class, $this->a);
    $structure->assignSection($this->class, $this->b);
    $structure->assignSection($this->other, $this->a);

    $this->maths = $structure->saveSubject(['code' => 'MATH', 'name' => 'Mathematics', 'type' => 'THEORY']);
    $this->sanskrit = $structure->saveSubject(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY']);
    $this->french = $structure->saveSubject(['code' => 'FR', 'name' => 'French', 'type' => 'THEORY']);
    $this->music = $structure->saveSubject(['code' => 'MUS', 'name' => 'Music', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);

    foreach ([$this->maths, $this->sanskrit, $this->french, $this->music] as $subject) {
        $structure->assignSubject($this->class, $subject);
    }

    $structure->assignSubject($this->other, $this->maths);

    // A choice of one, and a subject anybody may add on its own.
    $this->picker->setOptional($this->class, $this->sanskrit, true, 'Third language');
    $this->picker->setOptional($this->class, $this->french, true, 'Third language');
    $this->picker->setOptional($this->class, $this->music, true);

    $enrol = function (string $first, SchoolClass $class, Section $section, int $roll) {
        $student = Student::factory()->create(['first_name' => $first]);
        Enrollment::create([
            'academic_session_id' => app(SchoolContext::class)->sessionId(),
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'section_id' => $section->id,
            'roll_no' => $roll,
            'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->asha = $enrol('Asha', $this->class, $this->a, 1);
    $this->bhim = $enrol('Bhim', $this->class, $this->a, 2);
    $this->chandra = $enrol('Chandra', $this->class, $this->b, 1);
    $this->dev = $enrol('Dev', $this->other, $this->a, 1);

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

it('reads what a class offers: a group to pick from, and a subject on its own', function () {
    $offer = $this->picker->optionsFor($this->class);

    expect($offer['groups']->keys()->all())->toBe(['Third language'])
        ->and($offer['groups']['Third language']->pluck('code')->all())->toBe(['SANS', 'FR'])
        ->and($offer['singles']->pluck('code')->all())->toBe(['MUS'])
        ->and($offer['core']->pluck('code')->all())->toBe(['MATH']);
});

it('replaces the pick inside a group and keeps the one outside it', function () {
    $this->picker->pick($this->asha, $this->sanskrit, $this->user->id);
    $this->picker->pick($this->asha, $this->music);

    expect(StudentSubject::where('student_id', $this->asha->id)->pluck('subject_id')->all())
        ->toEqualCanonicalizing([$this->sanskrit->id, $this->music->id]);

    // French is the same decision as Sanskrit, so it takes its place.
    $this->picker->pick($this->asha, $this->french);

    $now = StudentSubject::where('student_id', $this->asha->id)->get();

    expect($now->pluck('subject_id')->all())->toEqualCanonicalizing([$this->french->id, $this->music->id])
        ->and($now->firstWhere('subject_id', $this->french->id)->option_group)->toBe('Third language')
        // The class and section they were in are kept with the choice.
        ->and($now->firstWhere('subject_id', $this->french->id)->school_class_id)->toBe($this->class->id)
        ->and($now->firstWhere('subject_id', $this->french->id)->section_id)->toBe($this->a->id);
});

it('refuses a subject the student\'s class does not offer as optional', function () {
    expect(fn () => $this->picker->pick($this->dev, $this->french))
        ->toThrow(RuntimeException::class, 'not optional in Class V')
        ->and(fn () => $this->picker->pick($this->asha, $this->maths))
        ->toThrow(RuntimeException::class, 'not optional in Class VIII');
});

it('refuses two subjects from one group in a single save', function () {
    expect(fn () => $this->picker->choose($this->asha, [$this->sanskrit->id, $this->french->id]))
        ->toThrow(RuntimeException::class, 'one subject from Third language');

    expect(StudentSubject::count())->toBe(0);
});

it('says who has still to choose, and counts the split', function () {
    $this->picker->pick($this->asha, $this->sanskrit);
    $this->picker->pick($this->bhim, $this->french);

    $roster = $this->picker->roster($this->class, $this->a);

    expect($roster)->toHaveCount(2)
        ->and($roster->firstWhere('roll', 1)['done'])->toBeTrue()
        ->and($this->picker->counts($this->class, $this->a))->toBe([$this->sanskrit->id => 1, $this->french->id => 1]);

    // Section B has not chosen at all.
    $whole = $this->picker->roster($this->class, null);

    expect($whole)->toHaveCount(3)
        ->and($whole->where('done', false)->pluck('student.first_name')->all())->toBe(['Chandra'])
        ->and($whole->firstWhere('student.first_name', 'Chandra')['missing'])->toBe(['Third language']);

    $overview = $this->picker->overview()->firstWhere(fn ($row) => $row['class']->id === $this->class->id);

    expect($overview['students'])->toBe(3)
        ->and($overview['done'])->toBe(2)
        ->and($overview['pending'])->toBe(1);
});

it('gives the rest of a section a subject without touching those who chose', function () {
    $this->picker->pick($this->asha, $this->french);

    $given = $this->picker->pickForRest($this->class, $this->a, $this->sanskrit, $this->user->id);

    expect($given)->toBe(1)
        ->and($this->picker->counts($this->class, $this->a))->toBe([$this->sanskrit->id => 1, $this->french->id => 1])
        // Running it again has nothing left to do.
        ->and($this->picker->pickForRest($this->class, $this->a, $this->sanskrit))->toBe(0);
});

it('lists a student\'s subjects as the class core plus what they chose', function () {
    $this->picker->pick($this->asha, $this->french);
    $this->picker->pick($this->asha, $this->music);

    expect($this->picker->subjectsFor($this->asha)->pluck('code')->all())
        ->toEqualCanonicalizing(['MATH', 'FR', 'MUS']);
});

it('drops the choices when a subject stops being optional', function () {
    $this->picker->pick($this->asha, $this->sanskrit);
    $this->picker->pick($this->bhim, $this->sanskrit);

    $this->picker->setOptional($this->class, $this->sanskrit, false);

    expect(StudentSubject::where('subject_id', $this->sanskrit->id)->count())->toBe(0)
        ->and($this->picker->optionsFor($this->class)['core']->pluck('code')->all())->toEqualCanonicalizing(['MATH', 'SANS']);
});

it('moves the choices with a subject when its group is renamed', function () {
    $this->picker->pick($this->asha, $this->sanskrit);
    $this->picker->setOptional($this->class, $this->sanskrit, true, 'Languages');

    expect(StudentSubject::where('student_id', $this->asha->id)->value('option_group'))->toBe('Languages');
});

it('keeps optional subjects as their own menu entry', function () {
    $this->actingAs($this->user)
        ->get(route('academics.optionals'))
        ->assertOk()
        ->assertSee('Optional subjects');
});

it('shows a Stream column only where the class has streams this year', function () {
    $screen = Livewire::actingAs($this->user)->test(OptionalSubjects::class)
        ->set('classId', $this->class->id)->set('sectionId', $this->a->id)
        ->assertViewHas('showStream', false);

    $science = Lookup::create(['type' => 'stream', 'code' => 'SCI_TEST', 'name' => 'Sci-Bio']);
    Enrollment::where('student_id', $this->asha->id)->update(['stream_id' => $science->id]);

    $screen->call('$refresh')
        ->assertViewHas('showStream', true)
        ->assertSeeHtml('data-stream>Sci-Bio</td>');

    // Another class with no streams keeps its table as it was.
    $screen->set('classId', $this->other->id)->set('sectionId', $this->a->id)
        ->assertViewHas('showStream', false);
});

it('lists students only once a class and a section are picked', function () {
    Livewire::actingAs($this->user)->test(OptionalSubjects::class)
        ->assertSee('Select class')->assertDontSee('Asha')
        ->set('classId', $this->class->id)
        ->assertSet('sectionId', null)
        ->assertSee('Select section')->assertDontSee('Asha')
        ->set('sectionId', $this->a->id)
        ->assertSee('Asha')->assertSee('Bhim')->assertDontSee('Chandra')
        // Another class starts with no section.
        ->set('classId', $this->other->id)
        ->assertSet('sectionId', null)->assertDontSee('Asha');
});

it('gives one student more than one subject from the dropdown, and takes one off', function () {
    $taken = fn () => StudentSubject::where('student_id', $this->asha->id)->pluck('subject_id')->all();

    $screen = Livewire::actingAs($this->user)
        ->withQueryParams(['class' => $this->class->id, 'section' => $this->a->id])
        ->test(OptionalSubjects::class)
        ->assertDontSee('Set up the options')
        ->call('setSubject', $this->asha->id, $this->french->id, true)
        ->call('setSubject', $this->asha->id, $this->music->id, true);
    expect($taken())->toEqualCanonicalizing([$this->french->id, $this->music->id]);

    // Sanskrit and French are one choice: the new one takes its place.
    $screen->call('setSubject', $this->asha->id, $this->sanskrit->id, true);
    expect($taken())->toEqualCanonicalizing([$this->sanskrit->id, $this->music->id]);

    $screen->call('setSubject', $this->asha->id, $this->sanskrit->id, false);
    expect($taken())->toBe([$this->music->id]);

    // Not optional here, or not in the section on screen: nothing happens.
    $screen->call('setSubject', $this->asha->id, $this->maths->id, true)
        ->call('setSubject', $this->chandra->id, $this->music->id, true);
    expect(StudentSubject::count())->toBe(1);
});

it('lists who has which subject, of a section or the whole class', function () {
    $this->picker->pick($this->asha, $this->music);

    Livewire::actingAs($this->user)
        ->withQueryParams(['class' => $this->class->id])
        ->test(OptionalSubjects::class)
        ->assertSee('Select section')
        ->call('openTab', 'list')
        // Only those who have one.
        ->assertSee('Asha')->assertSee('Music')->assertDontSee('Bhim')->assertDontSee('Chandra')
        ->assertDontSee('setSubject(', false)
        ->set('sectionId', $this->b->id)
        ->assertDontSee('Asha')->assertSee('No student here has an optional subject yet.');
});

it('shows a viewer the subjects and changes nothing for them', function () {
    $this->picker->pick($this->asha, $this->music);

    $role = Role::where('code', 'vice_principal')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['academics.optionals', 'students.all'], true);
    app(PermissionService::class)->setMany($role, ['academics.optionals:edit'], false);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs(User::factory()->create(['role_id' => $role->id]))
        ->withQueryParams(['class' => $this->class->id, 'section' => $this->a->id])
        ->test(OptionalSubjects::class)
        ->assertSee('Music')->assertDontSee('setSubject(', false)
        ->call('setSubject', $this->bhim->id, $this->music->id, true);

    expect(StudentSubject::count())->toBe(1);
});

// ----------------------------------------------- normal subjects, one student

it('takes a normal subject off one student, and gives it back', function () {
    $codes = fn (Student $student) => $this->picker->subjectsFor($student->fresh())->pluck('code')->all();
    expect($codes($this->asha))->toBe(['MATH']);

    $screen = Livewire::actingAs($this->user)
        ->withQueryParams(['class' => $this->class->id, 'section' => $this->a->id])
        ->test(OptionalSubjects::class)
        ->assertSee('Normal subjects')->assertSee('Mathematics')->assertDontSee('Does not take')
        ->call('setNormal', $this->asha->id, $this->maths->id, false)
        ->assertSee('Does not take: Mathematics');

    expect($codes($this->asha))->toBe([])
        ->and($codes($this->bhim))->toBe(['MATH'])
        ->and(StudentDroppedSubject::sole()->dropped_by)->toBe($this->user->id);

    // Optional here, or a student of another section: nothing happens.
    $screen->call('setNormal', $this->asha->id, $this->music->id, false)
        ->call('setNormal', $this->chandra->id, $this->maths->id, false);
    expect(StudentDroppedSubject::count())->toBe(1);

    $screen->call('setNormal', $this->asha->id, $this->maths->id, true)->assertDontSee('Does not take');
    expect($codes($this->asha))->toBe(['MATH'])->and(StudentDroppedSubject::count())->toBe(0);
});

it('asks first when the student already has marks in the subject, and keeps them', function () {
    $exam = Exam::create(['academic_session_id' => app(SchoolContext::class)->sessionId(), 'name' => 'Half Yearly', 'code' => 'HY', 'kind' => 'TERM']);
    $part = ExamComponent::create(['exam_id' => $exam->id, 'school_class_id' => $this->class->id, 'title' => 'Written', 'source' => 'WRITTEN', 'marks' => 80]);
    ExamMark::create(['exam_id' => $exam->id, 'exam_component_id' => $part->id, 'school_class_id' => $this->class->id, 'section_id' => $this->a->id,
        'subject_id' => $this->maths->id, 'student_id' => $this->asha->id, 'marks' => 40]);

    $screen = Livewire::actingAs($this->user)
        ->withQueryParams(['class' => $this->class->id, 'section' => $this->a->id])
        ->test(OptionalSubjects::class)
        ->call('setNormal', $this->asha->id, $this->maths->id, false)
        ->assertSee('already has marks in Mathematics');
    expect(StudentDroppedSubject::count())->toBe(0);

    $screen->call('cancelDrop')->assertDontSee('already has marks');
    expect(StudentDroppedSubject::count())->toBe(0);

    $screen->call('setNormal', $this->asha->id, $this->maths->id, false)->call('confirmDrop')->assertDontSee('already has marks');
    expect(StudentDroppedSubject::count())->toBe(1)->and(ExamMark::count())->toBe(1);
});

it('shows normal subjects of a class that has no optional ones', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['class' => $this->other->id, 'section' => $this->a->id])
        ->test(OptionalSubjects::class)
        ->assertSee('Dev')->assertSee('Mathematics')
        ->assertSee('This section has no optional subjects.')
        ->assertDontSee('Choose subjects')
        ->call('openTab', 'list')
        ->assertSee('Dev')->assertSee('Mathematics')->assertDontSee('setNormal(', false);
});

it('lets nobody without the change permission touch normal subjects', function () {
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['academics.optionals', 'students.all'], true);
    app(PermissionService::class)->setMany($role, ['academics.optionals:edit'], false);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs(User::factory()->create(['role_id' => $role->id]))
        ->withQueryParams(['class' => $this->class->id, 'section' => $this->a->id])
        ->test(OptionalSubjects::class)
        ->assertSee('Mathematics')->assertDontSee('setNormal(', false)
        ->call('setNormal', $this->bhim->id, $this->maths->id, false);

    expect(StudentDroppedSubject::count())->toBe(0);
});

it('forgets who does not take a subject once it is optional or the student changes class', function () {
    $session = app(SchoolContext::class)->sessionId();
    $this->picker->setNormal($this->asha, $this->maths, false);
    $this->picker->setNormal($this->bhim, $this->maths, false);

    Enrollment::where('student_id', $this->bhim->id)->update(['school_class_id' => $this->other->id]);
    expect($this->picker->dropped($session))->toBe([$this->maths->id => [$this->asha->id => true]]);

    $this->picker->setOptional($this->class, $this->maths, true);
    expect($this->picker->dropped($session))->toBe([])
        ->and(fn () => $this->picker->setNormal($this->asha, $this->maths, false))->toThrow(RuntimeException::class, 'not a normal subject in Class VIII');
});
