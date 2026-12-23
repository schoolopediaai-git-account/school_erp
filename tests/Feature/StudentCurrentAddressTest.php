<?php

use App\Livewire\StudentForm;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use Livewire\Livewire;

/*
| "Current address" on the student form (owner, 2026-10-29): where the child
| lives now, with "Same as permanent address" ticked by default. Ticked, the
| permanent address is copied into current_* at every save (Student::booted),
| so every reader can read current_* alone.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->class->sections()->attach($this->section->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
});

/** @return array<string, mixed> */
function currentAddressStudent(array $overrides = []): array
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
        'emergency_source' => 'FATHER',
        'status' => 'ACTIVE',
    ], $overrides);
}

/** The form opened blank, then filled - so its own defaults (the tick) stay. */
function openFilledForm(array $overrides = [])
{
    $form = Livewire::actingAs(test()->user)->test(StudentForm::class);

    // States first: choosing a state clears the district chosen under it.
    $fields = currentAddressStudent($overrides);
    uksort($fields, fn ($a, $b) => (int) ! str_ends_with($a, '_state_code') <=> (int) ! str_ends_with($b, '_state_code'));

    foreach ($fields as $field => $value) {
        $form->set("form.{$field}", $value);
    }

    return $form;
}

it('opens a new admission with "Same as permanent address" ticked and copies the address at save', function () {
    $form = Livewire::actingAs($this->user)->test(StudentForm::class);
    expect($form->get('form.current_same_as_permanent'))->toBeTrue();

    $form = openFilledForm()->set('step', 4)
        ->assertSee('Current address')
        ->assertSee('Same as permanent address')
        // Ticked: no fields of its own, just the permanent address in short.
        ->assertDontSeeHtml('name="form.current_address"')
        ->assertSee('14 Rajouri Garden, New Delhi, 110027');

    $form->call('save')->assertHasNoErrors();

    $student = Student::firstOrFail();

    expect($student->current_same_as_permanent)->toBeTrue()
        ->and($student->current_address)->toBe('14 Rajouri Garden')
        ->and($student->current_city)->toBe('New Delhi')
        ->and($student->current_district_id)->toBe(builtInDistrictId('DL', 'West Delhi'))
        ->and($student->current_district)->toBe('West Delhi')
        ->and($student->current_state_code)->toBe('DL')
        ->and($student->current_pin)->toBe('110027')
        ->and($student->livesElsewhere())->toBeFalse();
});

it('asks for the current address when the tick is taken off, and saves it', function () {
    $form = openFilledForm()->set('step', 4)
        ->set('form.current_same_as_permanent', false)
        ->assertSeeHtml('name="form.current_address"')
        ->call('next')
        ->assertHasErrors([
            'form.current_address' => 'required_if', 'form.current_city' => 'required_if',
            'form.current_state_code' => 'required_if', 'form.current_district_id' => 'required_if',
            'form.current_pin' => 'required_if',
        ]);

    expect($form->get('step'))->toBe(4);

    $form->set('form.current_address', 'Flat 3, Lake View')
        ->set('form.current_state_code', 'MH')
        ->set('form.current_district_id', builtInDistrictId('MH', 'Pune'))
        ->set('form.current_city', 'Pune')
        ->set('form.current_pin', '41100')
        ->call('next')
        ->assertHasErrors(['form.current_pin' => 'digits'])
        ->set('form.current_pin', '411001')
        ->call('next')
        ->assertHasNoErrors();

    expect($form->get('step'))->toBe(5);

    $form->call('save')->assertHasNoErrors();

    $student = Student::firstOrFail();

    expect($student->current_same_as_permanent)->toBeFalse()
        ->and($student->current_address)->toBe('Flat 3, Lake View')
        ->and($student->current_city)->toBe('Pune')
        ->and($student->current_state_code)->toBe('MH')
        ->and($student->current_district)->toBe('Pune')
        ->and($student->current_pin)->toBe('411001')
        // The permanent address is not touched.
        ->and($student->permanent_address)->toBe('14 Rajouri Garden')
        ->and($student->livesElsewhere())->toBeTrue();
});

