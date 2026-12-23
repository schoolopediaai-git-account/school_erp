<?php

use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Models\Lookup;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\OpeningBalanceService;
use App\Services\Accounts\PostingService;
use App\Services\FeeStructureService;
use App\Support\Access\Abilities;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| The accounts foundation (M10-02, M10-03, M10-13..16, M10-36, M10-37):
| the chart, the one posting door, balances, years and locks.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
});

it('installs the chart once, however often it runs', function () {
    $count = Ledger::query()->count();

    $this->chart->forget();
    $this->chart->install();
    $this->chart->install();

    expect(Ledger::query()->count())->toBe($count)
        ->and($count)->toBeGreaterThan(50)
        ->and($this->ledger('cash')->kind)->toBe(Ledger::CASH)
        ->and($this->ledger('bank')->kind)->toBe(Ledger::BANK);

    foreach (['rte_receivable', 'rte_fee_income', 'rte_claim_short', 'prior_period_expense', 'discount_received',
        'concession_allowed', 'fee_waived', 'suspense', 'opening_difference', 'late_fine', 'petty_cash'] as $key) {
        expect($this->ledger($key)->system_key)->toBe($key);
    }
});

it('keeps a rename when the chart is installed again', function () {
    $this->ledger('electricity')->fill(['name' => 'Power bill'])->save();

    $this->chart->install();

    expect($this->ledger('electricity')->name)->toBe('Power bill');
});

it('makes a fee head its income ledger the first time it is needed', function () {
    $head = app(FeeStructureService::class)->saveHead(['code' => 'TUI', 'name' => 'Tuition fee', 'kind_code' => 'TUITION']);

    $ledger = $this->chart->ledgerForFeeHead($head->id);
    $again = $this->chart->ledger('fee_head:'.$head->id);

    expect($ledger->id)->toBe($again->id)
        ->and($ledger->name)->toBe('Tuition fee')
        ->and($ledger->group->system_key)->toBe('fee_income');
});

it('sends cash to Cash and everything else to the bank, unless mapped', function () {
    expect($this->chart->ledgerForPaymentMode('CASH')->system_key)->toBe('cash')
        ->and($this->chart->ledgerForPaymentMode('UPI')->system_key)->toBe('bank');

    $hdfc = Ledger::query()->create([
        'account_group_id' => $this->chart->group('bank_accounts')->id,
        'name' => 'HDFC UPI', 'kind' => Ledger::BANK,
    ]);

    $this->chart->mapPaymentMode('UPI', $hdfc->id);

    $upi = Lookup::query()->where('type', 'payment_mode')->where('code', 'UPI')->first();

    expect($this->chart->ledgerForPaymentMode($upi)->id)->toBe($hdfc->id)
        ->and(fn () => $this->chart->mapPaymentMode('UPI', $this->ledger('electricity')->id))
        ->toThrow(DomainRefusal::class);
});

it('posts a balanced voucher with a number of its type and year', function () {
    $v = $this->posting->expense($this->ledger('electricity')->id, '8400.50', $this->ledger('bank')->id, '2026-09-10', 'September bill');

    expect($v->number)->toBe('PV/2026-27/0001')
        ->and($v->type)->toBe('PV')
        ->and($v->total_amount)->toBe('8400.50')
        ->and($v->financialYear->name)->toBe('2026-27')
        ->and($v->lines)->toHaveCount(2)
        ->and($this->balances->balance($this->ledger('electricity')->id))->toBe('8400.50')
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('-8400.50');

    $second = $this->posting->expense($this->ledger('water')->id, 100, $this->ledger('cash')->id, '2026-09-11');
    $receipt = $this->posting->income($this->ledger('donation')->id, 5000, $this->ledger('cash')->id, '2026-09-11');
    $contra = $this->posting->transfer($this->ledger('cash')->id, $this->ledger('bank')->id, 4000, '2026-09-12');

    expect($second->number)->toBe('PV/2026-27/0002')
        ->and($receipt->number)->toBe('RV/2026-27/0001')
        ->and($contra->number)->toBe('CV/2026-27/0001')
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('900.00');
});

