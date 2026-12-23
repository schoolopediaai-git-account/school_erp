<?php

use App\Livewire\Payroll\SalarySetup;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryComponentBase;
use App\Models\Payroll\StaffSalaryStructure;
use App\Services\Payroll\SalarySetupService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| Salary setup, the simple way (owner, 2026-10-29): the page opens on
| Staff salaries, where each person's monthly salary is typed straight into
| the list. Breaking it into Basic, HRA, PF is optional and lives under
| "Advanced: CTC break-up". The money rules sit in SalarySetupService
| (saveMonthlySalary); these check the screen's wiring.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-06 10:00'));
    $this->setUpPayroll();
    $this->setup = app(SalarySetupService::class);
});

it('opens on Staff salaries with the note and a box for each person', function () {
    $staff = $this->payrollStaff(['first_name' => 'Meena']);

    Livewire::test(SalarySetup::class)
        ->assertSet('tab', 'staff')
        ->assertSee('Type each person’s monthly salary. Breaking it into Basic, HRA, PF is optional — see Advanced.')
        ->assertSee('Advanced: CTC break-up')
        ->assertSee('Meena')
        ->assertSeeHtml('dusk="monthly-'.$staff->id.'"')
        ->assertSeeHtml('dusk="open-raise"')
        ->assertSet("monthly.{$staff->id}", '');
});

it('saves a typed monthly salary from the row, as Basic only', function () {
    $staff = $this->payrollStaff(['first_name' => 'Meena', 'last_name' => 'Joshi', 'joined_on' => '2020-06-01']);

    Livewire::test(SalarySetup::class)
        ->set("monthly.{$staff->id}", '18,500')
        ->call('saveMonthly', $staff->id)
        ->assertHasNoErrors()
        ->assertDispatched('toast', message: 'Salary of Meena Joshi saved from 01/04/2026.', variant: 'success')
        // The box now reads the saved figure.
        ->assertSet("monthly.{$staff->id}", '18500');

    $s = $this->setup->structureOn($staff, now());
    expect($s->gross)->toBe('18500.00')
        ->and($s->template_id)->toBeNull()
        ->and($s->lines)->toHaveCount(1)
        ->and($this->setup->hasBreakup($s))->toBeFalse()
        ->and($staff->fresh()->gross_salary)->toBe('18500.00');
});

it('needs no components first: typing a salary adds the usual ones', function () {
    SalaryComponentBase::query()->delete();
    SalaryComponent::query()->delete();
    $staff = $this->payrollStaff();

    Livewire::test(SalarySetup::class)
        ->set("monthly.{$staff->id}", '12000')
        ->call('saveMonthly', $staff->id)
        ->assertHasNoErrors();

    expect(SalaryComponent::query()->count())->toBe(count(SalaryComponent::DEFAULTS))
        ->and($this->setup->structureOn($staff, now())->gross)->toBe('12000.00');
});

it('puts a bad or missing figure under the row’s box and saves nothing', function (string $typed) {
    $staff = $this->payrollStaff();

    Livewire::test(SalarySetup::class)
        ->set("monthly.{$staff->id}", $typed)
        ->call('saveMonthly', $staff->id)
        ->assertHasErrors("monthly.{$staff->id}")
        ->assertSet("monthly.{$staff->id}", $typed);

    expect(StaffSalaryStructure::query()->count())->toBe(0);
})->with(['empty' => '', 'words' => 'abc', 'zero' => '0', 'negative' => '-500']);

it('clears the error once the box is typed in again', function () {
    $staff = $this->payrollStaff();

    Livewire::test(SalarySetup::class)
        ->set("monthly.{$staff->id}", 'abc')
        ->call('saveMonthly', $staff->id)
        ->assertHasErrors("monthly.{$staff->id}")
        ->set("monthly.{$staff->id}", '15000')
        ->assertHasNoErrors();
});

