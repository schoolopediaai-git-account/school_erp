<?php

use App\Events\PayrollPaid;
use App\Events\PayrollReversed;
use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Listeners\Accounts\PostPayrollToAccounts;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Models\Holiday;
use App\Models\Payroll\PayrollDeduction;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\SalaryComponent;
use App\Models\Staff;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\PayrollSettingsService;
use App\Services\Payroll\PayslipService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpPayroll;

/*
| The month's sheet (M16-04, M16-06) and its voucher (M16-07): build, type,
| approve, pay, reverse, build again.
|
| October 2026, calendar days (31). Basic 31,000 makes a day 1,000:
|   Asha    teaching, full month, PF, 2 days cut + 1 pending   -> 29,000
|   Bharat  non-teaching, joined 16/10                          -> 16 days, 16,000
|   Chitra  teaching, left 10/10                                -> 10 days, 10,000
|   Dev     left 30/09                                          -> not on the sheet
|   Esha    on the roll, no structure                           -> a warning, no line
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-03 10:00'));
    $this->setUpPayroll();

    $this->chart = app(ChartOfAccountsService::class);
    $this->chart->forget();
    $this->chart->install();

    $this->runs = app(PayrollRunService::class);
    $this->tds = $this->payComponent('TDS');

    $this->asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao', 'is_teaching' => true]);
    $this->bharat = $this->payrollStaff(['first_name' => 'Bharat', 'last_name' => 'Singh', 'is_teaching' => false, 'joined_on' => '2026-10-16']);
    $this->chitra = $this->payrollStaff(['first_name' => 'Chitra', 'last_name' => 'Das', 'is_teaching' => true, 'left_on' => '2026-10-10', 'status' => 'LEFT']);
    $this->dev = $this->payrollStaff(['first_name' => 'Dev', 'last_name' => 'Kumar', 'left_on' => '2026-09-30', 'status' => 'LEFT']);
    $this->esha = $this->payrollStaff(['first_name' => 'Esha', 'last_name' => 'Jain']);

    $this->salaryFor($this->asha, ['BASIC' => '31000'], ['pf_applicable' => true]);
    $this->salaryFor($this->bharat, ['BASIC' => '31000']);
    $this->salaryFor($this->chitra, ['BASIC' => '31000']);
    $this->salaryFor($this->dev, ['BASIC' => '31000']);

    foreach (['2026-10-07', '2026-10-08'] as $date) {
        PayrollDeduction::factory()->decided(PayrollDeduction::STATUS_DEDUCT)->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => $date]);
    }
    $this->pending = PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-09']);

    $this->bonus = SalaryComponent::factory()->earning()->manual()->create(['school_id' => $this->school->id, 'name' => 'Bonus', 'short_name' => 'Bonus', 'sort_order' => 60]);
});

function lineOf(PayrollRun $run, Staff $staff): PayrollLine
{
    return $run->lines()->where('staff_id', $staff->id)->firstOrFail();
}

/** A sheet ready to approve: the pending day waived, built again, TDS and a bonus typed. */
function readySheet($test): PayrollRun
{
    $test->pending->update(['status' => PayrollDeduction::STATUS_WAIVE, 'decided_at' => now()]);
    $run = $test->runs->generate(2026, 10);
    $test->runs->setManual(lineOf($run, $test->asha), $test->tds->id, '500');
    $test->runs->setManual(lineOf($run, $test->asha), $test->bonus->id, '1000');

    return $run->fresh();
}

/** @return array<string, array{0: string, 1: string}> system key => [debit, credit] */
function voucherByLedger(Voucher $voucher): array
{
    $out = [];
    foreach (VoucherLine::query()->where('voucher_id', $voucher->id)->with('ledger')->get() as $line) {
        $key = $line->ledger->system_key ?? $line->ledger->name;
        $out[$key] = [bcadd($out[$key][0] ?? '0', (string) $line->debit_amount, 2), bcadd($out[$key][1] ?? '0', (string) $line->credit_amount, 2)];
    }

    return $out;
}

// ------------------------------------------------------------- generate --

