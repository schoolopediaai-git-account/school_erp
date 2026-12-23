<?php

use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Models\Payroll\PayrollDeduction;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StatutoryPayment;
use App\Models\School;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\StatutoryReportService;
use App\Services\Payroll\StatutoryService;
use App\Support\Context\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpPayroll;

/*
| Paying PF, ESI, PT and TDS to the government (M16-12) and their returns
| (payroll design §10).
|
| October 2026, calendar days (31), paid 01/11/2026:
|   Asha    Basic 31,000, PF, 1 day cut -> gross 30,000; PF on the 15,000
|           ceiling: 1,800 + employer 1,800; TDS typed 500
|   Bharat  Basic 18,000, ESI and PT -> ESI 135 + employer 585; PT 200
| Due: PF 3,600 · ESI 720 · PT 200 · TDS 500.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-10 10:00'));
    $this->setUpPayroll();

    $this->chart = app(ChartOfAccountsService::class);
    $this->chart->forget();
    $this->chart->install();
    $this->bank = $this->chart->ledgerId('bank');
    $this->cash = $this->chart->ledgerId('cash');

    $this->runs = app(PayrollRunService::class);
    $this->statutory = app(StatutoryService::class);
    $this->reports = app(StatutoryReportService::class);
    $this->tdsId = $this->payComponent('TDS')->id;

    $this->asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao', 'is_teaching' => true, 'pf_uan' => '100200300400', 'pan' => 'abcde1234f']);
    $this->bharat = $this->payrollStaff(['first_name' => 'Bharat', 'last_name' => 'Singh', 'is_teaching' => false, 'esi_number' => '3100123456']);

    $this->salaryFor($this->asha, ['BASIC' => '31000'], ['pf_applicable' => true]);
    $this->salaryFor($this->bharat, ['BASIC' => '18000'], ['esi_applicable' => true, 'pt_applicable' => true]);
    $this->slabFor($this->payComponent('PT'), [[0, 10000, 0], [10001, null, 200]]);

    PayrollDeduction::factory()->decided(PayrollDeduction::STATUS_DEDUCT)->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-07']);
});

/** The October sheet, approved; paid unless told otherwise. */
function octoberSheet($test, bool $pay = true): PayrollRun
{
    $run = $test->runs->generate(2026, 10);
    $test->runs->setManual($run->lines()->where('staff_id', $test->asha->id)->firstOrFail(), $test->tdsId, '500');
    $run = $test->runs->approve($run->fresh());

    return $pay ? $test->runs->pay($run, $test->bank, '2026-11-01')->fresh() : $run;
}

/** @return array<string, array{0: string, 1: string}> system key => [debit, credit] */
function statutoryVoucherLines(int $voucherId): array
{
    $out = [];
    foreach (VoucherLine::query()->where('voucher_id', $voucherId)->with('ledger')->get() as $line) {
        $key = $line->ledger->system_key ?? $line->ledger->name;
        $out[$key] = [bcadd($out[$key][0] ?? '0', (string) $line->debit_amount, 2), bcadd($out[$key][1] ?? '0', (string) $line->credit_amount, 2)];
    }

    return $out;
}

// ----------------------------------------------------------------- dues --

it('owes nothing for a month whose sheet is only approved', function () {
    octoberSheet($this, pay: false);

    foreach ($this->statutory->dues(2026, 10) as $d) {
        expect($d['due'])->toBe('0.00')->and($d['balance'])->toBe('0.00');
    }
});

it('owes what the paid sheet put into each payable, to the paisa of the salary voucher', function () {
    $run = octoberSheet($this);
    $dues = $this->statutory->dues(2026, 10);

    expect($dues['PF'])->toMatchArray(['employee' => '1800.00', 'employer' => '1800.00', 'due' => '3600.00', 'paid' => '0.00', 'balance' => '3600.00'])
        ->and($dues['ESI'])->toMatchArray(['employee' => '135.00', 'employer' => '585.00', 'due' => '720.00'])
        ->and($dues['PT'])->toMatchArray(['due' => '200.00', 'employer' => '0.00'])
        ->and($dues['TDS'])->toMatchArray(['due' => '500.00']);

    $salary = statutoryVoucherLines((int) Voucher::query()->where('source_key', "payroll_run:{$run->id}:paid")->value('id'));
    expect($salary['pf_payable'][1])->toBe($dues['PF']['due'])
        ->and($salary['esi_payable'][1])->toBe($dues['ESI']['due'])
        ->and($salary['pt_payable'][1])->toBe($dues['PT']['due'])
        ->and($salary['tds_payable'][1])->toBe($dues['TDS']['due']);
});

