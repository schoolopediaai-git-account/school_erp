<?php

use App\Livewire\Attendance\StudentAttendance;
use App\Livewire\Dashboard;
use App\Livewire\ParentList;
use App\Livewire\StudentForm;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| A teacher sees the students of the classes they teach - as class teacher or
| subject teacher, this session - and nobody else's, on every screen and over
| the API. The office and the heads see every class.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    foreach ([$this->six, $this->seven] as $class) {
        foreach ([$this->a, $this->b] as $section) {
            $class->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
        }
    }

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $enrol = function (SchoolClass $class, Section $section, string $first) {
        $family = Family::create(['school_id' => $this->school->id, 'code' => 'P-'.$first]);
        $student = Student::factory()->create(['school_id' => $this->school->id, 'family_id' => $family->id, 'first_name' => $first, 'last_name' => 'Pupil']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $class->id, 'section_id' => $section->id,
            'roll_no' => 1, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol($this->six, $this->a, 'Aarav');     // VI A - hers
    $this->bela = $enrol($this->six, $this->b, 'Bela');       // VI B - not hers
    $this->chirag = $enrol($this->seven, $this->a, 'Chirag'); // VII A - not hers

    $this->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    // Beyond View (the default), so the form's class rule can be seen at work.
    foreach (['students.view:add', 'students.view:edit'] as $ability) {
        UserAbility::create(['user_id' => $this->teacher->id, 'ability' => $ability, 'granted' => true]);
    }
    app(RoleAbilities::class)->forget();
    $this->staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'first_name' => 'Jyoti', 'last_name' => 'Verma']);

    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $this->staff->id,
    ]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
});

it('shows a teacher only the students of the class-section she teaches', function () {
    Livewire::actingAs($this->teacher)->test(StudentList::class)
        ->assertSee('Aarav')
        ->assertDontSee('Bela')
        ->assertDontSee('Chirag')
        ->assertSee('Students of your class only');
});

it('shows the office every class', function () {
    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->assertSee('Aarav')->assertSee('Bela')->assertSee('Chirag');
});

it('shows a clerk every class on the pages they are given, without See every class', function () {
    $role = Role::where('code', 'clerk')->first();
    app(PermissionService::class)->setMany($role, ['students.view', 'students.view:edit', 'attendance.mark', 'parents.view'], true);
    app(PermissionService::class)->setMany($role, [TeachingScope::ALL], false);

    $clerk = User::factory()->create(['role_id' => $role->id]);
    Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $clerk->id]);

    expect(Abilities::allows($clerk, TeachingScope::ALL))->toBeFalse();

    Livewire::actingAs($clerk)->test(StudentList::class)
        ->assertSee('Aarav')->assertSee('Bela')->assertSee('Chirag')
        ->assertDontSee('Students of your class only');

    Livewire::actingAs($clerk)->test(ParentList::class)
        ->assertSee('Aarav')->assertSee('Bela')->assertSee('Chirag');

    Livewire::actingAs($clerk)->test(StudentAttendance::class)
        ->assertViewHas('classOptions', [$this->six->id => 'Class VI', $this->seven->id => 'Class VII']);

    $this->actingAs($clerk)->get(route('students.edit', $this->bela))->assertOk();
    Sanctum::actingAs($clerk, ['students.view']);
    $this->getJson('/api/v1/students/'.$this->bela->id)->assertOk();
});

it('still keeps a clerk out of a page they were not given', function () {
    $role = Role::where('code', 'clerk')->first();
    app(PermissionService::class)->setMany($role, ['students.view'], false);
    $clerk = User::factory()->create(['role_id' => $role->id]);

    $this->actingAs($clerk)->get(route('students.index'))->assertForbidden();
});

it('holds a class teacher to their own class, and a parent or a role-less login to nobody', function () {
    $scope = app(TeachingScope::class);
    $classTeacher = User::factory()->create(['role_id' => Role::where('code', 'class_teacher')->value('id')]);
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    $noRole = User::factory()->create(['role_id' => null]);

    expect($scope->seesEverything($classTeacher))->toBeFalse()
        ->and($scope->seesEverything($parent))->toBeFalse()
        ->and($scope->seesEverything($noRole))->toBeFalse();
});

