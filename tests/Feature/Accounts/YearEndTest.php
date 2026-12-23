<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\YearEnd;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\AccountPeriod;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\PostingService;
use App\Services\Accounts\VendorService;
use App\Services\Accounts\YearEndService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Year-end checklist, close and reopen (M10-34), and the books across the
| close (M10-38): every month's trial balance tallies; after closing 2025-26
| the balance sheet at 31 March 2026 is the opening of 2026-27 ledger by
| ledger; income and expense open at zero; reopen undoes it; a 2025-26
| vendor bill stays open and payable in 2026-27.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->years = app(FinancialYearService::class);
    $this->yearEnd = app(YearEndService::class);
    $this->reports = app(AccountReportService::class);
    $this->vendors = app(VendorService::class);
    $this->fy = $this->years->forDate('2025-06-01');
});

/** A year of books in 2025-26: capital, a donation, a bill, a part payment, electricity. */
function aYearOfBooks(object $t): array
{
    $chart = app(ChartOfAccountsService::class);
    $posting = app(PostingService::class);
    $bank = $chart->ledgerId('bank');
    $cash = $chart->ledgerId('cash');

    $posting->post(['type' => 'JV', 'voucher_date' => '2025-04-01', 'narration' => 'Capital'], [
        ['ledger' => 'bank', 'debit' => '100000'], ['ledger' => 'capital_fund', 'credit' => '100000'],
    ]);
    $posting->income($chart->ledgerId('donation'), '50000', $cash, '2025-06-10', 'Donation');
    $posting->transfer($cash, $bank, '30000', '2025-06-12', 'Deposit');
    $posting->expense($chart->ledgerId('electricity'), '8000', $bank, '2025-07-05', 'July bill');

    $sharma = $t->vendors->createVendor(['name' => 'Sharma Stationers']);
    $bill = $t->vendors->recordBill($sharma->id, [
        'bill_no' => 'SS/221', 'bill_date' => '2026-02-15',
        'lines' => [['ledger_id' => $chart->ledgerId('stationery'), 'amount' => '40000']],
    ]);
    $t->vendors->payVendor($sharma->id, ['date' => '2026-03-20', 'through_ledger_id' => $bank, 'amount' => '15000', 'allocations' => [$bill->id => '15000']]);

    return [$sharma, $bill];
}

/** Ledger ids of these natures. @return list<int> */
function idsOfNature(string ...$natures): array
{
    return Ledger::query()->withTrashed()->ofNature(...$natures)->pluck('id')->map(fn ($id) => (int) $id)->all();
}

it('tallies the trial balance at the end of every month of the year (M10-38)', function () {
    aYearOfBooks($this);

    for ($m = 0; $m < 12; $m++) {
        $end = Carbon::parse('2025-04-01')->addMonthsNoOverflow($m)->endOfMonth()->toDateString();
        expect($this->reports->trialBalance($end)['balanced'])->toBeTrue("trial balance on {$end}");
    }
});

it('lists the checklist with open vendor bills as information only', function () {
    aYearOfBooks($this);

    $check = $this->yearEnd->checklist($this->fy);
    $items = collect($check['items'])->keyBy('key');

    expect($check['can_close'])->toBeTrue()
        ->and($items['ended']['status'])->toBe('ok')
        ->and($items['pending']['status'])->toBe('ok')
        ->and($items['trial']['status'])->toBe('ok')
        ->and($items['months']['status'])->toBe('warning')
        ->and($items['months']['count'])->toBe(12)
        ->and($items['open_items']['status'])->toBe('info')
        ->and($items['open_items']['blocking'])->toBeFalse()
        ->and($check['open_items'])->toHaveCount(1)
        ->and($check['open_items'][0]['remaining'])->toBe('25000.00')
        ->and($check['income'])->toBe('50000.00')
        ->and($check['expense'])->toBe('48000.00')
        ->and($check['surplus'])->toBe('2000.00');
});