it('drops a reversed sheet out of the dues, and shows a deposit made before as extra', function () {
    $run = octoberSheet($this);
    $this->statutory->pay('PF', 2026, 10, '3600', $this->bank, '2026-11-05', 'CH-1');

    $this->runs->reverse($run, 'Wrong basic for Asha');

    $pf = $this->statutory->dues(2026, 10)['PF'];
    expect($pf['due'])->toBe('0.00')->and($pf['paid'])->toBe('3600.00')->and($pf['balance'])->toBe('-3600.00')
        ->and($this->statutory->outstanding())->toHaveCount(1)
        ->and($this->statutory->outstanding()[0]['balances'])->toBe(['PF' => '-3600.00']);
});

// ------------------------------------------------------------------ pay --

it('posts a deposit Dr payable / Cr bank, once, and brings the balance down', function () {
    octoberSheet($this);

    $first = $this->statutory->pay('PF', 2026, 10, '2,000', $this->bank, '2026-11-05', ' 1234567890 ');

    expect($first->amount)->toBe('2000.00')
        ->and($first->challan_no)->toBe('1234567890')
        ->and($first->exceeds_due)->toBeFalse()
        ->and($first->status)->toBe(StatutoryPayment::STATUS_POSTED)
        ->and($first->voucher_id)->not->toBeNull();

    $voucher = Voucher::query()->findOrFail($first->voucher_id);
    expect($voucher->source_key)->toBe("statutory:{$first->id}:paid")
        ->and($voucher->type)->toBe(Voucher::PAYMENT)
        ->and($voucher->voucher_date->toDateString())->toBe('2026-11-05')
        ->and(statutoryVoucherLines($voucher->id))->toBe(['pf_payable' => ['2000.00', '0.00'], 'bank' => ['0.00', '2000.00']]);

    $this->statutory->pay('PF', 2026, 10, '1600', $this->cash, '2026-11-06');

    expect($this->statutory->dues(2026, 10)['PF'])->toMatchArray(['paid' => '3600.00', 'balance' => '0.00'])
        ->and($this->statutory->outstanding()[0]['balances'])->not->toHaveKey('PF')
        ->and(Voucher::query()->where('source_type', 'statutory_payment')->count())->toBe(2);
});

it('clears the payable ledger to zero once everything is deposited', function () {
    octoberSheet($this);

    foreach (['PF' => '3600', 'ESI' => '720', 'PT' => '200', 'TDS' => '500'] as $kind => $amount) {
        $this->statutory->pay($kind, 2026, 10, $amount, $this->bank, '2026-11-07');
    }

    foreach (StatutoryPayment::PAYABLE_LEDGER as $key) {
        $sums = VoucherLine::query()->where('ledger_id', $this->chart->ledgerId($key))
            ->selectRaw('COALESCE(SUM(debit_amount), 0) as dr, COALESCE(SUM(credit_amount), 0) as cr')->first();
        expect(bcsub((string) $sums->cr, (string) $sums->dr, 2))->toBe('0.00');
    }

    expect($this->statutory->outstanding())->toBe([]);
});

it('refuses more than the balance unless told so with a note', function () {
    octoberSheet($this);

    expect(fn () => $this->statutory->pay('TDS', 2026, 10, '501', $this->bank, '2026-11-05'))
        ->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe('amount'));
    expect(fn () => $this->statutory->pay('TDS', 2026, 10, '501', $this->bank, '2026-11-05', null, null, true))
        ->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe('note'));

    $extra = $this->statutory->pay('TDS', 2026, 10, '650', $this->bank, '2026-11-05', null, 'Interest for late deposit', true);
    expect($extra->exceeds_due)->toBeTrue()->and($this->statutory->dues(2026, 10)['TDS']['balance'])->toBe('-150.00');

    // Nothing is due for a month with no paid sheet: all of it is excess.
    expect(fn () => $this->statutory->pay('PF', 2026, 9, '100', $this->bank, '2026-10-05'))->toThrow(DomainRefusal::class, 'Nothing of PF is due');
    expect(StatutoryPayment::query()->count())->toBe(1);
});

