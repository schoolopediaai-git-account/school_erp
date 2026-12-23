<?php

use App\Livewire\Payroll\SalarySetup;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryComponentBase;
use App\Models\Payroll\SalaryTemplate;
use App\Models\Payroll\StaffSalaryStructure;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollSettingsService;
use App\Services\Payroll\SalarySetupService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| The Salary setup screen (M16-02): it holds what is typed and hands it to
| SalarySetupService. These check the wiring - each step renders, each
| drawer saves through the service, refusals land on the right field, and
| only `payroll.structure` may use it.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-06 10:00'));
    $this->setUpPayroll();
    $this->setup = app(SalarySetupService::class);
});

it('renders every tab and step', function () {
    $this->get(route('payroll.setup'))->assertOk()->assertSee('Salary setup');

    Livewire::test(SalarySetup::class)
        ->assertSet('tab', 'staff')
        ->assertSee('Type each person’s monthly salary.')
        ->call('goToStep', 1)->assertSet('tab', 'advanced')
        ->assertSee('Basic')
        ->assertSee('Provident fund')
        ->call('goToStep', 2)->assertSee('No templates yet')
        ->call('goToStep', 3)->assertSet('tab', 'staff')->assertSee('Nobody to show')
        ->call('showTab', 'settings')->assertSee('Days in a month')->assertSee('Nothing saved yet');
});

it('refuses a person without payroll.structure', function () {
    $this->actingAs($this->payrollUser('teacher'));

    $this->get(route('payroll.setup'))->assertForbidden();
    Livewire::test(SalarySetup::class)->assertForbidden();
});

it('lets an accountant in, who holds payroll.structure by default', function () {
    $this->actingAs($this->payrollUser('accountant'));

    Livewire::test(SalarySetup::class)->assertOk();
});

it('offers to start from the gross on staff records, and does', function () {
    $staff = $this->payrollStaff(['gross_salary' => '24000']);

    Livewire::test(SalarySetup::class)
        ->assertSeeHtml('dusk="start-from-gross"')
        ->call('seedFromGross')
        ->assertSet('tab', 'staff')
        // The banner goes (the guide's own text still names the button).
        ->assertDontSeeHtml('dusk="start-from-gross"')
        ->assertSee($staff->fullName())
        // No break-up: the figure sits in the row's own box.
        ->assertSet("monthly.{$staff->id}", '24000');

    expect($this->setup->structureOn($staff, now())->gross)->toBe('24000.00');
});

it('adds the usual components on an empty school', function () {
    SalaryComponentBase::query()->delete();
    SalaryComponent::query()->delete();

    Livewire::test(SalarySetup::class)
        ->call('showTab', 'advanced')
        ->assertSee('Add the usual components')
        ->call('seedDefaults');

    expect(SalaryComponent::query()->count())->toBe(count(SalaryComponent::DEFAULTS));
});

it('adds a component in the drawer and shows a refusal on its field', function () {
    Livewire::test(SalarySetup::class)
        ->call('newComponent')
        ->assertSet('componentId', 0)
        ->set('componentForm.name', 'Basic')
        ->set('componentForm.short_name', 'B2')
        ->call('saveComponent')
        ->assertHasErrors('componentForm.name')
        ->set('componentForm.name', 'Hostel warden allowance')
        ->set('componentForm.short_name', 'Warden')
        ->set('componentForm.calc', 'percent_of')
        ->set('componentForm.bases.'.$this->payComponent('BASIC')->id, true)
        ->set('componentForm.percent', '4')
        ->call('saveComponent')
        ->assertHasNoErrors()
        ->assertSet('componentId', null);

    $c = SalaryComponent::query()->where('name', 'Hostel warden allowance')->with('bases')->first();
    expect($c->bases->pluck('system_code')->all())->toBe(['BASIC'])->and($c->percent)->toBe('4.000');
});

it('removes a component only after the confirm dialog, switching off one in use', function () {
    $hra = $this->payComponent('HRA');

    Livewire::test(SalarySetup::class)
        ->call('editComponent', $hra->id)
        ->call('askRemoveComponent', $hra->id)
        ->assertSee('Remove House rent allowance?')
        ->call('removeComponent');

    // A system component is never deleted.
    expect($hra->fresh()->is_active)->toBeFalse();
});

