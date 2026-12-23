<?php

use App\Events\PayrollPaid;
use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Models\Staff;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\PayslipService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpPayroll;

/*
| Salary hold and part payment (M16-13, payroll design §8, §17 Phase 2A):
| held on a draft or approved sheet, the held net left in salary payable when
| the sheet is paid, paid later with its own voucher, undone on reversal.
|
| October 2026: Asha 31,000 net, Bharat 20,000 net; nobody on PF.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-10 10:00'));
    $this->setUpPayroll();

    $chart = app(ChartOfAccountsService::class);
    $chart->forget();
    $chart->install();
    $this->bank = $chart->ledgerId('bank');
    $this->cash = $chart->ledgerId('cash');

    $this->runs = app(PayrollRunService::class);

    $this->asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao', 'is_teaching' => true]);
    $this->bharat = $this->payrollStaff(['first_name' => 'Bharat', 'last_name' => 'Singh']);
    $this->salaryFor($this->asha, ['BASIC' => '31000']);
    $this->salaryFor($this->bharat, ['BASIC' => '20000']);
});

function holdLine(PayrollRun $run, Staff $staff): PayrollLine
{
    return $run->lines()->where('staff_id', $staff->id)->firstOrFail();
}

/** @return array<string, array{0: string, 1: string}> */
function holdVoucher(int $voucherId): array
{
    $out = [];
    foreach (VoucherLine::query()->where('voucher_id', $voucherId)->with('ledger')->get() as $line) {
        $key = $line->ledger->system_key ?? $line->ledger->name;
        $out[$key] = [bcadd($out[$key][0] ?? '0', (string) $line->debit_amount, 2), bcadd($out[$key][1] ?? '0', (string) $line->credit_amount, 2)];
    }

    return $out;
}

it('holds a whole salary: the bank pays the rest, salary payable keeps the held net', function () {
    $run = $this->runs->generate(2026, 10);
    $held = $this->runs->hold(holdLine($run, $this->asha), 'Documents pending');

    expect($held->held)->toBeTrue()->and($held->pay_now)->toBeNull()->and($held->held_by)->toBe($this->admin->id)
        ->and($held->fresh()->paid_with_sheet)->toBe('0.00')
        ->and($held->fresh()->held_amount)->toBe('31000.00')
        ->and(holdLine($run, $this->bharat)->paid_with_sheet)->toBe('20000.00');

    // A rebuild keeps the hold.
    $run = $this->runs->generate(2026, 10);
    expect(holdLine($run, $this->asha)->held)->toBeTrue()->and(holdLine($run, $this->asha)->hold_reason)->toBe('Documents pending');

    $run = $this->runs->approve($run);
    $run = $this->runs->pay($run, $this->bank, '2026-11-01')->fresh();

    expect(PayrollPaid::fromRun($run)->heldNet)->toBe('31000.00')
        ->and(holdVoucher($run->voucher_id))->toMatchArray([
            'bank' => ['0.00', '20000.00'],
            'salary_payable' => ['0.00', '31000.00'],
        ]);
});

it('pays part now and holds the rest', function () {
    $run = $this->runs->generate(2026, 10);
    $this->runs->approve($run);
    $line = $this->runs->hold(holdLine($run, $this->asha), 'Half now, half next week', '15,000');

    expect($line->pay_now)->toBe('15000.00')
        ->and($line->fresh()->held_amount)->toBe('16000.00')
        ->and($line->owed())->toBe('16000.00');

    $run = $this->runs->pay($run->fresh(), $this->bank, '2026-11-01')->fresh();
    expect(holdVoucher($run->voucher_id))->toMatchArray([
        'bank' => ['0.00', '35000.00'],
        'salary_payable' => ['0.00', '16000.00'],
    ]);

    // The rest, a week later, from cash.
    $line = $this->runs->release(holdLine($run, $this->asha), $this->cash, '2026-11-08');

    $voucher = Voucher::query()->findOrFail($line->release_voucher_id);
    expect($line->released_at)->not->toBeNull()
        ->and($line->release_paid_on->toDateString())->toBe('2026-11-08')
        ->and($line->release_through_ledger_id)->toBe($this->cash)
        ->and($line->owed())->toBe('0.00')
        ->and($voucher->type)->toBe(Voucher::PAYMENT)
        ->and($voucher->source_key)->toBe("payroll_line:{$line->id}:released")
        ->and(holdVoucher($voucher->id))->toBe(['salary_payable' => ['16000.00', '0.00'], 'cash' => ['0.00', '16000.00']]);

    expect(fn () => $this->runs->release(holdLine($run, $this->asha), $this->cash, '2026-11-08'))->toThrow(DomainRefusal::class, 'already paid');

    $slip = app(PayslipService::class)->slip(holdLine($run, $this->asha), $run);
    expect($slip['held'])->toBe(['reason' => 'Half now, half next week', 'paid_now' => '15,000.00', 'held' => '16,000.00', 'released_on' => '08/11/2026']);
});

