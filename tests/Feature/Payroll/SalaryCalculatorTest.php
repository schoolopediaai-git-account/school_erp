<?php

use App\Exceptions\DomainRefusal;
use App\Models\Payroll\PayrollSetting;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryTemplate;
use App\Services\Payroll\PayrollSettingsService;
use App\Services\Payroll\SalaryCalculator;
use App\Support\Payroll\Rupees;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpPayroll;

/*
| The salary calculator (payroll design §4, §5, §6, §16.2): one staff
| member's month, worked out from their structure, the payroll settings and
| the share of the month they are paid for.
|
| Every amount is a bcmath string rounded to the rupee. The settings are the
| §15 defaults unless a test says otherwise: calendar days, PF 12% + 12% on
| wages up to ₹15,000, ESI 0.75% + 3.25% up to ₹21,000 gross.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-06 10:00'));
    $this->setUpPayroll();

    $this->calc = app(SalaryCalculator::class);
    $this->settings = app(PayrollSettingsService::class)->on(Carbon::parse('2026-10-31'));
    $this->staff = $this->payrollStaff(['first_name' => 'Ramesh', 'last_name' => 'Kumar']);
    $this->october = Carbon::parse('2026-10-31');

    // The amount of one component in a result, by system code or name.
    $this->line = fn (array $result, string $key, string $field = 'amount') => collect($result['lines'])
        ->first(fn (array $l) => $l['system_code'] === $key || $l['name'] === $key)[$field] ?? null;
});

/*
| §5.5, with the defaults the build chose (§15): Ramesh Sir, October 2026,
| gross ₹30,000 of which Basic ₹18,000. Two days absent and one half day,
| all three approved: 2.5 days cut.
|
| Calendar days: October has 31, so he is paid for 28.5 of them.
|   ratio          = 28.5 / 31            = 0.919354 (6 dp)
|   Basic          = 18,000 x 0.919354    = 16,548.37 -> 16,548
|   Special        = 12,000 x 0.919354    = 11,032.25 -> 11,032
|   Earned gross                          = 27,580
|   PF (staff)     = 12% of min(16,548, 15,000) = 1,800   (after the cut, Q2)
|   Advance                               = 0 (Phase 2)
|   Net            = 27,580 - 1,800       = 25,780
|   PF (school)    = 1,800
*/
it('works the design example out with calendar days', function () {
    $structure = $this->salaryFor($this->staff, ['BASIC' => '18000', 'Special allowance' => '12000'], [
        'gross' => '30000', 'pf_applicable' => true,
    ]);

    $ratio = bcdiv('28.5', '31', 6);
    expect($ratio)->toBe('0.919354');

    $r = $this->calc->compute($structure, $this->settings, $ratio, [], $this->october);

    expect($r['gross_full'])->toBe('30000.00')
        ->and(($this->line)($r, 'BASIC'))->toBe('16548.00')
        ->and(($this->line)($r, 'BASIC', 'full'))->toBe('18000.00')
        ->and(($this->line)($r, 'Special allowance'))->toBe('11032.00')
        ->and($r['gross_earned'])->toBe('27580.00')
        ->and(($this->line)($r, 'PF'))->toBe('1800.00')
        ->and($r['deductions'])->toBe('1800.00')
        ->and($r['net'])->toBe('25780.00')
        ->and($r['employer_pf'])->toBe('1800.00')
        ->and($r['employer_esi'])->toBe('0.00');
});

/*
| The same example on the "fixed 30 days" basis, which is the one §5.5 was
| written with - and the design's own figures come out:
|   ratio = 27.5 / 30 = 0.916666
|   Basic 18,000 -> 16,500, Special 12,000 -> 11,000, earned 27,500
|   PF 1,800, and the ₹2,000 advance instalment (typed here as a school's
|   own manual "Loan recovery", since advances are Phase 2)
|   Net = 27,500 - 1,800 - 2,000 = 23,700
*/
it('reproduces the design example on the 30-day basis', function () {
    $loan = SalaryComponent::factory()->deduction()->manual()->create(['name' => 'Loan recovery', 'short_name' => 'Loan']);
    $structure = $this->salaryFor($this->staff, ['BASIC' => '18000', 'Special allowance' => '12000'], [
        'gross' => '30000', 'pf_applicable' => true,
    ]);
    $settings = app(PayrollSettingsService::class)->save(['day_basis' => PayrollSetting::DAY_BASIS_FIXED_30], '2026-04-01');

    $r = $this->calc->compute($structure, $settings, bcdiv('27.5', '30', 6), [$loan->id => '2000'], $this->october);

    expect($r['gross_earned'])->toBe('27500.00')
        ->and(($this->line)($r, 'PF'))->toBe('1800.00')
        ->and(($this->line)($r, 'Loan recovery'))->toBe('2000.00')
        ->and(collect($r['lines'])->firstWhere('name', 'Loan recovery')['is_manual'])->toBeTrue()
        ->and($r['net'])->toBe('23700.00');
});

