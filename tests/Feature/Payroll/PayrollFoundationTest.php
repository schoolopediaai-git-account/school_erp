<?php

use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Livewire\Payroll\DeductionApprovals;
use App\Livewire\Payroll\PayrollRuns;
use App\Livewire\Payroll\SalarySetup;
use App\Models\Holiday;
use App\Models\Payroll\PayrollDeduction;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\PayrollSetting;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Role;
use App\Services\Payroll\PayrollSettingsService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Navigation\Menu;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| Payroll phase 1, the foundation (payroll design §11, §15, §16): the six
| abilities that replace payroll.manage, the menu and routes, the settings
| service, and the append-only guards on the sheet.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-06 10:00'));
    $this->setUpPayroll();
});

// ---------------------------------------------------------------- abilities --

it('splits payroll.manage into six abilities, given as §11 says', function () {
    $all = ['payroll.view', 'payroll.structure', 'payroll.approve_deductions', 'payroll.prepare', 'payroll.approve', 'payroll.pay'];

    expect(Abilities::all())->toContain(...$all)
        ->and(Abilities::all())->not->toContain('payroll.manage')
        ->and(Abilities::defaults('admin'))->toContain(...$all)
        ->and(Abilities::defaults('principal'))->toContain(...$all)
        ->and(Abilities::defaults('accountant'))->toContain('payroll.view', 'payroll.structure', 'payroll.prepare', 'payroll.pay')
        ->and(Abilities::defaults('accountant'))->not->toContain('payroll.approve')
        ->and(Abilities::defaults('accountant'))->not->toContain('payroll.approve_deductions');

    foreach (['teacher', 'clerk', 'class_teacher', 'vice_principal', 'auditor', 'parent'] as $role) {
        expect(array_filter(Abilities::defaults($role), fn ($a) => str_starts_with($a, 'payroll.')))->toBe([], $role);
    }
});

it('offers each payroll ability as a tick on Settings -> Permissions', function () {
    $ticks = collect(Abilities::catalogue())->flatten(1)->pluck('ability');

    expect($ticks)->toContain('payroll.view', 'payroll.structure', 'payroll.approve_deductions', 'payroll.prepare', 'payroll.approve', 'payroll.pay')
        ->and($ticks)->not->toContain('payroll.manage');
});

it('moves a role that held payroll.manage, and edited roles, onto the new abilities', function () {
    $migration = require database_path('migrations/2026_10_06_301300_split_payroll_abilities.php');
    $role = fn (string $code) => Role::query()->where('code', $code)->firstOrFail();

    // The vice principal was given payroll on Permissions; the accountant's
    // role was edited before payroll existed; the teacher's never was.
    $vp = $role('vice_principal');
    $vp->update(['abilities_configured_at' => now()]);
    DB::table('role_abilities')->insert(['role_id' => $vp->id, 'ability' => 'payroll.manage', 'created_at' => now(), 'updated_at' => now()]);
    $role('accountant')->update(['abilities_configured_at' => now()]);
    $person = $this->payrollUser('teacher');
    DB::table('user_abilities')->insert(['user_id' => $person->id, 'ability' => 'payroll.manage', 'granted' => true, 'created_at' => now(), 'updated_at' => now()]);

    $migration->up();
    $migration->up(); // twice is harmless

    $held = fn (Role $r) => DB::table('role_abilities')->where('role_id', $r->id)->where('ability', 'like', 'payroll.%')->orderBy('ability')->pluck('ability')->all();

    expect($held($vp))->toBe(['payroll.approve', 'payroll.approve_deductions', 'payroll.pay', 'payroll.prepare', 'payroll.structure', 'payroll.view'])
        ->and($held($role('accountant')))->toBe(['payroll.pay', 'payroll.prepare', 'payroll.structure', 'payroll.view'])
        ->and($held($role('teacher')))->toBe([])
        ->and(DB::table('user_abilities')->where('user_id', $person->id)->where('granted', true)->count())->toBe(6)
        ->and(DB::table('role_abilities')->where('ability', 'payroll.manage')->exists())->toBeFalse()
        ->and(DB::table('user_abilities')->where('ability', 'payroll.manage')->exists())->toBeFalse();

    app(RoleAbilities::class)->forget();
    expect(Abilities::allows($this->payrollUser('vice_principal'), 'payroll.approve'))->toBeTrue();
});

// ----------------------------------------------------------- menu and routes --

it('puts Payroll in the Staff menu, ready, with its pages under it', function () {
    $entry = collect(Menu::sections()[__('Staff')])->firstWhere('icon', 'payroll');

    expect($entry['ready'])->toBeTrue()
        ->and($entry['route'])->toBe('payroll.index')
        ->and($entry['ability'])->toBe('payroll.view')
        ->and(collect($entry['children'])->pluck('route')->all())->toBe(['payroll.index', 'payroll.deductions', 'payroll.advances', 'payroll.statutory', 'payroll.reports', 'payroll.setup']);

    foreach (['payroll.index', 'payroll.run', 'payroll.setup', 'payroll.deductions', 'payroll.payslip', 'payroll.payslips'] as $name) {
        expect(app('router')->has($name))->toBeTrue($name);
    }
});

