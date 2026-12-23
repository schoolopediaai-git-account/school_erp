<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\OpeningBills;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Services\Accounts\OpeningBalanceService;
use App\Services\Accounts\OpeningBillService;
use App\Services\Accounts\VendorService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Go-live opening bills (M10-41): a vendor's opening credit, bill by bill.
|
| The school goes live on 1 April 2026; the opening journal is dated
| 31 March 2026 and owes Sharma ₹60,000.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->vendors = app(VendorService::class);
    $this->service = app(OpeningBillService::class);
    $this->sharma = $this->vendors->createVendor(['name' => 'Sharma Stationers']);
    $this->anand = $this->vendors->createVendor(['name' => 'Anand Traders']);

    $this->journal = app(OpeningBalanceService::class)->post('2026-04-01', [
        $this->ledger('cash')->id => '100000',
        $this->sharma->id => '-60000',
        $this->ledger('capital_fund')->id => '-40000',
    ]);

    $this->twoBills = [
        ['bill_no' => 'SS/101', 'bill_date' => '2026-01-20', 'amount' => '25000'],
        ['bill_no' => 'SS/118', 'bill_date' => '2026-03-05', 'amount' => '35000.00'],
    ];
});

it('breaks a vendor’s opening credit into its bills, on the opening journal', function () {
    $made = $this->service->save($this->sharma->id, $this->twoBills);

    expect($made)->toHaveCount(2)
        ->and($made[0]->voucher_id)->toBe($this->journal->id)
        ->and($made[0]->kind)->toBe(OpenItem::BILL)
        ->and($made[0]->item_date->toDateString())->toBe('2026-01-20');

    // No second voucher: the vendor's ledger still owes exactly the opening.
    expect($this->balances->balance($this->sharma->id))->toBe('-60000.00');

    // Pay vendor sees them, tagged with their own (previous) year.
    $open = $this->vendors->outstanding($this->sharma->id);
    expect($open)->toHaveCount(2)
        ->and($open[0]['previous_year'])->toBeTrue()
        ->and($open[0]['year'])->toBe('2025-26')
        ->and($open[1]['remaining'])->toBe('35000.00');

    $row = collect($this->service->vendors())->firstWhere('vendor.id', $this->sharma->id);
    expect($row['opening'])->toBe('60000.00')->and($row['difference'])->toBe('0.00')->and($row['bills'])->toBe(2);
});

it('refuses bills that do not add up to the opening balance, and saves nothing', function () {
    $short = [['bill_no' => 'SS/101', 'bill_date' => '2026-01-20', 'amount' => '25000']];

    expect(fn () => $this->service->save($this->sharma->id, $short))
        ->toThrow(DomainRefusal::class, 'The bills add up to ₹25,000.00 but Sharma Stationers opened at ₹60,000.00 — ₹35,000.00 short. They must match exactly.');

    $over = [...$this->twoBills, ['bill_no' => 'SS/120', 'bill_date' => '2026-03-06', 'amount' => '0.50']];
    expect(fn () => $this->service->save($this->sharma->id, $over))->toThrow(DomainRefusal::class, '₹0.50 over');

    expect(OpenItem::query()->count())->toBe(0);
});

it('refuses a bill on or after go-live, a repeated number and a bad amount', function () {
    $try = function (array $change, int $row = 1) {
        $bills = $this->twoBills;
        $bills[$row] = array_merge($bills[$row], $change);

        try {
            $this->service->save($this->sharma->id, $bills);
        } catch (DomainRefusal $e) {
            return $e->field;
        }

        return null;
    };

    expect($try(['bill_date' => '2026-04-01']))->toBe('bills.1.bill_date')
        ->and($try(['bill_date' => '2026-02-30']))->toBe('bills.1.bill_date')
        ->and($try(['bill_no' => 'ss/101']))->toBe('bills.1.bill_no')
        ->and($try(['bill_no' => '  ']))->toBe('bills.1.bill_no')
        ->and($try(['amount' => '12,000']))->toBe('bills.1.amount')
        ->and($try(['amount' => '0']))->toBe('bills.1.amount');

    expect(fn () => $this->service->save($this->sharma->id, []))->toThrow(DomainRefusal::class, 'Enter at least one bill.');
});

it('refuses a vendor with no opening credit, and any vendor before the journal is posted', function () {
    expect(fn () => $this->service->save($this->anand->id, $this->twoBills))
        ->toThrow(DomainRefusal::class, 'Anand Traders has no opening credit balance');

    $this->posting->cancel($this->journal, 'Typed wrong');

    expect(fn () => $this->service->save($this->sharma->id, $this->twoBills))
        ->toThrow(DomainRefusal::class, 'Post the opening balances first.')
        ->and($this->service->vendors())->toBe([]);
});

