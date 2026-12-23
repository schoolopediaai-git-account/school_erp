<?php

use App\Exceptions\DomainRefusal;
use App\Models\Payroll\PayrollDeduction;
use App\Models\Payroll\StaffSalaryStructure;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\PayrollSettingsService;
use App\Services\Payroll\SalaryCalculator;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpPayroll;

/*
| Guest and part-time staff paid by the hour (payroll design §8, §17 Phase
| 2A): Basic = hourly rate x the hours typed on the sheet; days are shown and
| never cut.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-03 10:00'));
    $this->setUpPayroll();

    $this->calc = app(SalaryCalculator::class);
    $this->settings = app(PayrollSettingsService::class)->on(Carbon::parse('2026-10-31'));
    $this->runs = app(PayrollRunService::class);

    $this->guest = $this->payrollStaff(['first_name' => 'Gita', 'last_name' => 'Guest']);
    $this->hourly = $this->salaryFor($this->guest, ['BASIC' => '0'], ['pay_basis' => StaffSalaryStructure::PAY_HOURLY, 'hourly_rate' => '250', 'gross' => '0']);
});

it('pays the hourly rate times the hours as Basic, whatever the day ratio', function () {
    $r = $this->calc->compute($this->hourly, $this->settings, '0.5', [], null, '42.5');

    expect($r['gross_earned'])->toBe('10625.00')
        ->and($r['gross_full'])->toBe('10625.00')
        ->and($r['lines'][$this->payComponent('BASIC')->id]['amount'])->toBe('10625.00');
});

it('works out a percent of Basic from the hourly pay, and PF on it', function () {
    $s = $this->salaryFor($this->guest, ['BASIC' => '0', 'DA' => '10'], [
        'effective_from' => '2026-10-01', 'pay_basis' => 'hourly', 'hourly_rate' => '100', 'pf_applicable' => true,
    ]);

    $r = $this->calc->compute($s, $this->settings, '1', [], null, '100');

    expect($r['gross_earned'])->toBe('11000.00') // 10,000 + DA 1,000
        ->and($r['lines'][$this->payComponent('PF')->id]['amount'])->toBe('1320.00');
});

it('pays nothing for no hours, and refuses nonsense', function () {
    expect($this->calc->compute($this->hourly, $this->settings, '1', [], null, null)['gross_earned'])->toBe('0.00')
        ->and(fn () => $this->calc->compute($this->hourly, $this->settings, '1', [], null, '-1'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->calc->compute($this->hourly, $this->settings, '1', [], null, 'abc'))->toThrow(DomainRefusal::class);

    $noRate = $this->salaryFor($this->guest, ['BASIC' => '0'], ['effective_from' => '2026-09-01', 'pay_basis' => 'hourly', 'hourly_rate' => null]);
    expect(fn () => $this->calc->compute($noRate, $this->settings, '1', [], null, '10'))->toThrow(DomainRefusal::class, 'no hourly rate');

    $this->payComponent('BASIC')->update(['is_active' => false]);
    expect(fn () => $this->calc->compute($this->hourly->fresh('lines'), $this->settings, '1', [], null, '10'))->toThrow(DomainRefusal::class, 'Basic');
});

it('takes hours on the draft sheet, cuts no days, and keeps the hours across a rebuild', function () {
    PayrollDeduction::factory()->decided(PayrollDeduction::STATUS_DEDUCT)->create(['school_id' => $this->school->id, 'staff_id' => $this->guest->id, 'date' => '2026-10-07']);
    PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->guest->id, 'date' => '2026-10-08']);

    $run = $this->runs->generate(2026, 10);
    $line = $run->lines()->firstOrFail();

    expect($line->hours)->toBe('0.00')
        ->and($line->gross_earned)->toBe('0.00')
        ->and($line->lop_days)->toBe('0.0')
        ->and($line->pending_days)->toBe('0.0');

    $line = $this->runs->setHours($line, '40');
    expect($line->hours)->toBe('40.00')->and($line->gross_earned)->toBe('10000.00')
        ->and($run->fresh()->total_net)->toBe('10000.00');

    $line = $this->runs->generate(2026, 10)->lines()->firstOrFail();
    expect($line->hours)->toBe('40.00')->and($line->net)->toBe('10000.00');

    // The pending day does not hold up an hourly line.
    expect($this->runs->warnings(2026, 10, $run->fresh())['stale'])->toBe([]);
});

it('refuses hours for somebody paid by the month, bad hours, or a sheet past draft', function () {
    $monthly = $this->payrollStaff(['first_name' => 'Mona', 'last_name' => 'Month']);
    $this->salaryFor($monthly, ['BASIC' => '30000']);

    $run = $this->runs->generate(2026, 10);
    $monthLine = $run->lines()->where('staff_id', $monthly->id)->firstOrFail();
    $guestLine = $run->lines()->where('staff_id', $this->guest->id)->firstOrFail();

    expect($monthLine->hours)->toBeNull()
        ->and(fn () => $this->runs->setHours($monthLine, '10'))->toThrow(DomainRefusal::class, 'by the month')
        ->and(fn () => $this->runs->setHours($guestLine, '800'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->runs->setHours($guestLine, '1.234'))->toThrow(DomainRefusal::class);

    $this->runs->setHours($guestLine, '12');
    $this->runs->approve($run->fresh());

    expect(fn () => $this->runs->setHours($guestLine, '15'))->toThrow(DomainRefusal::class);
});
