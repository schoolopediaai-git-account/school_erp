<?php

use App\Livewire\Accounts\SupplierBill;
use App\Models\AcademicSession;
use App\Models\Accounts\OpenItem;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\OpeningBalanceService;
use App\Services\Accounts\VendorService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Add vendor bill: a vendor's pending bill in three steps (owner, 2026-10-11).
| The page decides how an old bill is booked, so nobody has to.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->vendors = app(VendorService::class);
    $this->sharma = $this->vendors->createVendor(['name' => 'Sharma Stationers']);
});

function billSteps(array $bill)
{
    return Livewire::test(SupplierBill::class)
        ->set('vendorId', (string) $bill['vendor'])
        ->call('next')
        ->assertSet('step', 2)
        ->set('billNo', $bill['no'])
        ->set('billDate', $bill['date'])
        ->set('amount', $bill['amount'])
        ->set('ledgerId', (string) $bill['ledger']);
}

it('books a bill on its own date in three steps', function () {
    billSteps(['vendor' => $this->sharma->id, 'no' => 'SS/12', 'date' => '2026-09-15', 'amount' => '1500', 'ledger' => $this->ledger('stationery')->id])
        ->call('next')
        ->assertSet('step', 3)
        ->assertSee('It will be posted on the bill date, 15/09/2026.')
        ->call('save')
        ->assertSee('Pending amount for Sharma Stationers: ₹1,500.00 (Bill No. SS/12).');

    $item = OpenItem::query()->where('reference', 'SS/12')->firstOrFail();
    expect($item->item_date->toDateString())->toBe('2026-09-15')
        ->and($item->voucher->voucher_date->toDateString())->toBe('2026-09-15')
        ->and($this->vendors->balance($this->sharma->id))->not->toBeNull();
});

it('checks each step in plain words before moving on', function () {
    Livewire::test(SupplierBill::class)
        ->call('next')
        ->assertHasErrors(['vendorId'])
        ->assertSee('Select a vendor.')
        ->set('vendorId', (string) $this->sharma->id)
        ->call('next')
        ->call('next')
        ->assertSet('step', 2)
        ->assertHasErrors(['billNo', 'amount', 'ledgerId']);
});

it('adds a new vendor with the bill, and refuses a name already in the list', function () {
    Livewire::test(SupplierBill::class)
        ->set('who', 'new')
        ->set('newName', 'Sharma Stationers')
        ->call('next')
        ->assertHasErrors(['newName'])
        ->assertSee('This vendor already exists.')
        ->set('newName', 'Gupta Electricals')
        ->call('next')
        ->assertSet('step', 2)
        ->set('billNo', 'GE-7')
        ->set('billDate', '2026-10-01')
        ->set('amount', '820.50')
        ->set('ledgerId', (string) $this->ledger('repairs')->id)
        ->call('next')
        ->call('save')
        ->assertSee('Gupta Electricals');

    expect(OpenItem::query()->where('reference', 'GE-7')->value('amount'))->toEqual('820.50');
});

it('books a bill of a closed year today as a prior period expense, keeping its date', function () {
    $years = app(FinancialYearService::class);
    $years->close($years->forDate('2025-06-01'));

    billSteps(['vendor' => $this->sharma->id, 'no' => 'OLD-3', 'date' => '2025-12-10', 'amount' => '2000', 'ledger' => $this->ledger('stationery')->id])
        ->call('next')
        ->assertSee('Prior period expense')
        ->call('save')
        ->assertHasNoErrors();

    $item = OpenItem::query()->where('reference', 'OLD-3')->firstOrFail();
    $debit = $item->voucher->lines()->where('debit_amount', '>', 0)->first();

    expect($item->item_date->toDateString())->toBe('2025-12-10')
        ->and($item->voucher->voucher_date->toDateString())->toBe('2026-10-02')
        ->and($debit->ledger_id)->toBe($this->ledger('prior_period_expense')->id);
});

it('sends a bill already in the opening balance to Opening bills instead of booking it twice', function () {
    app(OpeningBalanceService::class)->post('2026-04-01', [
        $this->ledger('cash')->id => '25000',
        $this->sharma->id => '-25000',
    ]);

    billSteps(['vendor' => $this->sharma->id, 'no' => 'SS/90', 'date' => '2026-03-10', 'amount' => '25000', 'ledger' => $this->ledger('stationery')->id])
        ->assertSee('Is this bill already in the Opening Balance of Sharma Stationers?')
        ->call('next')
        ->assertHasErrors(['inOpening'])
        ->set('inOpening', 'yes')
        ->call('next')
        ->assertSee('Do not add it here, or it will be counted twice.')
        ->call('save');

    expect(OpenItem::query()->where('reference', 'SS/90')->exists())->toBeFalse();

    // Left out of the opening balance: booked today as an old bill.
    billSteps(['vendor' => $this->sharma->id, 'no' => 'SS/91', 'date' => '2026-03-12', 'amount' => '400', 'ledger' => $this->ledger('stationery')->id])
        ->set('inOpening', 'no')
        ->call('next')
        ->call('save');

    expect(OpenItem::query()->where('reference', 'SS/91')->firstOrFail()->voucher->voucher_date->toDateString())->toBe('2026-10-02');
});

it('needs the vendors permission, and sits under Vouchers', function () {
    $this->actingAs($this->userWithRole('clerk'))->get(route('accounts.supplier-bill'))->assertForbidden();

    $this->actingAs($this->userWithRole('accountant'))->get(route('accounts.supplier-bill'))
        ->assertOk()
        ->assertSeeInOrder(['Vouchers', 'Payment', 'Purchase bill']);
});

// ------------------------------------------- the top-bar session (2026-12-06)

it('starts on the session’s day and refuses a bill on its own date outside the session at step 2', function () {
    Livewire::test(SupplierBill::class)->assertSet('billDate', '2026-10-02');

    $screen = billSteps(['vendor' => $this->sharma->id, 'no' => 'SS/90', 'date' => '2026-03-20', 'amount' => '700', 'ledger' => $this->ledger('stationery')->id])
        ->call('next')
        ->assertHasErrors(['billDate'])
        ->assertSet('step', 2);

    expect($screen->errors()->first('billDate'))->toBe('This date is outside session 2026-27. Change the session in the top bar.')
        ->and(OpenItem::query()->count())->toBe(0);
});

it('books that bill on its own date once the old session is picked', function () {
    $user = auth()->user();
    $old = AcademicSession::create([
        'school_id' => $user->school_id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $user->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    billSteps(['vendor' => $this->sharma->id, 'no' => 'SS/90', 'date' => '2026-03-20', 'amount' => '700', 'ledger' => $this->ledger('stationery')->id])
        ->call('next')
        ->assertSet('step', 3)
        ->call('save')
        ->assertHasNoErrors();

    expect(OpenItem::query()->where('reference', 'SS/90')->sole()->voucher->voucher_date->toDateString())->toBe('2026-03-20');
});
