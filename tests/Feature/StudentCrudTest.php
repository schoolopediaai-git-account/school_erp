<?php

use App\Livewire\Settings\SchoolProfile;
use App\Livewire\StudentForm;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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

    // The office: every class (a teacher sees only their own - TeachingScope).
    $this->user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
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
        'permanent_district_id' => builtInDistrictId('DL', 'West Delhi'),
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
    $form = Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent())
        ->call('save')
        ->assertHasNoErrors();

    $student = Student::firstOrFail();

    // Straight on to the new record's Documents step, to upload them.
    $form->assertRedirect(route('students.edit', [$student, 'step' => 7]));

    Livewire::actingAs($this->user)
        ->withQueryParams(['step' => 7])
        ->test(StudentForm::class, ['student' => $student])
        ->assertSee('Upload document');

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

it('takes an old student admitted years ago, as long as they were born first', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['dob' => '2015-06-01', 'admission_date' => '2019-04-01']))
        ->call('save')
        ->assertHasNoErrors();

    expect(Student::firstOrFail()->admission_date->toDateString())->toBe('2019-04-01');

    // Admitted before they were born: both dates are checked, with a toast saying how to fix it.
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['first_name' => 'Riya', 'dob' => '2019-06-01', 'admission_date' => '2019-04-01']))
        ->call('save')
        ->assertHasErrors('form.dob')
        ->assertSee('The date of birth is after the date of admission')
        ->assertDispatched('toast', variant: 'error');
});

it('says why an admission date is refused, and what to do', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['admission_date' => now()->subYears(31)->toDateString()]))
        ->call('save')
        ->assertHasErrors(['form.admission_date' => 'after_or_equal'])
        ->assertSee('for an old student, enter the day they first joined this school')
        ->assertDispatched('toast', variant: 'error');

    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['admission_date' => now()->addYears(2)->toDateString()]))
        ->call('save')
        ->assertHasErrors(['form.admission_date' => 'before_or_equal'])
        ->assertSee('up to a year ahead');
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

