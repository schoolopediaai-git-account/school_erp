<?php

use App\Livewire\Settings\SchoolProfile;
use App\Livewire\StudentForm;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Family;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use Laravel\Sanctum\Sanctum;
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
        'admission_type_code' => 'NEW',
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
        'permanent_state_code' => 'DL',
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
        ->and($student->admission_no)->toMatch('/^\d{5}$/')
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
        ->toBe(['00001', '00002', '00003']);
});

it('refuses to save without the required fields', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', ['admission_type_code' => 'NEW'])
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
        ->set('form', validStudent(['admission_type_code' => 'TRANSFER']))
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

it('counts a step done only once its rules pass', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->assertSet('passed', [])
        ->set('form', validStudent())
        ->call('next')
        ->assertSet('passed', [1])
        // A jump forward has to pass the steps in between, and ticks each one.
        ->call('goToStep', 4)
        ->assertSet('step', 4)
        ->assertSet('passed', [1, 2, 3])
        ->assertSee('3/7 done')
        // Going back does not undo what already passed.
        ->call('previous')
        ->assertSet('passed', [1, 2, 3]);
});

it('ticks nothing on a new form, whatever step the address opens', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['step' => 7])
        ->test(StudentForm::class)
        // The address may open step 7, but being there is not having filled
        // in 1 to 6 - and nobody has typed anything, so no errors either.
        ->assertSet('step', 7)
        ->assertSet('passed', [])
        ->assertHasNoErrors()
        ->assertSee('0/7 done');
});

it('opens a complete record with every step done', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent())
        ->call('save');

    Livewire::actingAs($this->user)
        ->test(StudentForm::class, ['student' => Student::firstOrFail()])
        ->assertSet('passed', [1, 2, 3, 4, 5, 6, 7])
        ->assertSee('7/7 done');
});

it('takes the tick off a step that a save found an error on', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent())
        ->call('goToStep', 7)
        ->assertSet('passed', [1, 2, 3, 4, 5, 6])
        ->set('form.permanent_pin', '')
        ->call('save')
        ->assertHasErrors(['form.permanent_pin'])
        ->assertSet('step', 4)
        ->assertSet('passed', [1, 2, 3, 5, 6]);
});

it('uses a parent as the emergency contact without typing them twice', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        // A new admission starts on the father.
        ->assertSet('form.emergency_source', 'FATHER')
        ->set('form', validStudent([
            'emergency_source' => 'FATHER',
            'emergency_name' => '', 'emergency_relationship' => '', 'emergency_mobile' => '',
        ]))
        ->call('save')
        ->assertHasNoErrors();

    expect(Student::firstOrFail())
        ->emergency_name->toBe('Rakesh Sharma')
        ->emergency_mobile->toBe('9810012345')
        ->emergency_relationship->toBe('FATHER');
});

it('asks for a number when the mother is the emergency contact but has none', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent([
            'emergency_source' => 'MOTHER', 'mother_mobile' => '',
            'emergency_name' => '', 'emergency_relationship' => '', 'emergency_mobile' => '',
        ]))
        ->call('save')
        ->assertHasErrors(['form.emergency_mobile' => 'required'])
        ->assertSet('step', 4);

    expect(Student::count())->toBe(0);
});

it('opens an edit on the choice the saved contact was made with', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['emergency_source' => 'MOTHER', 'mother_mobile' => '9810098765']))
        ->call('save')
        ->assertHasNoErrors();

    Livewire::actingAs($this->user)
        ->test(StudentForm::class, ['student' => Student::firstOrFail()])
        ->assertSet('form.emergency_source', 'MOTHER')
        ->assertSet('form.emergency_mobile', '9810098765');

    // Somebody who is neither parent opens on "Someone else", details intact.
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent([
            'first_name' => 'Diya', 'emergency_source' => 'OTHER',
            'emergency_name' => 'Meera Kapoor', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9811122233',
        ]))
        ->call('save')
        ->assertHasNoErrors();

    Livewire::actingAs($this->user)
        ->test(StudentForm::class, ['student' => Student::where('first_name', 'Diya')->firstOrFail()])
        ->assertSet('form.emergency_source', 'OTHER')
        ->assertSet('form.emergency_name', 'Meera Kapoor');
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