it('closes 2025-26 so its balance sheet is the opening of 2026-27, ledger by ledger (M10-38)', function () {
    aYearOfBooks($this);
    $before = $this->balances->balances(null, '2026-03-31');

    $voucher = $this->yearEnd->close($this->fy, $this->admin->id);

    expect($voucher->type)->toBe(Voucher::JOURNAL)
        ->and($voucher->voucher_date->toDateString())->toBe('2026-03-31')
        ->and($voucher->source_key)->toBe('year_close:'.$this->fy->id)
        ->and($this->fy->fresh()->status)->toBe(FinancialYear::CLOSED);

    $next = $this->years->forDate('2026-04-01');
    $sheet = $this->reports->balanceSheet('2026-03-31');
    expect($sheet['balanced'])->toBeTrue()
        ->and($sheet['surplus'])->toBe('0.00');

    // Every balance-sheet ledger opens 2026-27 at its 31 March balance.
    foreach (idsOfNature(AccountGroup::ASSET, AccountGroup::LIABILITY, AccountGroup::FUND) as $id) {
        $expected = $id === $this->ledger('surplus')->id
            ? bcsub($before[$id] ?? '0.00', '2000.00', 2) // the year's surplus, credited
            : ($before[$id] ?? '0.00');
        expect($this->balances->openingForYear($id, $next))->toBe(bcadd($expected, '0', 2), "ledger {$id}");
    }

    // ... and every income and expense ledger opens at zero.
    foreach (idsOfNature(AccountGroup::INCOME, AccountGroup::EXPENSE) as $id) {
        expect($this->balances->openingForYear($id, $next))->toBe('0.00');
    }

    // The balance sheet's funds carry the result once - in Surplus, not twice.
    $funds = collect($sheet['funds']['groups'])->flatMap(fn ($g) => $g['ledgers'])->keyBy('id');
    expect($funds[$this->ledger('surplus')->id]['amount'])->toBe('2000.00')
        ->and($sheet['liabilities_total'])->toBe($sheet['assets']['total']);

    // The closed year's income and expenditure still reads what happened in it.
    $ie = $this->reports->incomeExpenditure('2025-04-01', '2026-03-31');
    expect($ie['income']['total'])->toBe('50000.00')
        ->and($ie['expense']['total'])->toBe('48000.00')
        ->and($ie['surplus'])->toBe('2000.00')
        ->and($this->reports->monthWise('2025-04-01')['surplus_total'])->toBe('2000.00');

    // Closing twice writes nothing more; the year takes no entry now.
    expect($this->yearEnd->close($this->fy)->id)->toBe($voucher->id)
        ->and(Voucher::query()->where('source_type', 'year_close')->count())->toBe(1)
        ->and(fn () => $this->posting->expense($this->ledger('electricity')->id, '100', $this->ledger('cash')->id, '2026-03-15'))
        ->toThrow(DomainRefusal::class);
});

it('keeps a 2025-26 vendor bill open and payable in 2026-27 after the close (M10-38, §5.9)', function () {
    [$sharma, $bill] = aYearOfBooks($this);
    $this->yearEnd->close($this->fy);

    $open = $this->vendors->outstanding($sharma->id);
    expect($open)->toHaveCount(1)
        ->and($open[0]['remaining'])->toBe('25000.00')
        ->and($open[0]['previous_year'])->toBeTrue();

    $next = $this->years->forDate('2026-04-01');
    expect($this->balances->openingForYear($sharma->id, $next))->toBe('-25000.00');

    $this->vendors->payVendor($sharma->id, ['date' => '2026-05-10', 'through_ledger_id' => $this->ledger('bank')->id, 'amount' => '25000', 'allocations' => [$bill->id => '25000']]);

    expect($this->vendors->outstanding($sharma->id))->toBe([])
        ->and($this->balances->balance($sharma->id))->toBe('0.00')
        ->and($this->reports->incomeExpenditure('2026-04-01', '2027-03-31')['expense']['total'])->toBe('0.00');
});

it('reopens: the closing journal is cancelled on 31 March and the year takes entries again', function () {
    aYearOfBooks($this);
    $voucher = $this->yearEnd->close($this->fy);
    $next = $this->years->forDate('2026-04-01');

    $this->yearEnd->reopen($this->fy, 'Auditor adjustment');

    $reversal = $voucher->fresh()->reversal;
    expect($this->fy->fresh()->status)->toBe(FinancialYear::OPEN)
        ->and($voucher->fresh()->status)->toBe(Voucher::CANCELLED)
        ->and($reversal->voucher_date->toDateString())->toBe('2026-03-31')
        ->and($this->balances->openingForYear($this->ledger('donation')->id, $next))->toBe('-50000.00')
        ->and($this->balances->openingForYear($this->ledger('surplus')->id, $next))->toBe('0.00')
        ->and($this->yearEnd->checklist($this->fy)['surplus'])->toBe('2000.00');

    // An auditor's adjustment, then close again: a fresh closing journal.
    $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-03-31', 'narration' => 'Depreciation'], [
        ['ledger' => 'depreciation', 'debit' => '500'], ['ledger' => 'furniture', 'credit' => '500'],
    ]);
    $again = $this->yearEnd->close($this->fy);

    expect($again->id)->not->toBe($voucher->id)
        ->and($again->source_key)->toBe('year_close:'.$this->fy->id.':2')
        ->and($this->balances->openingForYear($this->ledger('surplus')->id, $next))->toBe('-1500.00')
        ->and($this->balances->openingForYear($this->ledger('depreciation')->id, $next))->toBe('0.00')
        ->and($this->reports->incomeExpenditure('2025-04-01', '2026-03-31')['surplus'])->toBe('1500.00');
});