it('demands a UDISE number once a student is marked CWSN', function () {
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

it('shows only RTE students, students with siblings, or students with a concession', function () {
    $lookups = app(LookupCatalogue::class);

    $elder = admittedSibling(['first_name' => 'Elder']);
    admittedSibling(['first_name' => 'Younger', 'sibling_ids' => [$elder->id]]);
    admittedSibling(['first_name' => 'Onlychild', 'father_mobile' => '9999900000', 'emergency_mobile' => '9999900000']);
    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ticked', 'is_rte' => true]);
    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Rtefee', 'concession_type_id' => $lookups->id('concession_type', 'RTE')]);
    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Staffward', 'concession_type_id' => $lookups->id('concession_type', 'STAFF_WARD')]);

    Livewire::actingAs($this->user)
        ->test(StudentList::class)
        ->set('list', 'RTE')
        ->assertSee('Ticked')->assertSee('Rtefee')
        ->assertDontSee('Staffward')->assertDontSee('Elder')
        ->set('list', 'SIBLINGS')
        ->assertSee('Elder')->assertSee('Younger')
        ->assertDontSee('Onlychild')->assertDontSee('Ticked')
        ->set('list', 'CONCESSION')
        ->assertSee('Rtefee')->assertSee('Staffward')
        ->assertDontSee('Ticked')->assertDontSee('Elder')
        ->call('clearFilters')
        ->assertSet('list', '')
        ->assertSee('Onlychild');
});

it('marks RTE students with a badge in the whole list, no filter needed', function () {
    $lookups = app(LookupCatalogue::class);
    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ticked', 'is_rte' => true]);
    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Rtefee', 'concession_type_id' => $lookups->id('concession_type', 'RTE')]);
    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Plain', 'is_rte' => false]);

    $html = Livewire::actingAs($this->user)->test(StudentList::class)->html();

    // One badge per RTE student, and none for the plain one.
    expect(substr_count($html, 'data-rte'))->toBe(2);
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

it('gives every admission a Parent ID, under the school\'s prefix', function () {
    $this->school->update(['admission_prefix' => 'SPH']);
    app(SchoolContext::class)->forget();

    $first = admittedSibling(['first_name' => 'One']);
    $other = admittedSibling(['first_name' => 'Other', 'father_mobile' => '9999900000']);

    expect($first->family->code)->toBe('SPH-PAR-00001')
        ->and($other->family->code)->toBe('SPH-PAR-00002');
});

it('finds parents by their mobile number, however it is typed - one result per family', function () {
    $elder = admittedSibling(['first_name' => 'Elder']);
    admittedSibling(['first_name' => 'Younger', 'sibling_ids' => [$elder->id]]);
    admittedSibling(['first_name' => 'Other', 'father_mobile' => '9999900000', 'emergency_mobile' => '9999900000', 'emergency_name' => 'Rakesh Sharma']);

    $service = app(StudentService::class);
    $found = $service->findFamilies('+91 98100 12345');

    expect($found)->toHaveCount(1)
        ->and($found->first()->id)->toBe($elder->family_id)
        ->and($found->first()->students->pluck('first_name')->all())->toBe(['Elder', 'Younger'])
        ->and($service->findFamilies($elder->family->code)->pluck('id')->all())->toBe([$elder->family_id])
        ->and($service->findFamilies('98'))->toBeEmpty();
});

it('shows the parent, not each child, in the search', function () {
    $elder = admittedSibling(['first_name' => 'Kabir']);
    admittedSibling(['first_name' => 'Meera', 'sibling_ids' => [$elder->id]]);

    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('step', 3)
        ->set('siblingSearch', '9810012345')
        ->call('searchSiblings')
        ->assertSee('Parent ID')
        ->assertSee($elder->fresh()->family->code)
        ->assertSee('Rakesh Sharma')
        ->assertSee('Sunita Sharma')
        ->assertSee('Kabir Sharma')
        ->assertSee('Meera Sharma')
        ->assertSeeHtml('linkFamily('.$elder->family_id.')');
});

it('links a new admission to a parent and copies the parents and address', function () {
    $elder = admittedSibling(['first_name' => 'Kabir', 'father_email' => 'rakesh@example.com']);
    $parentId = $elder->family_id;

    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('step', 3)
        ->call('linkFamily', $parentId)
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

    // The elder child's Parent ID is kept; no second one is made.
    expect($younger->family_id)->toBe($parentId)
        ->and($elder->fresh()->family_id)->toBe($parentId)
        ->and(Family::count())->toBe(1)
        ->and($younger->father->mobile)->toBe('9810012345')
        ->and($younger->permanent_city)->toBe('New Delhi')
        ->and($elder->fresh()->siblings()->pluck('id')->all())->toBe([$younger->id]);
});

it('never overwrites what the clerk already typed when linking', function () {
    $elder = admittedSibling();

    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form.permanent_address', 'New flat, 2nd floor')
        ->call('linkFamily', $elder->family_id)
        ->assertSet('form.permanent_address', 'New flat, 2nd floor')
        ->assertSet('form.permanent_city', 'New Delhi');
});

it('brings every child of the parent in when linking', function () {
    $service = app(StudentService::class);
    $first = admittedSibling(['first_name' => 'One']);
    $second = admittedSibling(['first_name' => 'Two', 'sibling_ids' => [$first->id]]);

    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->call('linkFamily', $second->family_id)
        ->assertSet('form.sibling_ids', fn ($ids) => collect($ids)->sort()->values()->all() === collect([$first->id, $second->id])->sort()->values()->all());

    $third = $service->admit(validStudent(['first_name' => 'Three', 'sibling_ids' => [$second->id, $first->id]]), $this->user->id);

    expect(Student::distinct()->pluck('family_id'))->toHaveCount(1)
        ->and($third->siblings()->pluck('first_name')->sort()->values()->all())->toBe(['One', 'Two']);
});

it('unlinks a sibling on edit: the one unlinked gets a Parent ID of their own', function () {
    $elder = admittedSibling(['first_name' => 'Elder']);
    $younger = admittedSibling(['first_name' => 'Younger', 'sibling_ids' => [$elder->id]]);
    $shared = $younger->family_id;

    Livewire::actingAs($this->user)
        ->test(StudentForm::class, ['student' => $younger])
        ->assertSet('form.sibling_ids', [$elder->id])
        ->call('unlinkSibling', $elder->id)
        ->call('save')
        ->assertHasNoErrors();

    // The one unlinked moves to a Parent ID of their own; the elder keeps
    // the one the office already knows.
    expect($elder->fresh()->family_id)->toBe($shared)
        ->and($younger->fresh()->family_id)->not->toBeNull()->not->toBe($shared)
        ->and(Family::count())->toBe(2);

    // The same from the other side: a child who leaves on their own goes,
    // the rest stay.
    $third = admittedSibling(['first_name' => 'Third', 'sibling_ids' => [$elder->id]]);
    app(StudentService::class)->update($third, validStudent(['first_name' => 'Third', 'sibling_ids' => []]), $this->user->id);

    expect($elder->fresh()->family_id)->toBe($shared)
        ->and($third->fresh()->family_id)->not->toBe($shared);
});

it('leaves the family alone when an update does not mention siblings', function () {
    $elder = admittedSibling(['first_name' => 'Elder']);
    $younger = admittedSibling(['first_name' => 'Younger', 'sibling_ids' => [$elder->id]]);

    app(StudentService::class)->update($younger, validStudent(['first_name' => 'Younger']), $this->user->id);

    expect($younger->fresh()->family_id)->toBe($elder->fresh()->family_id)->not->toBeNull();
});

it('shows the Parent ID and brothers and sisters on the student panel', function () {
    $elder = admittedSibling(['first_name' => 'Kabir']);
    $younger = admittedSibling(['first_name' => 'Meera', 'sibling_ids' => [$elder->id]]);

    Livewire::actingAs($this->user)
        ->test(StudentList::class)
        ->call('view', $younger->id)
        ->assertSee('Parent ID')
        ->assertSee($younger->family->code)
        ->assertSee('Brothers and sisters')
        ->assertSee('Kabir Sharma')
        ->call('view', $elder->id)
        ->assertSee('Meera Sharma');
});

it('lists the Parent ID and siblings on the student API record', function () {
    $elder = admittedSibling(['first_name' => 'Kabir']);
    $younger = admittedSibling(['first_name' => 'Meera', 'sibling_ids' => [$elder->id]]);

    Sanctum::actingAs($this->user, ['students.view']);

    $this->getJson("/api/v1/students/{$younger->id}")
        ->assertOk()
        ->assertJsonPath('data.parent_id', $younger->family->code)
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

it('offers the chosen class\'s sections, and clears the section whenever the class changes', function () {
    $b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->class2->sections()->attach($b->id, ['school_id' => $this->school->id, 'is_active' => true]);

    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form.school_class_id', $this->class2->id)
        ->assertSeeHtml('<option')
        ->assertSee('B')
        ->set('form.section_id', $b->id)
        // Class VI runs A only: B cannot follow the student there.
        ->set('form.school_class_id', $this->class->id)
        ->assertSet('form.section_id', null)
        ->set('form.section_id', $this->section->id)
        // A runs in both classes, but a new class still starts with no section.
        ->set('form.school_class_id', $this->class2->id)
        ->assertSet('form.section_id', null);
});

// ---------------------------------------------------------------- drafts

it('takes back a browser draft of the form, and only the form', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->call('restoreDraft', [
            'first_name' => 'Aarav',
            'father_name' => 'Rakesh Sharma',
            'school_class_id' => $this->class->id,
            'sibling_ids' => ['7', 'x', 9],
            // Not a field on the form: never set from a draft.
            'admission_no' => 'HACK-1',
            'school_id' => 999,
        ], [1, 2, 99])
        ->assertSet('form.first_name', 'Aarav')
        ->assertSet('form.father_name', 'Rakesh Sharma')
        ->assertSet('form.school_class_id', $this->class->id)
        ->assertSet('form.sibling_ids', [7, 9])
        ->assertSet('form.admission_no', null)
        ->assertSet('form.school_id', null)
        // Steps the draft said were done are checked, not believed: step 1
        // still lacks nothing required, step 2 does, and 99 does not exist.
        ->assertSet('passed', fn ($passed) => ! in_array(2, $passed, true) && ! in_array(99, $passed, true))
        ->assertDispatched('toast');
});

it('keeps the draft on the form page, and drops it anywhere else', function () {
    $view = file_get_contents(resource_path('views/livewire/student-form.blade.php'));
    $app = file_get_contents(resource_path('js/app.js'));

    expect($view)->toContain('x-data="formDraft"')
        ->and($app)->toContain('forgetOtherDrafts();')
        ->and($app)->toContain("addEventListener('livewire:navigated', forgetOtherDrafts)");
});

// ------------------------------------------------------ parents, once each

it('keeps the parents once per family, however many children', function () {
    $first = admittedSibling(['first_name' => 'One']);
    $second = admittedSibling(['first_name' => 'Two', 'sibling_ids' => [$first->id]]);
    admittedSibling(['first_name' => 'Three', 'sibling_ids' => [$first->id, $second->id]]);

    expect(Guardian::count())->toBe(2)
        ->and(Guardian::pluck('family_id')->unique()->all())->toBe([$first->fresh()->family_id]);
});

it('changes a parent for every brother and sister from any one record', function () {
    $elder = admittedSibling(['first_name' => 'Elder']);
    $younger = admittedSibling(['first_name' => 'Younger', 'sibling_ids' => [$elder->id]]);

    app(StudentService::class)->update($younger, validStudent([
        'first_name' => 'Younger', 'sibling_ids' => [$elder->id], 'father_mobile' => '9876500000',
    ]), $this->user->id);

    expect($elder->fresh()->father->mobile)->toBe('9876500000')
        ->and($younger->fresh()->father->mobile)->toBe('9876500000')
        ->and(Guardian::count())->toBe(2);
});

it('does not wipe what the form never asks for', function () {
    $student = admittedSibling();
    $student->father->update(['aadhaar' => '123412341234']);

    app(StudentService::class)->update($student, validStudent(), $this->user->id);

    expect($student->fresh()->father->aadhaar)->toBe('123412341234');
});

it('gives a child who leaves the family a copy of the parents', function () {
    $elder = admittedSibling(['first_name' => 'Elder']);
    $younger = admittedSibling(['first_name' => 'Younger', 'sibling_ids' => [$elder->id]]);

    // Leaves without a word about the parents: they still have them.
    app(StudentService::class)->linkSiblings($younger, []);

    expect($younger->fresh()->family_id)->not->toBe($elder->fresh()->family_id)
        ->and($younger->fresh()->father?->name)->toBe('Rakesh Sharma')
        ->and($elder->fresh()->father?->name)->toBe('Rakesh Sharma')
        ->and(Guardian::count())->toBe(4);
});

/*
 | District: a dropdown that follows the state, with "+ Add a district".
 */
it('offers the districts of the chosen state, and none before a state', function () {
    $form = Livewire::actingAs($this->user)
        ->withQueryParams(['step' => 4])
        ->test(StudentForm::class);

    expect($form->viewData('districts')['permanent'])->toBe([]);
    $form->assertSee('Choose the state first')->assertDontSee('Add a district');

    $form->set('form.permanent_state_code', 'RJ');

    $districts = $form->viewData('districts')['permanent'];

    expect($districts)->toContain('Kota')->toContain('Jaipur')
        ->and($districts)->not->toContain('West Delhi')
        ->and(array_keys($districts))->toContain(builtInDistrictId('RJ', 'Kota'));
    $form->assertSee('Choose the district')->assertSee('Add a district');
});

it('clears the district and the address errors when the state changes', function () {
    $form = Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['permanent_state_code' => '', 'permanent_district_id' => null]))
        ->call('save')
        ->assertHasErrors(['form.permanent_state_code']);

    // The bug this fixes: "The state field is required" stayed under a filled state.
    $form->set('form.permanent_state_code', 'DL')
        ->assertHasNoErrors(['form.permanent_state_code', 'form.permanent_district_id'])
        ->set('form.permanent_district_id', builtInDistrictId('DL', 'West Delhi'))
        ->set('form.permanent_state_code', 'RJ')
        ->assertSet('form.permanent_district_id', null);
});

it('saves the district picked from the list', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->set('form', validStudent(['permanent_state_code' => 'RJ', 'permanent_district_id' => builtInDistrictId('RJ', 'Kota')]))
        ->call('save')
        ->assertHasNoErrors();

    expect(Student::firstOrFail()->permanent_district_id)->toBe(builtInDistrictId('RJ', 'Kota'));
});

it('adds a district under the chosen state and chooses it', function () {
    $form = Livewire::actingAs($this->user)
        ->withQueryParams(['step' => 4])
        ->test(StudentForm::class)
        ->set('form.permanent_state_code', 'RJ')
        ->set('newDistrict.permanent', 'Neemrana Town')
        ->call('addDistrict', 'permanent')
        ->assertHasNoErrors()
        ->assertSet('newDistrict.permanent', '')
        ->assertDispatched('district-added', field: 'form.permanent_district_id')
        ->assertDispatched('toast', message: '“Neemrana Town” added to Rajasthan and chosen.', variant: 'success');

    $id = $form->get('form.permanent_district_id');

    expect($id)->not->toBeNull()
        ->and($form->viewData('districts')['permanent'][$id] ?? null)->toBe('Neemrana Town');
});

it('says under the new name why a district is refused', function () {
    $form = Livewire::actingAs($this->user)
        ->withQueryParams(['step' => 4])
        ->test(StudentForm::class)
        ->set('form.permanent_state_code', 'RJ')
        ->set('newDistrict.permanent', 'Kota')
        ->call('addDistrict', 'permanent')
        ->assertHasErrors(['newDistrict.permanent'])
        ->assertSet('form.permanent_district_id', null);

    $form->set('newDistrict.permanent', '   ')
        ->call('addDistrict', 'permanent')
        ->assertHasErrors(['newDistrict.permanent']);

    expect(DB::table('districts')->where('school_id', '<>', 0)->count())->toBe(0);
});

it('hides "+ Add a district" from somebody who may not add to the lists, and refuses the call', function () {
    Gate::before(fn ($user, string $ability) => $ability === 'settings.lists:add' ? false : null);

    Livewire::actingAs($this->user)
        ->withQueryParams(['step' => 4])
        ->test(StudentForm::class)
        ->set('form.permanent_state_code', 'RJ')
        ->assertSee('Choose the district')
        ->assertDontSee('Add a district')
        ->set('newDistrict.permanent', 'Neemrana Town')
        ->call('addDistrict', 'permanent')
        ->assertSet('form.permanent_district_id', null)
        ->assertDispatched('toast', variant: 'error');

    expect(DB::table('districts')->where('name', 'Neemrana Town')->exists())->toBeFalse();
});

it('refuses an address the form does not have', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class)
        ->call('addDistrict', 'office')
        ->assertStatus(404);
});

it('says what an old record typed when it has no district from the list', function () {
    Livewire::actingAs($this->user)->test(StudentForm::class)
        ->set('form', validStudent())->call('save')->assertHasNoErrors();

    $student = Student::firstOrFail();
    DB::table('students')->where('id', $student->id)
        ->update(['permanent_district_id' => null, 'permanent_district' => 'Old Delhi Town']);

    Livewire::actingAs($this->user)
        ->withQueryParams(['step' => 4])
        ->test(StudentForm::class, ['student' => $student->fresh()])
        ->assertSet('form.permanent_district_id', null)
        ->assertSee('Was saved as “Old Delhi Town” - pick it from the list.');
});