// ------------------------------------------------------------------ siblings

/** A student already on the register, admitted through the service. */
function admittedSibling(array $overrides = []): Student
{
    return app(StudentService::class)->admit(validStudent($overrides), test()->user->id);
}

it('finds a brother or sister by the parent\'s mobile number, however it is typed', function () {
    $elder = admittedSibling();
    admittedSibling(['first_name' => 'Other', 'father_mobile' => '9999900000', 'emergency_mobile' => '9999900000', 'emergency_name' => 'Rakesh Sharma']);

    $service = app(StudentService::class);

    expect($service->findSiblings('+91 98100 12345')->pluck('id')->all())->toBe([$elder->id])
        ->and($service->findSiblings('9810012345', $elder->id))->toBeEmpty()
        ->and($service->findSiblings('98'))->toBeEmpty();
});

it('links a new admission to a sibling and copies the parents and address', function () {
    $elder = admittedSibling(['first_name' => 'Kabir', 'father_email' => 'rakesh@example.com']);

    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('step', 3)
        ->set('siblingSearch', '9810012345')
        ->call('searchSiblings')
        ->assertSee('Kabir Sharma')
        ->call('linkSibling', $elder->id)
        ->assertSet('form.father_name', 'Rakesh Sharma')
        ->assertSet('form.father_email', 'rakesh@example.com')
        ->assertSet('form.mother_name', 'Sunita Sharma')
        ->assertSet('form.permanent_pin', '110027')
        ->assertSet('form.permanent_state_code', 'DL')
        ->assertSet('form.sibling_ids', [$elder->id])
        // Only what is left is the child's own.
        ->set('form.admission_date', now()->toDateString())
        ->set('form.admission_type_code', 'NEW')
        ->set('form.school_class_id', $this->class2->id)
        ->set('form.first_name', 'Meera')
        ->set('form.last_name', 'Sharma')
        ->set('form.dob', '2016-02-01')
        ->set('form.gender', 'F')
        ->set('form.category_code', 'GEN')
        ->call('save')
        ->assertHasNoErrors();

    $younger = Student::where('first_name', 'Meera')->firstOrFail();

    expect($younger->family_id)->not->toBeNull()
        ->and($younger->family_id)->toBe($elder->fresh()->family_id)
        ->and($younger->father->mobile)->toBe('9810012345')
        ->and($younger->permanent_city)->toBe('New Delhi')
        ->and($elder->fresh()->siblings()->pluck('id')->all())->toBe([$younger->id]);
});

it('never overwrites what the clerk already typed when linking', function () {
    $elder = admittedSibling();

    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form.permanent_address', 'New flat, 2nd floor')
        ->call('linkSibling', $elder->id)
        ->assertSet('form.permanent_address', 'New flat, 2nd floor')
        ->assertSet('form.permanent_city', 'New Delhi');
});

it('brings the whole family in when linking to a child who already has siblings', function () {
    $service = app(StudentService::class);
    $first = admittedSibling(['first_name' => 'One']);
    $second = admittedSibling(['first_name' => 'Two', 'sibling_ids' => [$first->id]]);

    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->call('linkSibling', $second->id)
        ->assertSet('form.sibling_ids', fn ($ids) => collect($ids)->sort()->values()->all() === collect([$first->id, $second->id])->sort()->values()->all());

    $third = $service->admit(validStudent(['first_name' => 'Three', 'sibling_ids' => [$second->id, $first->id]]), $this->user->id);

    expect(Student::whereNotNull('family_id')->distinct()->pluck('family_id'))->toHaveCount(1)
        ->and($third->siblings()->pluck('first_name')->sort()->values()->all())->toBe(['One', 'Two']);
});

