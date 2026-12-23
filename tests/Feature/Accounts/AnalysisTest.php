<?php

use App\Livewire\Accounts\Analysis;
use App\Models\AcademicSession;
use App\Models\Accounts\AnalysisView;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\AccountsAnalyticsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\OpeningBalanceService;
use App\Services\Accounts\VendorService;
use App\Services\Accounts\YearEndService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Accounts analysis (M10-50..M10-55, M10-57): every chart's total is the
| matching account report's figure on the same posted data, the page answers
| only to accounts.analysis, and a saved view comes back as it was saved.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $id = fn (string $key) => $this->ledger($key)->id;

    app(OpeningBalanceService::class)->post('2025-04-01', [
        $id('cash') => '10000', $id('bank') => '50000', $id('capital_fund') => '-60000',
    ]);

    // Last year, for the comparisons.
    $this->posting->income($id('donation'), '4000', $id('bank'), '2025-05-10', 'Donation');
    $this->posting->expense($id('electricity'), '3000', $id('bank'), '2025-06-10', 'June bill');

    // This year.
    $fee = function (string $date, string $amount, string $mode, int $receipt) use ($id) {
        return $this->posting->post([
            'type' => Voucher::RECEIPT, 'voucher_date' => $date, 'narration' => "Fee receipt {$receipt}",
            'source_key' => "fee_receipt:{$receipt}:paid", 'source_type' => 'fee_receipt', 'source_id' => $receipt,
        ], [
            ['ledger_id' => $mode === 'CASH' ? $id('cash') : $id('bank'), 'debit' => $amount, 'narration' => $mode],
            ['ledger_id' => $id('rte_fee_income'), 'credit' => $amount, 'narration' => 'Tuition'],
        ]);
    };
    $fee('2026-04-12', '12000', 'CASH', 1);
    $fee('2026-05-03', '8000', 'UPI', 2);
    $wrong = $fee('2026-05-04', '999', 'CASH', 3);
    $this->posting->cancel($wrong, 'Wrong student');

    $this->posting->income($id('donation'), '5000', $id('bank'), '2026-06-01', 'Donation');
    $this->posting->expense($id('salary_teaching'), '9000', $id('bank'), '2026-05-31', 'May salary');
    $this->posting->expense($id('electricity'), '2500', $id('cash'), '2026-06-10', 'June bill');
    $this->posting->expense($id('diesel'), '1500', $id('cash'), '2026-07-05', 'Bus diesel');

    $vendors = app(VendorService::class);
    $sharma = $vendors->createVendor(['name' => 'Sharma Stationers']);
    $bill = $vendors->recordBill($sharma->id, ['bill_no' => 'B-1', 'bill_date' => '2026-06-15', 'lines' => [['ledger_id' => $id('stationery'), 'amount' => '6000']]]);
    $vendors->payVendor($sharma->id, ['date' => '2026-07-20', 'through_ledger_id' => $id('bank'), 'amount' => '2000', 'allocations' => [$bill->id => '2000']]);

    $this->service = app(AccountsAnalyticsService::class);
    $this->reports = app(AccountReportService::class);
    // April to September 2026.
    $this->f = $this->service->normalise(['fy' => '2026-04-01', 'from' => '2026-04', 'to' => '2026-09', 'compare' => true]);
});

it('reads the range the filters say, inside the financial year', function () {
    expect($this->service->range($this->f))->toBe(['2026-04-01', '2026-09-30'])
        ->and($this->service->range($this->f, 1))->toBe(['2025-04-01', '2025-09-30'])
        ->and($this->service->normalise(['fy' => '2026-08-09', 'from' => '2027-02', 'to' => '2026-05'])['from'])->toBe('2026-05')
        ->and($this->service->normalise(['from' => '1999-01'])['from'])->toBe('2026-04');
});

it('totals income, expense and surplus exactly as Income & Expenditure does (charts 1, 2)', function () {
    $ie = $this->reports->incomeExpenditure('2026-04-01', '2026-09-30');
    $flows = $this->service->incomeExpense($this->f);

    expect($flows['income_total'])->toBe($ie['income']['total'])
        ->and($flows['expense_total'])->toBe($ie['expense']['total'])
        ->and($flows['surplus_total'])->toBe($ie['surplus'])
        ->and($ie['income']['total'])->toBe('25000.00')
        ->and($ie['expense']['total'])->toBe('19000.00')
        ->and($flows['lines']['series'])->toHaveCount(4);

    $kpis = $this->service->kpis($this->f);
    expect($kpis['income']['now'])->toBe('25000.00')
        ->and($kpis['income']['before'])->toBe('4000.00')
        ->and($kpis['expense']['before'])->toBe('3000.00')
        ->and($kpis['surplus']['now'])->toBe($ie['surplus']);
});