it('replaces the list until something is paid against it, then refuses', function () {
    $this->service->save($this->sharma->id, $this->twoBills);
    $this->service->save($this->sharma->id, [['bill_no' => 'SS/90', 'bill_date' => '2025-12-01', 'amount' => '60000']]);

    expect(OpenItem::query()->where('status', OpenItem::CANCELLED)->count())->toBe(2)
        ->and($this->service->bills($this->sharma->id))->toHaveCount(1)
        ->and($this->vendors->outstanding($this->sharma->id))->toHaveCount(1);

    // Paid in part through Pay vendor - the opening bill settles like any other.
    $bill = OpenItem::query()->open()->firstOrFail();
    $this->vendors->payVendor($this->sharma->id, [
        'date' => '2026-05-10', 'through_ledger_id' => $this->ledger('cash')->id,
        'amount' => '10000', 'allocations' => [$bill->id => '10000'],
    ]);
    expect($this->vendors->remaining($bill))->toBe('50000.00')
        ->and($this->balances->balance($this->sharma->id))->toBe('-50000.00');

    expect(fn () => $this->service->save($this->sharma->id, $this->twoBills))
        ->toThrow(DomainRefusal::class, 'already paid or adjusted');
    expect(collect($this->service->vendors())->firstWhere('vendor.id', $this->sharma->id)['locked'])->toBeTrue();
});

it('refuses a bill number the vendor already has as a regular bill', function () {
    $this->vendors->recordBill($this->sharma->id, [
        'bill_no' => 'SS/118', 'bill_date' => '2026-05-01',
        'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => '100']],
    ]);

    expect(fn () => $this->service->save($this->sharma->id, $this->twoBills))
        ->toThrow(DomainRefusal::class, 'Bill SS/118 of Sharma Stationers is already booked.');
});

// ----------------------------------------------------------------- screen

it('is behind its own Opening bills tick on the route and in the component', function () {
    expect(Route::getRoutes()->getByName('accounts.opening-bills')->gatherMiddleware())->toContain('can:accounts.opening-bills');

    $this->actingAs($this->userWithRole('clerk'))->get('/accounts/opening-bills')->assertForbidden();
    $this->actingAs($this->userWithRole('auditor'))->get('/accounts/opening-bills')->assertForbidden();

    $this->actingAs($this->userWithRole('accountant'))->get('/accounts/opening-bills')
        ->assertOk()
        ->assertSee('Sharma Stationers')
        ->assertSee('Not entered')
        ->assertDontSee('Anand Traders');
});

it('shows the difference live and saves only a matching list', function () {
    Livewire::test(OpeningBills::class)
        ->call('open', $this->sharma->id)
        ->assertSee('₹60,000.00 short')
        ->set('rows.0.bill_no', 'SS/101')
        ->set('rows.0.bill_date', '2026-01-20')
        ->set('rows.0.amount', '25,000')
        ->assertSee('₹35,000.00 short')
        ->call('save')
        ->assertHasErrors('rows')
        ->call('addRow')
        ->set('rows.1.bill_no', 'SS/118')
        ->set('rows.1.bill_date', '2026-03-05')
        ->set('rows.1.amount', '35000')
        ->assertSee('Matches')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('vendorId', null)
        ->assertSee('Matched');

    expect(OpenItem::query()->open()->count())->toBe(2);

    // Opening again brings the saved bills back to change.
    Livewire::test(OpeningBills::class)
        ->call('open', $this->sharma->id)
        ->assertSet('rows.1.bill_no', 'SS/118')
        ->set('rows.1.bill_date', '2026-04-02')
        ->call('save')
        ->assertHasErrors('rows.1.bill_date');
});

it('tells the accountant to post opening balances first', function () {
    $this->posting->cancel($this->journal, 'Typed wrong');

    Livewire::test(OpeningBills::class)->assertSee('Post the Opening Balances first.');
});

it('searches the vendors by name, bill number and amount, and keeps an open panel', function () {
    $this->service->save($this->sharma->id, $this->twoBills);

    Livewire::test(OpeningBills::class)
        ->assertSee('Sharma Stationers')
        ->set('search', 'ss/118')
        ->assertSee('Sharma Stationers')
        ->set('search', '35,000')
        ->assertSee('Sharma Stationers')
        ->set('search', '60000')
        ->assertSee('Sharma Stationers')
        ->set('search', 'Anand')
        ->assertSee('No vendor, bill number or amount matches')
        // The panel of a vendor the search hides stays open.
        ->call('open', $this->sharma->id)
        ->assertSet('vendorId', $this->sharma->id)
        ->assertSee('Opening bills of Sharma Stationers');

    // Narrowing between vendors, on the rows the page lists.
    $row = fn (string $name, string $opening, array $nos, array $amounts) => [
        'vendor' => (new Ledger)->forceFill(['name' => $name]), 'opening' => $opening, 'entered' => $opening,
        'difference' => '0.00', 'bills' => count($nos), 'locked' => false, 'bill_nos' => $nos, 'bill_amounts' => $amounts,
    ];
    $rows = [$row('Sharma Stationers', '60000.00', ['SS/101', 'SS/118'], ['25000.00', '35000.00']), $row('Anand Traders', '12000.00', ['AT_7'], ['12000.00'])];

    expect(array_map(fn ($r) => $r['vendor']->name, $this->service->matching($rows, 'at_7')))->toBe(['Anand Traders'])
        ->and(array_map(fn ($r) => $r['vendor']->name, $this->service->matching($rows, '25000')))->toBe(['Sharma Stationers'])
        ->and(array_map(fn ($r) => $r['vendor']->name, $this->service->matching($rows, 'traders')))->toBe(['Anand Traders'])
        ->and($this->service->matching($rows, '  '))->toHaveCount(2)
        ->and($this->service->matching($rows, '%'))->toBe([]);
});
