<?php

use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StaffAdvance;
use App\Models\Payroll\StaffAdvanceRecovery;
use App\Models\Staff;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\PayslipService;
use App\Services\Payroll\StaffAdvanceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpPayroll;

/*
| Staff advances and loans (M16-11, payroll design §8, §17 Phase 2A): given
| with a voucher, cut on the sheet (no more than the net allows), recorded on
| approve, mirrored on reverse, repaid in cash, cancelled.
|
| October 2026, calendar days, nobody on PF:
|   Asha  Basic 31,000 -> net 31,000
|   Ravi  Basic  1,500 -> net  1,500 (too little for a 2,000 instalment)
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-03 10:00'));
    $this->setUpPayroll();

    $this->chart = app(ChartOfAccountsService::class);
    $this->chart->forget();
    $this->chart->install();
    $this->cash = $this->chart->ledgerId('cash');
    $this->bank = $this->chart->ledgerId('bank');

    $this->advances = app(StaffAdvanceService::class);
    $this->runs = app(PayrollRunService::class);

    $this->asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao', 'is_teaching' => true]);
    $this->ravi = $this->payrollStaff(['first_name' => 'Ravi', 'last_name' => 'Kant']);
    $this->salaryFor($this->asha, ['BASIC' => '31000']);
    $this->salaryFor($this->ravi, ['BASIC' => '1500']);
});

/** @param  array<string, mixed>  $data */
function advanceFor($test, Staff $staff, array $data = []): StaffAdvance
{
    return $test->advances->give($staff, [
        'given_on' => '2026-10-05',
        'amount' => '10000',
        'instalment_amount' => '2000',
        'starts' => '2026-10',
        'through_ledger_id' => $test->cash,
        'note' => 'Medical',
        ...$data,
    ]);
}

function advLine(PayrollRun $run, Staff $staff): PayrollLine
{
    return $run->lines()->where('staff_id', $staff->id)->with('components')->firstOrFail();
}

function advCut(PayrollLine $line): string
{
    return (string) ($line->components->firstWhere('system_code', 'ADVANCE')?->amount ?? '0.00');
}

/** @return array<string, array{0: string, 1: string}> */
function advVoucher(Voucher $voucher): array
{
    $out = [];
    foreach (VoucherLine::query()->where('voucher_id', $voucher->id)->with('ledger')->get() as $line) {
        $key = $line->ledger->system_key ?? $line->ledger->name;
        $out[$key] = [bcadd($out[$key][0] ?? '0', (string) $line->debit_amount, 2), bcadd($out[$key][1] ?? '0', (string) $line->credit_amount, 2)];
    }

    return $out;
}

// ----------------------------------------------------------------- give --

it('gives an advance with a payment voucher from the cash', function () {
    $advance = advanceFor($this, $this->asha);

    expect($advance->status)->toBe(StaffAdvance::STATUS_OPEN)
        ->and($advance->instalments)->toBe(5)
        ->and($advance->voucher_id)->not->toBeNull()
        ->and($this->advances->balance($advance))->toBe('10000.00');

    $voucher = Voucher::query()->findOrFail($advance->voucher_id);
    expect($voucher->type)->toBe(Voucher::PAYMENT)
        ->and($voucher->source_key)->toBe("staff_advance:{$advance->id}:given")
        ->and($voucher->voucher_date->toDateString())->toBe('2026-10-05')
        ->and(advVoucher($voucher))->toBe(['staff_advance' => ['10000.00', '0.00'], 'cash' => ['0.00', '10000.00']]);
});

it('works the instalment out from a number of instalments, rounded up to the rupee', function () {
    $advance = advanceFor($this, $this->asha, ['instalment_amount' => '', 'instalments' => '3']);

    expect($advance->instalment_amount)->toBe('3334.00')->and($advance->instalments)->toBe(3);
});

