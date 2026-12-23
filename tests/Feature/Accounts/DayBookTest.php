<?php

use App\Livewire\Accounts\DayBook;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\VendorService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| The day book (M10-05): range, filters, the voucher drawer, cancel and
| approve / reject (M10-24).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->rv = $this->posting->income($this->ledger('donation')->id, '5000', $this->ledger('cash')->id, '2026-10-02', 'Donation from PTA');
    $this->pv = $this->posting->expense($this->ledger('electricity')->id, '800', $this->ledger('bank')->id, '2026-10-01', 'September bill');
    $this->pending = $this->posting->expense($this->ledger('repairs')->id, '15000', $this->ledger('cash')->id, '2026-10-02', 'Roof repair', ['status' => 'pending']);
});

it('lists today by default and the wider range when asked', function () {
    Livewire::test(DayBook::class)
        ->assertSet('from', '2026-10-02')
        ->assertSet('to', '2026-10-02')
        ->assertSee($this->rv->number)
        ->assertSee($this->pending->number)
        ->assertDontSee($this->pv->number)
        ->set('from', '2026-10-01')
        ->assertSee($this->pv->number);
});

it('filters by type, ledger, status and who entered it', function () {
    Livewire::test(DayBook::class)
        ->set('from', '2026-10-01')
        ->set('type', 'PV')
        ->assertSee($this->pv->number)->assertDontSee($this->rv->number)
        ->set('type', '')
        ->set('ledger', $this->ledger('bank')->id)
        ->assertSee($this->pv->number)->assertDontSee($this->rv->number)
        ->set('ledger', null)
        ->set('status', 'pending')
        ->assertSee($this->pending->number)->assertDontSee($this->pv->number)
        ->set('status', '')
        ->set('by', $this->admin->id + 999)
        ->assertDontSee($this->rv->number);
});

it('searches by voucher number, a ledger name, narration or amount', function () {
    $page = Livewire::test(DayBook::class)->set('from', '2026-10-01');

    // Voucher number.
    $page->set('search', $this->pv->number)
        ->assertSee($this->pv->number)->assertDontSee($this->rv->number)->assertDontSee($this->pending->number);

    // A ledger on its lines - a person, a vendor, an expense head.
    $page->set('search', 'electric')
        ->assertSee($this->pv->number)->assertDontSee($this->rv->number);

    // The narration.
    $page->set('search', 'Roof')
        ->assertSee($this->pending->number)->assertDontSee($this->pv->number);

    // The amount, typed plain or as money.
    $page->set('search', '5000')
        ->assertSee($this->rv->number)->assertDontSee($this->pv->number);
    $page->set('search', '15,000.00')
        ->assertSee($this->pending->number)->assertDontSee($this->rv->number);

    // Nothing matches: said so; Clear filters empties the box.
    $page->set('search', 'zzz-nobody')
        ->assertSee('No voucher matches')
        ->call('clearFilters')
        ->assertSet('search', '')
        ->assertSee($this->rv->number);
});

it('opens a voucher with its Dr / Cr lines, Tally style', function () {
    Livewire::test(DayBook::class)
        ->call('show', $this->rv->id)
        ->assertSee('Donation from PTA')
        ->assertSee('Particulars')
        ->assertSee('Dr')
        ->assertSee($this->ledger('cash')->name);
});

it('cancels a voucher with a reason, and keeps it in the list marked', function () {
    Livewire::test(DayBook::class)
        ->call('show', $this->rv->id)
        ->call('ask', 'cancel')
        ->call('cancelVoucher')
        ->assertHasErrors('reason')
        ->set('reason', 'Entered twice')
        ->call('cancelVoucher')
        ->assertHasNoErrors()
        ->assertSee('Cancelled');

    expect($this->rv->fresh()->status)->toBe('cancelled')
        ->and(Voucher::query()->where('reversal_of_id', $this->rv->id)->exists())->toBeTrue()
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('0.00');
});