it('starts the numbers again in a new financial year, made on the spot', function () {
    expect(FinancialYear::query()->where('name', '2027-28')->exists())->toBeFalse();

    $this->posting->expense($this->ledger('water')->id, 10, $this->ledger('cash')->id, '2027-03-31');
    $april = $this->posting->expense($this->ledger('water')->id, 10, $this->ledger('cash')->id, '2027-04-01');

    $year = FinancialYear::query()->where('name', '2027-28')->firstOrFail();

    expect($april->number)->toBe('PV/2027-28/0001')
        ->and($year->starts_on->toDateString())->toBe('2027-04-01')
        ->and($year->ends_on->toDateString())->toBe('2028-03-31')
        ->and(FinancialYearService::bounds('2026-01-15'))->toBe(['2025-04-01', '2026-03-31', '2025-26'])
        ->and(FinancialYearService::bounds('2099-04-01')[2])->toBe('2099-00');
});

it('refuses a voucher whose debits and credits differ', function () {
    $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-09-01'], [
        ['ledger' => 'cash', 'debit' => 100],
        ['ledger' => 'bank', 'credit' => 99.99],
    ]);
})->throws(DomainRefusal::class, 'do not match');

it('refuses lines that are two-sided, empty, negative or not money', function (array $line) {
    $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-09-01'], [
        $line,
        ['ledger' => 'bank', 'credit' => 100],
    ]);
})->throws(DomainRefusal::class)->with([
    'both sides' => [['ledger' => 'cash', 'debit' => 100, 'credit' => 100]],
    'neither side' => [['ledger' => 'cash']],
    'negative' => [['ledger' => 'cash', 'debit' => -100]],
    'three decimals' => [['ledger' => 'cash', 'debit' => '100.001']],
    'words' => [['ledger' => 'cash', 'debit' => 'hundred']],
]);

it('refuses a voucher of one line, of zero, or to an unknown ledger', function () {
    expect(fn () => $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-09-01'], [['ledger' => 'cash', 'debit' => 1]]))
        ->toThrow(DomainRefusal::class)
        ->and(fn () => $this->posting->post(['type' => 'XX', 'voucher_date' => '2026-09-01'], [['ledger' => 'cash', 'debit' => 1], ['ledger' => 'bank', 'credit' => 1]]))
        ->toThrow(DomainRefusal::class)
        ->and(fn () => $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-09-01'], [['ledger_id' => 999999, 'debit' => 1], ['ledger' => 'bank', 'credit' => 1]]))
        ->toThrow(DomainRefusal::class);

    $off = $this->ledger('water');
    $off->fill(['is_active' => false])->save();

    expect(fn () => $this->posting->expense($off->id, 10, $this->ledger('cash')->id, '2026-09-01'))->toThrow(DomainRefusal::class)
        ->and(Voucher::query()->count())->toBe(0);
});

it('posts a source once, however many times it is sent', function () {
    $send = fn () => $this->posting->income($this->ledger('late_fine')->id, 50, $this->ledger('cash')->id, '2026-09-01', null, [
        'source_key' => 'fee_receipt:12:paid', 'source_type' => 'fee_receipt', 'source_id' => 12,
    ]);

    $first = $send();
    $second = $send();

    expect($second->id)->toBe($first->id)
        ->and(Voucher::query()->count())->toBe(1)
        ->and(VoucherLine::query()->count())->toBe(2)
        ->and($this->posting->bySourceKey('fee_receipt:12:paid')?->id)->toBe($first->id);
});

it('refuses a date in a locked month or a closed year, and takes it once unlocked', function () {
    $years = app(FinancialYearService::class);
    $years->lockMonth('2026-08-15');

    expect(fn () => $this->posting->expense($this->ledger('water')->id, 10, $this->ledger('cash')->id, '2026-08-31'))
        ->toThrow(DomainRefusal::class, 'locked')
        ->and($years->isMonthLocked('2026-08-01'))->toBeTrue()
        ->and($years->isMonthLocked('2026-09-01'))->toBeFalse();

    $years->unlockMonth('2026-08-01');
    expect($this->posting->expense($this->ledger('water')->id, 10, $this->ledger('cash')->id, '2026-08-31')->number)->toBe('PV/2026-27/0001');

    $years->close($years->forDate('2025-06-01'));
    expect(fn () => $this->posting->expense($this->ledger('water')->id, 10, $this->ledger('cash')->id, '2025-06-01'))
        ->toThrow(DomainRefusal::class, 'closed');
});

it('cancels by reversal on the original date while its month is open', function () {
    $v = $this->posting->expense($this->ledger('electricity')->id, 8400, $this->ledger('bank')->id, '2026-09-10');

    $reversal = $this->posting->cancel($v, 'Entered twice');

    expect($v->fresh()->status)->toBe(Voucher::CANCELLED)
        ->and($v->fresh()->cancel_reason)->toBe('Entered twice')
        ->and($reversal->reversal_of_id)->toBe($v->id)
        ->and($reversal->type)->toBe('PV')
        ->and($reversal->number)->toBe('PV/2026-27/0002')
        ->and($reversal->voucher_date->toDateString())->toBe('2026-09-10')
        ->and($this->balances->balance($this->ledger('electricity')->id))->toBe('0.00')
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('0.00')
        // Twice is the same cancellation, not a second one.
        ->and($this->posting->cancel($v->fresh(), 'Again')->id)->toBe($reversal->id)
        ->and(fn () => $this->posting->cancel($reversal, 'Undo the undo'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->posting->cancel($v, '  '))->toThrow(DomainRefusal::class);
});

it('dates the reversal today when the original month is locked', function () {
    $v = $this->posting->expense($this->ledger('electricity')->id, 100, $this->ledger('cash')->id, '2026-08-10');
    app(FinancialYearService::class)->lockMonth('2026-08-01');

    $reversal = $this->posting->cancel($v, 'Wrong head');

    expect($reversal->voucher_date->toDateString())->toBe('2026-10-02')
        ->and($this->balances->balance($this->ledger('electricity')->id, '2026-08-31'))->toBe('100.00')
        ->and($this->balances->balance($this->ledger('electricity')->id))->toBe('0.00');
});

it('never changes or deletes a line, and changes a voucher only by status', function () {
    $v = $this->posting->expense($this->ledger('water')->id, 10, $this->ledger('cash')->id, '2026-09-01');
    $line = $v->lines->first();

    expect(fn () => $line->fill(['debit_amount' => 20])->save())->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $line->delete())->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $v->fill(['narration' => 'changed'])->save())->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $v->fresh()->delete())->toThrow(LedgerIsAppendOnly::class)
        ->and(VoucherLine::query()->find($line->id)->debit_amount)->toBe('10.00');
});