it('refuses to close with a voucher waiting for approval, or before the year is over', function () {
    aYearOfBooks($this);
    $this->posting->expense($this->ledger('repairs')->id, '20000', $this->ledger('bank')->id, '2026-03-10', 'Roof', ['status' => Voucher::PENDING]);

    $items = collect($this->yearEnd->checklist($this->fy)['items'])->keyBy('key');
    expect($items['pending']['status'])->toBe('blocked')
        ->and($items['pending']['count'])->toBe(1)
        ->and(fn () => $this->yearEnd->close($this->fy))->toThrow(DomainRefusal::class, 'waiting for approval');

    expect($this->fy->fresh()->status)->toBe(FinancialYear::OPEN)
        ->and(Voucher::query()->where('source_type', 'year_close')->count())->toBe(0);

    $current = $this->years->forDate('2026-10-02');
    expect(fn () => $this->yearEnd->close($current))->toThrow(DomainRefusal::class, 'can be closed from the next day');
});

it('closes with every month locked, and leaves March locked as it was', function () {
    aYearOfBooks($this);
    $accountant = $this->userWithRole('accountant');
    for ($m = 0; $m < 12; $m++) {
        $this->years->lockMonth(Carbon::parse('2025-04-01')->addMonthsNoOverflow($m), $accountant->id);
    }

    expect(collect($this->yearEnd->checklist($this->fy)['items'])->firstWhere('key', 'months')['status'])->toBe('ok');

    $voucher = $this->yearEnd->close($this->fy);
    $march = AccountPeriod::query()->whereDate('month_start', '2026-03-01')->first();

    expect($voucher->voucher_date->toDateString())->toBe('2026-03-31')
        ->and($march->isLocked())->toBeTrue()
        ->and($march->locked_by)->toBe($accountant->id)
        ->and($march->unlocked_at)->toBeNull();

    $this->yearEnd->reopen($this->fy, 'Audit change');
    expect($voucher->fresh()->reversal->voucher_date->toDateString())->toBe('2026-03-31')
        ->and($march->fresh()->isLocked())->toBeTrue();
});

it('refuses to close a year over an open earlier year, and to reopen under a closed later one', function () {
    $this->posting->income($this->ledger('donation')->id, '1000', $this->ledger('cash')->id, '2024-08-01');
    aYearOfBooks($this);

    $earlier = $this->years->forDate('2024-08-01');
    expect(fn () => $this->yearEnd->close($this->fy))->toThrow(DomainRefusal::class, '2024-25');

    $this->yearEnd->close($earlier);
    $this->yearEnd->close($this->fy);

    expect(fn () => $this->yearEnd->reopen($earlier, 'Change'))->toThrow(DomainRefusal::class, 'Reopen 2025-26 first')
        ->and($this->balances->openingForYear($this->ledger('surplus')->id, $this->years->forDate('2026-04-01')))->toBe('-3000.00');
});

it('shows the page to accounts.view and lets only accounts.lock close and reopen', function () {
    aYearOfBooks($this);

    $this->get(route('accounts.yearend', ['year' => $this->fy->id]))->assertOk()
        ->assertSee('Checklist')->assertSee('Sharma Stationers')->assertSee('SS/221');

    Livewire::test(YearEnd::class, ['yearId' => $this->fy->id])
        ->call('confirmClose')
        ->assertSet('confirmingClose', true)
        ->assertSee('to Surplus, and closes')
        ->call('closeYear')
        ->assertDispatched('toast');
    expect($this->fy->fresh()->status)->toBe(FinancialYear::CLOSED);

    Livewire::test(YearEnd::class, ['yearId' => $this->fy->id])
        ->call('confirmReopen')
        ->call('reopenYear')
        ->assertHasErrors('reopenReason')
        ->set('reopenReason', 'Auditor asked for depreciation')
        ->call('reopenYear')
        ->assertHasNoErrors();
    expect($this->fy->fresh()->status)->toBe(FinancialYear::OPEN);

    $this->actingAs($this->userWithRole('accountant'));
    $this->get(route('accounts.yearend'))->assertOk();
    Livewire::test(YearEnd::class, ['yearId' => $this->fy->id])->call('closeYear');
    expect($this->fy->fresh()->status)->toBe(FinancialYear::OPEN);

    $this->actingAs($this->userWithRole('clerk'));
    $this->get(route('accounts.yearend'))->assertForbidden();
});

it('renders an empty year and closes it without a journal when nothing moved', function () {
    $this->get(route('accounts.yearend'))->assertOk()->assertSee('No pending bill or advance at year end');

    $empty = $this->years->forDate('2024-06-01');
    expect($this->yearEnd->close($empty))->toBeNull()
        ->and($empty->fresh()->status)->toBe(FinancialYear::CLOSED);

    $this->get(route('accounts.yearend', ['year' => $empty->id]))->assertOk()->assertSee('Reopen 2024-25');
});