it('refuses a hold that makes no sense', function () {
    $run = $this->runs->generate(2026, 10);
    $line = holdLine($run, $this->asha);

    expect(fn () => $this->runs->hold($line, ''))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->runs->hold($line, 'x', '31000'))->toThrow(DomainRefusal::class, 'less than the net')
        ->and(fn () => $this->runs->hold($line, 'x', 'abc'))->toThrow(DomainRefusal::class);

    $this->runs->approve($run);
    $this->runs->pay($run->fresh(), $this->bank, '2026-11-01');

    expect(fn () => $this->runs->hold(holdLine($run, $this->asha), 'Late'))->toThrow(DomainRefusal::class, 'before the sheet is paid')
        ->and(fn () => $this->runs->release(holdLine($run, $this->bharat), $this->bank, '2026-11-02'))->toThrow(DomainRefusal::class, 'not held');
});

it('takes a hold off before payment', function () {
    $run = $this->runs->approve($this->runs->generate(2026, 10));
    $this->runs->hold(holdLine($run, $this->asha), 'Documents pending');
    $line = $this->runs->unhold(holdLine($run, $this->asha));

    expect($line->held)->toBeFalse()->and($line->fresh()->paid_with_sheet)->toBe('31000.00');

    $run = $this->runs->pay($run->fresh(), $this->bank, '2026-11-01')->fresh();
    expect(holdVoucher($run->voucher_id))->not->toHaveKey('salary_payable');
});

it('pays what was held only after the sheet, never before its payment date or ahead of today', function () {
    $run = $this->runs->approve($this->runs->generate(2026, 10));
    $this->runs->hold(holdLine($run, $this->asha), 'Documents pending');

    expect(fn () => $this->runs->release(holdLine($run, $this->asha), $this->bank, '2026-11-02'))->toThrow(DomainRefusal::class, 'after the sheet itself is paid');

    $run = $this->runs->pay($run->fresh(), $this->bank, '2026-11-05')->fresh();

    expect(fn () => $this->runs->release(holdLine($run, $this->asha), $this->bank, '2026-11-04'))->toThrow(DomainRefusal::class, 'before the sheet was paid')
        ->and(fn () => $this->runs->release(holdLine($run, $this->asha), $this->bank, '2026-11-11'))->toThrow(DomainRefusal::class, 'not ahead of it')
        ->and(fn () => $this->runs->release(holdLine($run, $this->asha), 999999, '2026-11-06'))->toThrow(DomainRefusal::class);
});

it('refuses to approve when a part payment is no longer below the net', function () {
    $run = $this->runs->generate(2026, 10);
    $this->runs->hold(holdLine($run, $this->asha), 'Half now', '30000');
    $this->runs->setManual(holdLine($run, $this->asha), $this->payComponent('TDS')->id, '2000');

    expect(fn () => $this->runs->approve($run->fresh()))->toThrow(DomainRefusal::class, 'part payment');
});

it('cancels the held salary’s payment along with the sheet’s when a paid sheet is reversed', function () {
    $run = $this->runs->approve($this->runs->generate(2026, 10));
    $this->runs->hold(holdLine($run, $this->asha), 'Documents pending');
    $run = $this->runs->pay($run->fresh(), $this->bank, '2026-11-01')->fresh();
    $line = $this->runs->release(holdLine($run, $this->asha), $this->bank, '2026-11-03');

    $this->runs->reverse($run, 'Wrong salaries');

    expect(Voucher::query()->findOrFail($run->voucher_id)->status)->toBe(Voucher::CANCELLED)
        ->and(Voucher::query()->findOrFail($line->release_voucher_id)->status)->toBe(Voucher::CANCELLED);
});

it('lets the hold and release columns change only at their own step', function () {
    $run = $this->runs->approve($this->runs->generate(2026, 10));
    $line = holdLine($run, $this->asha);

    // Approved: a hold may be written, a release may not.
    expect(fn () => $line->fresh()->update(['released_at' => now()]))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $line->fresh()->update(['net' => '1']))->toThrow(LedgerIsAppendOnly::class);

    $this->runs->hold($line, 'Documents pending');
    $run = $this->runs->pay($run->fresh(), $this->bank, '2026-11-01');

    // Paid: the hold is fixed.
    expect(fn () => holdLine($run, $this->asha)->update(['held' => false]))->toThrow(LedgerIsAppendOnly::class);

    $this->runs->release(holdLine($run, $this->asha), $this->bank, '2026-11-02');

    // Released once: never again.
    expect(fn () => holdLine($run, $this->asha)->update(['release_paid_on' => '2026-11-03']))->toThrow(LedgerIsAppendOnly::class);
});

it('lets only someone who may pay hold or release a salary', function () {
    $run = $this->runs->generate(2026, 10);

    $this->actingAs($this->payrollUser('teacher'));
    expect(fn () => $this->runs->hold(holdLine($run, $this->asha), 'x'))->toThrow(AuthorizationException::class);

    $this->actingAs($this->payrollUser('accountant'));
    expect($this->runs->hold(holdLine($run, $this->asha), 'Documents pending')->held)->toBeTrue();
});