it('pays a full month in full', function () {
    $structure = $this->salaryFor($this->staff, ['BASIC' => '18000', 'Special allowance' => '12000'], ['gross' => '30000']);

    $r = $this->calc->compute($structure, $this->settings, '1', [], $this->october);

    expect($r['gross_full'])->toBe('30000.00')
        ->and($r['gross_earned'])->toBe('30000.00')
        ->and($r['net'])->toBe('30000.00')
        // No PF without the structure's tick.
        ->and(($this->line)($r, 'PF'))->toBeNull()
        ->and($r['employer_pf'])->toBe('0.00');
});

it('caps PF at the wage ceiling, and has none without one', function () {
    $high = $this->salaryFor($this->staff, ['BASIC' => '20000'], ['pf_applicable' => true]);
    $r = $this->calc->compute($high, $this->settings, '1', [], $this->october);

    // 12% of 15,000, not of 20,000.
    expect(($this->line)($r, 'PF'))->toBe('1800.00')
        ->and($r['employer_pf'])->toBe('1800.00')
        ->and($r['pf_wage'])->toBe('15000.00');

    $noCeiling = app(PayrollSettingsService::class)->save(['pf_wage_ceiling' => null], '2026-04-01');
    $r = $this->calc->compute($high, $noCeiling, '1', [], $this->october);

    expect(($this->line)($r, 'PF'))->toBe('2400.00')
        ->and($r['employer_pf'])->toBe('2400.00');
});

it('works PF out on the earnings as cut, and only those that count for PF', function () {
    // Basic and DA count for PF by default; HRA does not.
    $structure = $this->salaryFor($this->staff, ['BASIC' => '8000', 'DA' => '25', 'HRA' => '50'], ['pf_applicable' => true]);

    $r = $this->calc->compute($structure, $this->settings, '0.5', [], $this->october);

    // Basic 4,000 + DA 1,000 (25% of 8,000 = 2,000, halved) = 5,000; 12% = 600.
    expect(($this->line)($r, 'BASIC'))->toBe('4000.00')
        ->and(($this->line)($r, 'DA'))->toBe('1000.00')
        ->and(($this->line)($r, 'HRA'))->toBe('2000.00')
        ->and(($this->line)($r, 'PF'))->toBe('600.00')
        ->and(($this->line)($r, 'PF', 'full'))->toBe('1200.00')
        ->and($r['employer_pf'])->toBe('600.00');
});

it('takes ESI only up to the gross limit, rounded up', function () {
    // Exactly ₹21,000: in. 0.75% = 157.50 -> 158; 3.25% = 682.50 -> 683.
    $at = $this->salaryFor($this->staff, ['BASIC' => '21000'], ['esi_applicable' => true]);
    $r = $this->calc->compute($at, $this->settings, '1', [], $this->october);

    expect($r['esi_applicable'])->toBeTrue()
        ->and(($this->line)($r, 'ESI'))->toBe('158.00')
        ->and($r['employer_esi'])->toBe('683.00')
        ->and($r['net'])->toBe('20842.00');

    // A rupee over: out, no line at all.
    $over = $this->salaryFor($this->payrollStaff(), ['BASIC' => '21001'], ['esi_applicable' => true]);
    $r = $this->calc->compute($over, $this->settings, '1', [], $this->october);

    expect($r['esi_applicable'])->toBeFalse()
        ->and(($this->line)($r, 'ESI'))->toBeNull()
        ->and($r['employer_esi'])->toBe('0.00');

    // ESI's employee share rounds up even on a paisa: 0.75% of 10,001 = 75.0075 -> 76.
    $paisa = $this->salaryFor($this->payrollStaff(), ['BASIC' => '10001'], ['esi_applicable' => true]);
    expect(($this->line)($this->calc->compute($paisa, $this->settings, '1', [], $this->october), 'ESI'))->toBe('76.00');
});

