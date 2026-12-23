<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\AccountsAnalyticsService;
use App\Services\Accounts\BankReconciliationService;
use App\Services\Accounts\BudgetService;
use App\Services\Accounts\CashClosingService;
use App\Services\Accounts\ChequeService;
use App\Services\Accounts\DashboardMoneyService;
use App\Services\Accounts\DayBookService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\FixedAssetService;
use App\Services\Accounts\RteReceiptQuery;
use App\Services\Accounts\VendorService;
use App\Services\Accounts\YearEndService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| Accounts multi-company, wave 2 (reports): every report reads only the books
| of the company that is open. The same kind of entries are posted in two
| companies with different amounts; each report, run in each company, shows
| only its own.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->companyB = $this->makeCompany(['name' => 'Second School', 'short_name' => 'SS']);

    /** Runs $fn in company A and in company B: [A's answer, B's answer]. */
    $this->both = fn (callable $fn) => [$this->inCompany($this->company, $fn), $this->inCompany($this->companyB, $fn)];

    // Company A: late fine 5,000 and a stationery bill 1,200, in cash; a 2,000 bank payment.
    // Company B: late fine 7,000 and stationery 300, in cash; a 950 bank payment.
    foreach ([[$this->company, '5000', '1200', '2000'], [$this->companyB, '7000', '300', '950']] as [$company, $fine, $stationery, $bankPaid]) {
        $this->inCompany($company, function () use ($fine, $stationery, $bankPaid) {
            $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-04-01', 'narration' => 'Capital'], [
                ['ledger' => 'bank', 'debit' => '50000'], ['ledger' => 'capital_fund', 'credit' => '50000'],
            ]);
            $this->posting->income($this->ledger('late_fine')->id, $fine, $this->ledger('cash')->id, '2026-09-10', 'Late fines');
            $this->posting->expense($this->ledger('stationery')->id, $stationery, $this->ledger('cash')->id, '2026-09-12', 'Registers');
            $this->posting->expense($this->ledger('electricity')->id, $bankPaid, $this->ledger('bank')->id, '2026-09-20', 'Power bill');
        });
    }
});

it('keeps the Balance Sheet, Income & Expenditure and Trial Balance apart', function () {
    [$a, $b] = ($this->both)(function () {
        $reports = app(AccountReportService::class);

        return [
            'ie' => $reports->tally()->incomeExpenditure('2026-04-01', '2026-10-02'),
            'bs' => $reports->tally()->balanceSheet('2026-10-02'),
            'tb' => $reports->tally()->trialBalance('2026-10-02'),
            'plain' => $reports->incomeExpenditure('2026-04-01', '2026-10-02'),
        ];
    });

    expect($a['ie']['income_total'])->toBe('5000.00')->and($a['ie']['expense_total'])->toBe('3200.00')->and($a['ie']['surplus'])->toBe('1800.00')
        ->and($b['ie']['income_total'])->toBe('7000.00')->and($b['ie']['expense_total'])->toBe('1250.00')->and($b['ie']['surplus'])->toBe('5750.00')
        ->and($a['plain']['surplus'])->toBe('1800.00')->and($b['plain']['surplus'])->toBe('5750.00')
        ->and($a['bs']['assets_total'])->toBe('51800.00')->and($a['bs']['balanced'])->toBeTrue()
        ->and($b['bs']['assets_total'])->toBe('55750.00')->and($b['bs']['balanced'])->toBeTrue()
        ->and($a['tb']['debit'])->toBe('55000.00')->and($a['tb']['balanced'])->toBeTrue()
        ->and($b['tb']['debit'])->toBe('57000.00')->and($b['tb']['balanced'])->toBeTrue();
});

