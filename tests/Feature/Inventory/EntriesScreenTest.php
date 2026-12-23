<?php

use App\Listeners\Accounts\StockPoster;
use App\Livewire\Inventory\Entries;
use App\Models\Inventory\StockEntry;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\PostingService;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Entries (M19-24): every stock entry newest first, filtered by kind, store,
| dates and a search; a drawer with the lines; and "Correct a mistake" - the
| opposite entry, both linked, refused when the stock has already gone out.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();

    $this->keeper = $this->inventoryUser('store_keeper');
    $this->chalk = $this->variant($this->item('Chalk'));
    $this->copy = $this->variant($this->item('Copy 100 page'));
    $vendor = app(VendorService::class)->createVendor(['name' => 'Sharma Stationers']);

    $this->travelTo(Carbon::parse('2026-09-20 10:00:00'));
    $this->september = $this->receive($this->copy, '50', '20');

    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->bill = app(StockService::class)->receive([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'vendor_ledger_id' => $vendor->id, 'bill_no' => 'SS-0457',
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '10', 'rate' => '5'], ['item_variant_id' => $this->copy->id, 'qty' => '2', 'rate' => '20']],
    ], $this->admin);
    $this->given = $this->issue($this->copy, '3');

    $this->actingAs($this->keeper);
});

it('lists this month newest first, and filters by kind, dates, store and search', function () {
    $lab = app(InventoryMasterService::class)->saveStore(null, ['name' => 'Science lab']);
    $labEntry = $this->receive($this->chalk, '1', '5', store: $lab);

    Livewire::test(Entries::class)
        ->assertSeeInOrder([$labEntry->number, $this->given->number, $this->bill->number])
        ->assertDontSee($this->september->number)
        ->assertSee('Sharma Stationers')
        ->set('type', StockEntry::ISSUE)
        ->assertSee($this->given->number)->assertDontSee($this->bill->number)
        ->set('type', '')
        ->set('period', 'all')
        ->assertSee($this->september->number)
        ->set('period', 'custom')
        ->set('from', '2026-09-01')->set('to', '2026-09-30')
        ->assertSee($this->september->number)->assertDontSee($this->bill->number)
        ->set('period', 'today')
        ->assertDontSee($this->september->number)->assertSee($this->bill->number)
        ->set('store', $lab->id)
        ->assertSee($labEntry->number)->assertDontSee($this->bill->number)
        ->set('store', null)
        ->set('q', 'sharma')
        ->assertSee($this->bill->number)->assertDontSee($this->given->number)
        ->set('q', 'SS-04')
        ->assertSee($this->bill->number)->assertDontSee($this->given->number)
        ->set('q', $this->given->number)
        ->assertSee($this->given->number)->assertDontSee($this->bill->number)
        ->call('clearFilters')
        ->assertSet('q', '')->assertSet('period', 'month');
});

it('opens an entry in a drawer with its lines and who entered it', function () {
    Livewire::test(Entries::class)
        ->call('show', $this->bill->id)
        ->assertSet('open', $this->bill->id)
        ->assertSee('SS-0457')
        ->assertSee('Chalk')
        ->assertSee('Copy 100 page')
        ->assertSee('₹90.00')
        ->assertSee($this->admin->name)
        ->assertSee('Correct a mistake');
});

it('corrects a mistake: the opposite entry, both linked, stock back as it was', function () {
    $stock = app(StockService::class);

    $screen = Livewire::test(Entries::class)
        ->call('show', $this->bill->id)
        ->call('askCorrect')
        ->assertSet('correcting', true)
        ->assertSee('Correct '.$this->bill->number.'?')
        ->call('correct')
        ->assertHasErrors('reason');   // a reason is asked for

    expect($this->bill->fresh()->status)->toBe(StockEntry::POSTED);

    $screen->set('reason', 'Bill entered against the wrong store')
        ->call('correct')
        ->assertHasNoErrors()
        ->assertSet('correcting', false)
        ->assertDispatched('toast');

    $bill = $this->bill->fresh();
    $reversal = StockEntry::query()->where('type', StockEntry::REVERSAL)->firstOrFail();

    expect($bill->status)->toBe(StockEntry::REVERSED)
        ->and($bill->reversed_by_id)->toBe($reversal->id)
        ->and($reversal->reversal_of_id)->toBe($bill->id)
        ->and($reversal->created_by)->toBe($this->keeper->id)
        ->and($stock->inStock($this->chalk->id, $this->store->id))->toBe('0.000')
        ->and($stock->inStock($this->copy->id, $this->store->id))->toBe('47.000');   // 50 + 2 - 3 - 2

    // The original says it was corrected, and by which entry; the correction links back.
    $screen->assertSee('Corrected by')->assertSee($reversal->number)->assertDontSee('Correct a mistake')
        ->call('show', $reversal->id)
        ->assertSee('This correction undoes')->assertSee($bill->number)->assertDontSee('Correct a mistake');

    // Both are in the list, the original marked.
    Livewire::test(Entries::class)->assertSee($reversal->number)->assertSee($bill->number)->assertSee('Corrected');
});