it('reads a slab band on the earned gross, from the slab in force that month', function () {
    $pt = $this->payComponent('PT');
    $this->slabFor($pt, [[0, 10000, 0], [10001, 15000, 150], [15001, null, 200]]);
    $this->slabFor($pt, [[0, 15000, 0], [15001, null, 300]], '2026-11-01');

    $ptFor = function (string $basic, string $ratio = '1', string $on = '2026-10-31') {
        $structure = $this->salaryFor($this->payrollStaff(), ['BASIC' => $basic], ['pt_applicable' => true]);

        return $this->calc->compute($structure, $this->settings, $ratio, [], Carbon::parse($on));
    };

    expect(($this->line)($ptFor('10000'), 'PT'))->toBe('0.00')
        ->and(($this->line)($ptFor('10001'), 'PT'))->toBe('150.00')
        ->and(($this->line)($ptFor('15000'), 'PT'))->toBe('150.00')
        ->and(($this->line)($ptFor('15001'), 'PT'))->toBe('200.00')
        // A cut month falls into a lower band: 16,000 halved is 8,000.
        ->and(($this->line)($ptFor('16000', '0.5'), 'PT'))->toBe('0.00')
        ->and(($this->line)($ptFor('16000', '0.5'), 'PT', 'full'))->toBe('200.00')
        // November's slab from 1 November.
        ->and(($this->line)($ptFor('15001', '1', '2026-11-30'), 'PT'))->toBe('300.00')
        ->and(($this->line)($ptFor('12000', '1', '2026-11-30'), 'PT'))->toBe('0.00');

    // An empty slab (the default, §15 Q5) takes nothing.
    $this->payComponent('PT')->slabs()->delete();
    expect(($this->line)($ptFor('50000'), 'PT'))->toBe('0.00');
});

it('works a percent of Basic + DA out after both, whatever the order on the payslip', function () {
    // HRA prints before DA but is 10% of Basic + DA, so DA is worked out first.
    $hra = SalaryComponent::factory()->percentOf($this->payComponent('BASIC'), $this->payComponent('DA'))
        ->create(['name' => 'City allowance', 'short_name' => 'CA', 'sort_order' => 15]);

    $structure = $this->salaryFor($this->staff, ['BASIC' => '10000', 'DA' => '50', $hra->id => '10', 'Conveyance allowance' => '1600']);

    $r = $this->calc->compute($structure, $this->settings, '1', [], $this->october);

    // Basic 10,000; DA 5,000; City allowance 10% of 15,000 = 1,500; Conveyance 1,600.
    expect(($this->line)($r, 'DA'))->toBe('5000.00')
        ->and(($this->line)($r, 'City allowance'))->toBe('1500.00')
        ->and($r['gross_full'])->toBe('18100.00')
        ->and(array_column($r['lines'], 'name'))->toBe(['Basic', 'City allowance', 'Dearness allowance', 'Conveyance allowance']);
});

it('refuses components that are a percent of each other in a loop', function () {
    $a = SalaryComponent::factory()->create(['name' => 'Allowance A', 'calc' => SalaryComponent::CALC_PERCENT_OF]);
    $b = SalaryComponent::factory()->percentOf($a)->create(['name' => 'Allowance B']);
    $a->bases()->attach($b->id, ['school_id' => $this->school->id]);

    $structure = $this->salaryFor($this->staff, ['BASIC' => '10000', $a->id => '10', $b->id => '10']);

    expect(fn () => $this->calc->compute($structure, $this->settings, '1', [], $this->october))
        ->toThrow(DomainRefusal::class, 'in a loop');

    // A component that is a percent of itself is the shortest loop.
    $self = SalaryComponent::factory()->create(['name' => 'Allowance C', 'calc' => SalaryComponent::CALC_PERCENT_OF]);
    $self->bases()->attach($self->id, ['school_id' => $this->school->id]);
    $structure = $this->salaryFor($this->payrollStaff(), ['BASIC' => '10000', $self->id => '10']);

    expect(fn () => $this->calc->compute($structure, $this->settings, '1', [], $this->october))
        ->toThrow(DomainRefusal::class, 'Allowance C → Allowance C');
});

it('refuses an earning that is a percent of a deduction, or of a statutory part', function () {
    $welfare = SalaryComponent::factory()->deduction()->create(['name' => 'Welfare fund']);
    $odd = SalaryComponent::factory()->percentOf($welfare)->create(['name' => 'Odd allowance']);
    $structure = $this->salaryFor($this->staff, ['BASIC' => '10000', $welfare->id => '100', $odd->id => '10']);

    expect(fn () => $this->calc->compute($structure, $this->settings, '1', [], $this->october))
        ->toThrow(DomainRefusal::class, 'a deduction');

    $onPf = SalaryComponent::factory()->percentOf($this->payComponent('PF'))->create(['name' => 'PF top-up']);
    $structure = $this->salaryFor($this->payrollStaff(), ['BASIC' => '10000', $onPf->id => '10']);

    expect(fn () => $this->calc->compute($structure, $this->settings, '1', [], $this->october))
        ->toThrow(DomainRefusal::class, 'worked out separately');
});