it('opens every payroll page for the principal, and shows the menu', function () {
    $this->actingAs($this->payrollUser('principal'));
    $run = PayrollRun::factory()->create();

    $this->get(route('payroll.index'))->assertOk()->assertSee(__('Deduction approval'))->assertSee(__('Salary setup'));
    $this->get(route('payroll.run', $run))->assertOk()->assertSee('October 2026');
    $this->get(route('payroll.setup'))->assertOk();
    $this->get(route('payroll.deductions'))->assertOk();
});

it('keeps the accountant out of deduction approval only', function () {
    $this->actingAs($this->payrollUser('accountant'));

    $this->get(route('payroll.index'))->assertOk()->assertDontSee(__('Deduction approval'));
    $this->get(route('payroll.setup'))->assertOk();
    $this->get(route('payroll.deductions'))->assertForbidden();
    Livewire::test(DeductionApprovals::class)->assertForbidden();
});

it('keeps a teacher out of payroll altogether', function () {
    $this->actingAs($this->payrollUser('teacher'));
    $run = PayrollRun::factory()->create();

    $this->get(route('payroll.index'))->assertForbidden();
    $this->get(route('payroll.run', $run))->assertForbidden();
    $this->get(route('payroll.setup'))->assertForbidden();
    $this->get(route('payroll.payslips', $run))->assertForbidden();
    Livewire::test(PayrollRuns::class)->assertForbidden();
    Livewire::test(SalarySetup::class)->assertForbidden();
});

it('serves the payslip routes as PDFs', function () {
    $run = PayrollRun::factory()->create();
    $line = PayrollLine::factory()->create([
        'run_id' => $run->id,
        'structure_id' => $this->salaryFor($this->payrollStaff(), ['BASIC' => '10000'])->id,
    ]);

    $this->get(route('payroll.payslips', $run))->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->get(route('payroll.payslip', $line))->assertOk()->assertHeader('content-type', 'application/pdf');
});

// ------------------------------------------------------------------ settings --

it('hands back the §15 defaults until the school saves its own', function () {
    $service = app(PayrollSettingsService::class);
    $setting = $service->on(Carbon::parse('2026-10-31'));

    expect($setting->exists)->toBeFalse()
        ->and($setting->day_basis)->toBe(PayrollSetting::DAY_BASIS_CALENDAR)
        ->and($setting->attendance_deduction)->toBeTrue()
        ->and($setting->lates_per_half_day)->toBeNull()
        ->and($setting->pf_employee_rate)->toBe('12.000')
        ->and($setting->pf_employer_rate)->toBe('12.000')
        ->and($setting->pf_wage_ceiling)->toBe('15000.00')
        ->and($setting->esi_employee_rate)->toBe('0.750')
        ->and($setting->esi_employer_rate)->toBe('3.250')
        ->and($setting->esi_gross_limit)->toBe('21000.00');
});

it('saves settings from a date, leaving earlier months on what they had', function () {
    $service = app(PayrollSettingsService::class);
    $saved = $service->save(['day_basis' => 'fixed_30', 'lates_per_half_day' => '3'], '2026-11-01');

    expect($saved->exists)->toBeTrue()
        ->and($saved->day_basis)->toBe('fixed_30')
        ->and($saved->lates_per_half_day)->toBe(3)
        // Kept from what was in force: the defaults.
        ->and($saved->pf_wage_ceiling)->toBe('15000.00')
        ->and($saved->created_by)->toBe($this->admin->id)
        ->and($service->on(Carbon::parse('2026-10-31'))->day_basis)->toBe('calendar')
        ->and($service->on(Carbon::parse('2026-11-01'))->day_basis)->toBe('fixed_30');

    // The same date again replaces that row; empty ceiling is "no ceiling".
    $service->save(['pf_wage_ceiling' => ''], Carbon::parse('2026-11-01'));
    expect(PayrollSetting::query()->count())->toBe(1)
        ->and($service->on(Carbon::parse('2027-01-01'))->pf_wage_ceiling)->toBeNull()
        ->and($service->on(Carbon::parse('2027-01-01'))->day_basis)->toBe('fixed_30');
});

it('refuses settings that make no sense', function () {
    $service = app(PayrollSettingsService::class);

    expect(fn () => $service->save(['day_basis' => 'lunar'], '2026-11-01'))->toThrow(DomainRefusal::class)
        ->and(fn () => $service->save(['pf_employee_rate' => '120'], '2026-11-01'))->toThrow(DomainRefusal::class)
        ->and(fn () => $service->save(['esi_employer_rate' => '-1'], '2026-11-01'))->toThrow(DomainRefusal::class)
        ->and(fn () => $service->save(['lates_per_half_day' => '2.5'], '2026-11-01'))->toThrow(DomainRefusal::class)
        ->and(fn () => $service->save(['lates_per_half_day' => -3], '2026-11-01'))->toThrow(DomainRefusal::class)
        ->and(fn () => $service->save(['pf_wage_ceiling' => 'abc'], '2026-11-01'))->toThrow(DomainRefusal::class)
        ->and(PayrollSetting::query()->count())->toBe(0);
});