it('refuses an advance that does not make sense', function (array $data, string $field) {
    try {
        advanceFor($this, $this->asha, $data);
        $this->fail('Expected a refusal');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe($field);
    }

    expect(StaffAdvance::query()->count())->toBe(0)->and(Voucher::query()->count())->toBe(0);
})->with([
    'no amount' => [['amount' => ''], 'amount'],
    'paise' => [['amount' => '1000.50'], 'amount'],
    'negative' => [['amount' => '-100'], 'amount'],
    'instalment above the advance' => [['instalment_amount' => '12000'], 'instalment_amount'],
    'no instalment' => [['instalment_amount' => '', 'instalments' => ''], 'instalment_amount'],
    'too many instalments' => [['instalment_amount' => '', 'instalments' => '500'], 'instalments'],
    'starts before it is given' => [['starts' => '2026-09'], 'starts'],
    'given in the future' => [['given_on' => '2026-11-04'], 'given_on'],
    'not a cash or bank ledger' => [['through_ledger_id' => 999999], 'through_ledger_id'],
]);

it('refuses to start recovery in a month whose sheet is approved', function () {
    $run = $this->runs->generate(2026, 10);
    $this->runs->approve($run);

    expect(fn () => advanceFor($this, $this->asha))->toThrow(DomainRefusal::class, 'already approved');
});

it('lets only someone who may pay give an advance', function () {
    $this->actingAs($this->payrollUser('accountant'));
    expect(advanceFor($this, $this->asha)->id)->toBeInt();

    $this->actingAs($this->payrollUser('teacher'));
    expect(fn () => advanceFor($this, $this->asha))->toThrow(AuthorizationException::class);
});

// ------------------------------------------------------------ the sheet --

it('cuts the instalment on the sheet, records it on approve and credits staff advances when paid', function () {
    $advance = advanceFor($this, $this->asha);

    $run = $this->runs->generate(2026, 10);
    $line = advLine($run, $this->asha);

    expect(advCut($line))->toBe('2000.00')
        ->and($line->net)->toBe('29000.00')
        ->and(StaffAdvanceRecovery::query()->count())->toBe(0); // not on a draft

    $this->runs->approve($run);
    $row = StaffAdvanceRecovery::query()->sole();

    expect($row->kind)->toBe(StaffAdvanceRecovery::KIND_PAYROLL)
        ->and($row->payroll_line_id)->toBe($line->id)
        ->and([$row->year, $row->month])->toBe([2026, 10])
        ->and($row->amount)->toBe('2000.00')
        ->and($this->advances->balance($advance))->toBe('8000.00');

    $run = $this->runs->pay($run->fresh(), $this->bank, '2026-11-01')->fresh();
    $entries = advVoucher(Voucher::query()->findOrFail($run->voucher_id));

    expect($entries['staff_advance'])->toBe(['0.00', '2000.00'])
        ->and($entries['bank'])->toBe(['0.00', '30500.00']); // 29,000 + Ravi's 1,500
});

it('never cuts more than the net pay allows; the schedule just runs longer', function () {
    advanceFor($this, $this->ravi);

    $line = advLine($this->runs->generate(2026, 10), $this->ravi);

    expect(advCut($line))->toBe('1500.00')->and($line->net)->toBe('0.00');
});

it('keeps the instalment when an amount is typed, but within the new net', function () {
    advanceFor($this, $this->ravi, ['amount' => '1000', 'instalment_amount' => '1000']);
    $run = $this->runs->generate(2026, 10);

    $line = $this->runs->setManual(advLine($run, $this->ravi), $this->payComponent('TDS')->id, '800');

    expect(advCut($line))->toBe('700.00')->and($line->net)->toBe('0.00');
});

it('skips a month, and cuts it again when the skip is taken back', function () {
    $advance = advanceFor($this, $this->asha);
    $this->advances->skip($advance, 2026, 10, 'Diwali');

    expect(advCut(advLine($this->runs->generate(2026, 10), $this->asha)))->toBe('0.00');

    $this->advances->unskip($advance, 2026, 10);
    expect(advCut(advLine($this->runs->generate(2026, 10), $this->asha)))->toBe('2000.00');
});

