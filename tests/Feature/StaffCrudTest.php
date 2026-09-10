<?php

use App\Livewire\Settings\RoleMaster;
use App\Livewire\StaffForm;
use App\Livewire\StaffList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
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
        'status' => 'ACTIVE',
        'is_teaching' => true,
        'first_name' => 'Neha',
        'last_name' => 'Kulkarni',
        'dob' => '1990-03-14',
        'gender' => 'F',
        'nationality' => 'IN',
        'mobile' => '9820011223',
        'current_address' => '12 FC Road',
        'current_city' => 'Pune',
        'current_state' => 'Maharashtra',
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
        ->and($person->employee_code)->toBe('EMP/'.now()->format('Y').'/0001')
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
        ->toBe(['EMP/'.now()->format('Y').'/0001', 'EMP/'.now()->format('Y').'/0002']);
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
            'status' => 'RESIGNED',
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
        ->set('form.status', 'ACTIVE')
        ->set('form.left_on', null)
        ->call('save')
        ->assertHasNoErrors();

    // Two answers to one question is how payroll pays a teacher who resigned.
    expect($person->fresh()->left_on)->toBeNull();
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