it('says nothing changed when the same figure is saved again', function () {
    $staff = $this->payrollStaff();
    $this->setup->saveMonthlySalary($staff, '20000');

    Livewire::test(SalarySetup::class)
        ->assertSet("monthly.{$staff->id}", '20000')
        ->call('saveMonthly', $staff->id)
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'info');

    expect(StaffSalaryStructure::query()->count())->toBe(1);
});

it('shows a broken-up salary with its tag and no box, and will not flatten it', function () {
    $staff = $this->payrollStaff(['first_name' => 'Ravi']);
    $this->setup->saveStructure($staff, ['lines' => [$this->payComponent('BASIC')->id => '18000', $this->payComponent('DA')->id => '17']], '2026-04-01');

    Livewire::test(SalarySetup::class)
        ->assertSee('Ravi')
        ->assertSee('Break-up')
        ->assertSee('₹21,060')
        ->assertDontSeeHtml('dusk="monthly-'.$staff->id.'"')
        ->assertNotSet("monthly.{$staff->id}", '21060')
        // Even when called by hand, the row's box refuses: Edit is the way.
        ->set("monthly.{$staff->id}", '25000')
        ->call('saveMonthly', $staff->id)
        ->assertHasErrors("monthly.{$staff->id}");

    expect(StaffSalaryStructure::query()->count())->toBe(1)
        ->and($this->setup->structureOn($staff, now())->gross)->toBe('21060.00');
});

it('opens the full salary drawer from Edit, with the template optional', function () {
    $staff = $this->payrollStaff();

    Livewire::test(SalarySetup::class)
        ->call('editSalary', $staff->id)
        ->assertSet('staffId', $staff->id)
        ->assertSee('Template (optional)')
        ->assertSee('A template is optional');
});

it('offers the staff-record gross only to staff who still have no salary here', function () {
    $paid = $this->payrollStaff(['first_name' => 'Asha']);
    $this->setup->saveMonthlySalary($paid, '20000');
    $waiting = $this->payrollStaff(['first_name' => 'Kiran', 'gross_salary' => '24000']);

    $page = Livewire::test(SalarySetup::class)
        ->assertSeeHtml('dusk="start-from-gross"')
        ->call('seedFromGross')
        ->assertDontSeeHtml('dusk="start-from-gross"');

    expect($this->setup->structureOn($waiting, now())->gross)->toBe('24000.00');

    // The banner belongs to the Staff salaries tab only.
    $this->payrollStaff(['gross_salary' => '9000']);
    $page->call('showTab', 'advanced')->assertDontSeeHtml('dusk="start-from-gross"');
});

it('does not save for somebody who has left', function () {
    $gone = $this->payrollStaff(['status' => 'LEFT']);

    Livewire::test(SalarySetup::class)
        ->set("monthly.{$gone->id}", '15000')
        ->call('saveMonthly', $gone->id);

    expect(StaffSalaryStructure::query()->count())->toBe(0);
});

it('keeps only the boxes of the page showing', function () {
    foreach (range(1, 30) as $i) {
        $this->payrollStaff(['first_name' => sprintf('Person%02d', $i)]);
    }

    $page = Livewire::test(SalarySetup::class);
    expect($page->get('monthly'))->toHaveCount(25);

    $page->call('gotoPage', 2);
    expect($page->get('monthly'))->toHaveCount(5);
});

it('sends an old bookmark to the right tab', function () {
    Livewire::withQueryParams(['tab' => 'setup', 'step' => 2])->test(SalarySetup::class)
        ->assertSet('tab', 'advanced')->assertSet('step', 2)->assertSee('No templates yet');

    Livewire::withQueryParams(['tab' => 'setup', 'step' => 3])->test(SalarySetup::class)
        ->assertSet('tab', 'staff');

    Livewire::withQueryParams(['tab' => 'nonsense'])->test(SalarySetup::class)
        ->assertSet('tab', 'staff');
});