it('refuses a wrong kind, amount, account or date, and writes nothing', function () {
    octoberSheet($this);

    $refused = fn (callable $call, string $field) => expect($call)->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe($field));

    $refused(fn () => $this->statutory->pay('GST', 2026, 10, '100', $this->bank, '2026-11-05'), 'kind');
    $refused(fn () => $this->statutory->pay('PF', 2026, 13, '100', $this->bank, '2026-11-05'), 'month');
    $refused(fn () => $this->statutory->pay('PF', 2026, 10, '0', $this->bank, '2026-11-05'), 'amount');
    $refused(fn () => $this->statutory->pay('PF', 2026, 10, '-5', $this->bank, '2026-11-05'), 'amount');
    $refused(fn () => $this->statutory->pay('PF', 2026, 10, '12.345', $this->bank, '2026-11-05'), 'amount');
    $refused(fn () => $this->statutory->pay('PF', 2026, 10, 'abc', $this->bank, '2026-11-05'), 'amount');
    $refused(fn () => $this->statutory->pay('PF', 2026, 10, '100', $this->chart->ledgerId('pf_payable'), '2026-11-05'), 'ledger_id');
    $refused(fn () => $this->statutory->pay('PF', 2026, 10, '100', 999999, '2026-11-05'), 'ledger_id');
    $refused(fn () => $this->statutory->pay('PF', 2026, 10, '100', $this->bank, '2026-11-11'), 'paid_on');
    $refused(fn () => $this->statutory->pay('PF', 2026, 10, '100', $this->bank, '2026-09-30'), 'paid_on');

    expect(StatutoryPayment::query()->count())->toBe(0)
        ->and(Voucher::query()->where('source_type', 'statutory_payment')->count())->toBe(0);
});

it('lets only payroll.pay deposit or reverse', function () {
    octoberSheet($this);
    $paid = $this->statutory->pay('PT', 2026, 10, '200', $this->bank, '2026-11-05');

    $this->actingAs($this->payrollUser('teacher'));
    expect(fn () => $this->statutory->pay('PF', 2026, 10, '100', $this->bank, '2026-11-05'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->statutory->reverse($paid, 'Wrong'))->toThrow(AuthorizationException::class);

    $this->actingAs($this->payrollUser('accountant'));
    expect($this->statutory->pay('PF', 2026, 10, '100', $this->bank, '2026-11-05')->created_by)->toBe(auth()->id());
});

// -------------------------------------------------------------- reverse --

it('reverses a deposit through a cancelled voucher, and the amount is due again', function () {
    octoberSheet($this);
    $paid = $this->statutory->pay('ESI', 2026, 10, '720', $this->bank, '2026-11-05', 'ESI-77');

    expect(fn () => $this->statutory->reverse($paid, '  '))->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe('reason'));

    $reversed = $this->statutory->reverse($paid, 'Typed against the wrong month');

    expect($reversed->status)->toBe(StatutoryPayment::STATUS_REVERSED)
        ->and($reversed->reversal_reason)->toBe('Typed against the wrong month')
        ->and($reversed->reversed_by)->toBe($this->admin->id)
        ->and(Voucher::query()->findOrFail($paid->voucher_id)->status)->toBe(Voucher::CANCELLED);

    $mirror = Voucher::query()->findOrFail($reversed->reversal_voucher_id);
    expect($mirror->reversal_of_id)->toBe($paid->voucher_id)
        ->and(statutoryVoucherLines($mirror->id))->toBe(['esi_payable' => ['0.00', '720.00'], 'bank' => ['720.00', '0.00']])
        ->and($this->statutory->dues(2026, 10)['ESI'])->toMatchArray(['paid' => '0.00', 'balance' => '720.00'])
        ->and(fn () => $this->statutory->reverse($reversed, 'Again'))->toThrow(DomainRefusal::class, 'already reversed');
});

it('never edits or deletes a deposit', function () {
    octoberSheet($this);
    $paid = $this->statutory->pay('PF', 2026, 10, '3600', $this->bank, '2026-11-05');

    expect(fn () => $paid->fresh()->update(['amount' => '3000']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $paid->fresh()->update(['voucher_id' => null]))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $paid->fresh()->delete())->toThrow(LedgerIsAppendOnly::class);

    $reversed = $this->statutory->reverse($paid, 'Wrong');
    expect(fn () => $reversed->fresh()->update(['status' => StatutoryPayment::STATUS_POSTED]))->toThrow(LedgerIsAppendOnly::class)
        ->and(StatutoryPayment::query()->count())->toBe(1);
});