it('counts a pending voucher only once approved, and never once rejected', function () {
    $pending = $this->posting->post(['type' => 'PV', 'voucher_date' => '2026-09-05', 'status' => Voucher::PENDING], [
        ['ledger' => 'repairs', 'debit' => 15000],
        ['ledger' => 'bank', 'credit' => 15000],
    ]);

    expect($this->balances->balance($this->ledger('repairs')->id))->toBe('0.00');

    $this->posting->approve($pending);
    expect($this->balances->balance($this->ledger('repairs')->id))->toBe('15000.00')
        ->and($pending->fresh()->approved_by)->toBe($this->admin->id);

    $other = $this->posting->post(['type' => 'PV', 'voucher_date' => '2026-09-05', 'status' => Voucher::PENDING], [
        ['ledger' => 'repairs', 'debit' => 500],
        ['ledger' => 'bank', 'credit' => 500],
    ]);
    $this->posting->reject($other, 'No bill');

    expect($this->balances->balance($this->ledger('repairs')->id))->toBe('15000.00')
        ->and($other->fresh()->status)->toBe(Voucher::REJECTED);
});

it('gives balances as of a date, movements in a range, and a statement', function () {
    $cash = $this->ledger('cash')->id;
    $this->posting->income($this->ledger('donation')->id, 1000, $cash, '2026-04-05');
    $this->posting->expense($this->ledger('water')->id, 300, $cash, '2026-05-10');
    $this->posting->income($this->ledger('form_sale')->id, 200, $cash, '2026-06-01');

    $statement = $this->balances->statement($cash, '2026-05-01', '2026-06-30');

    expect($this->balances->balance($cash, '2026-04-30'))->toBe('1000.00')
        ->and($this->balances->movement($cash, '2026-05-01', '2026-05-31'))->toBe(['debit' => '0.00', 'credit' => '300.00', 'net' => '-300.00'])
        ->and($this->balances->balances(null, '2026-06-30')[$cash])->toBe('900.00')
        ->and($statement['opening'])->toBe('1000.00')
        ->and($statement['closing'])->toBe('900.00')
        ->and(array_column($statement['rows'], 'balance'))->toBe(['700.00', '900.00'])
        ->and($this->balances->movements([$cash, $this->ledger('bank')->id], '2026-04-01', '2027-03-31')[$this->ledger('bank')->id]['net'])->toBe('0.00');
});

