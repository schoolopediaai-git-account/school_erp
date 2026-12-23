<?php

use App\Livewire\Payroll\SalarySetup;
use App\Livewire\Staff\IncompleteData;
use App\Livewire\Staff\MissingData;
use App\Livewire\StaffForm;
use App\Livewire\StaffList;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Role;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Staff\MissingStaffFields;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| Staff -> Incomplete data counts who has no salary yet, and fills it in
| (owner, 2026-10-29). Salaries are Payroll's: the detail is there only for a
| payroll.view holder, and filling it needs payroll.structure as well.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-06 10:00'));
    $this->setUpPayroll();
});

/** A role with Staff incomplete data (view and edit) and payroll as given. */
function incompleteEditor(bool $view, bool $structure): User
{
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['staff.incomplete', 'staff.incomplete:edit'], true);
    $permissions->setMany($role, ['payroll.view'], $view);
    $permissions->setMany($role, ['payroll.structure'], $structure);
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

it('counts the staff with no salary and lists only them', function () {
    $paid = $this->payrollStaff(['first_name' => 'Neha', 'last_name' => 'Kulkarni']);
    $this->payrollStaff(['first_name' => 'Ravi', 'last_name' => 'Kumar']);
    $this->salaryFor($paid, ['BASIC' => '25000'], ['gross' => '25000', 'effective_from' => '2026-04-01']);

    Livewire::test(IncompleteData::class)->assertSee('Monthly salary');

    Livewire::test(MissingData::class, ['field' => 'salary'])
        ->assertSee('Ravi')
        ->assertDontSee('Neha');
});

it('saves a typed salary as a payroll version and keeps the row', function () {
    $person = $this->payrollStaff(['first_name' => 'Ravi', 'last_name' => 'Kumar', 'joined_on' => '2026-04-01']);

    Livewire::test(MissingData::class, ['field' => 'salary'])
        ->set("values.{$person->id}.value", '18000')
        ->assertHasNoErrors()
        ->assertSee('Ravi');

    $structure = StaffSalaryStructure::query()->where('staff_id', $person->id)->sole();

    expect($structure->gross)->toBe('18000.00')
        ->and($person->fresh()->gross_salary)->toBe('18000.00');
});

it('refuses an empty or zero salary', function () {
    $person = $this->payrollStaff(['first_name' => 'Ravi', 'last_name' => 'Kumar']);

    Livewire::test(MissingData::class, ['field' => 'salary'])
        ->set("values.{$person->id}.value", '0')
        ->assertHasErrors("values.{$person->id}.value");

    expect(StaffSalaryStructure::query()->where('staff_id', $person->id)->exists())->toBeFalse();
});

it('shows the salary detail only to payroll.view, and fills it only with payroll.structure', function () {
    $person = $this->payrollStaff(['first_name' => 'Ravi', 'last_name' => 'Kumar']);

    $this->actingAs(incompleteEditor(view: false, structure: false));
    expect(MissingStaffFields::keys())->not->toContain('salary');

    $this->actingAs(incompleteEditor(view: true, structure: false));
    expect(MissingStaffFields::keys())->toContain('salary');

    Livewire::test(MissingData::class, ['field' => 'salary'])
        ->assertSee('Ravi')
        ->set("values.{$person->id}.value", '18000');

    expect(StaffSalaryStructure::query()->where('staff_id', $person->id)->exists())->toBeFalse();
});

it('reads one salary everywhere, whichever screen set it', function () {
    $fromForm = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao', 'joined_on' => '2026-04-01']);
    $fromSetup = $this->payrollStaff(['first_name' => 'Ravi', 'last_name' => 'Kumar', 'joined_on' => '2026-04-01']);
    $notYet = $this->payrollStaff(['first_name' => 'Gita', 'last_name' => 'Das', 'joined_on' => '2026-04-01']);

    // Staff list -> Actions -> Salary setup opens the form's Salary step.
    Livewire::test(StaffForm::class, ['staff' => $fromForm])
        ->set('step', StaffForm::salaryStep())
        ->set('form.monthly_salary', '21000')
        ->call('save')
        ->assertHasNoErrors();

    // Payroll -> Salary setup, the inline box.
    Livewire::test(SalarySetup::class)
        ->set("monthly.{$fromSetup->id}", '19000')
        ->call('saveMonthly', $fromSetup->id)
        ->assertHasNoErrors();

    // Incomplete data lists only the one still without a salary...
    Livewire::test(MissingData::class, ['field' => 'salary'])
        ->assertSee('Gita')
        ->assertDontSee('Asha')
        ->assertDontSee('Ravi');

    // ...and the staff list shows the two figures.
    Livewire::test(StaffList::class)
        ->assertSee('₹21,000')
        ->assertSee('₹19,000');

    expect($notYet->salaryStructures()->exists())->toBeFalse();
});