it('refuses, in the dialog, to correct stock that has already gone out', function () {
    // 52 copies came in, 3 went out; taking back the September 50 leaves 2 - fine.
    // But chalk: 10 in, then give away 8 - taking back the bill wants 10 chalk.
    $this->actingAs($this->admin);
    $this->issue($this->chalk, '8');
    $this->actingAs($this->keeper);

    Livewire::test(Entries::class)
        ->call('show', $this->bill->id)
        ->call('askCorrect')
        ->set('reason', 'Wrong bill')
        ->call('correct')
        ->assertHasErrors('correct')
        ->assertSet('correcting', true)
        ->assertSee('Correct the entries that gave them out first.');

    expect($this->bill->fresh()->status)->toBe(StockEntry::POSTED)
        ->and(StockEntry::query()->where('type', StockEntry::REVERSAL)->count())->toBe(0)
        ->and(app(StockService::class)->inStock($this->chalk->id, $this->store->id))->toBe('2.000');
});

it('lets the accountant read entries but not correct them', function () {
    $this->actingAs($this->inventoryUser('accountant'));

    Livewire::test(Entries::class)
        ->call('show', $this->bill->id)
        ->assertSee($this->bill->number)
        ->assertDontSee('Correct a mistake')
        ->call('askCorrect')
        ->assertSet('correcting', false)
        ->set('reason', 'Not mine to do')
        ->call('correct')
        ->assertDispatched('toast');

    expect($this->bill->fresh()->status)->toBe(StockEntry::POSTED);
});

it('keeps a teacher out of the entries page', function () {
    $this->actingAs($this->inventoryUser('teacher'));

    $this->get(route('inventory.entries'))->assertForbidden();
    Livewire::test(Entries::class)->assertForbidden();
});

it('hands the bill only through a signed address', function () {
    $this->get(route('inventory.bill', ['entry' => $this->bill->id]))->assertForbidden();
});

// ------------------------------------------- the newer kinds (M19-03, M19-11..)

it('filters to sales, names the student and how they paid, and finds them by name', function () {
    $this->actingAs($this->admin);
    $shirt = $this->item('School shirt', ['sale_rate' => '350']);
    $this->receive($this->variant($shirt), '5', '200');
    $riya = $this->inventoryStudent('V', 'Riya');
    $sale = app(StockService::class)->sell([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'student_id' => $riya->id,
        'payment' => StockEntry::PAY_NOW, 'payment_mode_code' => 'UPI', 'payment_ref' => 'UTR-881',
        'lines' => [['item_variant_id' => $this->variant($shirt)->id, 'qty' => '1']],
    ], $this->admin);
    $this->actingAs($this->keeper);

    $screen = Livewire::test(Entries::class)
        ->assertSee('Sold')                       // a kind in the filter
        ->assertSee('Damaged or lost')->assertSee('Count correction')->assertSee('Returned')
        ->set('type', StockEntry::SALE)
        ->assertSee($sale->number)->assertDontSee($this->bill->number)
        ->assertSee($riya->fullName())
        ->assertSee('Paid · UPI')
        ->set('type', '')
        ->set('q', 'Riya')
        ->assertSee($sale->number)->assertDontSee($this->given->number);

    // The drawer: the student, the payment and its reference - and nothing of the books for a store keeper.
    $screen->call('show', $sale->id)
        ->assertSeeHtml('dusk="entry-student"')->assertSeeHtml('dusk="entry-payment"')
        ->assertSee('UTR-881')
        ->assertDontSeeHtml('dusk="entry-accounts"');
});

it('shows whoever sees the books the voucher an entry made, or that it is not in accounts', function () {
    $this->actingAs($this->inventoryUser('accountant'));
    $voucher = app(PostingService::class)->bySourceKey(StockPoster::key($this->bill->id));

    Livewire::test(Entries::class)
        ->call('show', $this->bill->id)
        ->assertSeeHtml('dusk="entry-accounts"')
        ->assertSee($voucher->number)
        ->assertDontSee('Not in accounts');

    // A month locked before the entry: the stock moves, the drawer says the books do not have it.
    app(FinancialYearService::class)->lockMonth('2026-10-08');
    $this->actingAs($this->admin);
    $late = $this->issue($this->copy, '1');
    $this->actingAs($this->inventoryUser('accountant'));

    Livewire::test(Entries::class)
        ->call('show', $late->id)
        ->assertSee('Not in accounts')
        ->assertSee('accounts:post-inventory');

    // Opening stock never reaches the books: no line about them at all.
    $this->actingAs($this->admin);
    $opening = app(StockService::class)->openingStock([
        'entry_date' => '2026-09-30', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '2', 'rate' => '5']],
    ], $this->admin);
    $this->actingAs($this->inventoryUser('accountant'));

    Livewire::test(Entries::class)->set('period', 'all')
        ->call('show', $opening->id)
        ->assertDontSeeHtml('dusk="entry-accounts"');
});