it('approves and rejects pending vouchers', function () {
    Livewire::test(DayBook::class)
        ->call('show', $this->pending->id)
        ->call('approveVoucher');

    expect($this->pending->fresh()->status)->toBe('posted');

    $other = $this->posting->expense($this->ledger('repairs')->id, '20000', $this->ledger('cash')->id, '2026-10-02', null, ['status' => 'pending']);

    Livewire::test(DayBook::class)
        ->call('show', $other->id)
        ->call('ask', 'reject')
        ->set('reason', 'No bill attached')
        ->call('rejectVoucher')
        ->assertHasNoErrors();

    expect($other->fresh()->status)->toBe('rejected');
});

it('refuses cancel and approve to somebody without accounts.approve', function () {
    $this->actingAs($this->userWithRole('auditor'));

    Livewire::test(DayBook::class)
        ->call('show', $this->pending->id)
        ->call('approveVoucher')
        ->assertDispatched('toast')
        ->call('show', $this->rv->id)
        ->set('reason', 'x')
        ->call('cancelVoucher');

    expect($this->pending->fresh()->status)->toBe('pending')
        ->and($this->rv->fresh()->status)->toBe('posted');
});

it('is 403 without accounts.view, on the page and the component', function () {
    $this->actingAs($this->userWithRole('clerk'));

    $this->get(route('accounts.daybook'))->assertForbidden();
    Livewire::test(DayBook::class)->assertForbidden();
});

it('renders the page for the accountant', function () {
    $this->actingAs($this->userWithRole('accountant'));

    $this->get(route('accounts.daybook', ['from' => '2026-10-01', 'to' => '2026-10-02']))
        ->assertOk()
        ->assertSee($this->pv->number);
});

it('sends a voucher another screen made back to that screen instead of cancelling it', function () {
    $vendors = app(VendorService::class);
    $vendor = $vendors->createVendor(['name' => 'Sharma Stationers']);
    $bill = $vendors->recordBill($vendor->id, [
        'bill_no' => 'B-7', 'bill_date' => '2026-10-02',
        'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => '1200']],
    ]);

    Livewire::test(DayBook::class)
        ->call('show', $bill->voucher_id)
        ->assertSee('Posted from a Purchase bill or vendor payment')
        ->assertDontSeeHtml('dusk="cancel"')
        ->set('reason', 'Typed twice')
        ->call('cancelVoucher');

    expect(Voucher::find($bill->voucher_id)->status)->toBe('posted');

    // A hand-made entry still cancels from here.
    Livewire::test(DayBook::class)
        ->call('show', $this->rv->id)
        ->assertSeeHtml('dusk="cancel"');
});

it('exports the Day Book to Excel and Print with the screen filters', function () {
    $q = ['from' => '2026-10-01', 'to' => '2026-10-02'];

    Livewire::withQueryParams($q + ['type' => 'PV'])->test(DayBook::class)
        ->assertSee('Excel')
        ->assertViewHas('excel', fn (string $url) => str_contains($url, 'type=PV') && str_contains($url, 'from=2026-10-01'));

    $xlsx = $this->get(route('accounts.daybook.export', ['format' => 'xlsx'] + $q));
    $xlsx->assertOk();
    expect($xlsx->headers->get('Content-Type'))->toBe(Sheet::MIME);

    // Print opens the print view; the filters carry through.
    $this->get(route('accounts.daybook.export', ['format' => 'pdf', 'type' => 'PV'] + $q))
        ->assertOk()
        ->assertSee($this->pv->number)
        ->assertSee('Electricity', false)
        ->assertDontSee($this->rv->number);

    $this->get(route('accounts.daybook.export', ['format' => 'pdf', 'pdf' => 1] + $q))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});

it('keeps a clerk out of the Day Book files', function () {
    $this->actingAs($this->userWithRole('clerk'))
        ->get(route('accounts.daybook.export', ['format' => 'xlsx', 'from' => '2026-10-01', 'to' => '2026-10-02']))
        ->assertForbidden();
});

it('opens on the last day of an old session picked in the top bar', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(DayBook::class)
        ->assertSet('from', '2026-03-31')
        ->assertSet('to', '2026-03-31')
        ->assertDontSee($this->rv->number)
        ->set('from', '2026-10-01')->set('to', '2026-10-02')
        ->assertSee($this->rv->number);
});