it('posts opening balances the day before go-live, with the difference parked', function () {
    $opening = app(OpeningBalanceService::class)->post('2026-04-01', [
        $this->ledger('cash')->id => 25000,
        $this->ledger('bank')->id => '150000.00',
        $this->ledger('capital_fund')->id => -170000,
    ]);

    $year = app(FinancialYearService::class)->forDate('2026-04-01');

    expect($opening->type)->toBe('JV')
        ->and($opening->number)->toBe('JV/2025-26/0001')
        ->and($opening->voucher_date->toDateString())->toBe('2026-03-31')
        ->and($this->balances->openingForYear($this->ledger('cash')->id, $year))->toBe('25000.00')
        ->and($this->balances->openingForYear($this->ledger('capital_fund')->id, $year))->toBe('-170000.00')
        ->and($this->balances->openingForYear($this->ledger('opening_difference')->id, $year))->toBe('-5000.00')
        ->and(AccountSetting::current()->go_live_on->toDateString())->toBe('2026-04-01')
        ->and(fn () => app(OpeningBalanceService::class)->post('2026-04-01', [$this->ledger('cash')->id => 1]))
        ->toThrow(DomainRefusal::class);

    // Cancelled, it can be posted again.
    $this->posting->cancel($opening, 'Wrong cash figure');
    $again = app(OpeningBalanceService::class)->post('2026-04-01', [$this->ledger('cash')->id => 30000, $this->ledger('capital_fund')->id => -30000]);

    expect($this->balances->openingForYear($this->ledger('cash')->id, $year))->toBe('30000.00')
        ->and($again->lines)->toHaveCount(2);
});

it('splits the accounts abilities across the roles', function () {
    $principal = $this->userWithRole('principal');
    $accountant = $this->userWithRole('accountant');
    $clerk = $this->userWithRole('clerk');
    $auditor = $this->userWithRole('auditor');
    $keeper = $this->userWithRole('store_keeper');

    $all = ['accounts.view', 'accounts.entry', 'accounts.approve', 'accounts.journal', 'accounts.bank',
        'accounts.lock', 'accounts.reports', 'accounts.settings', 'accounts.analysis', 'accounts.vendors'];

    expect(Abilities::all())->toContain(...$all)
        ->and(Abilities::for($principal))->toContain(...$all)
        ->and(Abilities::for($accountant))->toContain(...array_values(array_diff($all, ['accounts.lock'])))
        ->and(Abilities::for($accountant))->not->toContain('accounts.lock')
        // No Accounts for the clerk (Tally plan section 8 q5, owner 2026-10-14).
        ->and(array_values(array_filter(Abilities::for($clerk), fn ($a) => str_starts_with($a, 'accounts.'))))->toBe([])
        // The auditor reads every report and register, changes nothing: no
        // voucher page, no Add / Edit / Delete (owner, 2026-12-12).
        ->and(Abilities::for($auditor))->toContain('accounts.view', 'accounts.reports', 'accounts.analysis', 'accounts.daybook', 'accounts.report.balance')
        ->and(array_filter(Abilities::for($auditor), fn ($a) => str_starts_with($a, 'accounts.') && (str_contains($a, ':') || str_starts_with($a, 'accounts.voucher.'))))->toBe([])
        ->and(Abilities::for($auditor))->not->toContain('accounts.entry', 'accounts.journal', 'accounts.bank')
        ->and(array_filter(Abilities::for($keeper), fn ($a) => str_starts_with($a, 'accounts.')))->toBe([]);
});

it('makes settings with the defaults on first read', function () {
    $settings = AccountSetting::current();

    expect($settings->basis)->toBe('cash')
        ->and($settings->approval_limit_amount)->toBe('10000.00')
        ->and($settings->cashier_limit_amount)->toBe('2000.00')
        ->and($settings->petty_cash_float_amount)->toBe('5000.00')
        ->and(AccountSetting::current()->id)->toBe($settings->id);
});

it('formats amounts exactly', function () {
    expect(PostingService::amount(0.1 + 0.2))->toBe('0.30')
        ->and(PostingService::amount(5))->toBe('5.00')
        ->and(PostingService::amount('12345.6'))->toBe('12345.60')
        ->and(PostingService::amount(null))->toBe('0.00');
});
