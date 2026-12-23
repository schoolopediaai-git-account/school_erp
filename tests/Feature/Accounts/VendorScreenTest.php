<?php

use App\Livewire\Accounts\Vendors;
use App\Models\AcademicSession;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\VendorService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| The vendors screen (M10-20): list, add, bill, pay, remove - and 403s.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->vendors = app(VendorService::class);
});

it('opens for an accountant and refuses a clerk and an auditor', function () {
    $this->actingAs($this->userWithRole('accountant'))->get(route('accounts.vendors'))->assertOk()->assertSee('Vendors');

    $this->actingAs($this->userWithRole('clerk'))->get(route('accounts.vendors'))->assertForbidden();
    $this->actingAs($this->userWithRole('auditor'))->get(route('accounts.vendors'))->assertForbidden();

    $this->actingAs($this->userWithRole('clerk'));
    Livewire::test(Vendors::class)->assertForbidden();
});

it('shows an empty state, then adds a vendor from the drawer', function () {
    Livewire::test(Vendors::class)
        ->assertSee('No vendors yet')
        ->call('startAdding')
        ->set('vendorForm.name', 'Sharma Stationers')
        ->set('vendorForm.phone', '98765')
        ->call('saveVendor')
        ->assertHasErrors(['vendorForm.phone'])
        ->set('vendorForm.phone', '9876543210')
        ->set('vendorForm.tds_rate', '2')
        ->call('saveVendor')
        ->assertHasNoErrors()
        ->assertSet('drawer', 'detail')
        ->assertSee('Sharma Stationers')
        ->assertSee('TDS 2%');
});

