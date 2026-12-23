<?php

use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\AccountPeriod;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\AnalysisView;
use App\Models\Accounts\BankClearance;
use App\Models\Accounts\BankStatementLine;
use App\Models\Accounts\Budget;
use App\Models\Accounts\CashClosing;
use App\Models\Accounts\Cheque;
use App\Models\Accounts\Donation;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\FixedAsset;
use App\Models\Accounts\FixedAssetDepreciation;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\OpenItemSettlement;
use App\Models\Accounts\PaymentModeLedger;
use App\Models\Accounts\RecurringExpense;
use App\Models\Accounts\VendorProfile;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherEditLog;
use App\Models\Accounts\VoucherLine;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\School;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\VendorService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| Scoping registry for the accounts module (M10-37, ADR-012, R-7). MySQL has
| no row-level security, so every accounts model must carry BelongsToSchool
| and must not show another school's rows. A new accounts model goes in
| ACCOUNTS_MODELS below, or this file fails.
|
| Multi-company (contract §2, §6): every accounts model is also company
| scoped (BelongsToCompany) and must not show another company's rows - except
| AccountCompany itself, which is school scoped only.
*/

uses(SetsUpAccounts::class);

const ACCOUNTS_MODELS = [
    AccountCompany::class,
    FinancialYear::class,
    AccountPeriod::class,
    AccountSetting::class,
    AccountGroup::class,
    Ledger::class,
    PaymentModeLedger::class,
    Voucher::class,
    VoucherLine::class,
    VoucherEditLog::class,
    VendorProfile::class,
    OpenItem::class,
    OpenItemSettlement::class,
    Budget::class,
    FixedAsset::class,
    FixedAssetDepreciation::class,
    Donation::class,
    RecurringExpense::class,
    CashClosing::class,
    Cheque::class,
    BankStatementLine::class,
    BankClearance::class,
    AnalysisView::class,
];

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
});

it('registers every accounts model, and each is school scoped', function () {
    $onDisk = collect(glob(app_path('Models/Accounts/*.php')))
        ->map(fn ($f) => 'App\\Models\\Accounts\\'.basename($f, '.php'))
        ->sort()->values()->all();

    expect($onDisk)->toBe(collect(ACCOUNTS_MODELS)->sort()->values()->all());

    foreach (ACCOUNTS_MODELS as $model) {
        expect(class_uses_recursive($model))->toHaveKey(BelongsToSchool::class);

        if ($model === AccountCompany::class) {
            expect(class_uses_recursive($model))->not->toHaveKey(BelongsToCompany::class);
        } else {
            expect(array_key_exists(BelongsToCompany::class, class_uses_recursive($model)))->toBeTrue("{$model} is not company scoped");
        }
    }
});

