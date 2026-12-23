<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\DayBook;
use App\Livewire\Accounts\Reports;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\VendorService;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Tally-layout reports (M10-72 .. M10-77): every Tally total equals the plain
| report's total on the same data, the two-sided statements balance, a group
| is the sum of what is under it, and Outstandings agree with the open items.
|
| The test builds its own small Tally-shaped tree of groups next to whatever
| chart the installer laid down - the reports walk parent_id, so they must
| read any tree - and posts to it by ledger id.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $group = function (string $name, string $nature, ?AccountGroup $parent = null, bool $gross = false): AccountGroup {
        return AccountGroup::query()->create([
            'name' => $name, 'nature' => $nature, 'parent_id' => $parent?->id,
            'affects_gross' => $gross, 'sort_order' => 900,
        ]);
    };
    $ledger = fn (string $name, AccountGroup $g, string $kind = Ledger::GENERAL) => Ledger::query()->create([
        'account_group_id' => $g->id, 'name' => $name, 'kind' => $kind, 'is_active' => true,
    ]);

    $g = [];
    $g['capital'] = $group('T4 Capital Account', AccountGroup::FUND);
    $g['cl'] = $group('T4 Current Liabilities', AccountGroup::LIABILITY);
    $g['ca'] = $group('T4 Current Assets', AccountGroup::ASSET);
    $g['cash'] = $group('T4 Cash-in-Hand', AccountGroup::ASSET, $g['ca']);
    $g['bank'] = $group('T4 Bank Accounts', AccountGroup::ASSET, $g['ca']);
    $g['direct_income'] = $group('T4 Direct Incomes', AccountGroup::INCOME, gross: true);
    // Not flagged itself: it is gross because its parent is.
    $g['fees'] = $group('T4 Fee income', AccountGroup::INCOME, $g['direct_income']);
    $g['sales'] = $group('T4 Sales Accounts', AccountGroup::INCOME, gross: true);
    $g['direct_expense'] = $group('T4 Direct Expenses', AccountGroup::EXPENSE, gross: true);
    $g['indirect_income'] = $group('T4 Indirect Incomes', AccountGroup::INCOME);
    $g['indirect_expense'] = $group('T4 Indirect Expenses', AccountGroup::EXPENSE);
    $g['staff'] = $group('T4 Staff expenses', AccountGroup::EXPENSE, $g['indirect_expense']);

    $debtorsId = app(AccountReportService::class)->tally()->groupByKey('tally_sundry_debtors');
    $g['debtors'] = $debtorsId !== null
        ? AccountGroup::query()->findOrFail($debtorsId)
        : AccountGroup::query()->create(['name' => 'T4 Sundry Debtors', 'nature' => AccountGroup::ASSET, 'parent_id' => $g['ca']->id, 'system_key' => 'tally_sundry_debtors', 'sort_order' => 900]);
    $this->g = $g;

    $l = [];
    $l['capital'] = $ledger('T4 Capital fund', $g['capital']);
    $l['cash'] = $ledger('T4 Cash', $g['cash'], Ledger::CASH);
    $l['bank'] = $ledger('T4 Bank', $g['bank'], Ledger::BANK);
    $l['tuition'] = $ledger('T4 Tuition fee', $g['fees']);
    $l['uniform'] = $ledger('T4 Uniform sale', $g['sales']);
    $l['cogs'] = $ledger('T4 Cost of goods sold', $g['direct_expense']);
    $l['fine'] = $ledger('T4 Late fine', $g['indirect_income']);
    $l['salary'] = $ledger('T4 Salary', $g['staff']);
    $l['power'] = $ledger('T4 Electricity', $g['indirect_expense']);
    $l['rte'] = $ledger('T4 RTE receivable', $g['debtors']);
    $l['payable'] = $ledger('T4 Audit fee payable', $g['cl']);
    $this->l = $l;
    $id = fn (string $k) => $l[$k]->id;

    $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-04-01', 'narration' => 'Opening'], [
        ['ledger_id' => $id('cash'), 'debit' => '10000'], ['ledger_id' => $id('bank'), 'debit' => '50000'], ['ledger_id' => $id('capital'), 'credit' => '60000'],
    ]);
    $this->posting->income($id('tuition'), '30000', $id('bank'), '2026-04-15', 'April fees');
    $this->posting->income($id('uniform'), '4000', $id('cash'), '2026-05-10', 'Uniforms');
    $this->posting->expense($id('cogs'), '2500', $id('cash'), '2026-05-12', 'Cost of uniforms');
    $this->posting->income($id('fine'), '1000', $id('cash'), '2026-06-01', 'Fines');
    $this->posting->expense($id('salary'), '12000', $id('bank'), '2026-06-30', 'June salary');
    $this->posting->expense($id('power'), '3000', $id('bank'), '2026-07-10', 'July bill');
    $wrong = $this->posting->expense($id('power'), '500', $id('bank'), '2026-07-10', 'Typed twice');
    $this->posting->cancel($wrong, 'Entered twice');
    $this->posting->transfer($id('cash'), $id('bank'), '2000', '2026-08-01', 'Deposit');
    $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-09-01', 'narration' => 'RTE claim'], [
        ['ledger_id' => $id('rte'), 'debit' => '5000'], ['ledger_id' => $id('tuition'), 'credit' => '5000'],
    ]);
    $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-09-30', 'narration' => 'Audit fee due'], [
        ['ledger_id' => $id('power'), 'debit' => '700'], ['ledger_id' => $id('payable'), 'credit' => '700'],
    ]);

    // A vendor: one old bill part paid, one new bill.
    $this->vendors = app(VendorService::class);
    $this->vendor = $this->vendors->createVendor(['name' => 'T4 Sharma Stationers']);
    $old = $this->vendors->recordBill($this->vendor->id, ['bill_no' => 'S-101', 'bill_date' => '2026-05-01', 'lines' => [['ledger_id' => $id('power'), 'amount' => '8000']]]);
    $this->vendors->payVendor($this->vendor->id, ['date' => '2026-07-01', 'through_ledger_id' => $id('bank'), 'amount' => '3000', 'allocations' => [$old->id => '3000']]);
    $this->vendors->recordBill($this->vendor->id, ['bill_no' => 'S-140', 'bill_date' => '2026-09-20', 'lines' => [['ledger_id' => $id('power'), 'amount' => '1500']]]);

    $this->reports = app(AccountReportService::class);
    $this->tally = $this->reports->tally();
});

