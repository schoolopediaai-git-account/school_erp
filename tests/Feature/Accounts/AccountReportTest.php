<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Reports;
use App\Models\AcademicSession;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\OpeningBalanceService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Account reports (M10-06, M10-30, M10-31, M10-07): the books, the statements
| and the year's accounts agree with each other and with the ledger balances.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $id = fn (string $key) => $this->ledger($key)->id;

    // Opening: cash 10,000, bank 50,000, furniture 20,000 against the capital fund.
    app(OpeningBalanceService::class)->post('2026-04-01', [
        $id('cash') => '10000', $id('bank') => '50000', $id('furniture') => '20000', $id('capital_fund') => '-80000',
    ]);

    $this->posting->income($id('late_fine'), '5000', $id('cash'), '2026-05-10', 'Late fines');
    $this->posting->income($id('donation'), '20000', $id('bank'), '2026-06-01', 'Donation');
    $this->posting->expense($id('stationery'), '1200', $id('cash'), '2026-07-05', 'Registers');
    $this->posting->transfer($id('cash'), $id('bank'), '3000', '2026-08-01', 'Cash deposited');
    $this->posting->expense($id('electricity'), '8400', $id('bank'), '2026-09-10', 'September bill');
    $wrong = $this->posting->expense($id('repairs'), '999', $id('cash'), '2026-09-15', 'Typed twice');
    $this->posting->cancel($wrong, 'Entered twice');
    $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-09-30', 'narration' => 'Depreciation'], [
        ['ledger' => 'depreciation', 'debit' => '1000'], ['ledger' => 'furniture', 'credit' => '1000'],
    ]);

    $this->reports = app(AccountReportService::class);
});

it('balances the trial balance', function () {
    $tb = $this->reports->trialBalance('2026-09-30');

    expect($tb['balanced'])->toBeTrue()
        ->and($tb['debit'])->toBe($tb['credit'])
        ->and(collect($tb['rows'])->firstWhere('id', $this->ledger('repairs')->id))->toBeNull();
});

it('balances the balance sheet, and its surplus is the income and expenditure surplus', function () {
    $bs = $this->reports->balanceSheet('2026-09-30');
    $ie = $this->reports->incomeExpenditure('2026-04-01', '2026-09-30');

    expect($bs['balanced'])->toBeTrue()
        ->and($bs['difference'])->toBe('0.00')
        ->and($ie['income']['total'])->toBe('25000.00')
        ->and($ie['expense']['total'])->toBe('10600.00')
        ->and($ie['surplus'])->toBe('14400.00')
        ->and($bs['surplus'])->toBe($ie['surplus'])
        ->and($bs['assets']['total'])->toBe('94400.00');
});

it('reconciles receipts and payments, leaving out contra and a cancelled pair', function () {
    $rp = $this->reports->receiptsPayments('2026-04-01', '2026-09-30');
    $names = fn (array $side) => collect($side['groups'])->flatMap(fn ($g) => collect($g['ledgers'])->pluck('amount', 'name'))->all();

    expect($rp['opening']['total'])->toBe('60000.00')
        ->and($rp['receipts']['total'])->toBe('25000.00')
        ->and($rp['payments']['total'])->toBe('9600.00')
        ->and($rp['closing']['total'])->toBe('75400.00')
        ->and(bcsub(bcadd($rp['opening']['total'], $rp['receipts']['total'], 2), $rp['payments']['total'], 2))->toBe($rp['closing']['total'])
        ->and($rp['reconciles'])->toBeTrue()
        ->and($names($rp['payments']))->toEqualCanonicalizing([$this->ledger('stationery')->name => '1200.00', $this->ledger('electricity')->name => '8400.00'])
        ->and($names($rp['payments']))->not->toHaveKey($this->ledger('repairs')->name)
        ->and($names($rp['receipts']))->not->toHaveKey($this->ledger('repairs')->name);
});