it('keeps another school out of the deposits', function () {
    octoberSheet($this);
    $this->statutory->pay('PF', 2026, 10, '3600', $this->bank, '2026-11-05');

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $context = app(SchoolContext::class);
    (fn () => $this->school = $other)->call($context);

    expect(StatutoryPayment::query()->count())->toBe(0)
        ->and($this->statutory->dues(2026, 10)['PF']['paid'])->toBe('0.00');
});

// -------------------------------------------------------------- reports --

it('makes the PF return with the EPS split, and the ECR file from it', function () {
    octoberSheet($this);
    $pf = $this->reports->pf(2026, 10);

    expect($pf['rows'])->toHaveCount(1)
        ->and($pf['rows'][0])->toMatchArray([
            'uan' => '100200300400', 'name' => 'Asha Rao', 'gross' => '30000.00',
            'epf_wages' => '15000.00', 'eps_wages' => '15000.00', 'edli_wages' => '15000.00',
            'employee' => '1800.00', 'eps' => '1250.00', 'epf_er' => '550.00', 'employer' => '1800.00', 'ncp_days' => '1',
        ])
        ->and($pf['totals']['employee'])->toBe('1800.00')
        ->and($pf['missing_uan'])->toBe([])
        ->and($this->reports->ecr(2026, 10))->toBe("100200300400#~#ASHA RAO#~#30000#~#15000#~#15000#~#15000#~#1800#~#1250#~#550#~#1#~#0\n");
});

it('caps EPS on low wages at 8.33 percent and leaves a member with no UAN out of the ECR', function () {
    $chitra = $this->payrollStaff(['first_name' => 'Chitra', 'last_name' => 'Das', 'pf_uan' => null]);
    $this->salaryFor($chitra, ['BASIC' => '9300'], ['pf_applicable' => true]);
    octoberSheet($this);

    $row = collect($this->reports->pf(2026, 10)['rows'])->firstWhere('name', 'Chitra Das');
    // 12% of 9,300 = 1,116; EPS 8.33% = 774.69 -> 775; EPF 341.
    expect($row)->toMatchArray(['uan' => null, 'epf_wages' => '9300.00', 'employee' => '1116.00', 'eps' => '775.00', 'epf_er' => '341.00'])
        ->and($this->reports->pf(2026, 10)['missing_uan'])->toBe(['Chitra Das'])
        ->and($this->reports->ecr(2026, 10))->not->toContain('CHITRA');
});

it('makes the ESI, PT and TDS returns staff-wise', function () {
    octoberSheet($this);

    $esi = $this->reports->esi(2026, 10);
    expect($esi['rows'])->toBe([[
        'ip_number' => '3100123456', 'name' => 'Bharat Singh', 'employee_code' => $this->bharat->employee_code,
        'days' => '31', 'gross' => '18000.00', 'employee' => '135.00', 'employer' => '585.00',
    ]])->and($esi['rates'])->toBe(['employee' => '0.75', 'employer' => '3.25']);

    expect($this->reports->staffWise('PT', 2026, 10)['rows'])->toHaveCount(1)
        ->and($this->reports->staffWise('PT', 2026, 10)['rows'][0])->toMatchArray(['name' => 'Bharat Singh', 'amount' => '200.00'])
        ->and($this->reports->staffWise('TDS', 2026, 10)['rows'][0])->toMatchArray(['name' => 'Asha Rao', 'pan' => 'ABCDE1234F', 'amount' => '500.00', 'gross' => '30000.00']);
});

it('makes no return from a draft, and writes a readable Excel file', function () {
    $this->runs->generate(2026, 10);
    expect($this->reports->pf(2026, 10)['rows'])->toBe([]);

    $this->runs->approve(PayrollRun::query()->firstOrFail());
    $file = tempnam(sys_get_temp_dir(), 'pf').'.xlsx';
    $this->reports->writeXlsx('PF', 2026, 10, 'PF report · October 2026', $file);

    $zip = new ZipArchive;
    expect($zip->open($file))->toBeTrue();
    $strings = (string) $zip->getFromName('xl/sharedStrings.xml').(string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    @unlink($file);

    expect($strings)->toContain('Asha Rao')->toContain('100200300400')->toContain('EPF wages');
});