/** One row (at least) in every accounts table, in the current company. */
function seedEveryAccountsTable(object $test): void
{
    (function () {
        $voucher = $this->posting->expense($this->ledger('water')->id, 10, $this->ledger('bank')->id, '2026-09-01');
        app(FinancialYearService::class)->lockMonth('2026-08-01');
        AccountSetting::current();
        $this->chart->mapPaymentMode('UPI', $this->ledger('bank')->id);

        // A vendor with a bill and a part payment gives every vendor table a row.
        $vendors = app(VendorService::class);
        $vendor = $vendors->createVendor(['name' => 'Scope Vendor']);
        $bill = $vendors->recordBill($vendor->id, [
            'bill_no' => 'S1', 'bill_date' => '2026-09-01',
            'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => '10']],
        ]);
        $vendors->payVendor($vendor->id, [
            'date' => '2026-09-02', 'through_ledger_id' => $this->ledger('cash')->id,
            'amount' => '5', 'allocations' => [$bill->id => '5'],
        ]);

        // One plain row in each of the other accounts tables. forceCreate keeps
        // this about scoping: BelongsToSchool still fills school_id on creating.
        $year = app(FinancialYearService::class)->forDate('2026-09-01');
        Budget::forceCreate(['financial_year_id' => $year->id, 'ledger_id' => $this->ledger('water')->id, 'amount' => '100.00']);
        $asset = FixedAsset::forceCreate([
            'asset_tag' => 'FA-1', 'name' => 'Desk', 'ledger_id' => $this->ledger('furniture')->id,
            'purchased_on' => '2026-04-10', 'cost_amount' => '1000.00', 'method' => 'wdv', 'rate_percent' => '10.00',
        ]);
        FixedAssetDepreciation::forceCreate([
            'fixed_asset_id' => $asset->id, 'financial_year_id' => $year->id, 'voucher_id' => $voucher->id,
            'opening_value' => '1000.00', 'amount' => '50.00', 'days' => 180,
        ]);
        Donation::forceCreate(['voucher_id' => $voucher->id, 'receipt_no' => 'DON/2026-27/0001', 'donor_name' => 'PTA']);
        RecurringExpense::forceCreate([
            'ledger_id' => $this->ledger('rent_paid')->id, 'through_ledger_id' => $this->ledger('bank')->id,
            'amount' => '500.00', 'day_of_month' => 5, 'narration' => 'Rent',
        ]);
        CashClosing::forceCreate([
            'ledger_id' => $this->ledger('cash')->id, 'closing_date' => '2026-09-30',
            'expected_amount' => '0.00', 'counted_amount' => '0.00', 'difference_amount' => '0.00',
        ]);
        Cheque::forceCreate(['direction' => 'received', 'instrument_date' => '2026-09-01', 'amount' => '10.00']);
        BankStatementLine::forceCreate(['ledger_id' => $this->ledger('bank')->id, 'txn_date' => '2026-09-01', 'batch' => 'B1', 'debit_amount' => '10.00', 'credit_amount' => '0.00']);
        BankClearance::forceCreate(['voucher_line_id' => $voucher->lines->first()->id, 'cleared_on' => '2026-09-02']);
        AnalysisView::forceCreate(['user_id' => $this->admin->id, 'name' => 'Monthly', 'filters' => ['fy' => $year->id]]);
        VoucherEditLog::forceCreate([
            'voucher_id' => $voucher->id, 'original_voucher_id' => $voucher->id, 'number' => $voucher->number,
            'old_values' => ['narration' => 'Before'], 'new_values' => ['narration' => 'After'], 'created_at' => now(),
        ]);

        foreach (ACCOUNTS_MODELS as $model) {
            expect($model::query()->count())->toBeGreaterThan(0, "{$model} has no rows to test with");
        }
    })->call($test);
}

it('shows one school none of another school’s books', function () {
    seedEveryAccountsTable($this);

    // Another school becomes the current one.
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $context = app(SchoolContext::class);
    (fn () => $this->school = $other)->call($context);

    foreach (ACCOUNTS_MODELS as $model) {
        if ($model === AccountCompany::class) {
            // The other school gets a default company of its own; the first school's stays out of sight.
            expect(AccountCompany::query()->whereKey($this->company->id)->exists())->toBeFalse('AccountCompany leaks across schools');

            continue;
        }

        expect($model::query()->count())->toBe(0, "{$model} leaks across schools");
    }
});

it('shows one company none of another company’s books', function () {
    seedEveryAccountsTable($this);

    $other = $this->makeCompany(['name' => 'Second School Trust']);

    $this->inCompany($other, function () use ($other) {
        foreach (ACCOUNTS_MODELS as $model) {
            if ($model === AccountCompany::class) {
                // School scoped only: both companies are listed.
                expect(AccountCompany::query()->count())->toBe(2);

                continue;
            }

            // Whatever the other company has of its own (its chart, its
            // settings), not one row of the first company's.
            expect($model::query()->where('company_id', '!=', $other->id)->count())->toBe(0, "{$model} leaks across companies");

            // scope-exempt: counting the first company's rows to prove they exist.
            expect($model::query()->withoutGlobalScope('company')->where('company_id', $this->company->id)->count())->toBeGreaterThan(0, "{$model} has no rows in the first company");
        }

        // The scope itself: the first company's voucher is not found by id.
        $first = Voucher::query()->withoutGlobalScope('company')->where('company_id', $this->company->id)->value('id');
        expect(Voucher::query()->find($first))->toBeNull();
    });
});