it('saves a slab for PT in the component drawer', function () {
    $pt = $this->payComponent('PT');

    Livewire::test(SalarySetup::class)
        ->call('editComponent', $pt->id)
        ->set('slabFrom', '2026-10-01')
        ->set('bands', [
            ['from' => '0', 'to' => '15000', 'amount' => '0'],
            ['from' => '15001', 'to' => '', 'amount' => '200'],
        ])
        ->call('saveSlab')
        ->assertHasNoErrors();

    expect($this->setup->slabsOn($pt, '2026-10-31'))->toHaveCount(2);
});

it('saves a template from the drawer', function () {
    $basic = $this->payComponent('BASIC')->id;
    $hra = $this->payComponent('HRA')->id;

    Livewire::test(SalarySetup::class)
        ->call('goToStep', 2)
        ->call('newTemplate')
        ->set('templateForm.name', 'TGT Teacher')
        ->set("templateForm.lines.{$basic}.value", '18000')
        ->set("templateForm.lines.{$hra}.on", true)
        ->set("templateForm.lines.{$hra}.value", '10')
        ->call('saveTemplate')
        ->assertHasNoErrors()
        ->assertSee('TGT Teacher');

    $t = SalaryTemplate::query()->where('name', 'TGT Teacher')->with('lines')->first();
    expect($t->lines->pluck('value', 'component_id')->map(fn ($v) => (string) $v)->all())
        ->toBe([$basic => '18000.000', $hra => '10.000']);
});

it('previews a template change and applies it through the confirm', function () {
    $basic = $this->payComponent('BASIC')->id;
    $hra = $this->payComponent('HRA')->id;
    $t = $this->setup->saveTemplate(['name' => 'Clerk', 'lines' => [$basic => '15000', $hra => '10']]);
    $staff = $this->payrollStaff(['first_name' => 'Kiran']);
    $this->setup->saveStructure($staff, ['template_id' => $t->id, 'lines' => [$basic => '15000', $hra => '10']], '2026-04-01');

    Livewire::test(SalarySetup::class)
        ->call('goToStep', 2)
        ->call('editTemplate', $t->id)
        ->assertSee('1 staff member is on it today.')
        ->set("templateForm.lines.{$hra}.value", '20')
        ->set('templateFrom', '2026-11-01')
        ->call('previewTemplate')
        ->assertSet('templatePreviewing', true)
        ->assertSee('Kiran')
        ->assertSee('+₹1,500')
        ->assertSeeHtml('data-confirm-title')
        ->call('applyTemplate')
        ->assertSet('templateId', null);

    expect($this->setup->structureOn($staff, '2026-11-01')->gross)->toBe('18000.00')
        ->and($this->setup->structureOn($staff, '2026-10-31')->gross)->toBe('16500.00');
});

it('editing a template field drops a stale preview', function () {
    $basic = $this->payComponent('BASIC')->id;
    $t = $this->setup->saveTemplate(['name' => 'Clerk', 'lines' => [$basic => '15000']]);
    $this->setup->saveStructure($this->payrollStaff(), ['template_id' => $t->id, 'lines' => [$basic => '15000']], '2026-04-01');

    Livewire::test(SalarySetup::class)
        ->call('editTemplate', $t->id)
        ->call('previewTemplate')
        ->assertSet('templatePreviewing', true)
        ->set('templateFrom', '2026-12-01')
        ->assertSet('templatePreviewing', false)
        // Apply without a fresh preview does nothing.
        ->call('applyTemplate');

    expect(StaffSalaryStructure::query()->count())->toBe(1);
});

it('sets a staff salary in the drawer with a live preview', function () {
    $basic = $this->payComponent('BASIC')->id;
    $da = $this->payComponent('DA')->id;
    $staff = $this->payrollStaff(['first_name' => 'Ramesh', 'pf_uan' => '100100100100']);

    Livewire::test(SalarySetup::class)
        ->call('goToStep', 3)
        ->assertSee('No salary yet')
        ->call('editSalary', $staff->id)
        ->assertSet('salary.pf_applicable', true)
        ->set('salary.from', '2026-10-01')
        ->set("salary.lines.{$basic}.on", true)
        ->set("salary.lines.{$basic}.value", '18000')
        ->set("salary.lines.{$da}.on", true)
        ->set("salary.lines.{$da}.value", '17')
        ->assertSee('₹21,060') // 18,000 + 3,060
        ->call('saveSalary')
        ->assertHasNoErrors()
        ->assertSet('staffId', null);

    $s = $this->setup->structureOn($staff, '2026-10-01');
    expect($s->gross)->toBe('21060.00')->and($s->pf_applicable)->toBeTrue();
});

