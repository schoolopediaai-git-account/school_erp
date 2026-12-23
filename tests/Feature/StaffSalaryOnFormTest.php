<?php

use App\Livewire\StaffForm;
use App\Livewire\StaffList;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Services\Payroll\SalarySetupService;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| The salary on the staff form (owner, 2026-10-29): one monthly figure, set
| while adding or editing a person, which payroll uses straight away. The
| break-up through a template is optional. Only a payroll.structure holder
| sees or sets it; the list shows it only to a payroll.view holder.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-06 10:00'));
    $this->setUpPayroll();
    $this->setup = app(SalarySetupService::class);
});

/** @return array<string, mixed> a complete, valid staff form */
function salaryFormStaff(array $overrides = []): array
{
    return array_merge([
        'role_id' => Role::where('code', 'teacher')->value('id'),
        'designation_code' => 'TGT',
        'department_code' => 'MATHS',
        'employment_type_code' => 'PERMANENT',
        'joined_on' => '2026-10-01',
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

/** A role that may add and edit staff but holds nothing of Payroll. */
function staffEditorWithoutPayroll(): User
{
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['staff.view', 'staff.view:add', 'staff.view:edit'], true);
    $permissions->setMany($role, ['payroll.view', 'payroll.structure'], false);
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

it('saves the monthly salary of a new person as Basic, from the joining date', function () {
    Livewire::test(StaffForm::class)
        ->set('form', [...salaryFormStaff(), 'monthly_salary' => '25000'])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('staff.index'));

    $person = Staff::query()->where('first_name', 'Neha')->firstOrFail();
    $structure = StaffSalaryStructure::query()->with('lines')->where('staff_id', $person->id)->sole();

    expect($structure->gross)->toBe('25000.00')
        ->and($structure->template_id)->toBeNull()
        ->and($structure->effective_from->toDateString())->toBe('2026-10-01')
        ->and($structure->lines)->toHaveCount(1)
        ->and((int) $structure->lines->first()->component_id)->toBe($this->payComponent('BASIC')->id)
        ->and((float) $structure->lines->first()->value)->toBe(25000.0)
        // The staff record's figure follows the salary, for anything still reading it.
        ->and($person->fresh()->gross_salary)->toBe('25000.00');
});

it('adds a person with no salary when the box is left empty', function () {
    Livewire::test(StaffForm::class)
        ->set('form', salaryFormStaff())
        ->call('save')
        ->assertHasNoErrors();

    expect(StaffSalaryStructure::query()->count())->toBe(0);
});

it('shows the salary of an existing person and writes a new version only when it changes', function () {
    $staff = $this->payrollStaff(['joined_on' => '2026-04-01']);
    $this->salaryFor($staff, ['BASIC' => '20000'], ['gross' => '20000', 'effective_from' => '2026-04-01']);

    $page = Livewire::test(StaffForm::class, ['staff' => $staff])
        ->assertSet('form.monthly_salary', '20000.00')
        ->set('step', 6)
        ->assertSee('A new figure applies from');

    // Saved without touching the salary: nothing new.
    $page->call('save')->assertHasNoErrors();
    expect(StaffSalaryStructure::query()->where('staff_id', $staff->id)->count())->toBe(1);

    Livewire::test(StaffForm::class, ['staff' => $staff])
        ->set('form.monthly_salary', '22000')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->setup->monthlySalaryOf($staff, '2026-12-01'))->toBe('22000.00')
        ->and($this->setup->monthlySalaryOf($staff, '2026-05-01'))->toBe('20000.00');
});

it('keeps a hand-made break-up read-only on the form', function () {
    $staff = $this->payrollStaff(['joined_on' => '2026-04-01']);
    $this->salaryFor($staff, ['BASIC' => '20000', 'Conveyance allowance' => '800'], ['gross' => '20800', 'effective_from' => '2026-04-01']);

    Livewire::test(StaffForm::class, ['staff' => $staff])
        ->set('step', 6)
        ->assertSee('This salary has a custom break-up. Change it in Salary setup.')
        ->assertDontSeeHtml('id="form-monthly_salary"')
        ->set('form.monthly_salary', '99999')
        ->call('save')
        ->assertHasNoErrors();

    expect(StaffSalaryStructure::query()->where('staff_id', $staff->id)->count())->toBe(1);
});

it('breaks the salary up through a template and saves which one', function () {
    $template = $this->setup->saveTemplate(['name' => 'TGT', 'lines' => [
        $this->payComponent('BASIC')->id => '0', $this->payComponent('DA')->id => '20', $this->payComponent('HRA')->id => '10',
    ]]);

    $page = Livewire::test(StaffForm::class)
        ->set('step', 6)
        ->set('form.monthly_salary', '26000')
        ->set('form.salary_breakup', true)
        ->assertSee('Salary template')
        ->set('form.salary_template_id', $template->id)
        ->assertSee('Basic')
        ->assertSee('₹20,000.00');

    $page->set('form', [...$page->get('form'), ...salaryFormStaff()])
        ->call('save')
        ->assertHasNoErrors();

    $structure = StaffSalaryStructure::query()->sole();

    expect((int) $structure->template_id)->toBe($template->id)
        ->and($structure->gross)->toBe('26000.00');
});

it('asks for a template once Break up salary is ticked, and says when there are none', function () {
    Livewire::test(StaffForm::class)
        ->set('step', 6)
        ->set('form.salary_breakup', true)
        ->assertSee('No templates yet. Make one in Salary setup → Advanced.')
        ->set('form', [...salaryFormStaff(), 'monthly_salary' => '25000', 'salary_breakup' => true])
        ->call('save')
        ->assertHasErrors(['form.salary_template_id']);

    expect(Staff::query()->count())->toBe(0);
});

it('rolls the new person back when payroll refuses the salary', function () {
    // Basic switched off: a whole salary cannot be Basic.
    $this->payComponent('BASIC')->update(['is_active' => false]);

    Livewire::test(StaffForm::class)
        ->set('form', [...salaryFormStaff(), 'monthly_salary' => '25000'])
        ->call('save')
        ->assertHasErrors(['form.monthly_salary'])
        ->assertSet('step', 6);

    expect(Staff::query()->count())->toBe(0);
});

it('shows no salary to somebody without payroll, and their edit leaves it alone', function () {
    $staff = $this->payrollStaff(['joined_on' => '2026-04-01', 'gross_salary' => '20000']);
    $this->salaryFor($staff, ['BASIC' => '20000'], ['gross' => '20000', 'effective_from' => '2026-04-01']);

    $this->actingAs(staffEditorWithoutPayroll());

    Livewire::test(StaffForm::class, ['staff' => $staff])
        ->set('step', 6)
        ->assertDontSee('Monthly salary')
        ->assertDontSeeHtml('data-guide="salary"')
        ->assertDontSee('20,000')
        ->set('form.monthly_salary', '1')
        ->set('form.gross_salary', '1')
        ->call('save')
        ->assertHasNoErrors();

    expect($staff->fresh()->gross_salary)->toBe('20000.00')
        ->and(StaffSalaryStructure::query()->where('staff_id', $staff->id)->count())->toBe(1);
});

it('shows the monthly salary column on the staff list only to payroll.view', function () {
    $paid = $this->payrollStaff(['first_name' => 'Neha', 'last_name' => 'Kulkarni']);
    $this->payrollStaff(['first_name' => 'Ravi', 'last_name' => 'Kumar']);
    $this->salaryFor($paid, ['BASIC' => '25000'], ['gross' => '25000', 'effective_from' => '2026-04-01']);

    Livewire::test(StaffList::class)
        ->assertSee('Monthly salary')
        ->assertSee('₹25,000')
        ->assertSee('—');

    $this->actingAs(staffEditorWithoutPayroll());

    Livewire::test(StaffList::class)
        ->assertDontSee('Monthly salary')
        ->assertDontSee('₹25,000');
});

it('gives the salary a step of its own, only to a payroll.structure holder', function () {
    $keys = fn () => array_column(Livewire::test(StaffForm::class)->get('steps'), 'key');

    expect($keys())->toBe(['appointment', 'person', 'contact', 'qualification', 'statutory', 'salary', 'documents'])
        ->and(StaffForm::salaryStep())->toBe(6);

    Livewire::test(StaffForm::class)
        ->set('step', 5)
        ->assertDontSeeHtml('data-guide="salary"')
        ->set('step', 6)
        ->assertSeeHtml('data-guide="salary"');

    $this->actingAs(staffEditorWithoutPayroll());

    expect($keys())->not->toContain('salary');
});

it('offers Salary setup in the row actions, opening the Salary step', function () {
    $person = $this->payrollStaff(['first_name' => 'Neha', 'last_name' => 'Kulkarni']);
    $link = route('staff.edit', ['staff' => $person, 'step' => StaffForm::salaryStep()]);

    Livewire::test(StaffList::class)
        ->assertSee('Salary setup')
        ->assertSeeHtml(e($link));

    $this->actingAs(staffEditorWithoutPayroll());

    Livewire::test(StaffList::class)
        ->assertDontSee('Salary setup');
});