it('refuses to skip a month whose sheet is approved, or one before recovery starts', function () {
    $advance = advanceFor($this, $this->asha, ['starts' => '2026-11']);

    expect(fn () => $this->advances->skip($advance, 2026, 10))->toThrow(DomainRefusal::class);

    $this->runs->approve($this->runs->generate(2026, 10));
    $advance2 = advanceFor($this, $this->ravi, ['starts' => '2026-11']);
    expect(fn () => $this->advances->skip($advance2, 2026, 10))->toThrow(DomainRefusal::class, 'already approved');
});

it('flags a sheet built before the advance changed, and refuses to approve it', function () {
    $advance = advanceFor($this, $this->asha);
    $run = $this->runs->generate(2026, 10);

    $this->advances->changeInstalment($advance, '3000');

    expect($this->runs->warnings(2026, 10, $run)['advance_changed'])->toBe(['Asha Rao'])
        ->and(fn () => $this->runs->approve($run))->toThrow(DomainRefusal::class, 'Advances changed');

    $run = $this->runs->generate(2026, 10);
    expect(advCut(advLine($run, $this->asha)))->toBe('3000.00')
        ->and($this->runs->warnings(2026, 10, $run)['advance_changed'])->toBe([]);
});

it('closes an advance on its last instalment, and opens it again when the sheet is reversed', function () {
    $advance = advanceFor($this, $this->asha, ['amount' => '2000', 'instalment_amount' => '2000']);

    $run = $this->runs->approve($this->runs->generate(2026, 10));
    expect($advance->fresh()->status)->toBe(StaffAdvance::STATUS_CLOSED)
        ->and($this->advances->balance($advance))->toBe('0.00');

    $this->runs->reverse($run, 'Wrong month');

    $mirror = StaffAdvanceRecovery::query()->where('kind', StaffAdvanceRecovery::KIND_REVERSAL)->sole();
    expect($mirror->amount)->toBe('-2000.00')
        ->and($mirror->reversal_of_id)->not->toBeNull()
        ->and($advance->fresh()->status)->toBe(StaffAdvance::STATUS_OPEN)
        ->and($this->advances->balance($advance))->toBe('2000.00');

    // Built again, the instalment is cut again.
    expect(advCut(advLine($this->runs->generate(2026, 10), $this->asha)))->toBe('2000.00');
});

it('shares one cut over two advances, oldest first', function () {
    $first = advanceFor($this, $this->asha, ['amount' => '3000', 'instalment_amount' => '1000']);
    $second = advanceFor($this, $this->asha, ['given_on' => '2026-10-10', 'amount' => '5000', 'instalment_amount' => '1500']);

    $run = $this->runs->generate(2026, 10);
    expect(advCut(advLine($run, $this->asha)))->toBe('2500.00');

    $this->runs->approve($run);
    expect($this->advances->balance($first))->toBe('2000.00')
        ->and($this->advances->balance($second))->toBe('3500.00')
        ->and($this->advances->owedBy($this->asha->id))->toBe('5500.00');
});

// ---------------------------------------------------------- close, cancel --

it('closes an advance early with a cash repayment and a receipt voucher', function () {
    $advance = advanceFor($this, $this->asha);
    $this->runs->approve($this->runs->generate(2026, 10));

    $advance = $this->advances->closeEarly($advance, $this->bank, '2026-11-02', 'Repaid from bonus');

    expect($advance->status)->toBe(StaffAdvance::STATUS_CLOSED)->and($this->advances->balance($advance))->toBe('0.00');

    $row = StaffAdvanceRecovery::query()->where('kind', StaffAdvanceRecovery::KIND_CASH)->sole();
    $voucher = Voucher::query()->findOrFail($row->voucher_id);
    expect($row->amount)->toBe('8000.00')
        ->and($voucher->type)->toBe(Voucher::RECEIPT)
        ->and($voucher->source_key)->toBe("staff_advance:{$advance->id}:repaid")
        ->and(advVoucher($voucher))->toBe(['bank' => ['8000.00', '0.00'], 'staff_advance' => ['0.00', '8000.00']]);

    expect(fn () => $this->advances->closeEarly($advance, $this->bank, '2026-11-02'))->toThrow(DomainRefusal::class);
});