it('keeps the Balance Sheet totals of the plain report, and balances', function () {
    $plain = $this->reports->balanceSheet('2026-09-30');
    $tally = $this->tally->balanceSheet('2026-09-30');

    expect($tally['balanced'])->toBeTrue()
        ->and($tally['assets_total'])->toBe($plain['assets']['total'])
        ->and($tally['liabilities_total'])->toBe($plain['liabilities_total'])
        ->and($tally['surplus'])->toBe($plain['surplus']);

    // Current Assets is one primary line: the sum of every ledger under it.
    $ca = collect($tally['assets'])->firstWhere('id', $this->g['ca']->id);
    $under = array_sum(array_map(fn (int $id) => (float) $this->balances->balance($id, '2026-09-30'), $this->tally->ledgersUnder($this->g['ca']->id)));
    expect((float) $ca['values'][0])->toBe($under)
        ->and(collect($ca['children'])->pluck('name')->all())->toContain('T4 Cash-in-Hand', 'T4 Bank Accounts');
});

it('splits Income & Expenditure into a gross and an indirect part that add up to the plain surplus', function () {
    $plain = $this->reports->incomeExpenditure('2026-04-01', '2026-09-30');
    $tally = $this->tally->incomeExpenditure('2026-04-01', '2026-09-30');

    $roots = fn (array $nodes) => collect($nodes)->pluck('name')->all();

    expect($tally['surplus'])->toBe($plain['surplus'])
        ->and($tally['income_total'])->toBe($plain['income']['total'])
        ->and($tally['expense_total'])->toBe($plain['expense']['total'])
        // Fees 30,000 + RTE 5,000 + uniforms 4,000 less cost of goods 2,500.
        ->and($tally['gross_surplus'])->toBe('36500.00')
        ->and(bcsub(bcadd($tally['gross_surplus'], $tally['income']['total'], 2), $tally['expense']['total'], 2))->toBe($plain['surplus'])
        ->and($roots($tally['gross_income']['nodes']))->toContain('T4 Direct Incomes', 'T4 Sales Accounts')
        ->and($roots($tally['gross_expense']['nodes']))->toContain('T4 Direct Expenses')
        ->and($roots($tally['income']['nodes']))->toContain('T4 Indirect Incomes')
        ->and($roots($tally['income']['nodes']))->not->toContain('T4 Direct Incomes');

    // Both parts of the T balance.
    $table = $this->reports->table($this->reports->report('income', '2026-04-01', '2026-09-30'));
    expect($table['tform'])->toHaveCount(2);
    foreach ($table['tform'] as $part) {
        expect($part['left']['total'])->toBe($part['right']['total']);
    }
});