it('caps a component at its maximum, full and earned', function () {
    $this->payComponent('HRA')->update(['max_amount' => '1000']);
    $structure = $this->salaryFor($this->staff, ['BASIC' => '20000', 'HRA' => '10']);

    $r = $this->calc->compute($structure, $this->settings, '1', [], $this->october);
    expect(($this->line)($r, 'HRA'))->toBe('1000.00')->and(($this->line)($r, 'HRA', 'full'))->toBe('1000.00');

    // The cap is the whole month's; a cut month is cut from the capped
    // amount: 1,000 x 0.25 = 250 (not 25% of the uncapped 2,000).
    $r = $this->calc->compute($structure, $this->settings, '0.25', [], $this->october);
    expect(($this->line)($r, 'HRA'))->toBe('250.00')->and(($this->line)($r, 'HRA', 'full'))->toBe('1000.00');
});

it('cuts only the earnings that are cut for absent days', function () {
    $phone = SalaryComponent::factory()->create(['name' => 'Phone allowance', 'prorate' => false]);
    $structure = $this->salaryFor($this->staff, ['BASIC' => '10000', $phone->id => '500']);

    $r = $this->calc->compute($structure, $this->settings, '0.5', [], $this->october);

    expect(($this->line)($r, 'BASIC'))->toBe('5000.00')
        ->and(($this->line)($r, 'Phone allowance'))->toBe('500.00')
        ->and($r['gross_earned'])->toBe('5500.00');
});

it('works a percent of gross out from the stated gross for an earning, and the earned gross for a deduction', function () {
    $this->payComponent('BASIC')->update(['calc' => SalaryComponent::CALC_PERCENT_OF_GROSS]);
    $welfare = SalaryComponent::factory()->deduction()->percentOfGross('1')->create(['name' => 'Welfare fund']);

    // Basic is 50% of the stated ₹30,000; DA 10% of that Basic.
    $structure = $this->salaryFor($this->staff, ['BASIC' => '50', 'DA' => '10', 'Special allowance' => '13500', $welfare->id => null], ['gross' => '30000']);

    $r = $this->calc->compute($structure, $this->settings, '1', [], $this->october);

    expect(($this->line)($r, 'BASIC'))->toBe('15000.00')
        ->and(($this->line)($r, 'DA'))->toBe('1500.00')
        ->and($r['gross_full'])->toBe('30000.00')
        // The component's own 1% when the structure leaves the value empty.
        ->and(($this->line)($r, 'Welfare fund'))->toBe('300.00');

    $half = $this->calc->compute($structure, $this->settings, '0.5', [], $this->october);
    expect(($this->line)($half, 'Welfare fund'))->toBe('150.00')
        ->and(($this->line)($half, 'Welfare fund', 'full'))->toBe('300.00');
});

it('takes TDS as typed, from the structure when nothing is typed, and never an advance yet', function () {
    $structure = $this->salaryFor($this->staff, ['BASIC' => '50000', 'TDS' => '1000', 'ADVANCE' => '2000']);

    $r = $this->calc->compute($structure, $this->settings, '1', [], $this->october);
    expect(($this->line)($r, 'TDS'))->toBe('1000.00')
        ->and(($this->line)($r, 'ADVANCE'))->toBe('0.00')
        ->and($r['net'])->toBe('49000.00');

    $r = $this->calc->compute($structure, $this->settings, '1', [$this->payComponent('TDS')->id => '2,500.40'], $this->october);
    expect(($this->line)($r, 'TDS'))->toBe('2500.00')
        ->and(collect($r['lines'])->firstWhere('system_code', 'TDS')['is_manual'])->toBeTrue()
        ->and($r['net'])->toBe('47500.00');
});

it('refuses an amount typed for a component the system works out, a negative one or a non-number', function () {
    $structure = $this->salaryFor($this->staff, ['BASIC' => '50000']);
    $tds = $this->payComponent('TDS')->id;

    expect(fn () => $this->calc->compute($structure, $this->settings, '1', [$this->payComponent('BASIC')->id => '100'], $this->october))
        ->toThrow(DomainRefusal::class, 'cannot be typed')
        ->and(fn () => $this->calc->compute($structure, $this->settings, '1', [$tds => '-5'], $this->october))
        ->toThrow(DomainRefusal::class, 'less than zero')
        ->and(fn () => $this->calc->compute($structure, $this->settings, '1', [$tds => 'abc'], $this->october))
        ->toThrow(DomainRefusal::class, 'not a number')
        ->and(fn () => $this->calc->compute($structure, $this->settings, '1.2', [], $this->october))
        ->toThrow(InvalidArgumentException::class);
});