it('builds a line for everybody on the roll, clipped to joining and leaving', function () {
    $run = $this->runs->generate(2026, 10);

    expect($run->status)->toBe(PayrollRun::STATUS_DRAFT)
        ->and($run->lines()->pluck('staff_id')->sort()->values()->all())->toBe(collect([$this->asha->id, $this->bharat->id, $this->chitra->id])->sort()->values()->all());

    $asha = lineOf($run, $this->asha);
    expect($asha->days_in_month)->toBe('31.0')
        ->and($asha->eligible_days)->toBe('31.0')
        ->and($asha->lop_days)->toBe('2.0')
        ->and($asha->pending_days)->toBe('1.0')
        ->and($asha->payable_days)->toBe('29.0')
        ->and($asha->gross_earned)->toBe('29000.00')
        ->and($asha->total_deductions)->toBe('1800.00') // PF on the 15,000 ceiling
        ->and($asha->employer_pf)->toBe('1800.00')
        ->and($asha->is_teaching)->toBeTrue()
        ->and($asha->staff_name)->toBe('Asha Rao');

    $bharat = lineOf($run, $this->bharat);
    expect($bharat->eligible_days)->toBe('16.0')->and($bharat->gross_earned)->toBe('16000.00')->and($bharat->is_teaching)->toBeFalse();

    $chitra = lineOf($run, $this->chitra);
    expect($chitra->eligible_days)->toBe('10.0')->and($chitra->gross_earned)->toBe('10000.00');

    expect($run->total_gross)->toBe('55000.00')
        ->and($run->total_net)->toBe('53200.00')
        ->and($run->total_employer_pf)->toBe('1800.00')
        ->and($run->prepared_by)->toBe($this->admin->id);

    $warnings = $this->runs->warnings(2026, 10, $run);
    expect($warnings['without_structure'])->toBe(['Esha Jain'])
        ->and($warnings['pending_days'])->toBe('1.0')
        ->and($warnings['pending_staff'])->toBe(1);
});

it('cuts nothing for a structure with attendance deduction off, but still clips the month', function () {
    $this->salaryFor($this->asha, ['BASIC' => '31000'], ['effective_from' => '2026-10-01', 'attendance_deduction' => false]);

    $asha = lineOf($this->runs->generate(2026, 10), $this->asha);

    expect($asha->lop_days)->toBe('0.0')->and($asha->pending_days)->toBe('0.0')->and($asha->gross_earned)->toBe('31000.00');
});

it('takes the structure in force on the last day of the month', function () {
    $this->salaryFor($this->bharat, ['BASIC' => '62000'], ['effective_from' => '2026-10-20']);
    $this->salaryFor($this->bharat, ['BASIC' => '93000'], ['effective_from' => '2026-11-01']);

    expect(lineOf($this->runs->generate(2026, 10), $this->bharat)->gross_earned)->toBe('32000.00');
});

it('counts fixed 30 and working days by the settings', function () {
    app(PayrollSettingsService::class)->save(['day_basis' => 'fixed_30'], '2026-04-01');
    $run = $this->runs->generate(2026, 10);

    expect(lineOf($run, $this->asha)->days_in_month)->toBe('30.0')
        ->and(lineOf($run, $this->asha)->eligible_days)->toBe('30.0')
        ->and(lineOf($run, $this->bharat)->eligible_days)->toBe('15.0'); // 30 less the 15 days before joining

    app(PayrollSettingsService::class)->save(['day_basis' => 'working'], '2026-04-01');
    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-10-02', 'name' => 'Gandhi Jayanti', 'applies_to' => Holiday::APPLIES_BOTH]);
    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-10-20', 'name' => 'PTM', 'applies_to' => Holiday::APPLIES_STUDENTS]);

    $run = $this->runs->generate(2026, 10);
    // October 2026: 31 days, four Sundays, one staff holiday; the students-only day is a working day.
    expect(lineOf($run, $this->asha)->days_in_month)->toBe('26.0')
        ->and(lineOf($run, $this->chitra)->eligible_days)->toBe('8.0'); // 1-10 Oct less the 2nd (holiday) and the 4th (Sunday)
});