it('totals the expense groups as Expense by category does, and narrows to a group (chart 3)', function () {
    $report = $this->reports->expenseByCategory('2026-04-01', '2026-09-30');
    $chart = $this->service->expenseCategories($this->f);

    expect($chart['total'])->toBe($report['total'])
        ->and($chart['level'])->toBe('group')
        ->and($chart['categories'][0])->toBe($report['groups'][0]['name']);

    $running = $this->chart->group('running_expenses')->id;
    $narrowed = $this->service->normalise(array_merge($this->f, ['group' => $running]));

    expect($this->service->expenseCategories($narrowed)['level'])->toBe('ledger')
        ->and($this->service->expenseCategories($narrowed)['total'])->toBe('8500.00')
        ->and($this->service->incomeExpense($narrowed)['income_total'])->toBe('0.00')
        ->and($this->service->incomeExpense($narrowed)['expense_total'])->toBe('8500.00');
});

it('splits fee receipts by mode, the cancelled one netting to zero (chart 5)', function () {
    $chart = $this->service->feeByMode($this->f);
    $byName = collect($chart['series'])->mapWithKeys(fn ($s) => [$s['name'] => array_sum($s['data'])]);

    expect($chart['total'])->toBe('20000.00')
        ->and($byName->sum())->toEqual(20000.0);

    $fees = collect($this->reports->incomeExpenditure('2026-04-01', '2026-09-30')['income']['groups'])->firstWhere('id', $this->chart->group('fee_income')->id);
    expect($fees['total'])->toBe($chart['total']);
});

it('ends the daily cash and bank line on the receipts and payments closing (chart 7)', function () {
    $daily = $this->service->moneyDaily($this->f);
    $rp = $this->reports->receiptsPayments('2026-04-01', '2026-09-30');

    expect($daily['closing'])->toBe($rp['closing']['total'])
        ->and(end($daily['ids']))->toBe('2026-09-30')
        ->and($daily['ids'])->toHaveCount(183);

    // The month still running stops at today.
    $now = $this->service->moneyDaily($this->service->normalise(['fy' => '2026-04-01', 'from' => '2026-10', 'to' => '2026-10']));
    expect($now['ids'])->toBe(['2026-10-01', '2026-10-02']);

    $kpis = $this->service->kpis($this->f);
    expect($kpis['cash']['now'])->toBe($this->reports->receiptsPayments('2026-04-01', '2026-09-30')['closing']['total']);
});

it('reads salary against fee income (chart 8)', function () {
    $chart = $this->service->salaryRatio($this->f);

    expect($chart['salary_total'])->toBe('9000.00')
        ->and($chart['fee_total'])->toBe('20000.00')
        ->and($chart['ratio'])->toBe(45.0);
});

it('measures each head against last year (chart 9)', function () {
    $chart = $this->service->expenseVsYardstick($this->f);
    $electricity = array_search($this->ledger('electricity')->id, $chart['ids'], true);

    expect($chart['total'])->toBe($this->reports->expenseByCategory('2026-04-01', '2026-09-30')['total'])
        ->and($chart['series'][1]['data'][$electricity])->toEqual(3000.0)
        ->and($chart['series'][0]['data'][$electricity])->toEqual(2500.0);
});

it('lists vendors billed, paid and owed, and their open bills by age (chart 10)', function () {
    $chart = $this->service->vendorsChart($this->f);

    expect($chart['top']['categories'])->toBe(['Sharma Stationers'])
        ->and($chart['top']['series'][0]['data'])->toEqual([6000.0])
        ->and($chart['top']['series'][1]['data'])->toEqual([2000.0])
        ->and($chart['top']['series'][2]['data'])->toEqual([4000.0])
        ->and($chart['ageing']['total'])->toBe(app(VendorService::class)->ageing(null, '2026-09-30')['total'])
        ->and($chart['ageing']['total'])->toBe('4000.00')
        ->and($this->service->kpis($this->f)['vendors']['now'])->toBe('4000.00');
});

it('estimates the next three months from the last three', function () {
    $chart = $this->service->forecast();

    // July to September 2026: no income, no salary, 1,500 of diesel.
    expect($chart['basis'])->toBe(['2026-07-01', '2026-09-30'])
        ->and($chart['ids'])->toBe(['2026-11', '2026-12', '2027-01'])
        ->and($chart['series'][0]['data'][0])->toEqual(0.0)
        ->and($chart['series'][2]['data'][0])->toEqual(500.0);
});