it('refuses a current district from another state', function () {
    openFilledForm([
        'current_same_as_permanent' => false, 'current_address' => 'Flat 3', 'current_city' => 'Pune',
        'current_state_code' => 'MH', 'current_district_id' => builtInDistrictId('DL', 'West Delhi'), 'current_pin' => '411001',
    ])->call('save')->assertHasErrors(['form.current_district_id']);

    expect(Student::count())->toBe(0);
});

it('loads the tick and the current address on Edit, and ticking again copies the permanent one back', function () {
    $student = app(StudentService::class)->admit(currentAddressStudent([
        'current_same_as_permanent' => false, 'current_address' => 'Flat 3, Lake View', 'current_city' => 'Pune',
        'current_state_code' => 'MH', 'current_district_id' => builtInDistrictId('MH', 'Pune'), 'current_pin' => '411001',
    ]), $this->user->id);

    $form = Livewire::actingAs($this->user)->withQueryParams(['step' => 4])
        ->test(StudentForm::class, ['student' => $student])
        ->assertSet('form.current_same_as_permanent', false)
        ->assertSet('form.current_address', 'Flat 3, Lake View')
        ->assertSet('form.current_state_code', 'MH')
        ->assertSet('form.current_district_id', builtInDistrictId('MH', 'Pune'))
        ->assertSet('form.current_pin', '411001')
        ->assertSeeHtml('name="form.current_address"');

    // Moved back home: tick it, and the old current address is replaced.
    $form->set('form.current_same_as_permanent', true)->call('save')->assertHasNoErrors();

    $student->refresh();
    expect($student->current_same_as_permanent)->toBeTrue()
        ->and($student->current_address)->toBe('14 Rajouri Garden')
        ->and($student->current_state_code)->toBe('DL')
        ->and($student->current_district)->toBe('West Delhi');
});

it('clears the chosen current district when the current state changes', function () {
    openFilledForm()->set('step', 4)
        ->set('form.current_same_as_permanent', false)
        ->set('form.current_state_code', 'MH')
        ->set('form.current_district_id', builtInDistrictId('MH', 'Pune'))
        ->set('form.current_state_code', 'DL')
        ->assertSet('form.current_district_id', null)
        // The permanent district is not touched.
        ->assertSet('form.permanent_district_id', builtInDistrictId('DL', 'West Delhi'));
});

it('keeps a ticked current address in step when the permanent one changes elsewhere', function () {
    $student = app(StudentService::class)->admit(currentAddressStudent(), $this->user->id);

    // The Parents page writes the family's permanent address to every child.
    app(StudentService::class)->updateFamily($student->family, [
        'permanent_address' => '22 Park Street', 'permanent_city' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_district_id' => builtInDistrictId('WB', 'Kolkata'), 'permanent_pin' => '700016',
    ], $this->user->id);

    $student->refresh();
    expect($student->current_address)->toBe('22 Park Street')
        ->and($student->current_state_code)->toBe('WB')
        ->and($student->current_district)->toBe('Kolkata')
        ->and($student->current_pin)->toBe('700016');
});

it('leaves the tick on for a caller that does not send it', function () {
    // An older phone app knows nothing of the current address.
    $student = app(StudentService::class)->admit(currentAddressStudent(), $this->user->id);
    app(StudentService::class)->updateDetails($student, ['first_name' => 'Arav'], $this->user->id);

    expect($student->fresh()->current_same_as_permanent)->toBeTrue()
        ->and($student->fresh()->current_city)->toBe('New Delhi');
});

it('shows the current address in the student panel only when it is somewhere else', function () {
    $home = app(StudentService::class)->admit(currentAddressStudent(), $this->user->id);
    $away = app(StudentService::class)->admit(currentAddressStudent([
        'first_name' => 'Riya', 'current_same_as_permanent' => false, 'current_address' => 'Flat 3, Lake View',
        'current_city' => 'Pune', 'current_state_code' => 'MH', 'current_district_id' => builtInDistrictId('MH', 'Pune'),
        'current_pin' => '411001',
    ]), $this->user->id);

    Livewire::actingAs($this->user)->test(StudentList::class)
        ->call('view', $home->id)
        ->assertSee('Current address')
        ->assertSee('Same as permanent address')
        ->call('view', $away->id)
        ->assertSee('Flat 3, Lake View, Pune, Pune');
});
