<?php

use App\Http\Requests\StudentRequest;
use App\Livewire\Students\BulkEdit;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentBulkEditService;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
| Students -> Bulk edit (owner, 2026-12-08): many students' details changed
| on one grid, each row saved through StudentService as Edit saves it, and
| every change in the activity log.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->old = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false]);
    $this->session = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    foreach ([$this->six, $this->seven] as $class) {
        foreach ([$this->a, $this->b] as $section) {
            $class->sections()->attach($section->id, ['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'is_active' => true]);
        }
    }

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();
    app(TeachingScope::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->admitBulk = fn (string $first, SchoolClass $class, Section $section, string $mobile) => app(StudentService::class)->admit(StudentRequest::withEmergencyFromParent([
        'admission_date' => '2026-04-01',
        'admission_type_code' => 'NEW',
        'school_class_id' => $class->id,
        'section_id' => $section->id,
        'first_name' => $first,
        'last_name' => 'Sharma',
        'dob' => '2014-06-11',
        'gender' => 'M',
        'category_code' => 'OBC',
        'father_name' => "{$first} Father",
        'father_mobile' => $mobile,
        'mother_name' => "{$first} Mother",
        'permanent_address' => '14 Rajouri Garden',
        'permanent_city' => 'New Delhi',
        'permanent_district_id' => builtInDistrictId('DL', 'West Delhi'),
        'permanent_state_code' => 'DL',
        'permanent_pin' => '110027',
        'emergency_source' => 'FATHER',
        'emergency_relationship' => 'FATHER',
        'status' => 'ACTIVE',
    ]), $this->admin->id);

    $this->riya = ($this->admitBulk)('Riya', $this->six, $this->a, '9810011111');
    $this->aman = ($this->admitBulk)('Aman', $this->six, $this->a, '9810022222');
    $this->kiran = ($this->admitBulk)('Kiran', $this->six, $this->b, '9810033333');
    $this->dev = ($this->admitBulk)('Dev', $this->seven, $this->a, '9810044444');

    // Last year's only: not on this session's roll.
    $this->gone = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Gone', 'last_name' => 'Away', 'admission_no' => 'OLD-1']);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->old->id, 'student_id' => $this->gone->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE']);
});

it('is forbidden without the bulk edit permission', function () {
    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);

    $this->actingAs($clerk)->get(route('students.bulk-edit'))->assertForbidden();
    Livewire::actingAs($clerk)->test(BulkEdit::class)->assertForbidden();
});

it('opens for an admin', function () {
    $this->get(route('students.bulk-edit'))->assertOk()->assertSee('Bulk edit');
});

it('lists only this session\'s students of the picked class and section', function () {
    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->assertSee('Riya Sharma')->assertSee('Aman Sharma')->assertSee('Kiran Sharma')
        ->assertDontSee('Dev Sharma')->assertDontSee('Gone Away')
        ->set('section', $this->b->id)
        ->assertSee('Kiran Sharma')->assertDontSee('Riya Sharma');
});

it('empties the section when the class changes', function () {
    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('section', $this->a->id)
        ->set('class', $this->seven->id)
        ->assertSet('section', null);
});

it('keeps the chosen columns known, with a state bringing its district', function () {
    Livewire::test(BulkEdit::class)
        ->set('fields', ['first_name', 'nonsense', 'permanent_state_code'])
        ->assertSet('fields', ['first_name', 'permanent_state_code', 'permanent_district_id']);
});

it('draws only the ticked columns, and Show all / Hide all switch them', function () {
    $page = Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('fields', ['first_name'])
        ->assertSeeHtml("values.{$this->riya->id}.first_name")
        ->assertDontSeeHtml("values.{$this->riya->id}.dob")
        ->assertDontSeeHtml("values.{$this->riya->id}.father_occupation");

    $page->call('showAllColumns')
        ->assertSeeHtml("values.{$this->riya->id}.father_occupation")
        ->assertSeeHtml("values.{$this->riya->id}.mother_qualification_code");
    expect($page->get('fields'))->toHaveCount(count(StudentBulkEditService::fields()));

    $page->call('hideAllColumns')->assertSet('fields', [])
        ->assertDontSeeHtml("values.{$this->riya->id}.first_name");
});

it('remembers the columns for the next visit', function () {
    Livewire::test(BulkEdit::class)->set('fields', ['dob', 'blood_group']);

    Livewire::test(BulkEdit::class)->assertSet('fields', ['dob', 'blood_group']);
});

it('keeps a column with an unsaved change when Hide all is pressed', function () {
    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('fields', ['first_name', 'dob'])
        ->set("values.{$this->riya->id}.first_name", 'Riyaa')
        ->call('hideAllColumns')
        ->assertSet('fields', ['first_name']);
});

it('moves a student to another section of the class, and the log records it on the enrolment', function () {
    $from = ActivityLog::max('id') ?? 0;

    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('fields', ['section_id'])
        ->set("values.{$this->riya->id}.section_id", (string) $this->b->id)
        ->call('save')
        ->assertHasNoErrors();

    $enrolment = $this->riya->fresh()->currentEnrollment;
    expect($enrolment->section_id)->toBe($this->b->id);

    $log = ActivityLog::where('id', '>', $from)->where('subject_type', 'Enrollment')->where('subject_id', $enrolment->id)->first();
    expect($log)->not->toBeNull()
        ->and(array_keys($log->changed_fields))->toContain('section_id');
});