it('still reconciles when the range cuts through the year', function () {
    foreach ([['2026-05-01', '2026-06-30'], ['2026-09-15', '2026-09-15'], ['2026-08-01', '2026-08-01'], ['2027-01-01', '2027-01-31']] as [$from, $to]) {
        expect($this->reports->receiptsPayments($from, $to)['reconciles'])->toBeTrue();
    }
});

it('closes the cash book on the ledger balance', function () {
    $cash = $this->ledger('cash')->id;
    $all = $this->reports->cashBook('2026-04-01', '2026-09-30');
    $one = $this->reports->cashBook('2026-04-01', '2026-09-30', $cash);

    expect($all['closing'])->toBe($this->balances->balance($cash, '2026-09-30'))
        ->and($all['closing'])->toBe('10800.00')
        ->and($all['opening'])->toBe('10000.00')
        ->and($one['closing'])->toBe($all['closing'])
        ->and(collect($all['rows'])->firstWhere('particulars', $this->ledger('late_fine')->name)['debit'] ?? null)->toBe('5000.00');

    $bank = $this->reports->bankBook('2026-04-01', '2026-09-30');
    expect($bank['closing'])->toBe($this->balances->balance($this->ledger('bank')->id, '2026-09-30'))
        ->and($bank['closing'])->toBe('64600.00');
});

it('nets a cancelled voucher and its reversal to zero', function () {
    $st = $this->reports->ledgerStatement($this->ledger('repairs')->id, '2026-04-01', '2026-09-30');

    expect($st['rows'])->toHaveCount(2)
        ->and($st['closing'])->toBe('0.00')
        ->and($st['debit'])->toBe($st['credit']);
});

it('lays the year out month by month', function () {
    $m = $this->reports->monthWise('2026-06-15');
    $fine = collect($m['income']['rows'])->firstWhere('name', $this->ledger('late_fine')->name);

    expect($m['months'])->toHaveCount(12)
        ->and($m['months'][0])->toBe('2026-04')
        ->and($fine['months'][1])->toBe('5000.00')
        ->and($m['income']['total'])->toBe('25000.00')
        ->and($m['expense']['total'])->toBe('10600.00')
        ->and($m['surplus_total'])->toBe('14400.00');
});

it('shares the expense out by category', function () {
    $e = $this->reports->expenseByCategory('2026-04-01', '2026-09-30');

    expect($e['total'])->toBe('10600.00')
        ->and(array_sum(array_map(fn ($g) => (float) $g['share'], $e['groups'])))->toEqualWithDelta(100, 0.3);
});

it('refuses a range that runs backwards', function () {
    AccountReportService::range('2026-09-30', '2026-04-01');
})->throws(DomainRefusal::class);

it('draws every report on the screen and drills into a ledger', function () {
    $group = $this->ledger('cash')->account_group_id;

    foreach (array_keys(AccountReportService::REPORTS) as $report) {
        Livewire::withQueryParams(['report' => $report, 'from' => '2026-04-01', 'to' => '2026-09-30', 'ledger' => $report === 'ledger' ? $this->ledger('cash')->id : null, 'group' => in_array($report, ['group', 'group-vouchers', 'columnar'], true) ? $group : null])
            ->test(Reports::class)
            ->assertOk()
            ->assertSee(__(AccountReportService::REPORTS[$report]));
    }

    Livewire::withQueryParams(['report' => 'trial', 'from' => '2026-04-01', 'to' => '2026-09-30'])
        ->test(Reports::class)
        ->assertSee('₹')
        ->call('drill', $this->ledger('electricity')->id)
        ->assertSet('report', 'ledger')
        ->assertSee('September bill');
});

it('says what is wrong with the dates instead of drawing a blank', function () {
    Livewire::withQueryParams(['report' => 'income', 'from' => '2026-09-30', 'to' => '2026-04-01'])
        ->test(Reports::class)
        ->assertSee('The From date must be on or before the To date.');
});

