<?php

use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\OpenItemSettlement;
use App\Models\Accounts\VendorProfile;
use App\Models\Accounts\Voucher;
use App\Models\School;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\VendorService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| Vendors, bills and payments (M10-19, M10-40, M10-42, M10-48).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->vendors = app(VendorService::class);
    $this->sharma = $this->vendors->createVendor(['name' => 'Sharma Stationers', 'phone' => '9876543210', 'gstin' => '08abcde1234f1z5', 'tds_rate' => '2']);
});

function vendorBill(object $t, string $date, string $amount, string $no = 'B-1', string $key = 'stationery'): OpenItem
{
    return $t->vendors->recordBill($t->sharma->id, [
        'bill_no' => $no, 'bill_date' => $date,
        'lines' => [['ledger_id' => app(ChartOfAccountsService::class)->ledgerId($key), 'amount' => $amount]],
    ]);
}

it('makes a vendor as a party ledger under Vendors with a profile', function () {
    expect($this->sharma->kind)->toBe(Ledger::PARTY)
        ->and($this->sharma->account_group_id)->toBe($this->chart->group('vendors')->id);

    $profile = VendorProfile::query()->where('ledger_id', $this->sharma->id)->first();
    expect($profile->gstin)->toBe('08ABCDE1234F1Z5')->and($profile->tds_rate)->toBe('2.00');

    expect(fn () => $this->vendors->createVendor(['name' => 'Electricity']))->toThrow(DomainRefusal::class);
});

it('carries a February bill across the year end, paid in two parts (M10-48)', function () {
    $item = vendorBill($this, '2026-02-15', '40000', 'SS/221');

    $voucher = $item->voucher;
    expect($voucher->type)->toBe(Voucher::PURCHASE)
        ->and($voucher->financialYear->name)->toBe('2025-26')
        ->and($this->balances->balance($this->ledger('stationery')->id))->toBe('40000.00')
        ->and($this->balances->balance($this->sharma->id))->toBe('-40000.00');

    $bank = $this->ledger('bank')->id;
    $this->vendors->payVendor($this->sharma->id, ['date' => '2026-03-20', 'through_ledger_id' => $bank, 'amount' => '15000', 'allocations' => [$item->id => '15000']]);

    // 1 April 2026: a new year, the bill still open, aged from 15 February.
    $out = $this->vendors->outstanding($this->sharma->id, '2026-04-01');
    expect($out)->toHaveCount(1)
        ->and($out[0]['remaining'])->toBe('25000.00')
        ->and($out[0]['age_days'])->toBe(45)
        ->and($out[0]['year'])->toBe('2025-26')
        ->and($out[0]['previous_year'])->toBeTrue();

    $ageing = $this->vendors->ageing($this->sharma->id, '2026-04-01');
    expect($ageing['buckets']['31-60'])->toBe('25000.00')->and($ageing['total'])->toBe('25000.00');

    $expensesBefore = $this->balances->movements(null, '2026-04-01', '2027-03-31');

    $payment = $this->vendors->payVendor($this->sharma->id, ['date' => '2026-05-10', 'through_ledger_id' => $bank, 'amount' => '25000', 'allocations' => [$item->id => '25000']]);
    expect($payment->financialYear->name)->toBe('2026-27');

    // The payment moved only the vendor and the bank in 2026-27.
    $stationery = $this->balances->movement($this->ledger('stationery')->id, '2026-04-01', '2027-03-31');
    expect($stationery['net'])->toBe('0.00');
    expect($this->balances->movement($this->sharma->id, '2026-04-01', '2027-03-31')['debit'])->toBe('25000.00');

    $after = $this->balances->movements(null, '2026-04-01', '2027-03-31');
    $natureOf = Ledger::query()->with('group')->get()->mapWithKeys(fn ($l) => [$l->id => $l->group->nature]);
    foreach ($after as $id => $m) {
        if ($natureOf[$id] === 'expense') {
            expect($m['net'])->toBe($expensesBefore[$id]['net'] ?? '0.00');
        }
    }

    expect($this->balances->balance($this->sharma->id))->toBe('0.00')
        ->and($item->fresh()->status)->toBe(OpenItem::SETTLED)
        ->and($this->vendors->outstanding($this->sharma->id))->toBe([]);

    // As of 1 April it still reads 25,000 open: ageing is as of a date.
    expect($this->vendors->ageing($this->sharma->id, '2026-04-01')['total'])->toBe('25000.00')
        ->and($this->vendors->ageing($this->sharma->id, '2026-10-02')['total'])->toBe('0.00');
});