it('opens with accounts.analysis and refuses without it, on the route and the component', function () {
    $this->get(route('accounts.analysis'))->assertOk()->assertSee('Accounts analysis');

    $this->actingAs($this->userWithRole('auditor'));
    $this->get(route('accounts.analysis'))->assertOk();

    $this->actingAs($this->userWithRole('clerk'));
    $this->get(route('accounts.analysis'))->assertForbidden();
    Livewire::test(Analysis::class)->assertForbidden();
});

it('cross-filters from a click and clears from a chip', function () {
    $running = $this->chart->group('running_expenses')->id;

    Livewire::withQueryParams(['fy' => '2026-04-01', 'from' => '2026-04', 'to' => '2026-09'])
        ->test(Analysis::class)
        ->call('crossFilter', 'expense', $running)
        ->assertSet('group', $running)
        ->call('crossFilter', 'income', '2026-06')
        ->assertSet('from', '2026-06')
        ->assertSet('to', '2026-06')
        ->call('clear', 'months')
        ->assertSet('from', '2026-04')
        ->call('clear', 'group')
        ->assertSet('group', null)
        ->call('crossFilter', 'money', '2026-06-10')
        ->assertRedirect(route('accounts.daybook', ['from' => '2026-06-10', 'to' => '2026-06-10']));
});

it('saves, opens and deletes a view - only the owner\'s', function () {
    $running = $this->chart->group('running_expenses')->id;

    $page = Livewire::withQueryParams(['fy' => '2026-04-01', 'from' => '2026-05', 'to' => '2026-07'])
        ->test(Analysis::class)
        ->set('group', $running)
        ->set('compare', true)
        ->set('viewName', 'Running costs')
        ->call('saveView')
        ->assertHasNoErrors();

    $view = AnalysisView::query()->sole();
    expect($view->user_id)->toBe($this->admin->id)
        ->and($view->filters)->toMatchArray(['fy' => '2026-04-01', 'from' => '2026-05', 'to' => '2026-07', 'compare' => true, 'group' => $running]);

    $page->call('clearAll')->assertSet('group', null)
        ->call('openView', $view->id)
        ->assertSet('group', $running)->assertSet('from', '2026-05')->assertSet('to', '2026-07')->assertSet('compare', true);

    // Somebody else neither sees nor deletes it.
    $other = $this->userWithRole('accountant');
    expect($this->service->view($other->id, $view->id))->toBeNull()
        ->and($this->service->deleteView($other->id, $view->id))->toBeFalse();

    $page->set('viewName', '')->call('saveView')->assertHasErrors('viewName');

    $page->call('deleteView', $view->id);
    expect(AnalysisView::query()->count())->toBe(0);
});

it('draws the page with every chart on a year of data', function () {
    $start = microtime(true);
    Livewire::test(Analysis::class)
        ->assertOk()
        ->assertSee('Where the money went')
        ->assertSee('Top 10 vendors')
        ->assertSee('The next three months, estimated')
        ->assertSee('Day Book');

    expect(microtime(true) - $start)->toBeLessThan(3.0);
});

it('still shows a closed year\'s real income and expense', function () {
    $year = app(FinancialYearService::class)->forDate('2025-06-01');
    expect(app(YearEndService::class)->close($year, $this->admin->id))->not->toBeNull();

    $last = $this->service->normalise(['fy' => '2025-04-01', 'from' => '2025-04', 'to' => '2026-03']);
    $ie = $this->reports->incomeExpenditure('2025-04-01', '2026-03-31');
    $flows = $this->service->incomeExpense($last);

    expect($flows['income_total'])->toBe('4000.00')
        ->and($flows['expense_total'])->toBe('3000.00')
        ->and($flows['income_total'])->toBe($ie['income']['total'])
        ->and($this->service->expenseCategories($last)['total'])->toBe('3000.00')
        ->and($this->service->expenseVsYardstick($last)['total'])->toBe('3000.00');

    // This year's comparison with the closed year is unchanged too.
    expect($this->service->kpis($this->f)['income']['before'])->toBe('4000.00')
        ->and($this->service->kpis($this->f)['expense']['before'])->toBe('3000.00');
});

it('opens on the year of an old session picked in the top bar', function () {
    $old = AcademicSession::query()->where('starts_on', '2025-04-01')->first()
        ?? AcademicSession::create([
            'school_id' => $this->school->id, 'name' => '2025-26',
            'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
        ]);

    Livewire::test(Analysis::class)
        ->assertSet('fy', '2026-04-01')->assertSet('from', '2026-04')->assertSet('to', '2026-10');

    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(Analysis::class)
        ->assertSet('fy', '2025-04-01')->assertSet('from', '2025-04')->assertSet('to', '2026-03');
});