it('exports every report to Excel and PDF', function () {
    $group = $this->ledger('cash')->account_group_id;

    foreach (array_keys(AccountReportService::REPORTS) as $report) {
        $q = ['report' => $report, 'from' => '2026-04-01', 'to' => '2026-09-30'] + ($report === 'ledger' ? ['ledger' => $this->ledger('cash')->id] : [])
            + (in_array($report, ['group', 'group-vouchers', 'columnar'], true) ? ['group' => $group] : []);

        $xlsx = $this->get(route('accounts.reports.export', ['format' => 'xlsx'] + $q));
        $xlsx->assertOk();
        expect($xlsx->headers->get('Content-Type'))->toBe(Sheet::MIME);

        $this->get(route('accounts.reports.export', ['format' => 'pdf', 'pdf' => 1] + $q))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
});

it('lets an accountant in and keeps a clerk out of screen and files', function () {
    $this->actingAs($this->userWithRole('accountant'))->get(route('accounts.reports'))->assertOk();

    $clerk = $this->userWithRole('clerk');
    $this->actingAs($clerk)->get(route('accounts.reports'))->assertForbidden();
    $this->actingAs($clerk)->get(route('accounts.reports.export', ['format' => 'pdf', 'report' => 'trial', 'from' => '2026-04-01', 'to' => '2026-09-30']))->assertForbidden();
});

it('gives Receipts & Payments a Go to button for each main heading only', function () {
    $params = ['from' => '2026-04-01', 'to' => '2026-09-30'];
    $screen = Livewire::withQueryParams(['report' => 'receipts'] + $params)->test(Reports::class);
    $jumps = $screen->viewData('jumps');
    $rows = $screen->viewData('table')['rows'];

    expect(array_column($jumps, 'label'))->toBe(['Opening balance', 'Receipts', 'Payments', 'Closing balance']);

    foreach ($jumps as $item) {
        expect($rows[$item['row']]['cells'][0])->toBe($item['label']);
        $screen->assertSeeHtml('id="row-t-'.$item['row'].'"')->assertSeeHtml("jump('row-t-".$item['row']."')");
    }

    Livewire::withQueryParams(['report' => 'trial'] + $params)->test(Reports::class)->assertDontSeeHtml('dusk="report-jumps"');
});

// ------------------------------------------------- the top-bar session (2026-12-06)

it('opens on the session in the top bar and its quick picks read that session', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    // The current session: its first day to today; Previous session = 2025-26.
    Livewire::test(Reports::class)
        ->assertSet('from', '2026-04-01')->assertSet('to', '2026-10-02')
        ->call('quick', 'previous-session')
        ->assertSet('from', '2025-04-01')->assertSet('to', '2026-03-31')
        ->assertSee('This session')->assertSee('Previous session')->assertDontSee('This FY');

    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    // An old session: the whole of it; the picks count from its last day.
    Livewire::test(Reports::class)
        ->assertSet('from', '2025-04-01')->assertSet('to', '2026-03-31')
        ->call('quick', 'today')->assertSet('from', '2026-03-31')->assertSet('to', '2026-03-31')
        ->call('quick', 'month')->assertSet('from', '2026-03-01')->assertSet('to', '2026-03-31')
        ->call('quick', 'last-month')->assertSet('from', '2026-02-01')->assertSet('to', '2026-02-28')
        ->call('quick', 'session')->assertSet('from', '2025-04-01')->assertSet('to', '2026-03-31')
        // No session before 2025-26: the year before stands in. The old FY keys still work.
        ->call('quick', 'last-fy')->assertSet('from', '2024-04-01')->assertSet('to', '2025-03-31')
        ->call('quick', 'fy')->assertSet('from', '2025-04-01')->assertSet('to', '2026-03-31');
});

it('still takes dates outside the session when typed', function () {
    Livewire::test(Reports::class)
        ->set('from', '2024-06-01')
        ->set('to', '2024-06-30')
        ->assertHasNoErrors()
        ->assertSet('from', '2024-06-01')->assertSet('to', '2024-06-30');

    Livewire::withQueryParams(['from' => '2023-04-01', 'to' => '2027-05-31'])->test(Reports::class)
        ->assertSet('from', '2023-04-01')->assertSet('to', '2027-05-31');
});