it('unlinks a sibling on edit and dissolves a family of one', function () {
    $elder = admittedSibling(['first_name' => 'Elder']);
    $younger = admittedSibling(['first_name' => 'Younger', 'sibling_ids' => [$elder->id]]);

    expect($younger->family_id)->not->toBeNull();

    Livewire::actingAs($this->user)
        ->test(StudentForm::class, ['student' => $younger])
        ->assertSet('form.sibling_ids', [$elder->id])
        ->call('unlinkSibling', $elder->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($younger->fresh()->family_id)->toBeNull()
        ->and($elder->fresh()->family_id)->toBeNull()
        ->and(Family::count())->toBe(0);
});

it('leaves the family alone when an update does not mention siblings', function () {
    $elder = admittedSibling(['first_name' => 'Elder']);
    $younger = admittedSibling(['first_name' => 'Younger', 'sibling_ids' => [$elder->id]]);

    app(StudentService::class)->update($younger, validStudent(['first_name' => 'Younger']), $this->user->id);

    expect($younger->fresh()->family_id)->toBe($elder->fresh()->family_id)->not->toBeNull();
});

it('shows brothers and sisters on the student panel, and opens theirs', function () {
    $elder = admittedSibling(['first_name' => 'Kabir']);
    $younger = admittedSibling(['first_name' => 'Meera', 'sibling_ids' => [$elder->id]]);

    Livewire::actingAs($this->user)
        ->test(StudentList::class)
        ->call('view', $younger->id)
        ->assertSee('Brothers and sisters')
        ->assertSee('Kabir Sharma')
        ->call('view', $elder->id)
        ->assertSee('Meera Sharma');
});

it('lists siblings on the student API record', function () {
    $elder = admittedSibling(['first_name' => 'Kabir']);
    $younger = admittedSibling(['first_name' => 'Meera', 'sibling_ids' => [$elder->id]]);

    Sanctum::actingAs($this->user, ['students.view']);

    $this->getJson("/api/v1/students/{$younger->id}")
        ->assertOk()
        ->assertJsonPath('data.siblings.0.id', $elder->id)
        ->assertJsonPath('data.siblings.0.name', 'Kabir Sharma');
});

// -------------------------------------------------------- admission numbers

it('puts the school\'s prefix on the admission number, five digits after it', function () {
    $this->school->update(['admission_prefix' => 'SPH']);
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->assertSee('SPH-00001')
        ->set('form', validStudent())
        ->call('save')
        ->assertHasNoErrors();

    expect(Student::sole()->admission_no)->toBe('SPH-00001');
});

it('counts on from the last number when the prefix changes, and ignores old shapes', function () {
    Student::factory()->create(['school_id' => $this->school->id, 'admission_no' => '2026/0099']);
    Student::factory()->create(['school_id' => $this->school->id, 'admission_no' => 'SPH-00041']);
    // A removed student's number is still spent.
    Student::factory()->create(['school_id' => $this->school->id, 'admission_no' => 'SPH-00042'])->delete();

    $this->school->update(['admission_prefix' => 'NEW']);
    app(SchoolContext::class)->forget();

    $student = app(StudentService::class)->admit(validStudent(), $this->user->id);

    expect($student->admission_no)->toBe('NEW-00043');
});

it('sets the prefix on School details, in capitals, and refuses a symbol', function () {
    Livewire::actingAs($this->user)
        ->test(SchoolProfile::class)
        ->set('form.admission_prefix', ' sph ')
        ->assertSee('SPH-00001')
        ->assertSee('SPH-MEM-00001')
        ->call('save')
        ->assertHasNoErrors()
        ->set('form.admission_prefix', 'sph-')
        ->call('save')
        ->assertHasErrors('form.admission_prefix');

    expect($this->school->fresh()->admission_prefix)->toBe('SPH');
});