it('reads a chart with no gross groups as one indirect part', function () {
    AccountGroup::query()->update(['affects_gross' => false]);
    $tally = app(AccountReportService::class)->tally()->incomeExpenditure('2026-04-01', '2026-09-30');

    expect($tally['has_gross'])->toBeFalse()
        ->and($tally['gross_surplus'])->toBe('0.00')
        ->and($tally['surplus'])->toBe($this->reports->incomeExpenditure('2026-04-01', '2026-09-30')['surplus']);
});

it('keeps the trial balance totals in the group-wise layout', function () {
    $plain = $this->reports->trialBalance('2026-09-30');
    $tally = $this->tally->trialBalance('2026-09-30');

    expect($tally['debit'])->toBe($plain['debit'])
        ->and($tally['credit'])->toBe($plain['credit'])
        ->and($tally['balanced'])->toBeTrue();
});

it('makes a group summary of a parent the sum of its children', function () {
    $ca = $this->tally->groupSummary($this->g['ca']->id, '2026-04-01', '2026-09-30');
    $children = collect($ca['nodes']);

    foreach ([0, 1, 2, 3] as $i) {
        expect($children->reduce(fn (string $c, array $n) => bcadd($c, $n['values'][$i], 2), '0.00'))->toBe($ca['totals'][$i]);
    }

    // The child's own summary is the same figure as its line in the parent's.
    $bank = $this->tally->groupSummary($this->g['bank']->id, '2026-04-01', '2026-09-30');
    expect($bank['totals'])->toBe($children->firstWhere('id', $this->g['bank']->id)['values'])
        ->and($bank['totals'][3])->toBe($this->balances->balance($this->l['bank']->id, '2026-09-30'));

    // Group Vouchers ends on the same closing balance.
    $gv = $this->tally->groupVouchers($this->g['ca']->id, '2026-04-01', '2026-09-30');
    expect($gv['closing'])->toBe($ca['totals'][3])
        ->and($gv['opening'])->toBe($ca['totals'][0]);
});

it('lays a group out month by month, adding up to the period', function () {
    $c = $this->tally->columnar('2026-04-01', '2026-09-30', null, $this->g['indirect_expense']->id);
    $ie = $this->tally->incomeExpenditure('2026-04-01', '2026-09-30');
    $indirect = collect($ie['expense']['nodes'])->firstWhere('id', $this->g['indirect_expense']->id);

    expect($c['months'])->toHaveCount(6)
        ->and($c['totals'][6])->toBe($indirect['values'][0])
        // June: the salary.
        ->and($c['totals'][2])->toBe('12000.00')
        ->and($c['closing'][6])->toBe($c['totals'][6]);

    // A ledger: debits less credits, credit side positive for income.
    $fees = $this->tally->columnar('2026-04-01', '2026-09-30', $this->l['tuition']->id, null);
    expect($fees['totals'][6])->toBe('35000.00')->and($fees['credit_side'])->toBeTrue();

    expect(fn () => $this->tally->columnar('2026-01-01', '2027-01-31', $this->l['cash']->id, null))->toThrow(DomainRefusal::class);
});

it('shows payables bill-wise, matching the open items and the vendor ledger', function () {
    $out = $this->tally->outstandings('payables', '2026-10-02');
    $vendor = collect($out['parties'])->firstWhere('id', $this->vendor->id);
    $ageing = $this->vendors->ageing(null, '2026-10-02');

    expect($out['totals']['bills'])->toBe($ageing['total'])
        ->and($vendor['bills'])->toBe('6500.00')
        ->and($vendor['net'])->toBe(bcsub('0', $this->balances->balance($this->vendor->id, '2026-10-02'), 2))
        ->and($vendor['on_account'])->toBe('0.00')
        ->and($out['totals']['90+'])->toBe('5000.00')
        ->and($out['totals']['0-30'])->toBe('1500.00')
        ->and($out['totals']['0-30'])->toBe($ageing['buckets']['0-30']);
});

it('shows receivables from Sundry Debtors, on account when there is no bill', function () {
    $out = $this->tally->outstandings('receivables', '2026-10-02');
    $rte = collect($out['parties'])->firstWhere('id', $this->l['rte']->id);

    expect($rte['on_account'])->toBe('5000.00')
        ->and($rte['lines'])->toBe([]);
});

it('reconciles the cash flow month by month with receipts and payments', function () {
    $cf = $this->tally->cashFlow('2026-04-01', '2026-09-30');
    $rp = $this->reports->receiptsPayments('2026-04-01', '2026-09-30');

    expect($cf['reconciles'])->toBeTrue()
        ->and($cf['inflow']['totals'][6])->toBe($rp['receipts']['total'])
        ->and($cf['outflow']['totals'][6])->toBe($rp['payments']['total'])
        ->and($cf['closing'][6])->toBe($rp['closing']['total']);
});

