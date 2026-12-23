<?php

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\Ledger;
use App\Models\ActivityLog;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryComponentBase;
use App\Models\Payroll\SalaryComponentSlab;
use App\Models\Payroll\SalaryTemplate;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\School;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\SalarySetupService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SetsUpPayroll;

/*
| Salary setup (payroll design §4, §16.2; M16-02): components, slabs,
| templates, each staff member's salary from a date, template changes and
| raises with a preview, and the go-live seeding (§4.7).
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-06 10:00'));
    $this->setUpPayroll();
    $this->setup = app(SalarySetupService::class);
});

// ------------------------------------------------------------- seeding

it('seeds the default components once, and again adds nothing', function () {
    // A school with nothing set up yet.
    SalaryComponentBase::query()->delete();
    SalaryComponent::query()->delete();

    expect($this->setup->seedDefaults())->toBe(count(SalaryComponent::DEFAULTS))
        ->and($this->setup->seedDefaults())->toBe(0)
        ->and(SalaryComponent::query()->count())->toBe(count(SalaryComponent::DEFAULTS));

    $da = SalaryComponent::query()->where('system_code', 'DA')->with('bases')->first();
    expect($da->bases->pluck('system_code')->all())->toBe(['BASIC']);
});

it('does not re-add a renamed default that has a system code', function () {
    $this->payComponent('HRA')->update(['name' => 'Rent allowance']);

    expect($this->setup->seedDefaults())->toBe(0);
});

it('starts staff from the gross on their record, from the later of joining and session start', function () {
    $old = $this->payrollStaff(['gross_salary' => '25000', 'joined_on' => '2019-07-01', 'pf_uan' => '100200300400']);
    $new = $this->payrollStaff(['gross_salary' => '18000', 'joined_on' => '2026-08-15']);
    $none = $this->payrollStaff(['gross_salary' => null]);
    $left = $this->payrollStaff(['gross_salary' => '20000', 'status' => 'LEFT']);

    expect($this->setup->seedFromGrossSalary())->toBe(2);

    $s = $this->setup->structureOn($old, '2026-10-31');
    expect($s->effective_from->toDateString())->toBe('2026-04-01')
        ->and($s->gross)->toBe('25000.00')
        ->and($s->pf_applicable)->toBeTrue()
        ->and($s->esi_applicable)->toBeFalse()
        ->and($s->lines)->toHaveCount(1)
        ->and($s->lines->first()->component_id)->toBe($this->payComponent('BASIC')->id)
        ->and((string) $s->lines->first()->value)->toBe('25000.000');

    expect($this->setup->structureOn($new, '2026-10-31')->effective_from->toDateString())->toBe('2026-08-15')
        ->and($this->setup->structureOn($none, '2026-10-31'))->toBeNull()
        ->and($this->setup->structureOn($left, '2026-10-31'))->toBeNull();

    // Idempotent.
    expect($this->setup->seedFromGrossSalary())->toBe(0)
        ->and(StaffSalaryStructure::query()->count())->toBe(2);
});

// ---------------------------------------------------------- components

it('adds a component with bases, logs it, and refuses a duplicate name', function () {
    $c = $this->setup->saveComponent([
        'name' => 'Smart class allowance', 'short_name' => 'Smart', 'kind' => 'earning', 'calc' => 'percent_of',
        'percent' => '5', 'bases' => [$this->payComponent('BASIC')->id], 'prorate' => true, 'counts_for_esi' => true,
    ]);

    expect($c->bases->pluck('id')->all())->toBe([$this->payComponent('BASIC')->id])
        ->and($c->percent)->toBe('5.000')
        ->and(ActivityLog::query()->where('summary', 'like', 'Added salary component%')->exists())->toBeTrue();

    expect(fn () => $this->setup->saveComponent(['name' => 'smart CLASS allowance', 'short_name' => 'X', 'kind' => 'earning', 'calc' => 'fixed']))
        ->toThrow(DomainRefusal::class, 'already a component');
});

it('refuses a percent loop between components', function () {
    $a = $this->setup->saveComponent(['name' => 'A', 'short_name' => 'A', 'kind' => 'earning', 'calc' => 'percent_of', 'bases' => [$this->payComponent('BASIC')->id]]);
    $b = $this->setup->saveComponent(['name' => 'B', 'short_name' => 'B', 'kind' => 'earning', 'calc' => 'percent_of', 'bases' => [$a->id]]);

    expect(fn () => $this->setup->saveComponent(['name' => 'A', 'short_name' => 'A', 'kind' => 'earning', 'calc' => 'percent_of', 'bases' => [$b->id]], $a))
        ->toThrow(DomainRefusal::class, 'loop');
});

it('refuses a percent of a statutory or a deduction for an earning', function () {
    expect(fn () => $this->setup->saveComponent(['name' => 'X', 'short_name' => 'X', 'kind' => 'earning', 'calc' => 'percent_of', 'bases' => [$this->payComponent('PF')->id]]))
        ->toThrow(DomainRefusal::class, 'worked out separately');
});

it('locks how a component is worked out once a salary names it', function () {
    $conv = $this->payComponent('Conveyance allowance');
    $this->salaryFor($this->payrollStaff(), ['BASIC' => '10000', 'Conveyance allowance' => '800']);

    expect(fn () => $this->setup->saveComponent(['name' => $conv->name, 'short_name' => 'Conv.', 'kind' => 'earning', 'calc' => 'percent_of_gross'], $conv))
        ->toThrow(DomainRefusal::class, 'cannot change');

    // A rename is fine.
    $this->setup->saveComponent(['name' => 'Travel allowance', 'short_name' => 'TA', 'kind' => 'earning', 'calc' => 'fixed'], $conv);
    expect($conv->fresh()->name)->toBe('Travel allowance');
});

it('never lets PF stop being worked out by the system', function () {
    $pf = $this->payComponent('PF');

    expect(fn () => $this->setup->saveComponent(['name' => 'PF', 'short_name' => 'PF', 'kind' => 'deduction', 'calc' => 'fixed'], $pf))
        ->toThrow(DomainRefusal::class);

    // Renamed, and the percent of a statutory one needs no bases.
    $this->setup->saveComponent(['name' => 'EPF', 'short_name' => 'EPF', 'kind' => 'deduction', 'calc' => 'percent_of'], $pf);
    expect($pf->fresh()->name)->toBe('EPF');
});

it('deletes an unused component but only switches off one in use or a system one', function () {
    $new = $this->setup->saveComponent(['name' => 'Uniform', 'short_name' => 'Unif.', 'kind' => 'deduction', 'calc' => 'fixed']);
    expect($this->setup->removeComponent($new))->toBe('deleted')
        ->and(SalaryComponent::query()->find($new->id))->toBeNull();

    $hra = $this->payComponent('HRA');
    expect($this->setup->removeComponent($hra))->toBe('retired')
        ->and($hra->fresh()->is_active)->toBeFalse();

    $used = $this->setup->saveComponent(['name' => 'Bus', 'short_name' => 'Bus', 'kind' => 'deduction', 'calc' => 'fixed']);
    $this->salaryFor($this->payrollStaff(), ['BASIC' => '10000', $used->id => '500']);
    expect($this->setup->removeComponent($used))->toBe('retired');
});

it('moves a component up the payslip order', function () {
    $hra = $this->payComponent('HRA');
    $da = $this->payComponent('DA');

    $this->setup->moveComponent($hra, -1);

    expect($hra->fresh()->sort_order)->toBeLessThan($da->fresh()->sort_order);
});

// --------------------------------------------------------------- slabs

it('saves slab bands from a date and refuses overlaps', function () {
    $pt = $this->payComponent('PT');

    $this->setup->saveSlabs($pt, [
        ['from' => '0', 'to' => '10000', 'amount' => '0'],
        ['from' => '10001', 'to' => '15000', 'amount' => '150'],
        ['from' => '15001', 'to' => '', 'amount' => '200'],
    ], '2026-04-01');

    expect($this->setup->slabsOn($pt, '2026-10-01'))->toHaveCount(3)
        ->and($this->setup->slabDates($pt))->toBe(['2026-04-01']);

    expect(fn () => $this->setup->saveSlabs($pt, [
        ['from' => '0', 'to' => '10000', 'amount' => '0'],
        ['from' => '9000', 'to' => '', 'amount' => '200'],
    ], '2026-11-01'))->toThrow(DomainRefusal::class, 'overlap');

    expect(fn () => $this->setup->saveSlabs($pt, [], '2026-11-01'))->toThrow(DomainRefusal::class, 'at least one band');

    // Saving the same date replaces the set.
    $this->setup->saveSlabs($pt, [['from' => '0', 'to' => '', 'amount' => '200']], '2026-04-01');
    expect(SalaryComponentSlab::query()->where('component_id', $pt->id)->count())->toBe(1);
});

it('refuses a slab from a date an approved sheet already covers', function () {
    PayrollRun::factory()->month(2026, 9)->create(['status' => PayrollRun::STATUS_APPROVED]);

    expect(fn () => $this->setup->saveSlabs($this->payComponent('PT'), [['from' => '0', 'to' => '', 'amount' => '200']], '2026-09-01'))
        ->toThrow(DomainRefusal::class, 'already approved');

    $this->setup->saveSlabs($this->payComponent('PT'), [['from' => '0', 'to' => '', 'amount' => '200']], '2026-10-01');
    expect($this->setup->slabDates($this->payComponent('PT')))->toBe(['2026-10-01']);
});

// ----------------------------------------------------------- structures

it('saves a version from a date, works out the gross, and reads the one in force', function () {
    $staff = $this->payrollStaff();

    $first = $this->setup->saveStructure($staff, [
        'lines' => [$this->payComponent('BASIC')->id => '18,000', $this->payComponent('DA')->id => '17', $this->payComponent('HRA')->id => '10'],
        'pf_applicable' => true,
    ], '2026-04-01');

    // 18,000 + 17% (3,060) + 10% (1,800).
    expect($first->gross)->toBe('22860.00');

    $raise = $this->setup->saveStructure($staff, [
        'lines' => [$this->payComponent('BASIC')->id => '20000', $this->payComponent('DA')->id => '17', $this->payComponent('HRA')->id => '10'],
    ], '2026-11-01');

    expect($raise->id)->not->toBe($first->id)
        ->and($raise->pf_applicable)->toBeTrue() // carried from the version in force
        ->and($this->setup->structureOn($staff, '2026-10-31')->id)->toBe($first->id)
        ->and($this->setup->structureOn($staff, '2026-11-01')->id)->toBe($raise->id)
        ->and($this->setup->structureOn($staff, '2026-03-31'))->toBeNull()
        ->and(StaffSalaryStructure::query()->count())->toBe(2);

    // Logged, with old and new.
    $log = ActivityLog::query()->where('subject_type', 'StaffSalaryStructure')->where('subject_id', $raise->id)->first();
    expect($log->changed_fields['Basic'])->toBe(['from' => '18000.000', 'to' => '20000.000']);
});

it('writes nothing when the salary is the same as the one in force', function () {
    $staff = $this->payrollStaff();
    $lines = [$this->payComponent('BASIC')->id => '18000'];

    $a = $this->setup->saveStructure($staff, ['lines' => $lines], '2026-04-01');
    $b = $this->setup->saveStructure($staff, ['lines' => $lines], '2026-11-01');

    expect($b->id)->toBe($a->id)->and(StaffSalaryStructure::query()->count())->toBe(1);
});

it('replaces a same-date version until an approved sheet has used it', function () {
    $staff = $this->payrollStaff();
    $basic = $this->payComponent('BASIC')->id;

    $v = $this->setup->saveStructure($staff, ['lines' => [$basic => '18000']], '2026-04-01');
    $again = $this->setup->saveStructure($staff, ['lines' => [$basic => '19000']], '2026-04-01');

    expect($again->id)->toBe($v->id)->and($again->gross)->toBe('19000.00');

    $run = PayrollRun::factory()->month(2026, 9)->create(['status' => PayrollRun::STATUS_DRAFT]);
    PayrollLine::factory()->create(['run_id' => $run->id, 'staff_id' => $staff->id, 'structure_id' => $v->id]);
    $run->update(['status' => PayrollRun::STATUS_APPROVED]);

    expect(fn () => $this->setup->saveStructure($staff, ['lines' => [$basic => '20000']], '2026-04-01'))
        ->toThrow(DomainRefusal::class, 'already been paid');

    // From a later date it is a new version.
    expect($this->setup->saveStructure($staff, ['lines' => [$basic => '20000']], '2026-10-01')->id)->not->toBe($v->id);
});

it('needs a stated gross for percent-of-gross earnings and keeps it', function () {
    $basicPct = $this->setup->saveComponent(['name' => 'Basic pay %', 'short_name' => 'BP', 'kind' => 'earning', 'calc' => 'percent_of_gross', 'percent' => '50']);
    $staff = $this->payrollStaff();

    expect(fn () => $this->setup->saveStructure($staff, ['lines' => [$basicPct->id => '50']], '2026-04-01'))
        ->toThrow(DomainRefusal::class, 'type the gross');

    $s = $this->setup->saveStructure($staff, ['lines' => [$basicPct->id => '50'], 'gross' => '30000'], '2026-04-01');
    expect($s->gross)->toBe('30000.00');
});

it('refuses figures out of range and a salary after the staff member left', function () {
    $staff = $this->payrollStaff();

    expect(fn () => $this->setup->saveStructure($staff, ['lines' => [$this->payComponent('BASIC')->id => '-5']], '2026-04-01'))
        ->toThrow(DomainRefusal::class)
        ->and(fn () => $this->setup->saveStructure($staff, ['lines' => [$this->payComponent('DA')->id => '1500']], '2026-04-01'))
        ->toThrow(DomainRefusal::class)
        ->and(fn () => $this->setup->saveStructure($staff, ['lines' => [$this->payComponent('BASIC')->id => 'abc']], '2026-04-01'))
        ->toThrow(DomainRefusal::class);

    $gone = $this->payrollStaff(['left_on' => '2026-06-30', 'status' => 'LEFT']);
    expect(fn () => $this->setup->saveStructure($gone, ['lines' => [$this->payComponent('BASIC')->id => '10000']], '2026-07-01'))
        ->toThrow(DomainRefusal::class, 'left on');
});

it('drops statutory lines: PF, ESI and PT come from the flags', function () {
    $staff = $this->payrollStaff();

    $s = $this->setup->saveStructure($staff, [
        'lines' => [$this->payComponent('BASIC')->id => '12000', $this->payComponent('PF')->id => '12'],
        'pf_applicable' => true,
    ], '2026-04-01');

    expect($s->lines->pluck('component_id')->all())->toBe([$this->payComponent('BASIC')->id]);
});

it('splits a gross through a template', function () {
    $t = $this->setup->saveTemplate(['name' => 'TGT', 'lines' => [
        $this->payComponent('BASIC')->id => '0', $this->payComponent('DA')->id => '20', $this->payComponent('HRA')->id => '10',
    ]]);

    $split = $this->setup->splitGross($t, '26,000');

    // Basic x 1.3 = 26,000.
    expect($split['values'][$this->payComponent('BASIC')->id])->toBe('20000.00')
        ->and($split['unallocated'])->toBe('0.00');
});

// ------------------------------------------------------------ templates

it('marks the lines that differ from the template, but never Basic', function () {
    $t = $this->setup->saveTemplate(['name' => 'Clerk', 'lines' => [
        $this->payComponent('BASIC')->id => '15000', $this->payComponent('HRA')->id => '10', $this->payComponent('Conveyance allowance')->id => '800',
    ]]);

    $s = $this->setup->saveStructure($this->payrollStaff(), [
        'template_id' => $t->id,
        'lines' => [$this->payComponent('BASIC')->id => '16000', $this->payComponent('HRA')->id => '10', $this->payComponent('Conveyance allowance')->id => '1200'],
    ], '2026-04-01');

    $overrides = $s->lines->where('is_override', true)->pluck('component_id')->all();
    expect($overrides)->toBe([$this->payComponent('Conveyance allowance')->id]);
});

it('previews a template change staff by staff and applies it from a date, keeping Basic and overrides', function () {
    $basic = $this->payComponent('BASIC')->id;
    $hra = $this->payComponent('HRA')->id;
    $conv = $this->payComponent('Conveyance allowance')->id;

    $t = $this->setup->saveTemplate(['name' => 'TGT Teacher', 'lines' => [$basic => '18000', $hra => '10', $conv => '800']]);
    $other = $this->setup->saveTemplate(['name' => 'Peon', 'lines' => [$basic => '9000']]);

    $ramesh = $this->payrollStaff(['first_name' => 'Ramesh']);
    $sunita = $this->payrollStaff(['first_name' => 'Sunita']);
    $mohan = $this->payrollStaff(['first_name' => 'Mohan']);

    $this->setup->saveStructure($ramesh, ['template_id' => $t->id, 'lines' => [$basic => '18000', $hra => '10', $conv => '800']], '2026-04-01');
    // Sunita has her own conveyance.
    $this->setup->saveStructure($sunita, ['template_id' => $t->id, 'lines' => [$basic => '20000', $hra => '10', $conv => '1500']], '2026-04-01');
    $this->setup->saveStructure($mohan, ['template_id' => $other->id, 'lines' => [$basic => '9000']], '2026-04-01');

    // HRA 10% -> 12%, conveyance 800 -> 1,000.
    $new = [$basic => '18000', $hra => '12', $conv => '1000'];
    $preview = $this->setup->previewTemplateChange($t, $new, '2026-11-01');

    expect($preview['totals']['staff'])->toBe(2)
        ->and($preview['totals']['changed'])->toBe(2)
        // Ramesh: +360 HRA +200 conveyance; Sunita: +400 HRA, own conveyance kept.
        ->and($preview['totals']['difference'])->toBe('960.00');

    $rows = collect($preview['rows'])->keyBy('name');
    expect($rows['Ramesh '.$ramesh->last_name]['difference'])->toBe('560.00')
        ->and($rows['Sunita '.$sunita->last_name]['difference'])->toBe('400.00');

    // Nothing written yet.
    expect(StaffSalaryStructure::query()->count())->toBe(3);

    $result = $this->setup->applyTemplate($t, $new, '2026-11-01');

    expect($result['applied'])->toBe(2)
        ->and(StaffSalaryStructure::query()->count())->toBe(5)
        ->and($t->fresh()->lines->firstWhere('component_id', $hra)->value)->toBe('12.000');

    $sunitaNow = $this->setup->structureOn($sunita, '2026-11-01');
    expect((string) $sunitaNow->lines->firstWhere('component_id', $basic)->value)->toBe('20000.000')
        ->and((string) $sunitaNow->lines->firstWhere('component_id', $conv)->value)->toBe('1500.000')
        ->and($sunitaNow->lines->firstWhere('component_id', $conv)->is_override)->toBeTrue();

    // October still pays the old salary.
    expect((string) $this->setup->structureOn($ramesh, '2026-10-31')->lines->firstWhere('component_id', $hra)->value)->toBe('10.000');
});

it('skips a staff member with a later version in a template change', function () {
    $basic = $this->payComponent('BASIC')->id;
    $t = $this->setup->saveTemplate(['name' => 'TGT', 'lines' => [$basic => '18000', $this->payComponent('HRA')->id => '10']]);
    $staff = $this->payrollStaff();

    $this->setup->saveStructure($staff, ['template_id' => $t->id, 'lines' => [$basic => '18000', $this->payComponent('HRA')->id => '10']], '2026-04-01');
    $this->setup->saveStructure($staff, ['template_id' => $t->id, 'lines' => [$basic => '19000', $this->payComponent('HRA')->id => '10']], '2027-01-01');

    $preview = $this->setup->previewTemplateChange($t, [$basic => '18000', $this->payComponent('HRA')->id => '12'], '2026-11-01');

    expect($preview['totals']['skipped'])->toBe(1)
        ->and($preview['rows'][0]['error'])->toContain('01/01/2027')
        ->and($this->setup->applyTemplate($t, [$basic => '18000', $this->payComponent('HRA')->id => '12'], '2026-11-01')['applied'])->toBe(0);
});

it('deletes an unused template and retires one a salary names', function () {
    $t = $this->setup->saveTemplate(['name' => 'Driver', 'lines' => [$this->payComponent('BASIC')->id => '12000']]);
    expect($this->setup->removeTemplate($t))->toBe('deleted');

    $u = $this->setup->saveTemplate(['name' => 'Peon', 'lines' => [$this->payComponent('BASIC')->id => '9000']]);
    $this->setup->saveStructure($this->payrollStaff(), ['template_id' => $u->id, 'lines' => [$this->payComponent('BASIC')->id => '9000']], '2026-04-01');
    expect($this->setup->removeTemplate($u))->toBe('retired')
        ->and($u->fresh()->is_active)->toBeFalse();

    expect(fn () => $this->setup->saveTemplate(['name' => 'peon', 'lines' => []]))->toThrow(DomainRefusal::class, 'already a template');
});

// ---------------------------------------------------------------- raise

it('previews and applies a raise of Basic by 5% from a date', function () {
    $basic = $this->payComponent('BASIC')->id;
    $da = $this->payComponent('DA')->id;

    $a = $this->payrollStaff(['first_name' => 'Asha']);
    $b = $this->payrollStaff(['first_name' => 'Bimal']);
    $this->setup->saveStructure($a, ['lines' => [$basic => '18000', $da => '10']], '2026-04-01');
    $this->setup->saveStructure($b, ['lines' => [$basic => '10001']], '2026-04-01');

    $preview = $this->setup->previewRaise(['component_id' => $basic, 'mode' => 'percent', 'value' => '5'], '2027-04-01');

    // Asha: Basic 18,900 (+900) and DA 1,890 (+90); Bimal: 10,501.05 -> 10,501 (+500).
    expect($preview['totals']['changed'])->toBe(2)
        ->and($preview['totals']['difference'])->toBe('1490.00');

    $result = $this->setup->applyRaise(['component_id' => $basic, 'mode' => 'percent', 'value' => '5'], '2027-04-01');

    expect($result['applied'])->toBe(2)
        ->and((string) $this->setup->structureOn($b, '2027-04-01')->lines->firstWhere('component_id', $basic)->value)->toBe('10501.000')
        ->and($this->setup->structureOn($a, '2027-04-01')->gross)->toBe('20790.00')
        ->and($this->setup->structureOn($a, '2027-03-31')->gross)->toBe('19800.00');
});

it('raises by rupees only staff on a chosen template, and refuses a percent component', function () {
    $basic = $this->payComponent('BASIC')->id;
    $t = $this->setup->saveTemplate(['name' => 'Peon', 'lines' => [$basic => '9000']]);
    $on = $this->payrollStaff();
    $off = $this->payrollStaff();
    $this->setup->saveStructure($on, ['template_id' => $t->id, 'lines' => [$basic => '9000']], '2026-04-01');
    $this->setup->saveStructure($off, ['lines' => [$basic => '9000']], '2026-04-01');

    $result = $this->setup->applyRaise(['component_id' => $basic, 'mode' => 'amount', 'value' => '1,000', 'template_id' => $t->id], '2026-11-01');

    expect($result['applied'])->toBe(1)
        ->and($this->setup->structureOn($on, '2026-11-01')->gross)->toBe('10000.00')
        ->and($this->setup->structureOn($off, '2026-11-01')->gross)->toBe('9000.00');

    expect(fn () => $this->setup->previewRaise(['component_id' => $this->payComponent('DA')->id, 'mode' => 'percent', 'value' => '5'], '2026-11-01'))
        ->toThrow(DomainRefusal::class)
        ->and(fn () => $this->setup->previewRaise(['component_id' => $basic, 'mode' => 'percent', 'value' => '0'], '2026-11-01'))
        ->toThrow(DomainRefusal::class);
});

// ------------------------------------------------------------- settings

it('saves the payroll settings from a date and logs what moved', function () {
    $saved = $this->setup->saveSettings(['day_basis' => 'fixed_30', 'pf_wage_ceiling' => ''], '2026-11-01');

    expect($saved->day_basis)->toBe('fixed_30')
        ->and($saved->pf_wage_ceiling)->toBeNull();

    $log = ActivityLog::query()->where('summary', 'like', 'Saved the payroll settings%')->first();
    expect($log->changed_fields)->toHaveKeys(['day_basis', 'pf_wage_ceiling']);
});

it('keeps every school to its own salary setup', function () {
    $this->setup->saveTemplate(['name' => 'Mine', 'lines' => [$this->payComponent('BASIC')->id => '1000']]);

    $otherSchool = School::create(['name' => 'Other', 'board_code' => 'CBSE']);
    SalaryTemplate::query()->withoutGlobalScopes()->create(['school_id' => $otherSchool->id, 'name' => 'Theirs', 'is_active' => true, 'sort_order' => 0]); // scope-exempt: test fixture for another school

    expect($this->setup->templates()->pluck('name')->all())->toBe(['Mine']);
});

// -------------------------------------------------------- accounts ledger

function payrollLedgers(): array
{
    $chart = app(ChartOfAccountsService::class);
    $chart->ensureInstalled();

    return [
        'expense' => $chart->ledgerId('salary_teaching'),
        'electricity' => $chart->ledgerId('electricity'),
        'liability' => $chart->ledgerId('salary_payable'),
        'income' => $chart->ledgerId('misc_income'),
        'cash' => $chart->ledgerId('cash'),
        'asset' => $chart->ledgerId('staff_advance'),
    ];
}

it('saves an expense ledger on an earning, a liability or income one on a deduction, and empty as the default', function () {
    $l = payrollLedgers();

    $earning = $this->setup->saveComponent(['name' => 'Warden allowance', 'short_name' => 'Warden', 'kind' => 'earning', 'calc' => 'fixed', 'ledger_id' => (string) $l['electricity']]);
    $society = $this->setup->saveComponent(['name' => 'Staff society', 'short_name' => 'Soc.', 'kind' => 'deduction', 'calc' => 'manual', 'ledger_id' => $l['liability']]);
    $uniform = $this->setup->saveComponent(['name' => 'Uniform recovery', 'short_name' => 'Unif.', 'kind' => 'deduction', 'calc' => 'manual', 'ledger_id' => $l['income']]);
    $plain = $this->setup->saveComponent(['name' => 'Phone allowance', 'short_name' => 'Phone', 'kind' => 'earning', 'calc' => 'fixed', 'ledger_id' => '']);

    expect($earning->ledger_id)->toBe($l['electricity'])
        ->and($society->ledger_id)->toBe($l['liability'])
        ->and($uniform->ledger_id)->toBe($l['income'])
        ->and($plain->ledger_id)->toBeNull();

    // Saving without the key keeps what it had; an empty one clears it.
    expect($this->setup->saveComponent(['name' => 'Warden allowance', 'short_name' => 'W.'], $earning)->ledger_id)->toBe($l['electricity'])
        ->and($this->setup->saveComponent(['name' => 'Warden allowance', 'short_name' => 'W.', 'ledger_id' => ''], $earning->fresh())->ledger_id)->toBeNull();

    $log = ActivityLog::query()->where('summary', 'Added salary component "Warden allowance"')->first();
    expect($log->changed_fields)->toHaveKey('accounts ledger');
});

it('refuses a ledger of the wrong nature, cash, switched off, unknown or of another school, on its field', function () {
    $l = payrollLedgers();
    $earning = fn ($ledger) => fn () => $this->setup->saveComponent(['name' => 'Warden allowance', 'short_name' => 'Warden', 'kind' => 'earning', 'calc' => 'fixed', 'ledger_id' => $ledger]);
    $deduction = fn ($ledger) => fn () => $this->setup->saveComponent(['name' => 'Staff society', 'short_name' => 'Soc.', 'kind' => 'deduction', 'calc' => 'manual', 'ledger_id' => $ledger]);

    $refusedOn = function (callable $save, string $message) {
        try {
            $save();
        } catch (DomainRefusal $e) {
            expect($e->field)->toBe('ledger_id')->and($e->getMessage())->toContain($message);

            return;
        }
        test()->fail('Expected the ledger to be refused.');
    };

    $refusedOn($earning($l['liability']), 'expense ledger');
    $refusedOn($earning($l['income']), 'expense ledger');
    $refusedOn($earning($l['cash']), 'expense ledger');
    $refusedOn($deduction($l['expense']), 'liability or income');
    $refusedOn($deduction($l['asset']), 'liability or income');
    $refusedOn($deduction('abc'), 'Choose a ledger');
    $refusedOn($deduction(999999), 'not in this school');

    Ledger::query()->whereKey($l['electricity'])->update(['is_active' => false]);
    $refusedOn($earning($l['electricity']), 'switched off');

    $other = School::create(['name' => 'Other', 'board_code' => 'CBSE']);
    // The other school's own accounts company (multi-company, 2026-11-18).
    $theirCompany = DB::table('account_companies')->insertGetId(['school_id' => $other->id, 'name' => 'Other', 'short_name' => 'Other', 'is_default' => true]);
    $theirs = DB::table('ledgers')->insertGetId([
        'school_id' => $other->id, 'company_id' => $theirCompany, 'account_group_id' => Ledger::query()->whereKey($l['expense'])->value('account_group_id'),
        'name' => 'Their salaries', 'kind' => 'general', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $refusedOn($earning($theirs), 'not in this school');

    expect(SalaryComponent::query()->whereIn('name', ['Warden allowance', 'Staff society'])->exists())->toBeFalse();
});

it('never gives PF, ESI, PT, TDS or the advance a ledger: they post to their own payable', function () {
    $l = payrollLedgers();

    foreach (['PF', 'TDS'] as $code) {
        $c = $this->payComponent($code);
        $saved = $this->setup->saveComponent(['name' => $c->name, 'short_name' => $c->short_name, 'ledger_id' => $l['liability']], $c);
        expect($saved->ledger_id)->toBeNull();
    }

    expect(SalarySetupService::takesLedger('deduction', 'PT'))->toBeFalse()
        ->and(SalarySetupService::takesLedger('deduction', 'ADVANCE'))->toBeFalse()
        ->and(SalarySetupService::takesLedger('earning', 'BASIC'))->toBeTrue()
        ->and(SalarySetupService::takesLedger('deduction', null))->toBeTrue();
});

it('offers expense ledgers for an earning and liability then income ledgers for a deduction, live ones only', function () {
    $l = payrollLedgers();
    Ledger::query()->whereKey($l['electricity'])->update(['is_active' => false]);

    $earning = $this->setup->ledgerOptions('earning');
    $deduction = $this->setup->ledgerOptions('deduction');

    expect($earning)->toHaveKey($l['expense'])
        ->not->toHaveKey($l['electricity'])
        ->not->toHaveKey($l['liability'])
        ->not->toHaveKey($l['cash'])
        ->and($earning[$l['expense']])->toContain(' · Salary - teaching staff');

    expect($deduction)->toHaveKey($l['liability'])->toHaveKey($l['income'])
        ->not->toHaveKey($l['expense'])
        ->not->toHaveKey($l['asset'])
        ->not->toHaveKey($l['cash']);

    // Liabilities before income.
    $keys = array_keys($deduction);
    expect(array_search($l['liability'], $keys, true))->toBeLessThan(array_search($l['income'], $keys, true));

    // A component still carrying a switched-off ledger keeps it in its list, marked.
    expect($this->setup->ledgerOptions('earning', $l['electricity'])[$l['electricity']])->toBe('Electricity (cannot be used now)');
});

// ---------------------------------------------------------- paid by the hour

it('saves an hourly salary with its rate, and NULL for the rate on a monthly one', function () {
    $basic = $this->payComponent('BASIC')->id;
    $guest = $this->payrollStaff(['first_name' => 'Gita']);

    $hourly = $this->setup->saveStructure($guest, ['lines' => [$basic => '0'], 'pay_basis' => 'hourly', 'hourly_rate' => '₹1,250.50'], '2026-04-01');

    expect($hourly->pay_basis)->toBe(StaffSalaryStructure::PAY_HOURLY)
        ->and($hourly->hourly_rate)->toBe('1250.50')
        ->and($hourly->isHourly())->toBeTrue();

    // Back to the month: the rate is dropped, whatever is sent.
    $monthly = $this->setup->saveStructure($guest, ['lines' => [$basic => '18000'], 'pay_basis' => 'monthly', 'hourly_rate' => '300'], '2026-11-01');

    expect($monthly->id)->not->toBe($hourly->id)
        ->and($monthly->pay_basis)->toBe(StaffSalaryStructure::PAY_MONTHLY)
        ->and($monthly->hourly_rate)->toBeNull();

    // Not given at all: carried from the version in force.
    $carried = $this->setup->saveStructure($guest, ['lines' => [$basic => '1']], '2026-05-01');
    expect($carried->pay_basis)->toBe('hourly')->and($carried->hourly_rate)->toBe('1250.50');
});

it('refuses a bad pay basis, a missing or bad hourly rate, and an hourly salary without Basic', function () {
    $basic = $this->payComponent('BASIC')->id;
    $hra = $this->payComponent('HRA')->id;
    $staff = $this->payrollStaff();

    $refusal = fn (array $data) => (function () use ($staff, $data) {
        try {
            $this->setup->saveStructure($staff, $data, '2026-04-01');
        } catch (DomainRefusal $r) {
            return $r->field;
        }

        return null;
    })();

    expect($refusal(['lines' => [$basic => '0'], 'pay_basis' => 'weekly']))->toBe('pay_basis')
        ->and($refusal(['lines' => [$basic => '0'], 'pay_basis' => 'hourly']))->toBe('hourly_rate')
        ->and($refusal(['lines' => [$basic => '0'], 'pay_basis' => 'hourly', 'hourly_rate' => '']))->toBe('hourly_rate')
        ->and($refusal(['lines' => [$basic => '0'], 'pay_basis' => 'hourly', 'hourly_rate' => '-5']))->toBe('hourly_rate')
        ->and($refusal(['lines' => [$basic => '0'], 'pay_basis' => 'hourly', 'hourly_rate' => 'abc']))->toBe('hourly_rate')
        ->and($refusal(['lines' => [$hra => '10'], 'pay_basis' => 'hourly', 'hourly_rate' => '200']))->toBe('pay_basis')
        ->and(StaffSalaryStructure::query()->count())->toBe(0);

    // A rate of 0 is allowed (a volunteer still on the roll).
    expect($this->setup->saveStructure($staff, ['lines' => [$basic => '0'], 'pay_basis' => 'hourly', 'hourly_rate' => '0'], '2026-04-01')->hourly_rate)->toBe('0.00');
});

it('counts the pay basis and the rate as a change, and logs them', function () {
    $basic = $this->payComponent('BASIC')->id;
    $staff = $this->payrollStaff();

    $a = $this->setup->saveStructure($staff, ['lines' => [$basic => '0'], 'pay_basis' => 'hourly', 'hourly_rate' => '200'], '2026-04-01');

    // The same again writes nothing.
    expect($this->setup->saveStructure($staff, ['lines' => [$basic => '0'], 'pay_basis' => 'hourly', 'hourly_rate' => '200.00'], '2026-11-01')->id)->toBe($a->id);

    // Only the rate moves: a new version, logged with old and new.
    $b = $this->setup->saveStructure($staff, ['lines' => [$basic => '0'], 'pay_basis' => 'hourly', 'hourly_rate' => '225'], '2026-11-01');
    expect($b->id)->not->toBe($a->id);

    $log = ActivityLog::query()->where('subject_type', 'StaffSalaryStructure')->where('subject_id', $b->id)->first();
    expect($log->changed_fields['hourly rate'])->toBe(['from' => '200.00', 'to' => '225.00']);

    // Only the basis moves (same lines): also a new version.
    $c = $this->setup->saveStructure($staff, ['lines' => [$basic => '0'], 'pay_basis' => 'monthly'], '2026-12-01');
    expect($c->id)->not->toBe($b->id);

    $log = ActivityLog::query()->where('subject_type', 'StaffSalaryStructure')->where('subject_id', $c->id)->first();
    expect($log->changed_fields['paid'])->toBe(['from' => 'by the hour', 'to' => 'by the month'])
        ->and($log->changed_fields['hourly rate'])->toBe(['from' => '225.00', 'to' => null]);
});

it('keeps hourly staff hourly through a template change and leaves them out of a Basic raise', function () {
    $basic = $this->payComponent('BASIC')->id;
    $da = $this->payComponent('DA')->id;
    $t = $this->setup->saveTemplate(['name' => 'Guest', 'lines' => [$basic => '0', $da => '10']]);

    $guest = $this->payrollStaff(['first_name' => 'Gita']);
    $this->setup->saveStructure($guest, ['template_id' => $t->id, 'lines' => [$basic => '0', $da => '10'], 'pay_basis' => 'hourly', 'hourly_rate' => '300'], '2026-04-01');

    $this->setup->applyTemplate($t, [$basic => '0', $da => '12'], '2026-11-01');
    $after = $this->setup->structureOn($guest, '2026-11-01');

    expect($after->effective_from->toDateString())->toBe('2026-11-01')
        ->and($after->pay_basis)->toBe('hourly')
        ->and($after->hourly_rate)->toBe('300.00');

    $preview = $this->setup->previewRaise(['component_id' => $basic, 'mode' => 'percent', 'value' => '5'], '2027-04-01');
    expect(collect($preview['rows'])->pluck('staff_id')->all())->not->toContain($guest->id);
});