it('keeps Group Summary, Ledger Vouchers, the Cash Book and the Bank Book apart', function () {
    [$a, $b] = ($this->both)(function () {
        $reports = app(AccountReportService::class);
        $cashId = $this->ledger('cash')->id;

        return [
            'cash' => $reports->cashBook('2026-04-01', '2026-10-02'),
            'bank' => $reports->bankBook('2026-04-01', '2026-10-02'),
            'ledger' => $reports->ledgerStatement($cashId, '2026-04-01', '2026-10-02'),
            'group' => $reports->tally()->groupSummary($this->ledger('stationery')->account_group_id, '2026-04-01', '2026-10-02'),
            'groupVouchers' => $reports->tally()->groupVouchers($this->ledger('stationery')->account_group_id, '2026-04-01', '2026-10-02'),
            'cashId' => $cashId,
        ];
    });

    expect($a['cashId'])->not->toBe($b['cashId'])
        ->and($a['cash']['closing'])->toBe('3800.00')->and($b['cash']['closing'])->toBe('6700.00')
        ->and($a['bank']['closing'])->toBe('48000.00')->and($b['bank']['closing'])->toBe('49050.00')
        ->and($a['ledger']['closing'])->toBe('3800.00')->and($b['ledger']['closing'])->toBe('6700.00')
        ->and(json_encode($a['group']))->toContain('1200.00')->not->toContain('"300.00"')
        ->and(json_encode($b['group']))->toContain('300.00')->not->toContain('1200.00')
        ->and(json_encode($a['groupVouchers']))->toContain('1200.00')->not->toContain('"300.00"');
});

it('lets one company not open a ledger of the other on its reports', function () {
    $bCash = $this->inCompany($this->companyB, fn () => $this->ledger('cash')->id);

    expect(fn () => app(AccountReportService::class)->ledgerStatement($bCash, '2026-04-01', '2026-10-02'))
        ->toThrow(DomainRefusal::class);
});

it('keeps the Day Book and its summary apart', function () {
    [$a, $b] = ($this->both)(function () {
        $book = app(DayBookService::class);

        return [
            'total' => (string) $book->vouchers(['from' => '2026-04-01', 'to' => '2026-10-02'])->sum('total_amount'),
            'count' => $book->vouchers(['from' => '2026-04-01', 'to' => '2026-10-02'])->count(),
        ];
    });

    expect($a['count'])->toBe(4)->and($b['count'])->toBe(4)
        ->and((float) $a['total'])->toBe(58200.0)
        ->and((float) $b['total'])->toBe(58250.0);
});