it('puts a bad figure on its field in the staff drawer', function () {
    $basic = $this->payComponent('BASIC')->id;
    $staff = $this->payrollStaff();

    Livewire::test(SalarySetup::class)
        ->call('editSalary', $staff->id)
        ->set("salary.lines.{$basic}.on", true)
        ->set("salary.lines.{$basic}.value", 'abc')
        ->call('saveSalary')
        ->assertHasErrors("salary.lines.{$basic}.value")
        ->assertSet('staffId', $staff->id);

    expect(StaffSalaryStructure::query()->count())->toBe(0);
});

it('splits a gross into the chosen template', function () {
    $basic = $this->payComponent('BASIC')->id;
    $da = $this->payComponent('DA')->id;
    $t = $this->setup->saveTemplate(['name' => 'TGT', 'lines' => [$basic => '0', $da => '25']]);
    $staff = $this->payrollStaff();

    Livewire::test(SalarySetup::class)
        ->call('editSalary', $staff->id)
        ->set('salary.template_id', (string) $t->id)
        ->assertSet("salary.lines.{$da}.on", true)
        ->set('salary.gross', '25,000')
        ->call('splitGross')
        ->assertSet("salary.lines.{$basic}.value", '20000');
});

it('previews a raise and applies it', function () {
    $basic = $this->payComponent('BASIC')->id;
    $staff = $this->payrollStaff(['first_name' => 'Asha']);
    $this->setup->saveStructure($staff, ['lines' => [$basic => '20000']], '2026-04-01');

    Livewire::test(SalarySetup::class)
        ->call('goToStep', 3)
        ->call('openRaise')
        ->assertSet('raise.component_id', (string) $basic)
        ->set('raise.value', '5')
        ->set('raise.from', '2027-04-01')
        ->call('previewRaise')
        ->assertSee('Asha')
        ->assertSee('+₹1,000')
        ->call('applyRaise')
        ->assertSet('raiseOpen', false);

    expect($this->setup->structureOn($staff, '2027-04-01')->gross)->toBe('21000.00');
});

it('refuses a raise of zero on its field', function () {
    $this->setup->saveStructure($this->payrollStaff(), ['lines' => [$this->payComponent('BASIC')->id => '20000']], '2026-04-01');

    Livewire::test(SalarySetup::class)
        ->call('openRaise')
        ->set('raise.value', '0')
        ->call('previewRaise')
        ->assertHasErrors('raise.value')
        ->assertSet('raisePreviewing', false);
});

it('saves the payroll settings from a date', function () {
    Livewire::test(SalarySetup::class)
        ->call('showTab', 'settings')
        ->set('settingsFrom', '2026-11-01')
        ->set('settings.day_basis', 'fixed_30')
        ->set('settings.lates_per_half_day', '3')
        ->call('saveSettings')
        ->assertHasNoErrors()
        ->set('settings.pf_employee_rate', '150')
        ->call('saveSettings')
        ->assertHasErrors('settings.pf_employee_rate');

    $on = app(PayrollSettingsService::class)->on(Carbon::parse('2026-11-15'));
    expect($on->day_basis)->toBe('fixed_30')->and($on->lates_per_half_day)->toBe(3);
});

it('filters staff to those with no salary yet', function () {
    $basic = $this->payComponent('BASIC')->id;
    $on = $this->payrollStaff(['first_name' => 'Onkar']);
    $this->payrollStaff(['first_name' => 'Nidhi']);
    $this->setup->saveStructure($on, ['lines' => [$basic => '9000']], '2026-04-01');

    Livewire::test(SalarySetup::class)
        ->assertSee('Onkar')->assertSee('Nidhi')
        ->set('show', 'missing')
        ->assertSee('Nidhi')->assertDontSee('Onkar');
});

it('pages a long staff list', function () {
    foreach (range(1, 30) as $i) {
        $this->payrollStaff(['first_name' => sprintf('Person%02d', $i)]);
    }

    Livewire::test(SalarySetup::class)
        ->call('goToStep', 3)
        ->assertSee('Person01')
        ->assertDontSee('Person30')
        ->call('gotoPage', 2)
        ->assertSee('Person30');
});