it('cancels a mistaken advance by reversing its voucher, but not once anything came back', function () {
    $advance = advanceFor($this, $this->asha);
    $cancelled = $this->advances->cancel($advance, 'Typed for the wrong person');

    expect($cancelled->status)->toBe(StaffAdvance::STATUS_CANCELLED)
        ->and(Voucher::query()->findOrFail($advance->voucher_id)->status)->toBe(Voucher::CANCELLED)
        ->and($this->advances->dueFor(2026, 10))->toBe([]);

    $other = advanceFor($this, $this->ravi);
    $this->runs->approve($this->runs->generate(2026, 10));
    expect(fn () => $this->advances->cancel($other, 'Oops'))->toThrow(DomainRefusal::class, 'already been recovered')
        ->and(fn () => $this->advances->cancel($other, ' '))->toThrow(DomainRefusal::class);
});

// ------------------------------------------------------------- the rest --

it('keeps what was given and what came back append-only', function () {
    $advance = advanceFor($this, $this->asha);
    $this->runs->approve($this->runs->generate(2026, 10));
    $row = StaffAdvanceRecovery::query()->sole();

    expect(fn () => $advance->fresh()->update(['amount' => '9000']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $advance->fresh()->delete())->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $row->update(['amount' => '1']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $row->delete())->toThrow(LedgerIsAppendOnly::class);
});

it('draws the schedule: what came back, then the plan with skipped months', function () {
    $advance = advanceFor($this, $this->asha, ['amount' => '5000', 'instalment_amount' => '2000']);
    $this->runs->approve($this->runs->generate(2026, 10));
    $this->advances->skip($advance, 2026, 11);

    $rows = collect($this->advances->schedule($advance))->map(fn ($r) => [$r['label'], $r['state'], $r['amount'], $r['balance']])->all();

    expect($rows)->toBe([
        ['October 2026', 'recovered', '2000.00', '3000.00'],
        ['November 2026', 'skipped', '0.00', '3000.00'],
        ['December 2026', 'planned', '2000.00', '1000.00'],
        ['January 2027', 'planned', '1000.00', '0.00'],
    ]);
});

it('prints the advance still owed on the payslip, as it stood that month', function () {
    advanceFor($this, $this->asha);
    $run = $this->runs->generate(2026, 10);

    $slips = app(PayslipService::class);
    expect($slips->slip(advLine($run, $this->asha), $run)['advance_balance'])->toBe('8,000.00')
        ->and($slips->slip(advLine($run, $this->ravi), $run)['advance_balance'])->toBeNull();

    $run = $this->runs->approve($run);
    expect($slips->slip(advLine($run, $this->asha), $run)['advance_balance'])->toBe('8,000.00');
});

it('lists the outstanding advances for the report', function () {
    advanceFor($this, $this->asha);
    $closed = advanceFor($this, $this->ravi, ['amount' => '500', 'instalment_amount' => '500']);
    $this->runs->approve($this->runs->generate(2026, 10));

    $rows = $this->advances->outstanding();

    expect($closed->fresh()->status)->toBe(StaffAdvance::STATUS_CLOSED)
        ->and(count($rows))->toBe(1)
        ->and($rows[0]['staff_name'])->toBe('Asha Rao')
        ->and($rows[0]['recovered'])->toBe('2000.00')
        ->and($rows[0]['balance'])->toBe('8000.00');
});
