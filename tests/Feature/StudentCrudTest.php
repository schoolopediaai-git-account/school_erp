<?php

use App\Livewire\StudentForm;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Livewire\Livewire;

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
    ]);

    $this->class = SchoolClass::create([
        'school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60,
    ]);
    $this->class2 = SchoolClass::create([
        'school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70,
    ]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->class->sections()->attach($this->section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->class2->sections()->attach($this->section->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();

    $this->user = User::factory()->create();
});

/** @return array<string, mixed> */
function validStudent(array $overrides = []): array
{
    return array_merge([
        'admission_date' => now()->toDateString(),
        'admission_type' => 'NEW',
        'school_class_id' => test()->class->id,
        'section_id' => test()->section->id,
        'first_name' => 'Aarav',
        'last_name' => 'Sharma',
        'dob' => '2014-06-11',
        'gender' => 'M',
        'category_code' => 'GEN',
        'nationality' => 'IN',
        'father_name' => 'Rakesh Sharma',
        'father_mobile' => '9810012345',
        'mother_name' => 'Sunita Sharma',
        'permanent_address' => '14 Rajouri Garden',
        'permanent_city' => 'New Delhi',
        'permanent_district' => 'West Delhi',
        'permanent_state' => 'Delhi',
        'permanent_pin' => '110027',
        'emergency_name' => 'Rakesh Sharma',
        'emergency_relationship' => 'FATHER',
        'emergency_mobile' => '9810012345',
        'status' => 'ACTIVE',
    ], $overrides);
}

it('keeps a guest out of the register and the form', function () {
    $this->get('/students')->assertRedirect('/login');
    $this->get('/students/create')->assertRedirect('/login');
});

it('admits a student with an enrolment and guardians in one go', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent())
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('students.index'));

    $student = Student::firstOrFail();

    expect($student->fullName())->toBe('Aarav Sharma')
        ->and($student->admission_no)->toMatch('/^\d{4}\/\d{4}$/')
        ->and($student->school_id)->toBe($this->school->id)
        // Class lives on the enrolment, never on the student (6.2).
        ->and($student->getAttributes())->not->toHaveKey('school_class_id')
        ->and($student->currentEnrollment->schoolClass->code)->toBe('VI')
        ->and($student->currentEnrollment->academic_session_id)->not->toBeNull()
        ->and($student->guardians)->toHaveCount(2)
        ->and($student->father->name)->toBe('Rakesh Sharma');
});

it('issues sequential admission numbers', function () {
    foreach (['Aarav', 'Diya', 'Ishaan'] as $name) {
        Livewire::actingAs($this->user)
            ->test(StudentForm::class)
            ->set('form', validStudent(['first_name' => $name]))
            ->call('save')
            ->assertHasNoErrors();
    }

    expect(Student::orderBy('id')->pluck('admission_no')->all())
        ->toBe(['2026/0001', '2026/0002', '2026/0003']);
});

it('refuses to save without the required fields', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', ['admission_type' => 'NEW'])
        ->call('save')
        ->assertHasErrors([
            'form.first_name' => 'required',
            'form.last_name' => 'required',
            'form.dob' => 'required',
            'form.gender' => 'required',
            'form.category_code' => 'required',
            'form.school_class_id' => 'required',
            'form.father_name' => 'required',
            'form.permanent_pin' => 'required',
            'form.emergency_mobile' => 'required',
        ]);

    expect(Student::count())->toBe(0);
});

it('refuses a future date of birth on the server, not only in the picker', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['dob' => now()->addDay()->toDateString()]))
        ->call('save')
        ->assertHasErrors(['form.dob' => 'before_or_equal']);
});

it('refuses a future TC date', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['tc_date' => now()->addMonth()->toDateString()]))
        ->call('save')
        ->assertHasErrors(['form.tc_date' => 'before_or_equal']);
});

it('demands the previous school and TC for a transfer', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['admission_type' => 'TRANSFER']))
        ->call('save')
        ->assertHasErrors(['form.prev_school_name', 'form.tc_number']);
});

it('demands a UDID once a student is marked CWSN', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['is_cwsn' => true]))
        ->call('save')
        ->assertHasErrors(['form.udid' => 'required_if']);
});

it('rejects a mobile number that is not Indian', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['father_mobile' => '1234567890']))
        ->call('save')
        ->assertHasErrors(['form.father_mobile' => 'regex']);
});

it('validates one step at a time on Continue', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form.school_class_id', '')
        ->call('next')
        ->assertHasErrors(['form.school_class_id'])
        // Step 2 fields are not the user's problem yet.
        ->assertHasNoErrors(['form.first_name'])
        ->assertSet('step', 1);
});

it('sends the user to the step that has the error', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['permanent_pin' => '']))
        ->call('save')
        ->assertHasErrors(['form.permanent_pin'])
        ->assertSet('step', 4);
});

it('loads an existing student into the form for editing', function () {
    $student = Student::factory()->create(['school_id' => $this->school->id]);

    Livewire::actingAs($this->user)
        ->test(StudentForm::class, ['student' => $student])
        ->assertSet('form.first_name', $student->first_name)
        ->assertSet('form.dob', $student->dob->toDateString());
});

it('updates a student without issuing a new admission number', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent())
        ->call('save');

    $student = Student::firstOrFail();
    $originalNumber = $student->admission_no;

    Livewire::actingAs($this->user)
        ->test(StudentForm::class, ['student' => $student])
        ->set('form.first_name', 'Aarush')
        ->set('form.school_class_id', $this->class2->id)
        ->call('save')
        ->assertHasNoErrors();

    $student->refresh();

    expect($student->first_name)->toBe('Aarush')
        ->and($student->admission_no)->toBe($originalNumber)
        ->and($student->currentEnrollment->schoolClass->code)->toBe('VII')
        ->and(Student::count())->toBe(1);
});

it('lists students and filters by search, class and status', function () {
    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Zoya', 'status' => 'ACTIVE']);
    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Kabir', 'status' => 'INACTIVE']);

    Livewire::actingAs($this->user)
        ->test(StudentList::class)
        ->assertSee('Zoya')
        ->assertSee('Kabir')
        ->set('search', 'Zoya')
        ->assertSee('Zoya')
        ->assertDontSee('Kabir')
        ->set('search', '')
        ->set('status', 'INACTIVE')
        ->assertSee('Kabir')
        ->assertDontSee('Zoya');
});

it('soft deletes a student rather than erasing them', function () {
    $student = Student::factory()->create(['school_id' => $this->school->id]);

    Livewire::actingAs($this->user)
        ->test(StudentList::class)
        ->call('confirmDelete', $student->id)
        ->call('delete');

    expect(Student::count())->toBe(0)
        // scope-exempt: proving the row survives the delete.
        ->and(Student::withTrashed()->count())->toBe(1);
});

it('scopes every student query to the school', function () {
    // R-7: MySQL has no row-level security, so the trait is the whole defence.
    $other = School::create(['name' => 'Another School', 'board_code' => 'ICSE']);

    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ours']);
    Student::factory()->create(['school_id' => $other->id, 'first_name' => 'Theirs']);

    expect(Student::count())->toBe(1)
        ->and(Student::first()->first_name)->toBe('Ours');
});

it('stamps school_id on create without being told', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent())
        ->call('save');

    expect(Student::firstOrFail()->school_id)->toBe($this->school->id);
});