it('leaves a switched-off component out', function () {
    $this->payComponent('HRA')->update(['is_active' => false]);
    $structure = $this->salaryFor($this->staff, ['BASIC' => '10000', 'HRA' => '40']);

    $r = $this->calc->compute($structure, $this->settings, '1', [], $this->october);

    expect(($this->line)($r, 'HRA'))->toBeNull()->and($r['gross_full'])->toBe('10000.00');
});

it('takes nothing for a staff member who earned nothing this month', function () {
    $structure = $this->salaryFor($this->staff, ['BASIC' => '18000', 'DA' => '10'], ['pf_applicable' => true, 'esi_applicable' => true]);

    $r = $this->calc->compute($structure, $this->settings, '0', [], $this->october);

    expect($r['gross_earned'])->toBe('0.00')
        ->and($r['deductions'])->toBe('0.00')
        ->and($r['net'])->toBe('0.00')
        ->and($r['employer_pf'])->toBe('0.00');
});

it('splits a gross into the template by solving for Basic', function () {
    // Basic fixed, DA 17% of Basic, HRA 10% of Basic, Conveyance ₹1,600:
    // 1.27 Basic + 1,600 = 30,000 -> Basic 22,362, DA 3,802, HRA 2,236.
    $template = SalaryTemplate::factory()->withLines([
        $this->payComponent('BASIC')->id => '0',
        $this->payComponent('DA')->id => '17',
        $this->payComponent('HRA')->id => '10',
        $this->payComponent('Conveyance allowance')->id => '1600',
        $this->payComponent('TDS')->id => null,
    ])->create(['name' => 'TGT Teacher']);

    $split = $this->calc->splitGross($template->load('lines'), '30000');

    expect($split['values'][$this->payComponent('BASIC')->id])->toBe('22362.00')
        ->and($split['values'][$this->payComponent('DA')->id])->toBe('17.000')
        ->and($split['amounts'][$this->payComponent('DA')->id])->toBe('3802.00')
        ->and($split['amounts'][$this->payComponent('HRA')->id])->toBe('2236.00')
        ->and($split['gross'])->toBe('30000.00')
        ->and($split['unallocated'])->toBe('0.00')
        ->and($split['solved_component_id'])->toBe($this->payComponent('BASIC')->id)
        // Deductions keep the template's value.
        ->and(array_key_exists($this->payComponent('TDS')->id, $split['values']))->toBeTrue();

    // The structure the split gives pays exactly that gross.
    $structure = $this->salaryFor($this->staff, $split['values'], ['gross' => '30000']);
    expect($this->calc->compute($structure, $this->settings, '1', [], $this->october)['gross_full'])->toBe('30000.00');
});

it('refuses a gross below the template’s fixed parts', function () {
    $template = SalaryTemplate::factory()->withLines([
        $this->payComponent('BASIC')->id => '0',
        $this->payComponent('Conveyance allowance')->id => '40000',
    ])->create();

    expect(fn () => $this->calc->splitGross($template, '30000'))->toThrow(DomainRefusal::class, 'more than the gross');
});

it('reports what a percent-of-gross template leaves unallocated', function () {
    $this->payComponent('BASIC')->update(['calc' => SalaryComponent::CALC_PERCENT_OF_GROSS]);
    $template = SalaryTemplate::factory()->withLines([
        $this->payComponent('BASIC')->id => '60',
        $this->payComponent('DA')->id => '10',
    ])->create();

    // Basic 18,000 + DA 1,800 = 19,800 of 30,000.
    $split = $this->calc->splitGross($template, '30000');

    expect($split['gross'])->toBe('19800.00')
        ->and($split['unallocated'])->toBe('10200.00')
        ->and($split['solved_component_id'])->toBeNull();
});

it('rounds half up to the rupee, and ESI-style up', function () {
    expect(Rupees::round('2.5'))->toBe('3.00')
        ->and(Rupees::round('2.499999'))->toBe('2.00')
        ->and(Rupees::round('-2.5'))->toBe('-3.00')
        ->and(Rupees::round('0.4'))->toBe('0.00')
        ->and(Rupees::ceil('12.01'))->toBe('13.00')
        ->and(Rupees::ceil('12'))->toBe('12.00')
        ->and(Rupees::percent('15000', '12'))->toBe('1800.000000')
        ->and(fn () => Rupees::of('1e3'))->toThrow(InvalidArgumentException::class);
});