it('balances sources and applications of funds', function () {
    $ff = $this->tally->fundsFlow('2026-04-01', '2026-09-30');

    expect($ff['sources_total'])->toBe($ff['applications_total'])
        ->and(bcsub('0', $ff['surplus'], 2))->not->toBe('0.00');
});

it('works the ratios out without inventing a figure', function () {
    $r = $this->tally->ratios('2026-04-01', '2026-09-30');
    $ie = $this->reports->incomeExpenditure('2026-04-01', '2026-09-30');

    expect($r['surplus'])->toBe($ie['surplus'])
        ->and((float) $r['surplus_to_income'])->toEqualWithDelta((float) $ie['surplus'] * 100 / (float) $ie['income']['total'], 0.051)
        ->and($r['months_covered'])->not->toBeNull();

    // A fee income of nil gives no salary ratio, not a division by zero.
    $empty = $this->tally->ratios('2027-01-01', '2027-01-31');
    expect($empty['salary_to_fees'])->toBeNull()->and($empty['surplus_to_income'])->toBeNull();
});

it('draws every Tally report on the screen and walks the drill with Esc', function () {
    $params = fn (string $report) => ['report' => $report, 'from' => '2026-04-01', 'to' => '2026-09-30']
        + (in_array($report, ['group', 'group-vouchers', 'columnar'], true) ? ['group' => $this->g['ca']->id] : []);

    foreach (['balance', 'income', 'trial', 'group', 'group-vouchers', 'columnar', 'payables', 'receivables', 'cashflow', 'fundsflow', 'ratios'] as $report) {
        Livewire::withQueryParams($params($report))
            ->test(Reports::class)
            ->assertOk()
            ->assertSee(__(AccountReportService::REPORTS[$report]))
            ->assertDontSee(__('Nothing to show yet'));
    }

    Livewire::withQueryParams($params('balance'))
        ->test(Reports::class)
        ->assertSee('T4 Current Assets')
        ->call('drillGroup', $this->g['ca']->id)
        ->assertSet('report', 'group')
        ->assertSee('T4 Bank Accounts')
        ->call('drill', $this->l['bank']->id)
        ->assertSet('report', 'ledger')
        ->assertSee('June salary')
        ->call('back')
        ->assertSet('report', 'group')
        ->call('back')
        ->assertSet('report', 'balance')
        ->assertSet('trail', []);

    Livewire::withQueryParams(['report' => 'group', 'from' => '2026-04-01', 'to' => '2026-09-30'])
        ->test(Reports::class)
        ->assertSee(__('Pick a group to open.'));
});

it('exports every Tally report to Excel and PDF, folded and detailed', function () {
    foreach (['balance', 'income', 'trial', 'group', 'group-vouchers', 'columnar', 'payables', 'receivables', 'cashflow', 'fundsflow', 'ratios'] as $report) {
        $q = ['report' => $report, 'from' => '2026-04-01', 'to' => '2026-09-30']
            + (in_array($report, ['group', 'group-vouchers', 'columnar'], true) ? ['group' => $this->g['ca']->id] : []);

        foreach ([[], ['detailed' => 1]] as $extra) {
            $xlsx = $this->get(route('accounts.reports.export', ['format' => 'xlsx'] + $q + $extra));
            $xlsx->assertOk();
            expect($xlsx->headers->get('Content-Type'))->toBe(Sheet::MIME);

            $this->get(route('accounts.reports.export', ['format' => 'pdf', 'pdf' => 1] + $q + $extra))
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');
        }
    }
});

it('serves the Tally reports to the app in the same table', function () {
    Sanctum::actingAs($this->userWithRole('accountant'), ['accounts.reports']);

    $this
        ->getJson('/api/v1/accounts/reports/group-summary?group='.$this->g['ca']->id.'&from=2026-04-01&to=2026-09-30')
        ->assertOk()
        ->assertJsonPath('data.report', 'group-summary')
        ->assertJsonPath('data.group_id', $this->g['ca']->id);

    $this
        ->getJson('/api/v1/accounts/reports/balance-sheet?from=2026-04-01&to=2026-09-30')
        ->assertOk()
        ->assertJsonStructure(['data' => ['sides' => [['left' => ['label', 'rows', 'total'], 'right' => ['label', 'rows', 'total']]]]]);
});

it('offers every voucher type the books know in the day book filter', function () {
    $screen = Livewire::test(DayBook::class)->assertOk();

    foreach (Voucher::TYPES as $type) {
        $screen->assertSeeHtml('value="'.$type.'"');
    }
});