// ----------------------------------------------------------- append-only sheet --

it('keeps an approved sheet as it was, letting only its next step through', function () {
    $run = PayrollRun::factory()->create(['total_net' => '1000']);
    $structure = $this->salaryFor($this->payrollStaff(), ['BASIC' => '1000']);
    $line = PayrollLine::factory()->create(['run_id' => $run->id, 'structure_id' => $structure->id]);
    $part = PayrollLineComponent::create([
        'line_id' => $line->id, 'component_id' => $this->payComponent('BASIC')->id, 'name' => 'Basic', 'short_name' => 'Basic',
        'kind' => 'earning', 'system_code' => 'BASIC', 'full_amount' => '1000', 'amount' => '1000',
    ]);

    // A draft changes freely.
    $run->update(['total_net' => '1100']);
    $line->update(['net' => '1100']);
    $part->update(['amount' => '1100']);

    $run->update(['status' => PayrollRun::STATUS_APPROVED, 'approved_by' => $this->admin->id, 'approved_at' => now()]);

    // The payslip number, once.
    $line->update(['payslip_no' => 'PS/2026-27/0001']);

    expect(fn () => $run->update(['total_net' => '1']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $run->fresh()->update(['status' => PayrollRun::STATUS_DRAFT]))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $run->fresh()->delete())->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $line->fresh()->update(['net' => '1']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $line->fresh()->update(['payslip_no' => 'PS/2026-27/0002']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $line->fresh()->delete())->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $part->fresh()->update(['amount' => '1']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $part->fresh()->delete())->toThrow(LedgerIsAppendOnly::class);

    $run = $run->fresh();
    $run->update(['status' => PayrollRun::STATUS_PAID, 'paid_by' => $this->admin->id, 'paid_at' => now(), 'paid_on' => '2026-11-01']);
    $run->update(['status' => PayrollRun::STATUS_REVERSED, 'reversed_by' => $this->admin->id, 'reversed_at' => now(), 'reversal_reason' => 'Wrong month']);

    expect($run->fresh()->status)->toBe(PayrollRun::STATUS_REVERSED)
        ->and(fn () => $run->fresh()->update(['status' => PayrollRun::STATUS_PAID]))->toThrow(LedgerIsAppendOnly::class);
});

it('lets a draft go, lines and all', function () {
    $run = PayrollRun::factory()->create();
    PayrollLine::factory()->create(['run_id' => $run->id, 'structure_id' => $this->salaryFor($this->payrollStaff(), ['BASIC' => '1000'])->id]);

    $run->delete();

    expect(PayrollLine::query()->count())->toBe(0);
});

it('has one live sheet a month, any number reversed', function () {
    $first = PayrollRun::factory()->create();

    expect(fn () => PayrollRun::factory()->create())->toThrow(QueryException::class);

    $first->update(['status' => PayrollRun::STATUS_APPROVED]);
    $first->update(['status' => PayrollRun::STATUS_REVERSED]);

    $second = PayrollRun::factory()->create();
    expect($second->exists)->toBeTrue()
        ->and(PayrollRun::factory()->month(2026, 11)->create()->period_end->toDateString())->toBe('2026-11-30');
});

it('has one live deduction per staff, day and reason, superseded ones kept', function () {
    $staff = $this->payrollStaff();
    $first = PayrollDeduction::factory()->create(['staff_id' => $staff->id]);

    expect(fn () => PayrollDeduction::factory()->create(['staff_id' => $staff->id]))->toThrow(QueryException::class);

    // Another reason on the same day is its own row.
    PayrollDeduction::factory()->halfDay()->create(['staff_id' => $staff->id]);

    $first->update(['superseded_at' => now()]);
    PayrollDeduction::factory()->create(['staff_id' => $staff->id]);

    expect(PayrollDeduction::query()->where('staff_id', $staff->id)->count())->toBe(3)
        ->and(PayrollDeduction::query()->live()->where('staff_id', $staff->id)->count())->toBe(2);
});

// -------------------------------------------------------------- the rest --

it('makes every holiday one for both students and staff unless it says otherwise', function () {
    $holiday = Holiday::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'date' => '2026-10-20', 'name' => 'Diwali']);

    expect($holiday->fresh()->applies_to)->toBe(Holiday::APPLIES_BOTH)
        ->and(Holiday::APPLIES_TO)->toBe(['students', 'staff', 'both']);
});

it('lists a staff member’s salary versions oldest first', function () {
    $staff = $this->payrollStaff();
    $this->salaryFor($staff, ['BASIC' => '20000'], ['effective_from' => '2027-04-01']);
    $this->salaryFor($staff, ['BASIC' => '18000'], ['effective_from' => '2026-04-01']);

    expect($staff->salaryStructures->pluck('effective_from')->map->toDateString()->all())->toBe(['2026-04-01', '2027-04-01'])
        ->and(fn () => $this->salaryFor($staff, ['BASIC' => '1'], ['effective_from' => '2026-04-01']))->toThrow(QueryException::class)
        ->and(StaffSalaryStructure::query()->first()->lines)->toHaveCount(1);
});