it('keeps typed amounts across a rebuild, and works the line out again', function () {
    $run = $this->runs->generate(2026, 10);

    $line = $this->runs->setManual(lineOf($run, $this->asha), $this->payComponent('TDS')->id, '500');
    $line = $this->runs->setManual($line, $this->bonus->id, '1,000');

    expect($line->gross_earned)->toBe('30000.00')->and($line->total_deductions)->toBe('2300.00')->and($line->net)->toBe('27700.00')
        ->and($run->fresh()->total_net)->toBe('53700.00');

    $rebuilt = $this->runs->generate(2026, 10);
    expect($rebuilt->id)->toBe($run->id);

    $again = lineOf($rebuilt, $this->asha)->load('components');
    expect($again->net)->toBe('27700.00')
        ->and($again->components->firstWhere('component_id', $this->bonus->id)->is_manual)->toBeTrue();

    // Zero takes off a component the structure does not carry.
    $cleared = $this->runs->setManual($again, $this->bonus->id, '0');
    expect($cleared->components->pluck('component_id'))->not->toContain($this->bonus->id)->and($cleared->net)->toBe('26700.00');
});

it('refuses a typed amount for a worked-out component or a negative one', function () {
    $line = lineOf($this->runs->generate(2026, 10), $this->asha);

    expect(fn () => $this->runs->setManual($line, $this->payComponent('BASIC')->id, '100'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->runs->setManual($line, $this->payComponent('ADVANCE')->id, '100'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->runs->setManual($line, $this->payComponent('TDS')->id, '-5'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->runs->setManual($line, $this->payComponent('TDS')->id, 'abc'))->toThrow(DomainRefusal::class);
});

// -------------------------------------------------------------- approve --

it('refuses to approve while a day awaits the principal, or the sheet is out of date', function () {
    $run = $this->runs->generate(2026, 10);

    expect(fn () => $this->runs->approve($run))->toThrow(DomainRefusal::class, 'await the principal');

    $this->pending->update(['status' => PayrollDeduction::STATUS_DEDUCT, 'decided_at' => now()]);
    expect(fn () => $this->runs->approve($run))->toThrow(DomainRefusal::class, 'Build the sheet again');
    expect($this->runs->warnings(2026, 10, $run)['stale'])->toBe(['Asha Rao']);

    $run = $this->runs->generate(2026, 10);
    expect(lineOf($run, $this->asha)->lop_days)->toBe('3.0');
    expect($this->runs->approve($run)->status)->toBe(PayrollRun::STATUS_APPROVED);
});

it('refuses to approve when a salary changed after the sheet was built, until it is built again', function () {
    $this->pending->update(['status' => PayrollDeduction::STATUS_WAIVE, 'decided_at' => now()]);
    $run = $this->runs->generate(2026, 10);
    $structure = lineOf($run, $this->bharat)->structure;

    // Saved again on the same date, as Salary setup does: same id, new lines.
    $this->travel(5)->seconds();
    $structure->lines()->delete();
    $structure->lines()->create(['school_id' => $this->school->id, 'component_id' => $this->payComponent('BASIC')->id, 'value' => '62000']);

    expect($this->runs->warnings(2026, 10, $run)['salary_changed'])->toBe(['Bharat Singh'])
        ->and(fn () => $this->runs->approve($run))->toThrow(DomainRefusal::class, 'Salaries changed');

    $run = $this->runs->generate(2026, 10);
    expect(lineOf($run, $this->bharat)->gross_earned)->toBe('32000.00')
        ->and($this->runs->approve($run)->status)->toBe(PayrollRun::STATUS_APPROVED);
});

it('refuses to approve when a newer salary version starts within the month', function () {
    $this->pending->update(['status' => PayrollDeduction::STATUS_WAIVE, 'decided_at' => now()]);
    $run = $this->runs->generate(2026, 10);

    $this->salaryFor($this->chitra, ['BASIC' => '62000'], ['effective_from' => '2026-10-05']);

    expect(fn () => $this->runs->approve($run))->toThrow(DomainRefusal::class, 'Chitra Das');
});

it('numbers the payslips on approval, by name, and locks everything', function () {
    $run = $this->runs->approve(readySheet($this));

    expect($run->status)->toBe(PayrollRun::STATUS_APPROVED)
        ->and($run->approved_by)->toBe($this->admin->id)
        ->and($run->lines()->orderBy('staff_name')->pluck('payslip_no')->all())->toBe(['PS/2026-27/0001', 'PS/2026-27/0002', 'PS/2026-27/0003']);

    $line = lineOf($run, $this->asha);
    expect(fn () => $this->runs->setManual($line, $this->payComponent('TDS')->id, '900'))->toThrow(DomainRefusal::class)
        ->and(fn () => $line->update(['net' => '1.00']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $this->runs->generate(2026, 10))->toThrow(DomainRefusal::class, 'Reverse it first')
        ->and(fn () => $this->runs->approve($run))->toThrow(DomainRefusal::class);
});

it('lets only payroll.approve approve and reverse, and payroll.pay pay', function () {
    $run = readySheet($this);
    $this->actingAs($this->payrollUser('accountant'));

    expect(fn () => $this->runs->approve($run))->toThrow(AuthorizationException::class);

    $this->actingAs($this->admin);
    $this->runs->approve($run);

    $this->actingAs($this->payrollUser('teacher'));
    expect(fn () => $this->runs->pay($run, $this->chart->ledgerId('bank'), '2026-11-01'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->runs->generate(2026, 11))->toThrow(AuthorizationException::class);

    $this->actingAs($this->payrollUser('accountant'));
    expect($this->runs->pay($run, $this->chart->ledgerId('bank'), '2026-11-01')->status)->toBe(PayrollRun::STATUS_PAID)
        ->and(fn () => $this->runs->reverse($run, 'x'))->toThrow(AuthorizationException::class);
});

// ------------------------------------------------------------------ pay --

it('pays from a cash or bank ledger only, on a sensible day', function () {
    $run = $this->runs->approve(readySheet($this));

    expect(fn () => $this->runs->pay($run, $this->chart->ledgerId('salary_payable'), '2026-11-01'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->runs->pay($run, $this->chart->ledgerId('bank'), '2026-09-30'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->runs->pay($run, $this->chart->ledgerId('bank'), '2026-11-04'))->toThrow(DomainRefusal::class);

    $draft = PayrollRun::factory()->month(2026, 9)->create(['school_id' => $this->school->id]);
    expect(fn () => $this->runs->pay($draft, $this->chart->ledgerId('bank'), '2026-11-01'))->toThrow(DomainRefusal::class, 'Only an approved');
});

it('posts one balanced voucher to the right ledgers, once', function () {
    $run = $this->runs->approve(readySheet($this));
    $run = $this->runs->pay($run, $this->chart->ledgerId('bank'), '2026-11-01')->fresh();

    expect($run->status)->toBe(PayrollRun::STATUS_PAID)->and($run->voucher_id)->not->toBeNull();

    $voucher = Voucher::query()->findOrFail($run->voucher_id);
    expect($voucher->source_key)->toBe('payroll_run:'.$run->id.':paid')
        ->and($voucher->type)->toBe(Voucher::PAYMENT)
        ->and($voucher->voucher_date->toDateString())->toBe('2026-11-01')
        ->and($voucher->total_amount)->toBe('57800.00');

    expect(voucherByLedger($voucher))->toEqual([
        'salary_teaching' => ['40000.00', '0.00'],     // Asha 29,000 + bonus 1,000, Chitra 10,000
        'salary_non_teaching' => ['16000.00', '0.00'],
        'employer_pf' => ['1800.00', '0.00'],
        'bank' => ['0.00', '53700.00'],
        'pf_payable' => ['0.00', '3600.00'],             // employee + employer
        'tds_payable' => ['0.00', '500.00'],
    ]);

    // A replayed event, or the listener run twice, writes nothing more.
    app(PostPayrollToAccounts::class)->handlePayrollPaid(PayrollPaid::fromRun($run));
    event(PayrollPaid::fromRun($run));
    expect(Voucher::query()->where('source_key', 'like', 'payroll_run:%')->count())->toBe(1);
});

it('sends an earning or a deduction with its own ledger there, and other deductions to salary payable', function () {
    $rent = SalaryComponent::factory()->deduction()->manual()->create(['school_id' => $this->school->id, 'name' => 'Quarters rent', 'short_name' => 'Rent', 'sort_order' => 160]);
    $uniform = SalaryComponent::factory()->deduction()->manual()->create([
        'school_id' => $this->school->id, 'name' => 'Uniform', 'short_name' => 'Unif.', 'sort_order' => 170, 'ledger_id' => $this->chart->ledgerId('misc_income'),
    ]);

    $run = readySheet($this);
    $this->runs->setManual(lineOf($run, $this->bharat), $rent->id, '700');
    $this->runs->setManual(lineOf($run, $this->bharat), $uniform->id, '300');
    $run = $this->runs->pay($this->runs->approve($run->fresh()), $this->chart->ledgerId('cash'), '2026-11-02')->fresh();

    $lines = voucherByLedger(Voucher::query()->findOrFail($run->voucher_id));
    expect($lines['salary_payable'])->toBe(['0.00', '700.00'])
        ->and($lines['misc_income'])->toBe(['0.00', '300.00'])
        ->and($lines['cash'])->toBe(['0.00', '52700.00']);
});

it('leaves the payment standing when accounts refuse it, and the command posts it later', function () {
    $run = $this->runs->approve(readySheet($this));
    app(FinancialYearService::class)->lockMonth('2026-11-01');

    $run = $this->runs->pay($run, $this->chart->ledgerId('bank'), '2026-11-01')->fresh();
    expect($run->status)->toBe(PayrollRun::STATUS_PAID)->and($run->voucher_id)->toBeNull();

    app(FinancialYearService::class)->unlockMonth('2026-11-01');
    $this->artisan('payroll:post-accounts')->assertSuccessful();

    expect($run->fresh()->voucher_id)->not->toBeNull();
    $this->artisan('payroll:post-accounts')->assertSuccessful();
    expect(Voucher::query()->where('source_key', 'payroll_run:'.$run->id.':paid')->count())->toBe(1);
});

// -------------------------------------------------------------- reverse --

it('reverses a paid sheet with the mirror voucher, and the month can be built again', function () {
    $run = $this->runs->pay($this->runs->approve(readySheet($this)), $this->chart->ledgerId('bank'), '2026-11-01')->fresh();
    $paid = Voucher::query()->findOrFail($run->voucher_id);

    expect(fn () => $this->runs->reverse($run, '  '))->toThrow(DomainRefusal::class);

    $run = $this->runs->reverse($run, 'TDS typed for the wrong person');

    expect($run->status)->toBe(PayrollRun::STATUS_REVERSED)
        ->and($run->reversal_reason)->toBe('TDS typed for the wrong person')
        ->and($paid->fresh()->status)->toBe(Voucher::CANCELLED);

    $mirror = Voucher::query()->where('reversal_of_id', $paid->id)->firstOrFail();
    $original = voucherByLedger($paid);
    foreach (voucherByLedger($mirror) as $key => [$dr, $cr]) {
        expect([$cr, $dr])->toBe($original[$key]);
    }

    // Heard twice: still one mirror.
    event(PayrollReversed::fromRun($run));
    expect(Voucher::query()->where('reversal_of_id', $paid->id)->count())->toBe(1)
        ->and(fn () => $this->runs->reverse($run, 'again'))->toThrow(DomainRefusal::class);

    $fresh = $this->runs->generate(2026, 10);
    expect($fresh->id)->not->toBe($run->id)->and($fresh->status)->toBe(PayrollRun::STATUS_DRAFT)
        // Typed amounts belonged to the reversed sheet; the new one starts from the structures.
        ->and(lineOf($fresh, $this->asha)->net)->toBe('27200.00');
});

it('reverses an approved sheet without touching accounts, and numbers the next sheet on', function () {
    $run = $this->runs->approve(readySheet($this));
    $this->runs->reverse($run, 'Approved too early');

    expect(Voucher::query()->count())->toBe(0);

    $next = $this->runs->approve($this->runs->generate(2026, 10));
    expect($next->lines()->orderBy('staff_name')->pluck('payslip_no')->first())->toBe('PS/2026-27/0004');
});

it('refuses a draft reversal and a sheet for a month that is not one', function () {
    $run = $this->runs->generate(2026, 10);

    expect(fn () => $this->runs->reverse($run, 'why'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->runs->generate(2026, 13))->toThrow(DomainRefusal::class);
});

it('copies the bank and statutory numbers onto the line, so a later change leaves the month alone', function () {
    $this->asha->update(['bank_code' => 'SBI', 'bank_account_no' => '11112222', 'bank_ifsc' => 'SBIN0000001', 'pf_uan' => '100200300400']);

    $line = lineOf($this->runs->generate(2026, 10), $this->asha);
    $this->asha->update(['bank_code' => 'HDFC', 'bank_account_no' => '99998888']);

    $staff = app(PayslipService::class)->slip($line->fresh())['staff'];

    expect($line->fresh()->bank_account_no)->toBe('11112222')
        ->and($line->fresh()->pf_uan)->toBe('100200300400')
        ->and($staff['bank_name'])->toBe('State Bank of India')
        ->and($staff['bank_account'])->toEndWith('2222');
});