it('keeps outstanding payables apart', function () {
    foreach ([[$this->company, '6500'], [$this->companyB, '400']] as [$company, $amount]) {
        $this->inCompany($company, function () use ($amount) {
            $vendors = app(VendorService::class);
            $v = $vendors->createVendor(['name' => 'Sharma Stationers']);
            $vendors->recordBill($v->id, ['bill_no' => 'SS/1', 'bill_date' => '2026-09-25', 'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => $amount]]]);
        });
    }

    [$a, $b] = ($this->both)(fn () => app(AccountReportService::class)->tally()->outstandings('payables', '2026-10-02'));

    expect($a['totals']['bills'])->toBe('6500.00')->and($b['totals']['bills'])->toBe('400.00');
});

it('keeps bank reconciliation apart', function () {
    [$a, $b] = ($this->both)(function () {
        $reco = app(BankReconciliationService::class);
        $bank = $this->ledger('bank')->id;

        return ['brs' => $reco->brs($bank, '2026-10-02'), 'uncleared' => $reco->uncleared($bank, '2026-10-02')->count(), 'bank' => $bank];
    });

    expect($a['brs']['payments_total'])->toBe('2000.00')->and($b['brs']['payments_total'])->toBe('950.00')
        ->and($a['uncleared'])->toBe(2)->and($b['uncleared'])->toBe(2);

    // Clearing A's payment leaves B's list alone.
    $this->inCompany($this->company, function () use ($a) {
        $reco = app(BankReconciliationService::class);
        $line = $reco->uncleared($a['bank'], '2026-10-02')->firstWhere('credit_amount', '2000.00');
        $reco->clear($line->id, '2026-09-25');
    });

    [$a2, $b2] = ($this->both)(function () {
        $reco = app(BankReconciliationService::class);
        $bank = $this->ledger('bank')->id;

        return ['uncleared' => $reco->uncleared($bank, '2026-10-02')->count(), 'cleared' => $reco->recentlyCleared($bank, '2026-09-01', '2026-10-02')->count()];
    });

    expect($a2['uncleared'])->toBe(1)->and($a2['cleared'])->toBe(1)
        ->and($b2['uncleared'])->toBe(2)->and($b2['cleared'])->toBe(0);
});

it('keeps fixed assets and their depreciation apart', function () {
    $this->travelTo(Carbon::parse('2027-03-31 10:00:00'));

    foreach ([[$this->company, '10000'], [$this->companyB, '40000']] as [$company, $cost]) {
        $this->inCompany($company, function () use ($cost) {
            $year = app(FinancialYearService::class)->forDate('2026-10-02');
            app(FixedAssetService::class)->save([
                'asset_tag' => 'FUR-1', 'name' => 'Staff room table', 'ledger_id' => $this->ledger('furniture')->id,
                'purchased_on' => '2025-04-01', 'cost_amount' => $cost, 'method' => 'slm', 'rate_percent' => '10',
            ], $this->admin);
            app(FixedAssetService::class)->run($year, $this->admin);
        });
    }

    [$a, $b] = ($this->both)(function () {
        $assets = app(FixedAssetService::class);
        $year = app(FinancialYearService::class)->forDate('2026-10-02');

        return ['journal' => $assets->journalFor($year)?->total_amount, 'register' => json_encode($assets->register($year))];
    });

    expect($a['journal'])->toBe('1000.00')->and($b['journal'])->toBe('4000.00')
        ->and($a['register'])->toContain('10000')->not->toContain('40000')
        ->and($b['register'])->toContain('40000');
});

it('closes the year of one company only', function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));

    foreach ([[$this->company, '30000'], [$this->companyB, '12000']] as [$company, $donation]) {
        $this->inCompany($company, fn () => $this->posting->income($this->ledger('donation')->id, $donation, $this->ledger('cash')->id, '2025-06-10', 'Donation'));
    }

    [$a, $b] = ($this->both)(function () {
        $fy = app(FinancialYearService::class)->forDate('2025-06-01');

        return app(YearEndService::class)->checklist($fy);
    });

    expect($a['income'])->toBe('30000.00')->and($b['income'])->toBe('12000.00');

    $voucher = $this->inCompany($this->company, fn () => app(YearEndService::class)->close(app(FinancialYearService::class)->forDate('2025-06-01'), $this->admin->id));

    expect($voucher)->not->toBeNull()
        ->and($voucher->company_id)->toBe($this->company->id)
        ->and($this->inCompany($this->companyB, fn () => app(YearEndService::class)->closingVoucher(app(FinancialYearService::class)->forDate('2025-06-01'))))->toBeNull()
        ->and($this->inCompany($this->companyB, fn () => FinancialYear::query()->where('starts_on', '2025-04-01')->value('closed_at')))->toBeNull()
        // A's closing does not leak into B's income for that year.
        ->and($this->inCompany($this->companyB, fn () => app(AccountReportService::class)->tally()->incomeExpenditure('2025-04-01', '2026-03-31')['income_total']))->toBe('12000.00');
});

it('keeps budgets apart', function () {
    $this->inCompany($this->company, function () {
        $year = app(FinancialYearService::class)->forDate('2026-10-02');
        app(BudgetService::class)->save($year, [$this->ledger('stationery')->id => '10000']);
    });

    [$a, $b] = ($this->both)(function () {
        $year = app(FinancialYearService::class)->forDate('2026-10-02');
        $r = app(BudgetService::class)->report($year, '2026-10-02');

        return ['budget' => app(BudgetService::class)->amounts($year), 'stationery' => collect($r['rows'])->firstWhere('ledger_id', $this->ledger('stationery')->id)];
    });

    expect(array_values($a['budget']))->toBe(['10000.00'])->and($b['budget'])->toBe([])
        ->and($a['stationery']['budget'])->toBe('10000.00')->and($a['stationery']['actual'])->toBe('1200.00')
        ->and($b['stationery']['actual'] ?? '0.00')->toBe('300.00');
});