it('gives a teacher every class once See every class is ticked for them', function () {
    UserAbility::create(['user_id' => $this->teacher->id, 'ability' => TeachingScope::ALL, 'granted' => true]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($this->teacher)->test(StudentList::class)
        ->assertSee('Aarav')->assertSee('Bela')->assertSee('Chirag');
});

it('keeps another class’s student out of the side panel, the edit form and the documents', function () {
    Livewire::withQueryParams(['student' => $this->bela->id])
        ->actingAs($this->teacher)->test(StudentList::class)
        ->assertDontSee('Bela');

    $this->actingAs($this->teacher)->get(route('students.edit', $this->bela))->assertForbidden();
    $this->actingAs($this->teacher)->get(route('students.edit', $this->aarav))->assertOk();
});

it('lets her admit a student only into a class she teaches', function () {
    $options = Livewire::actingAs($this->teacher)->test(StudentForm::class)->instance()->options();

    expect($options['classes'])->toBe([$this->six->id => 'Class VI']);
});

it('does not give a subject teacher the students of the class they teach a subject in', function () {
    SubjectTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->seven->id, 'section_id' => null,
        'subject_id' => Subject::create(['school_id' => $this->school->id, 'code' => 'MATH', 'name' => 'Mathematics', 'category' => 'SCHOLASTIC'])->id,
        'staff_id' => $this->staff->id,
    ]);

    Livewire::actingAs($this->teacher)->test(StudentList::class)
        ->assertSee('Aarav')->assertDontSee('Chirag')->assertDontSee('Bela');

    $this->actingAs($this->teacher)->get(route('students.edit', $this->chirag))->assertForbidden();
});

it('lets a subject teacher touch only their own subject, in every section of a class named as a whole', function () {
    $math = Subject::create(['school_id' => $this->school->id, 'code' => 'MATH', 'name' => 'Mathematics', 'category' => 'SCHOLASTIC']);
    $hindi = Subject::create(['school_id' => $this->school->id, 'code' => 'HIN', 'name' => 'Hindi', 'category' => 'SCHOLASTIC']);
    SubjectTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->seven->id, 'section_id' => null,
        'subject_id' => $math->id, 'staff_id' => $this->staff->id,
    ]);
    $scope = app(TeachingScope::class);

    expect($scope->allowsSubject($this->teacher, $this->seven->id, $this->a->id, $math->id))->toBeTrue()
        ->and($scope->allowsSubject($this->teacher, $this->seven->id, $this->b->id, $math->id))->toBeTrue()
        ->and($scope->allowsSubject($this->teacher, $this->seven->id, $this->a->id, $hindi->id))->toBeFalse()
        ->and($scope->allowsSubject($this->teacher, $this->seven->id, $this->a->id, null))->toBeFalse()
        // Her own class: every subject, and work with no subject.
        ->and($scope->allowsSubject($this->teacher, $this->six->id, $this->a->id, $hindi->id))->toBeTrue()
        ->and($scope->allowsSubject($this->teacher, $this->six->id, $this->a->id, null))->toBeTrue()
        ->and($scope->allowsSubject($this->teacher, $this->six->id, $this->b->id, $math->id))->toBeFalse();
});

it('shows nobody to a teacher who teaches nothing this session', function () {
    ClassTeacher::query()->delete();
    app(TeachingScope::class)->forget();

    Livewire::actingAs($this->teacher)->test(StudentList::class)
        ->assertDontSee('Aarav')->assertDontSee('Bela');
});

it('shows only the parents of her own students', function () {
    Livewire::actingAs($this->teacher)->test(ParentList::class)
        ->assertSee('Aarav')->assertDontSee('Bela')->assertDontSee('Chirag');
});

it('offers only her classes on the attendance register, and will not open another', function () {
    Livewire::actingAs($this->teacher)->test(StudentAttendance::class)
        ->assertViewHas('classOptions', [$this->six->id => 'Class VI'])
        ->set('classId', $this->six->id)
        ->assertViewHas('sectionOptions', [$this->a->id => 'A'])
        ->set('sectionId', $this->b->id)
        ->assertViewHas('class', null);

    Livewire::withQueryParams(['class' => $this->six->id, 'section' => $this->a->id])
        ->actingAs($this->teacher)->test(StudentAttendance::class)
        ->assertViewHas('class', fn ($class) => $class?->id === $this->six->id)
        ->assertSee('Aarav');
});

it('counts only her students on the dashboard', function () {
    Livewire::actingAs($this->teacher)->test(Dashboard::class)
        ->assertViewHas('stats', fn (array $stats) => $stats[0]['value'] === '1');

    Livewire::actingAs($this->admin)->test(Dashboard::class)
        ->assertViewHas('stats', fn (array $stats) => $stats[0]['value'] === '3');
});

it('holds the same rule over the API', function () {
    Sanctum::actingAs($this->teacher, ['students.view', 'attendance.mark']);

    $names = collect($this->getJson('/api/v1/students')->assertOk()->json('data'))->pluck('name.full')->join(' ');
    expect($names)->toContain('Aarav')->not->toContain('Bela')->not->toContain('Chirag');

    $this->getJson('/api/v1/students/'.$this->bela->id)->assertForbidden();
    $this->getJson('/api/v1/students/'.$this->aarav->id)->assertOk();

    $this->getJson('/api/v1/attendance/section?class=VI&section=B&date=2026-09-09')->assertForbidden();
    $this->getJson('/api/v1/attendance/section?class=VI&section=A&date=2026-09-09')->assertOk();
});

it('follows a change of class teacher at once', function () {
    ClassTeacher::query()->first()->update(['section_id' => $this->b->id]);

    Livewire::actingAs($this->teacher)->test(StudentList::class)
        ->assertSee('Bela')->assertDontSee('Aarav');
});
