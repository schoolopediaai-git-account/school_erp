<?php

use App\Livewire\Settings\RoleMaster;
use App\Livewire\StaffForm;
use App\Livewire\StaffList;
use App\Models\AcademicSession;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->user = User::factory()->create([
        'role_id' => Role::where('code', 'super_admin')->value('id'),
    ]);
});

/** @return array<string, mixed> */
function validStaff(array $overrides = []): array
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
        'emergency_name' => 'Sudhir Kulkarni',
        'emergency_relationship' => 'FATHER',
        'emergency_mobile' => '9820011224',
        'highest_qualification_code' => 'POST_GRADUATE',
        'subjects_taught' => 'Mathematics',
        'is_tet_qualified' => false,
        'is_cwsn' => false,
    ], $overrides);
}

it('ships every role the application branches on, and the two that are not staff', function () {
    $codes = Role::pluck('code');

    expect($codes)->toContain('super_admin')
        ->toContain('teacher')
        ->toContain('accountant')
        // A student and a parent sign in to the same application.
        ->toContain('student')
        ->toContain('parent');

    expect(Role::where('code', 'student')->value('scope'))->toBe('student')
        ->and(Role::where('code', 'super_admin')->value('is_system'))->toBeTrue();
});

it('makes the account that set the school up its super admin', function () {
    // Somebody has to be able to hand out the other roles, and on a fresh
    // install there is nobody else to do it.
    expect(User::orderBy('id')->first()->isSuperAdmin())->toBeTrue();
});

it('offers a staff member only the roles a staff member can hold', function () {
    $options = Livewire::actingAs($this->user)->test(StaffForm::class)->instance()->options()['roles'];

    expect($options)->not->toContain('Student')
        ->and($options)->not->toContain('Parent / guardian')
        ->and($options)->toContain('Teacher');
});

it('appoints a staff member and issues the employee code itself', function () {
    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff())
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('staff.index'));

    $person = Staff::first();

    expect($person->fullName())->toBe('Neha Kulkarni')
        ->and($person->employee_code)->toBe('MEM-00001')
        ->and($person->school_id)->toBe($this->school->id)
        // Codes in and out, ids only in the column (ADR-017).
        ->and($person->designation_code)->toBe('TGT')
        ->and($person->getAttributes()['designation_id'])->toBeInt();
});

it('issues sequential employee codes', function () {
    Livewire::actingAs($this->user)->test(StaffForm::class)
        ->set('form', validStaff())->call('save')->assertHasNoErrors();

    Livewire::actingAs($this->user)->test(StaffForm::class)
        ->set('form', validStaff(['first_name' => 'Ravi', 'mobile' => '9820011225']))
        ->call('save')->assertHasNoErrors();

    expect(Staff::orderBy('id')->pluck('employee_code')->all())
        ->toBe(['MEM-00001', 'MEM-00002']);
});

it('refuses a teacher with no subjects, and allows a caretaker with none', function () {
    // A teaching post without subjects is an unfinished record; a non-teaching
    // one has nothing to put there.
    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff(['subjects_taught' => '']))
        ->call('save')
        ->assertHasErrors(['form.subjects_taught']);

    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff(['is_teaching' => false, 'subjects_taught' => '', 'designation_code' => 'HOUSEKEEPING']))
        ->call('save')
        ->assertHasNoErrors();
});

it('will not let somebody leave before they joined', function () {
    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff([
            'joined_on' => '2024-04-01',
            'status_code' => 'RESIGNED',
            'left_on' => '2023-01-01',
        ]))
        ->call('save')
        ->assertHasErrors(['form.left_on']);
});

it('clears the leaving date when somebody is put back on the roll', function () {
    $person = Staff::factory()->create([
        'school_id' => $this->school->id,
        'status' => 'RESIGNED',
        'left_on' => '2026-03-31',
    ]);

    Livewire::actingAs($this->user)
        ->test(StaffForm::class, ['staff' => $person])
        ->set('form.status_code', 'ACTIVE')
        ->set('form.left_on', null)
        ->call('save')
        ->assertHasNoErrors();

    // Two answers to one question is how payroll pays a teacher who resigned.
    expect($person->fresh()->left_on)->toBeNull();
});