it('keeps analytics and the dashboard money apart', function () {
    [$a, $b] = ($this->both)(function () {
        $analytics = app(AccountsAnalyticsService::class);
        $f = $analytics->normalise(['fy' => '2026-04-01', 'from' => '2026-04', 'to' => '2026-10']);
        $money = app(DashboardMoneyService::class)->summary(DashboardMoneyService::PARTS, CarbonImmutable::parse('2026-09-30'));

        return ['kpis' => $analytics->kpis($f), 'money' => $money];
    });

    expect($a['kpis']['income']['now'])->toBe('5000.00')->and($b['kpis']['income']['now'])->toBe('7000.00')
        ->and($a['money']['income_month'])->toBe('5000.00')->and($b['money']['income_month'])->toBe('7000.00')
        ->and($a['money']['expense_month'])->toBe('3200.00')->and($b['money']['expense_month'])->toBe('1250.00');
});

it('keeps RTE receipts apart', function () {
    $session = (int) AcademicSession::query()->where('name', '2026-27')->value('id');

    foreach ([[$this->company, '30000'], [$this->companyB, '8000']] as [$company, $amount]) {
        $this->inCompany($company, fn () => $this->posting->post(['type' => Voucher::RECEIPT, 'voucher_date' => '2026-09-15', 'narration' => 'RTE'], [
            ['ledger_id' => $this->ledger('bank')->id, 'debit' => $amount],
            ['ledger_id' => $this->ledger('rte_fee_income')->id, 'credit' => $amount, 'academic_session_id' => $session],
        ]));
    }

    [$a, $b] = ($this->both)(fn () => ['by' => app(RteReceiptQuery::class)->receivedBySession(), 'list' => app(RteReceiptQuery::class)->receipts($session)]);

    expect($a['by'])->toBe([$session => '30000.00'])->and($b['by'])->toBe([$session => '8000.00'])
        ->and($a['list'])->toHaveCount(1)->and($b['list'])->toHaveCount(1);
});

it('keeps the cheque register apart', function () {
    $this->inCompany($this->company, fn () => app(ChequeService::class)->register(['direction' => 'received', 'instrument_no' => '445566', 'instrument_date' => '2026-10-01', 'amount' => '25000', 'party' => 'Mr Mehta']));
    $this->inCompany($this->companyB, fn () => app(ChequeService::class)->register(['direction' => 'received', 'instrument_no' => '778899', 'instrument_date' => '2026-10-01', 'amount' => '700', 'party' => 'Mr Rao']));

    [$a, $b] = ($this->both)(fn () => ['open' => app(ChequeService::class)->openTotals(), 'nos' => app(ChequeService::class)->registerQuery(null, null, '2026-09-01', '2026-10-31')->pluck('instrument_no')->all()]);

    expect($a['open']['received'])->toBe('25000.00')->and($a['open']['received_count'])->toBe(1)
        ->and($b['open']['received'])->toBe('700.00')
        ->and($a['nos'])->toBe(['445566'])->and($b['nos'])->toBe(['778899']);
});

it('keeps cash closing apart', function () {
    [$a, $b] = ($this->both)(fn () => app(CashClosingService::class)->expected($this->ledger('cash')->id, '2026-09-30'));

    expect($a)->toBe('3800.00')->and($b)->toBe('6700.00');

    $this->inCompany($this->company, fn () => app(CashClosingService::class)->close($this->ledger('cash')->id, '2026-09-30', '3800'));

    [$ac, $bc] = ($this->both)(fn () => app(CashClosingService::class)->closings('2026-09-01', '2026-09-30')->count());

    expect($ac)->toBe(1)->and($bc)->toBe(0)
        // B closes the same day with its own count: the day is per company.
        ->and($this->inCompany($this->companyB, fn () => app(CashClosingService::class)->close($this->ledger('cash')->id, '2026-09-30', '6700'))->company_id)->toBe($this->companyB->id);
});