it('books a bill with two lines and pays an earlier year’s bill tagged as previous year', function () {
    $v = $this->vendors->createVendor(['name' => 'Sharma Stationers']);
    $old = $this->vendors->recordBill($v->id, ['bill_no' => 'OLD-9', 'bill_date' => '2026-02-15', 'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => '40000']]]);

    Livewire::test(Vendors::class)
        ->call('startBill', $v->id)
        ->set('billForm.bill_no', 'SS/300')
        ->set('billForm.bill_date', '2026-09-30')
        ->set('billForm.lines.0.ledger_id', (string) $this->ledger('stationery')->id)
        ->set('billForm.lines.0.amount', '1200')
        ->call('addBillLine')
        ->set('billForm.lines.1.ledger_id', (string) $this->ledger('computers')->id)
        ->set('billForm.lines.1.amount', '800.50')
        ->call('saveBill')
        ->assertHasNoErrors()
        ->assertSet('drawer', 'detail')
        ->assertSee('Previous year · 2025-26')
        ->assertSee('2,000.50');

    expect(OpenItem::query()->where('reference', 'SS/300')->value('amount'))->toBe('2000.50');

    Livewire::test(Vendors::class)
        ->call('startPay', $v->id)
        ->assertSee('OLD-9')
        ->assertSee('Previous year · 2025-26')
        ->call('toggleBill', $old->id)
        ->assertSet('payForm.amount', '40000.00')
        ->set("picks.{$old->id}", '25000')
        ->assertSet('payForm.amount', '25000.00')
        ->call('savePayment')
        ->assertHasNoErrors()
        ->assertSet('drawer', 'detail');

    expect($this->vendors->remaining($old->fresh()))->toBe('15000.00')
        ->and(Voucher::query()->where('type', 'PV')->first()->voucher_date->toDateString())->toBe('2026-10-02');
});

it('shows a refusal on the field and keeps the drawer open', function () {
    $v = $this->vendors->createVendor(['name' => 'Sharma Stationers']);
    $bill = $this->vendors->recordBill($v->id, ['bill_no' => 'A', 'bill_date' => '2026-09-01', 'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => '100']]]);

    Livewire::test(Vendors::class)
        ->call('startPay', $v->id)
        ->call('toggleBill', $bill->id)
        ->set("picks.{$bill->id}", '100')
        ->set('payForm.amount', '50')
        ->call('savePayment')
        ->assertHasErrors(['picks'])
        ->assertSet('drawer', 'pay');

    expect(Voucher::query()->where('type', 'PV')->count())->toBe(0);
});

it('refuses to remove a vendor with an open bill, and removes one without', function () {
    $v = $this->vendors->createVendor(['name' => 'Sharma Stationers']);
    $this->vendors->recordBill($v->id, ['bill_no' => 'A', 'bill_date' => '2026-09-01', 'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => '100']]]);
    $clean = $this->vendors->createVendor(['name' => 'Gupta Traders']);

    Livewire::test(Vendors::class)
        ->call('open', $v->id)
        ->call('confirmRemove')
        ->call('removeVendor')
        ->assertDispatched('toast', variant: 'error')
        ->call('open', $clean->id)
        ->call('confirmRemove')
        ->call('removeVendor')
        ->assertSet('drawer', null);

    expect($this->vendors->vendors()->pluck('name')->all())->toBe(['Sharma Stationers']);
});

it('cancels an unpaid bill from the open bills tab', function () {
    $v = $this->vendors->createVendor(['name' => 'Sharma Stationers']);
    $bill = $this->vendors->recordBill($v->id, ['bill_no' => 'A', 'bill_date' => '2026-09-01', 'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => '100']]]);

    Livewire::test(Vendors::class)
        ->call('open', $v->id)
        ->call('askCancelBill', $bill->id)
        ->assertSee('This will cancel bill A for ₹100.00')
        ->call('cancelBill')
        ->assertHasErrors(['cancelReason'])
        ->set('cancelReason', 'Entered twice')
        ->call('cancelBill')
        ->assertHasNoErrors();

    expect($bill->fresh()->status)->toBe(OpenItem::CANCELLED);
});

it('renders the statement and ageing tabs, and lists many vendors paginated', function () {
    $v = $this->vendors->createVendor(['name' => 'Sharma Stationers']);
    $this->vendors->recordBill($v->id, ['bill_no' => 'A', 'bill_date' => '2026-05-01', 'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => '100']]]);

    Livewire::test(Vendors::class)
        ->call('open', $v->id)
        ->call('showTab', 'statement')
        ->assertSee('Closing Balance')
        ->assertSee('100.00 Cr')
        ->assertDontSee('₹100.00 Cr')
        ->call('showTab', 'ageing')
        ->assertSee('Over 90 days');

    foreach (range(1, 30) as $n) {
        $this->vendors->createVendor(['name' => sprintf('Vendor %02d', $n)]);
    }

    Livewire::test(Vendors::class)
        ->assertSee('Vendor 01')
        ->assertDontSee('Vendor 30')
        ->set('search', 'Vendor 30')
        ->assertSee('Vendor 30');
});

it('searches vendors by phone, GSTIN, bill number, voucher number, ledger and amount', function () {
    $this->vendors->createVendor(['name' => 'Sharma Stationers', 'phone' => '9876543210', 'gstin' => '27ABCDE1234F1Z5']);
    $anand = $this->vendors->createVendor(['name' => 'Anand Traders']);
    $bill = $this->vendors->recordBill($anand->id, ['bill_no' => 'AT/77', 'bill_date' => '2026-09-20', 'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => '2345.50']]]);

    Livewire::test(Vendors::class)
        ->assertSee('Sharma Stationers')->assertSee('Anand Traders')
        ->set('search', '98765')
        ->assertSee('Sharma Stationers')->assertDontSee('Anand Traders')
        ->set('search', '27abcde')
        ->assertSee('Sharma Stationers')->assertDontSee('Anand Traders')
        ->set('search', 'at/77')
        ->assertSee('Anand Traders')->assertDontSee('Sharma Stationers')
        ->set('search', '2,345.50')
        ->assertSee('Anand Traders')->assertDontSee('Sharma Stationers')
        ->set('search', $bill->voucher->number)
        ->assertSee('Anand Traders')->assertDontSee('Sharma Stationers')
        ->set('search', 'Printing and stationery')
        ->assertSee('Anand Traders')->assertDontSee('Sharma Stationers')
        ->set('search', '_')
        ->assertSee('No vendor, bill, voucher or amount matches')
        ->assertDontSee('Anand Traders');
});

// ------------------------------------------- the top-bar session (2026-12-06)

it('refuses a bill and a payment dated outside the session, and books a prior-period bill on the session’s day', function () {
    $v = $this->vendors->createVendor(['name' => 'Sharma Stationers']);

    $screen = Livewire::test(Vendors::class)
        ->call('startBill', $v->id)
        ->assertSet('billForm.bill_date', '2026-10-02')
        ->set('billForm.bill_no', 'SS/400')
        ->set('billForm.bill_date', '2026-03-10')
        ->set('billForm.lines.0.ledger_id', (string) $this->ledger('stationery')->id)
        ->set('billForm.lines.0.amount', '1200')
        ->call('saveBill')
        ->assertHasErrors(['billForm.bill_date'])
        ->assertSet('drawer', 'bill');

    expect($screen->errors()->first('billForm.bill_date'))->toBe('This date is outside session 2026-27. Change the session in the top bar.')
        ->and(OpenItem::query()->count())->toBe(0);

    // The same old bill as a prior period expense posts on the session's day.
    $screen->set('billForm.prior_period', true)
        ->set('billForm.lines.0.ledger_id', (string) $this->ledger('prior_period_expense')->id)
        ->call('saveBill')
        ->assertHasNoErrors();

    $bill = OpenItem::query()->where('reference', 'SS/400')->sole();
    expect($bill->item_date->toDateString())->toBe('2026-03-10')
        ->and($bill->voucher->voucher_date->toDateString())->toBe('2026-10-02');

    Livewire::test(Vendors::class)
        ->call('startPay', $v->id)
        ->assertSet('payForm.date', '2026-10-02')
        ->set('payForm.date', '2027-04-05')
        ->call('toggleBill', $bill->id)
        ->call('savePayment')
        ->assertHasErrors(['payForm.date'])
        ->assertSet('drawer', 'pay');

    expect(Voucher::query()->where('type', 'PV')->count())->toBe(0);
});

it('reads the statement over the top-bar session', function () {
    $v = $this->vendors->createVendor(['name' => 'Sharma Stationers']);
    $user = auth()->user();
    $old = AcademicSession::create([
        'school_id' => $user->school_id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $user->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(Vendors::class)
        ->call('open', $v->id)
        ->set('tab', 'statement')
        ->assertSee('From 01/04/2025 to 31/03/2026');
});