it('ticks only the steps that passed on the staff form, whatever the address says', function () {
    $steps = count(StaffForm::stepDefinition());

    Livewire::actingAs($this->user)
        ->withQueryParams(['step' => $steps])
        ->test(StaffForm::class)
        ->assertSet('step', $steps)
        ->assertSet('passed', [])
        ->assertHasNoErrors();

    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff())
        ->call('save')
        ->assertHasNoErrors();

    Livewire::actingAs($this->user)
        ->test(StaffForm::class, ['staff' => Staff::firstOrFail()])
        ->assertSet('passed', range(1, $steps))
        ->assertSee($steps.'/'.$steps.' done');
});

it('takes staff without an emergency contact, but not a contact name without a number', function () {
    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff(['emergency_name' => '', 'emergency_relationship' => '', 'emergency_mobile' => '']))
        ->call('save')
        ->assertHasNoErrors();

    expect(Staff::firstOrFail())
        ->emergency_name->toBeNull()
        ->emergency_mobile->toBeNull();

    // A name with no number reaches nobody.
    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff(['first_name' => 'Ravi', 'emergency_mobile' => '']))
        ->call('save')
        ->assertHasErrors(['form.emergency_mobile' => 'required_with']);
});

it('refuses a person reporting to themselves', function () {
    $person = Staff::factory()->create(['school_id' => $this->school->id]);

    Livewire::actingAs($this->user)
        ->test(StaffForm::class, ['staff' => $person])
        ->set('form.reports_to_id', $person->id)
        ->call('save')
        ->assertHasErrors(['form.reports_to_id']);
});

it('checks a PAN and an IFSC the way a bank would', function () {
    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff(['pan' => 'NOTAPAN', 'bank_ifsc' => 'ABC123']))
        ->call('save')
        ->assertHasErrors(['form.pan', 'form.bank_ifsc']);
});

it('marks somebody resigned, retired or terminated with a day and a reason, and blocks their login', function () {
    $this->travelTo(Carbon::parse('2026-12-12 10:00'));
    $login = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $person = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Farhan', 'status' => 'ACTIVE',
        'joined_on' => '2020-06-01', 'user_id' => $login->id,
    ]);

    $page = Livewire::actingAs($this->user)->test(StaffList::class)
        ->call('askLeft', $person->id)
        ->assertSet('leavingId', $person->id)
        ->assertSee('Mark Farhan')
        ->assertViewHas('leavingOptions', fn (array $o) => array_keys($o) === ['RESIGNED', 'RETIRED', 'TERMINATED']);

    // Each refusal lands on its own field.
    $page->call('markLeft')->assertHasErrors('leftStatus');
    $page->set('leftStatus', 'ACTIVE')->call('markLeft')->assertHasErrors('leftStatus');
    $page->set('leftStatus', 'RESIGNED')->set('leftOn', '2026-12-13')->call('markLeft')->assertHasErrors('leftOn');
    $page->set('leftOn', '2019-01-01')->call('markLeft')->assertHasErrors('leftOn');
    $page->set('leftOn', '2026-11-30')->set('leftReason', 'no')->call('markLeft')->assertHasErrors('leftReason');

    $page->set('leftReason', 'Moved to another city.')
        ->call('markLeft')
        ->assertHasNoErrors()
        ->assertSet('leavingId', null)
        ->assertDispatched('toast');

    $person->refresh();
    expect($person->status)->toBe('RESIGNED')
        ->and($person->left_on->toDateString())->toBe('2026-11-30')
        ->and($person->leaving_reason)->toBe('Moved to another city.')
        ->and($login->fresh()->blocked_at)->not->toBeNull();

    // Not on the roll any more: no Staff left box for them.
    Livewire::actingAs($this->user)->test(StaffList::class)
        ->call('askLeft', $person->id)
        ->assertSet('leavingId', null);

    // Back on the roll on Edit record: the date and the reason go.
    Livewire::actingAs($this->user)
        ->test(StaffForm::class, ['staff' => $person])
        ->assertSet('form.leaving_reason', 'Moved to another city.')
        ->set('form.status_code', 'ACTIVE')
        ->set('form.left_on', null)
        ->call('save')
        ->assertHasNoErrors();

    expect($person->fresh()->leaving_reason)->toBeNull()
        ->and($person->fresh()->left_on)->toBeNull();
});