it('picks an accounts ledger in the component drawer and shows it in the list', function () {
    $chart = app(ChartOfAccountsService::class);
    $chart->ensureInstalled();
    $expense = $chart->ledgerId('salary_teaching');
    $liability = $chart->ledgerId('salary_payable');

    $screen = Livewire::test(SalarySetup::class)
        ->call('showTab', 'advanced')
        ->call('newComponent')
        ->assertSet('componentForm.ledger_id', '')
        ->assertSee('Accounts ledger')
        ->assertSee('Salary - teaching staff')
        ->assertDontSee('Salary payable')
        // A deduction's ledger on an earning is refused on the field.
        ->set('componentForm.name', 'Warden allowance')
        ->set('componentForm.short_name', 'Warden')
        ->set('componentForm.ledger_id', (string) $liability)
        ->call('saveComponent')
        ->assertHasErrors('componentForm.ledger_id')
        ->set('componentForm.ledger_id', (string) $expense)
        ->call('saveComponent')
        ->assertHasNoErrors()
        ->assertSet('componentId', null);

    $warden = SalaryComponent::query()->where('name', 'Warden allowance')->first();
    expect($warden->ledger_id)->toBe($expense);

    $screen->assertSeeHtml('dusk="component-ledger-'.$warden->id.'"')->assertSee('Salary - teaching staff');

    // Editing loads it; switching the kind starts the ledger over, and the list changes.
    $screen->call('editComponent', $warden->id)
        ->assertSet('componentForm.ledger_id', (string) $expense)
        ->set('componentForm.kind', 'deduction')
        ->assertSet('componentForm.ledger_id', '')
        ->assertSee('Salary payable');
});

it('offers no ledger for PF: it always goes to its own payable', function () {
    Livewire::test(SalarySetup::class)
        ->call('editComponent', $this->payComponent('PF')->id)
        ->assertSeeHtml('dusk="component-ledger-fixed"')
        ->assertDontSeeHtml('dusk="component-ledger"');
});

it('sets an hourly salary in the drawer: Basic ticked, rate required, shown per hour in the list', function () {
    $basic = $this->payComponent('BASIC')->id;
    $staff = $this->payrollStaff(['first_name' => 'Gita', 'last_name' => 'Guest']);

    $screen = Livewire::test(SalarySetup::class)
        ->call('goToStep', 3)
        ->call('editSalary', $staff->id)
        ->assertSet('salary.pay_basis', 'monthly')
        ->assertDontSee('Hourly rate')
        ->set('salary.from', '2026-10-01')
        ->set('salary.pay_basis', 'hourly')
        ->assertSet("salary.lines.{$basic}.on", true)
        ->assertSee('Hourly rate')
        ->assertSee('Basic here counts no hours')
        ->call('saveSalary')
        ->assertHasErrors('salary.hourly_rate')
        ->assertSet('staffId', $staff->id);

    expect(StaffSalaryStructure::query()->count())->toBe(0);

    $screen->set('salary.hourly_rate', '187.50')
        ->call('saveSalary')
        ->assertHasNoErrors()
        ->assertSet('staffId', null)
        ->assertSee('₹187.50 / hour')
        ->assertSee('Paid by the hour');

    $s = $this->setup->structureOn($staff, '2026-10-01');
    expect($s->pay_basis)->toBe('hourly')->and($s->hourly_rate)->toBe('187.50');

    // Opening it again reads the basis and the rate back.
    $screen->call('editSalary', $staff->id)
        ->assertSet('salary.pay_basis', 'hourly')
        ->assertSet('salary.hourly_rate', '187.5');
});

it('puts a missing Basic on the pay basis field for an hourly salary', function () {
    $basic = $this->payComponent('BASIC')->id;
    $staff = $this->payrollStaff();

    Livewire::test(SalarySetup::class)
        ->call('editSalary', $staff->id)
        ->set('salary.pay_basis', 'hourly')
        ->set('salary.hourly_rate', '200')
        ->set("salary.lines.{$basic}.on", false)
        ->call('saveSalary')
        ->assertHasErrors('salary.pay_basis');

    expect(StaffSalaryStructure::query()->count())->toBe(0);
});
