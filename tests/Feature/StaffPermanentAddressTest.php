<?php

use App\Livewire\StaffForm;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| "Same as current address" on the staff form (owner, 2026-10-29): ticked, the
| permanent address is the current one, stored as a copy; unticked, its own.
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

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->user = User::factory()->create([
        'role_id' => Role::where('code', 'super_admin')->value('id'),
    ]);
});

/** @return array<string, mixed> */
function sameAddressStaff(array $overrides = []): array
{
    return array_merge([
        'role_id' => Role::where('code', 'teacher')->value('id'),
        'designation_code' => 'TGT',
        'department_code' => 'MATHS',
        'employment_type_code' => 'PERMANENT',
        'joined_on' => now()->toDateString(),
        'status_code' => 'ACTIVE',
        'is_teaching' => true,
        'first_name' => 'Neha',
        'last_name' => 'Kulkarni',
        'dob' => '1990-03-14',
        'gender' => 'F',
        'nationality' => 'IN',
        'mobile' => '9820011223',
        'current_address' => '12 FC Road',
        'current_city' => 'Pune',
        'current_state_code' => 'MH',
        'current_district_id' => builtInDistrictId('MH', 'Pune'),
        'current_pin' => '411004',
        'highest_qualification_code' => 'POST_GRADUATE',
        'subjects_taught' => 'Mathematics',
        'is_tet_qualified' => false,
        'is_cwsn' => false,
    ], $overrides);
}

it('opens ticked for a new person and stores the current address as the permanent one', function () {
    $form = Livewire::actingAs($this->user)->test(StaffForm::class);

    expect($form->get('form.permanent_same'))->toBeTrue();

    $form->set('form', sameAddressStaff(['permanent_same' => true, 'permanent_city' => 'Old typed city']))
        ->call('save')
        ->assertHasNoErrors();

    $person = Staff::query()->where('first_name', 'Neha')->firstOrFail();

    expect($person->permanent_address)->toBe('12 FC Road')
        ->and($person->permanent_city)->toBe('Pune')
        ->and($person->permanent_state_code)->toBe('MH')
        ->and((int) $person->permanent_district_id)->toBe(builtInDistrictId('MH', 'Pune'))
        ->and($person->permanent_pin)->toBe('411004');
});

it('hides the permanent fields while ticked and shows them unticked', function () {
    Livewire::actingAs($this->user)->test(StaffForm::class)
        ->set('step', 3)
        ->assertSee('Same as current address')
        ->assertDontSeeHtml('name="form.permanent_pin"')
        ->set('form.permanent_same', false)
        ->assertSeeHtml('form.permanent_pin');
});

it('keeps a different permanent address when unticked, and opens unticked for it', function () {
    Livewire::actingAs($this->user)->test(StaffForm::class)
        ->set('form', sameAddressStaff([
            'permanent_same' => false,
            'permanent_address' => 'Village Road',
            'permanent_city' => 'Satara',
            'permanent_state_code' => 'MH',
            'permanent_pin' => '415001',
        ]))
        ->call('save')
        ->assertHasNoErrors();

    $person = Staff::query()->where('first_name', 'Neha')->firstOrFail();

    expect($person->permanent_city)->toBe('Satara')
        ->and($person->current_city)->toBe('Pune');

    Livewire::actingAs($this->user)->test(StaffForm::class, ['staff' => $person])
        ->assertSet('form.permanent_same', false)
        ->assertSet('form.permanent_city', 'Satara');
});

it('opens ticked for an older record whose permanent address was left empty', function () {
    Livewire::actingAs($this->user)->test(StaffForm::class)
        ->set('form', sameAddressStaff(['permanent_same' => true]))
        ->call('save');

    $person = Staff::query()->where('first_name', 'Neha')->firstOrFail();
    Staff::query()->whereKey($person->id)->toBase()->update([
        'permanent_address' => null, 'permanent_city' => null, 'permanent_state_id' => null,
        'permanent_district_id' => null, 'permanent_district' => null, 'permanent_pin' => null,
    ]);

    Livewire::actingAs($this->user)->test(StaffForm::class, ['staff' => $person->fresh()])
        ->assertSet('form.permanent_same', true);
});