it('keeps Staff left from a role without Edit on the staff page', function () {
    $person = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE']);
    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);

    if (Gate::forUser($clerk)->allows('staff.view:edit')) {
        $this->markTestSkipped('A clerk has Edit on the staff page by default.');
    }

    Livewire::actingAs($clerk)->test(StaffList::class)->call('askLeft', $person->id)->assertSet('leavingId', null);
    expect($person->fresh()->status)->toBe('ACTIVE');
});

it('filters the directory and removes somebody without losing the record', function () {
    Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Zoya', 'is_teaching' => false]);
    $teacher = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Farhan', 'is_teaching' => true]);

    Livewire::actingAs($this->user)
        ->test(StaffList::class)
        ->set('teaching', 'yes')
        ->assertSee('Farhan')
        ->assertDontSee('Zoya')
        ->call('confirmDelete', $teacher->id)
        ->call('delete')
        ->assertDontSee('Farhan');

    // Soft deleted: a payslip or an experience certificate may still resolve it.
    expect(Staff::withTrashed()->find($teacher->id))->not->toBeNull()
        ->and(Staff::find($teacher->id))->toBeNull();
});

it('refuses to delete a role the application branches on', function () {
    $role = Role::where('code', 'teacher')->first();

    Livewire::actingAs($this->user)
        ->test(RoleMaster::class)
        ->set('confirmingDelete', $role->id)
        ->call('delete');

    expect(Role::find($role->id))->not->toBeNull();
});

it('refuses to delete a role somebody still holds', function () {
    $role = Role::create(['code' => 'lab_technician', 'name' => 'Lab technician', 'scope' => 'staff']);

    Staff::factory()->create(['school_id' => $this->school->id, 'role_id' => $role->id]);

    Livewire::actingAs($this->user)
        ->test(RoleMaster::class)
        ->set('confirmingDelete', $role->id)
        ->call('delete');

    // Deleting it would leave that person with no role at all - a silent loss
    // of access rather than an error anyone can read.
    expect(Role::find($role->id))->not->toBeNull();
});

it('adds a school role and lets it go once nobody holds it', function () {
    Livewire::actingAs($this->user)
        ->test(RoleMaster::class)
        ->call('startAdding')
        ->set('form.code', 'lab_technician')
        ->set('form.name', 'Lab technician')
        ->set('form.scope', 'staff')
        ->call('save')
        ->assertHasNoErrors();

    $role = Role::where('code', 'lab_technician')->first();

    expect($role->is_system)->toBeFalse();

    Livewire::actingAs($this->user)
        ->test(RoleMaster::class)
        ->set('confirmingDelete', $role->id)
        ->call('delete');

    expect(Role::find($role->id))->toBeNull();
});

it('keeps a built-in role from being redefined', function () {
    $teacher = Role::where('code', 'teacher')->first();

    Livewire::actingAs($this->user)
        ->test(RoleMaster::class)
        ->call('edit', $teacher->id)
        ->set('form.name', 'Faculty')
        ->set('form.code', 'faculty')
        ->set('form.scope', 'parent')
        ->call('save')
        ->assertHasNoErrors();

    $teacher->refresh();

    // Renaming is fine. Redefining what the code branches on is not.
    expect($teacher->name)->toBe('Faculty')
        ->and($teacher->code)->toBe('teacher')
        ->and($teacher->scope)->toBe('staff');
});

it('puts the school\'s prefix on the staff code, and counts on when it changes', function () {
    Staff::factory()->create(['school_id' => $this->school->id, 'employee_code' => 'EMP/2026/0099']);
    Staff::factory()->create(['school_id' => $this->school->id, 'employee_code' => 'OLD-MEM-00007']);

    $this->school->update(['admission_prefix' => 'SPH']);
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->user)->test(StaffForm::class)
        ->assertSee('SPH-MEM-00008')
        ->set('form', validStaff())->call('save')->assertHasNoErrors();

    expect(Staff::latest('id')->value('employee_code'))->toBe('SPH-MEM-00008');
});

/*
 | District on both addresses: a dropdown that follows its own state.
 */