it('refuses a bill in a closed year, pointing at prior period expense (M10-42)', function () {
    $year = app(FinancialYearService::class)->forDate('2026-02-15');
    app(FinancialYearService::class)->close($year);

    expect(fn () => vendorBill($this, '2026-02-15', '500'))
        ->toThrow(DomainRefusal::class, 'Prior period expense');

    // Booked today against Prior period expense, the bill keeps its own date.
    $item = $this->vendors->recordBill($this->sharma->id, [
        'bill_no' => 'LATE-1', 'bill_date' => '2026-02-15', 'voucher_date' => '2026-10-02',
        'lines' => [['ledger_id' => $this->ledger('prior_period_expense')->id, 'amount' => '500']],
    ]);

    expect($item->item_date->toDateString())->toBe('2026-02-15')
        ->and($item->voucher->voucher_date->toDateString())->toBe('2026-10-02')
        ->and($this->vendors->outstanding($this->sharma->id)[0]['age_days'])->toBe(229);
});

it('refuses a bill in a locked month', function () {
    app(FinancialYearService::class)->lockMonth('2026-08-01');

    expect(fn () => vendorBill($this, '2026-08-10', '500'))->toThrow(DomainRefusal::class, 'locked');
});

it('refuses a bill against cash, a vendor, a duplicate number, or a future date', function () {
    expect(fn () => vendorBill($this, '2026-09-01', '100', 'X', 'cash'))->toThrow(DomainRefusal::class);
    vendorBill($this, '2026-09-01', '100', 'X');
    expect(fn () => vendorBill($this, '2026-09-02', '100', 'X'))->toThrow(DomainRefusal::class, 'already booked');
    expect(fn () => vendorBill($this, '2026-12-01', '100', 'Y'))->toThrow(DomainRefusal::class, 'future');
});

it('deducts TDS: Dr vendor gross, Cr bank net, Cr TDS payable', function () {
    $item = vendorBill($this, '2026-09-01', '10000');

    $v = $this->vendors->payVendor($this->sharma->id, [
        'date' => '2026-09-20', 'through_ledger_id' => $this->ledger('bank')->id,
        'amount' => '10000', 'tds_amount' => '200', 'allocations' => [$item->id => '10000'],
    ]);

    expect($v->total_amount)->toBe('10000.00')
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('-9800.00')
        ->and($this->balances->balance($this->ledger('tds_payable')->id))->toBe('-200.00')
        ->and($this->balances->balance($this->sharma->id))->toBe('0.00')
        ->and($item->fresh()->status)->toBe(OpenItem::SETTLED);

    expect(fn () => $this->vendors->payVendor($this->sharma->id, [
        'date' => '2026-09-20', 'through_ledger_id' => $this->ledger('bank')->id, 'amount' => '100', 'tds_amount' => '100',
    ]))->toThrow(DomainRefusal::class);
});

it('turns what is not allocated into an advance, and sets it against a later bill', function () {
    $this->vendors->payVendor($this->sharma->id, ['date' => '2026-09-01', 'through_ledger_id' => $this->ledger('cash')->id, 'amount' => '3000']);

    $summary = $this->vendors->summaries([$this->sharma->id])[$this->sharma->id];
    expect($summary['advances'])->toBe('3000.00')->and($summary['net'])->toBe('-3000.00');

    $bill = vendorBill($this, '2026-09-10', '5000');
    expect($this->vendors->applyAdvances($this->sharma->id))->toBe('3000.00');

    expect($this->vendors->remaining($bill->fresh()))->toBe('2000.00')
        ->and(OpenItem::query()->where('kind', 'advance')->value('status'))->toBe(OpenItem::SETTLED)
        ->and($this->balances->balance($this->sharma->id))->toBe('-2000.00');
});

it('refuses to over-pay a bill or allocate more than is paid', function () {
    $item = vendorBill($this, '2026-09-01', '1000');
    $bank = $this->ledger('bank')->id;

    expect(fn () => $this->vendors->payVendor($this->sharma->id, ['date' => '2026-09-02', 'through_ledger_id' => $bank, 'amount' => '1500', 'allocations' => [$item->id => '1500']]))
        ->toThrow(DomainRefusal::class, 'left to pay');
    expect(fn () => $this->vendors->payVendor($this->sharma->id, ['date' => '2026-09-02', 'through_ledger_id' => $bank, 'amount' => '500', 'allocations' => [$item->id => '600']]))
        ->toThrow(DomainRefusal::class);
    expect(fn () => $this->vendors->payVendor($this->sharma->id, ['date' => '2026-09-02', 'through_ledger_id' => $this->ledger('electricity')->id, 'amount' => '500']))
        ->toThrow(DomainRefusal::class);

    expect(Voucher::query()->where('type', 'PV')->count())->toBe(0);
});