it('saves a parent detail the form does not ask for to the family guardian', function () {
    $qualification = app(LookupCatalogue::class)->codes('qualification')[0] ?? null;

    $page = Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('fields', ['father_occupation', 'father_qualification_code', 'mother_annual_income'])
        ->set("values.{$this->riya->id}.father_occupation", 'Teacher')
        ->set("values.{$this->riya->id}.mother_annual_income", '250000');

    if ($qualification) {
        $page->set("values.{$this->riya->id}.father_qualification_code", $qualification);
    }

    $page->call('save')->assertHasNoErrors();

    $riya = $this->riya->fresh(['father', 'mother']);
    expect($riya->father->occupation)->toBe('Teacher')
        ->and((float) $riya->mother->annual_income)->toBe(250000.0);

    if ($qualification) {
        expect($riya->father->qualification_code)->toBe($qualification);
    }

    expect(array_keys(ActivityLog::where('subject_type', 'Guardian')->where('subject_id', $riya->father->id)->latest('id')->first()->changed_fields))
        ->toContain('occupation');
});

it('refuses a parent Aadhaar that is not 12 digits', function () {
    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('fields', ['father_aadhaar'])
        ->set("values.{$this->riya->id}.father_aadhaar", '1234')
        ->call('save')
        ->assertHasErrors(["values.{$this->riya->id}.father_aadhaar"]);
});

it('saves two changed students and leaves the others untouched', function () {
    $amanBefore = $this->aman->fresh()->getAttributes();

    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('fields', ['first_name', 'dob', 'roll_no'])
        ->set("values.{$this->riya->id}.first_name", 'Riyaa')
        ->set("values.{$this->kiran->id}.dob", '2014-01-02')
        ->set("values.{$this->kiran->id}.roll_no", '12')
        ->call('askSave')
        ->assertSet('confirmingSave', true)
        ->assertSee('Save changes for 2 students?')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('outcome', ['saved' => 2, 'failed' => 0]);

    expect($this->riya->fresh()->first_name)->toBe('Riyaa')
        ->and($this->kiran->fresh()->dob->toDateString())->toBe('2014-01-02')
        ->and($this->kiran->fresh()->currentEnrollment->roll_no)->toBe('12');

    $after = $this->aman->fresh()->getAttributes();
    unset($after['updated_at'], $amanBefore['updated_at']);
    expect($after)->toEqual($amanBefore);
});

it('says nothing changed and opens no box when nothing was typed', function () {
    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->call('askSave')
        ->assertSet('confirmingSave', false);
});

it('shows a bad row\'s mistake under its box and still saves the good row', function () {
    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('fields', ['admission_no', 'dob'])
        ->set("values.{$this->riya->id}.dob", now()->addDays(3)->toDateString())
        ->set("values.{$this->kiran->id}.admission_no", $this->aman->admission_no)
        ->set("values.{$this->aman->id}.dob", '2013-05-05')
        ->call('save')
        ->assertHasErrors(["values.{$this->riya->id}.dob", "values.{$this->kiran->id}.admission_no"])
        ->assertHasNoErrors(["values.{$this->aman->id}.dob"])
        ->assertSet('outcome', ['saved' => 1, 'failed' => 2]);

    expect($this->aman->fresh()->dob->toDateString())->toBe('2013-05-05')
        ->and($this->riya->fresh()->dob->toDateString())->toBe('2014-06-11')
        ->and($this->kiran->fresh()->admission_no)->not->toBe($this->aman->admission_no);
});

it('logs the changed student, with the field, and nobody else', function () {
    $from = ActivityLog::max('id') ?? 0;

    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('fields', ['first_name', 'blood_group'])
        ->set("values.{$this->riya->id}.first_name", 'Riyaa')
        ->call('save');

    $rows = ActivityLog::where('id', '>', $from)->where('subject_type', 'Student')->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->subject_id)->toBe($this->riya->id)
        ->and(array_keys($rows->first()->changed_fields))->toContain('first_name')
        ->and(array_keys($rows->first()->changed_fields))->not->toContain('blood_group_id');
});

it('changes the family\'s guardian when the father\'s mobile is changed on the grid', function () {
    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('fields', ['father_mobile'])
        ->set("values.{$this->riya->id}.father_mobile", '9876500000')
        ->call('save')
        ->assertHasNoErrors();

    $father = Guardian::where('family_id', $this->riya->fresh()->family_id)
        ->where('relationship_id', app(LookupCatalogue::class)->id('relationship', 'FATHER'))->first();

    expect($father->mobile)->toBe('9876500000')
        // The emergency contact was the father: it follows him, as on Edit.
        ->and($this->riya->fresh()->emergency_mobile)->toBe('9876500000');

    expect(ActivityLog::where('subject_type', 'Guardian')->where('subject_id', $father->id)->latest('id')->first()?->changed_fields)
        ->toHaveKey('mobile');
});

it('refuses a section the class does not run, under its box', function () {
    $eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $c = Section::create(['school_id' => $this->school->id, 'name' => 'C']);
    $eight->sections()->attach($c->id, ['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'is_active' => true]);

    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set('fields', ['section_id'])
        ->set("values.{$this->riya->id}.section_id", (string) $c->id)
        ->call('save')
        ->assertHasErrors(["values.{$this->riya->id}.section_id"]);

    expect($this->riya->fresh()->currentEnrollment->section_id)->toBe($this->a->id);
});

it('never lets the page set what a row was loaded with', function () {
    Livewire::test(BulkEdit::class)
        ->set('class', $this->six->id)
        ->set("original.{$this->gone->id}.first_name", 'x');
})->throws(CannotUpdateLockedPropertyException::class);