it('gives each address the districts of its own state', function () {
    $form = Livewire::actingAs($this->user)
        ->withQueryParams(['step' => 3])
        ->test(StaffForm::class)
        ->assertSee('Choose the state first')
        ->set('form.current_state_code', 'MH')
        ->set('form.permanent_state_code', 'RJ');

    $districts = $form->viewData('districts');

    expect($districts['current'])->toContain('Pune')->not->toContain('Kota')
        ->and($districts['permanent'])->toContain('Kota')->not->toContain('Pune');
});

it('clears only the district under the state that changed', function () {
    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff([
            'permanent_state_code' => 'RJ',
            'permanent_district_id' => builtInDistrictId('RJ', 'Kota'),
        ]))
        ->set('form.permanent_state_code', 'DL')
        ->assertSet('form.permanent_district_id', null)
        ->assertSet('form.current_district_id', builtInDistrictId('MH', 'Pune'));
});

it('saves both districts picked from the list', function () {
    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff([
            'permanent_address' => 'Station Road', 'permanent_city' => 'Kota',
            'permanent_state_code' => 'RJ', 'permanent_district_id' => builtInDistrictId('RJ', 'Kota'), 'permanent_pin' => '324001',
        ]))
        ->call('save')
        ->assertHasNoErrors();

    $person = Staff::firstOrFail();

    expect($person->current_district_id)->toBe(builtInDistrictId('MH', 'Pune'))
        ->and($person->permanent_district_id)->toBe(builtInDistrictId('RJ', 'Kota'));
});

it('adds a district to the address it was asked under', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['step' => 3])
        ->test(StaffForm::class)
        ->set('form.current_state_code', 'MH')
        ->set('newDistrict.current', 'Hinjewadi')
        ->call('addDistrict', 'current')
        ->assertHasNoErrors()
        ->assertDispatched('toast', message: '“Hinjewadi” added to Maharashtra and chosen.', variant: 'success')
        ->assertSet('form.permanent_district_id', null)
        ->set('newDistrict.permanent', 'Pune')
        ->set('form.permanent_state_code', 'MH')
        ->set('newDistrict.permanent', 'Pune')
        ->call('addDistrict', 'permanent')
        ->assertHasErrors(['newDistrict.permanent']);

    expect(DB::table('districts')->where('name', 'Hinjewadi')->value('school_id'))
        ->toBe($this->school->id);
});

it('hides "+ Add a district" on the staff form from somebody who may not add to the lists', function () {
    Gate::before(fn ($user, string $ability) => $ability === 'settings.lists:add' ? false : null);

    Livewire::actingAs($this->user)
        ->withQueryParams(['step' => 3])
        ->test(StaffForm::class)
        ->set('form.current_state_code', 'MH')
        ->assertSee('Choose the district')
        ->assertDontSee('Add a district');
});

it('keeps the bank as the list\'s id and offers the bank list on the form', function () {
    $page = Livewire::actingAs($this->user)->test(StaffForm::class);
    expect($page->instance()->options()['banks'])->toHaveKey('SBI', 'State Bank of India');

    $page
        ->set('form', validStaff(['bank_code' => 'SBI', 'bank_account_no' => '001234567890', 'bank_ifsc' => 'SBIN0000001']))
        ->call('save')
        ->assertHasNoErrors();

    $person = Staff::first();
    $sbi = Lookup::query()->where('type', 'bank')->where('code', 'SBI')->value('id');

    expect($person->bank_code)->toBe('SBI')
        ->and($person->getAttributes()['bank_id'])->toBe($sbi)
        ->and($person->getAttributes()['bank_name'] ?? null)->toBeNull()
        ->and($person->lookupLabel('bank_code'))->toBe('State Bank of India');

    // Editing shows the same bank picked.
    Livewire::actingAs($this->user)->test(StaffForm::class, ['staff' => $person])
        ->assertSet('form.bank_code', 'SBI');
});

it('refuses a bank that is not on the bank list', function () {
    Livewire::actingAs($this->user)
        ->test(StaffForm::class)
        ->set('form', validStaff(['bank_code' => 'NOT_A_BANK']))
        ->call('save')
        ->assertHasErrors(['form.bank_code']);

    expect(Staff::count())->toBe(0);
});