it('cancels a bill only while nothing is paid on it', function () {
    $item = vendorBill($this, '2026-09-01', '1000');
    $this->vendors->payVendor($this->sharma->id, ['date' => '2026-09-02', 'through_ledger_id' => $this->ledger('bank')->id, 'amount' => '400', 'allocations' => [$item->id => '400']]);

    expect(fn () => $this->vendors->cancelBill($item, 'Wrong vendor'))->toThrow(DomainRefusal::class, 'payments');

    $other = vendorBill($this, '2026-09-03', '700', 'B-2');
    $reversal = $this->vendors->cancelBill($other, 'Duplicate');

    expect($reversal->reversal_of_id)->toBe($other->voucher_id)
        ->and($other->fresh()->status)->toBe(OpenItem::CANCELLED)
        ->and($this->balances->balance($this->sharma->id))->toBe('-600.00');
});

it('cancels a payment and reopens the bill with a negative settlement', function () {
    $item = vendorBill($this, '2026-09-01', '1000');
    $pv = $this->vendors->payVendor($this->sharma->id, ['date' => '2026-09-02', 'through_ledger_id' => $this->ledger('bank')->id, 'amount' => '1200', 'allocations' => [$item->id => '1000']]);
    expect($item->fresh()->status)->toBe(OpenItem::SETTLED);

    $this->vendors->cancelPayment($pv, 'Cheque bounced');

    expect($item->fresh()->status)->toBe(OpenItem::OPEN)
        ->and($this->vendors->remaining($item->fresh()))->toBe('1000.00')
        ->and(OpenItem::query()->where('kind', 'advance')->value('status'))->toBe(OpenItem::CANCELLED)
        ->and(OpenItemSettlement::query()->count())->toBe(2)
        ->and($this->balances->balance($this->sharma->id))->toBe('-1000.00');

    expect(fn () => OpenItemSettlement::query()->first()->update(['amount' => 1]))->toThrow(LedgerIsAppendOnly::class);
});

it('settles the rest of a bill as a discount received', function () {
    $item = vendorBill($this, '2026-09-01', '1000');
    $this->vendors->payVendor($this->sharma->id, ['date' => '2026-09-02', 'through_ledger_id' => $this->ledger('bank')->id, 'amount' => '950', 'allocations' => [$item->id => '950']]);

    $jv = $this->vendors->settleWithDiscount($item, '2026-09-03', 'Rounded off');

    expect($jv->type)->toBe(Voucher::JOURNAL)
        ->and($this->balances->balance($this->ledger('discount_received')->id))->toBe('-50.00')
        ->and($this->balances->balance($this->sharma->id))->toBe('0.00')
        ->and($item->fresh()->status)->toBe(OpenItem::SETTLED);
});

it('removes a vendor only with nothing open', function () {
    vendorBill($this, '2026-09-01', '1000');
    expect(fn () => $this->vendors->removeVendor($this->sharma))->toThrow(DomainRefusal::class, 'open bills');

    $clean = $this->vendors->createVendor(['name' => 'Gupta Traders']);
    $this->vendors->removeVendor($clean);

    expect(Ledger::query()->find($clean->id))->toBeNull()
        ->and(Ledger::withTrashed()->find($clean->id))->not->toBeNull()
        ->and(VendorProfile::query()->where('ledger_id', $clean->id)->exists())->toBeFalse();

    // The name is free again.
    expect($this->vendors->createVendor(['name' => 'Gupta Traders'])->id)->not->toBe($clean->id);
});

it('keeps one school’s vendors, bills and settlements from another', function () {
    $item = vendorBill($this, '2026-09-01', '1000');
    $this->vendors->payVendor($this->sharma->id, ['date' => '2026-09-02', 'through_ledger_id' => $this->ledger('bank')->id, 'amount' => '400', 'allocations' => [$item->id => '400']]);

    foreach ([VendorProfile::class, OpenItem::class, OpenItemSettlement::class] as $model) {
        expect($model::query()->count())->toBeGreaterThan(0);
    }

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $context = app(SchoolContext::class);
    (fn () => $this->school = $other)->call($context);

    foreach ([VendorProfile::class, OpenItem::class, OpenItemSettlement::class] as $model) {
        expect($model::query()->count())->toBe(0, "{$model} leaks across schools");
    }
});

it('uses financial years, not sessions, for the previous-year tag', function () {
    expect(VendorService::yearName('2026-03-31'))->toBe('2025-26')
        ->and(VendorService::yearName('2026-04-01'))->toBe('2026-27');
});
