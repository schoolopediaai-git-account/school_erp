<?php

use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Laravel\Sanctum\Sanctum;

/*
| The staff Results screen on the app without the Students permission
| (owner, 2026-12-13): GET /results/{setup}/filters and
| GET /results/{setup}/students, on `exams.results` alone.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();
    app(TeachingScope::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class 5', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class 6', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class 7', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    foreach ([$this->five, $this->six, $this->seven] as $class) {
        $class->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
        $class->sections()->attach($this->b->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    $this->setup = ResultSetup::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'name' => 'Term 1', 'report_title' => 'Term 1', 'generated_at' => '2026-09-20 10:00:00',
        'published_at' => '2026-09-21 10:00:00',
    ]);
    // Attached out of school order; Class 7 is not in this result.
    $this->setup->classes()->attach($this->six->id, ['school_id' => $this->school->id]);
    $this->setup->classes()->attach($this->five->id, ['school_id' => $this->school->id]);

    $enrol = function (string $first, ?string $roll, bool $rte = false) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Kumar',
            'admission_no' => 'ADM-'.$first, 'is_rte' => $rte,
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };
    $this->ten = $enrol('Tara', '10');
    $this->two = $enrol('Dev', '2', true);
    $this->noRoll = $enrol('Om', null);
    $this->left = $enrol('Gone', '3');
    Enrollment::query()->where('student_id', $this->left->id)->update(['status' => 'LEFT']);

    $this->result = Result::create([
        'school_id' => $this->school->id, 'result_setup_id' => $this->setup->id, 'student_id' => $this->two->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'obtained' => 450, 'max' => 500, 'percent' => 90, 'grade' => 'A1', 'rank' => 1,
        'status' => Result::PASS, 'subjects' => [],
    ]);

    $this->director = User::factory()->create(['role_id' => Role::where('code', 'director')->value('id')]);

    $teacherRole = Role::where('code', 'teacher')->firstOrFail();
    $this->teacher = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $teacherRole->id]);
    $staff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $this->teacher->id,
    ]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->b->id, 'staff_id' => $staff->id,
    ]);
});

it('asks for Results', function () {
    Sanctum::actingAs($this->director, ['students.view']);

    $this->getJson("/api/v1/results/{$this->setup->id}/filters")->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->getJson("/api/v1/results/{$this->setup->id}/students?class_id={$this->six->id}&section_id={$this->a->id}")->assertForbidden();
});

it('knows no result that is not published', function () {
    $this->setup->update(['published_at' => null]);
    Sanctum::actingAs($this->director, ['exams.results']);

    $this->getJson("/api/v1/results/{$this->setup->id}/filters")->assertNotFound();
    $this->getJson("/api/v1/results/{$this->setup->id}/students?class_id={$this->six->id}&section_id={$this->a->id}")->assertNotFound();
});

it('gives a Director the classes of the result in school order, every section, without Students', function () {
    Sanctum::actingAs($this->director, ['exams.results']);

    $this->getJson("/api/v1/results/{$this->setup->id}/filters")->assertOk()->assertExactJson(['data' => ['classes' => [
        ['id' => $this->five->id, 'name' => 'Class 5', 'sections' => [['id' => $this->a->id, 'name' => 'A'], ['id' => $this->b->id, 'name' => 'B']]],
        ['id' => $this->six->id, 'name' => 'Class 6', 'sections' => [['id' => $this->a->id, 'name' => 'A'], ['id' => $this->b->id, 'name' => 'B']]],
    ]]]);
});

it('lists the section on roll by roll number, each with their result or nulls', function () {
    Sanctum::actingAs($this->director, ['exams.results']);

    $this->getJson("/api/v1/results/{$this->setup->id}/students?class_id={$this->six->id}&section_id={$this->a->id}")
        ->assertOk()
        ->assertExactJson(['data' => [
            [
                'student_id' => $this->two->id, 'name' => 'Dev Kumar', 'roll_no' => '2', 'admission_no' => 'ADM-Dev', 'is_rte' => true,
                'result_id' => $this->result->id, 'percentage' => 90, 'grade' => 'A1', 'rank' => 1,
            ],
            [
                'student_id' => $this->ten->id, 'name' => 'Tara Kumar', 'roll_no' => '10', 'admission_no' => 'ADM-Tara', 'is_rte' => false,
                'result_id' => null, 'percentage' => null, 'grade' => null, 'rank' => null,
            ],
            [
                'student_id' => $this->noRoll->id, 'name' => 'Om Kumar', 'roll_no' => null, 'admission_no' => 'ADM-Om', 'is_rte' => false,
                'result_id' => null, 'percentage' => null, 'grade' => null, 'rank' => null,
            ],
        ]]);
});

it('asks for both class and section, and only ones the result covers', function () {
    Sanctum::actingAs($this->director, ['exams.results']);
    $url = "/api/v1/results/{$this->setup->id}/students";

    $this->getJson($url)->assertStatus(422)->assertJsonValidationErrors(['class_id', 'section_id']);
    $this->getJson($url.'?class_id='.$this->six->id)->assertStatus(422)->assertJsonValidationErrors('section_id');
    $this->getJson($url.'?class_id=abc&section_id='.$this->a->id)->assertStatus(422)->assertJsonValidationErrors('class_id');
    $this->getJson($url.'?class_id='.$this->seven->id.'&section_id='.$this->a->id)->assertStatus(422);
});

it('narrows a teacher to the sections they are class teacher of', function () {
    Sanctum::actingAs($this->teacher, ['exams.results']);

    $this->getJson("/api/v1/results/{$this->setup->id}/filters")->assertOk()->assertExactJson(['data' => ['classes' => [
        ['id' => $this->six->id, 'name' => 'Class 6', 'sections' => [['id' => $this->b->id, 'name' => 'B']]],
    ]]]);

    $this->getJson("/api/v1/results/{$this->setup->id}/students?class_id={$this->six->id}&section_id={$this->a->id}")->assertForbidden();
    $this->getJson("/api/v1/results/{$this->setup->id}/students?class_id={$this->six->id}&section_id={$this->b->id}")
        ->assertOk()->assertExactJson(['data' => []]);
});
