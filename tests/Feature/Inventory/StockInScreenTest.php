<?php

use App\Http\Controllers\Inventory\StockBillController;
use App\Livewire\Inventory\StockIn;
use App\Models\Inventory\Item;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\Store;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Stock in (Maal aaya, M19-22): the store keeper's bill in one drawer -
| vendor, bill number, the items (one made right there, one in boxes, one by
| size), the bill photo - saved with its number, and the drawer ready for
| the next bill.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();

    $this->keeper = $this->inventoryUser('store_keeper');
    $this->actingAs($this->keeper);

    $this->copy = $this->variant($this->item('Copy 100 page', ['code' => 'C100']));
    $this->shirt = $this->item('School shirt', ['sizes' => ['28', '30', '32']]);
    $this->vendor = app(VendorService::class)->createVendor(['name' => 'Sharma Stationers']);
});

it('saves a three-line bill from the store keeper: a quick-added item, a box line and a size', function () {
    Storage::fake(config('uploads.disk', 'local'));
    $this->receive($this->copy, '10', '20');   // last purchase: ₹20 a piece
    $shirt28 = $this->variant($this->shirt, '28');
    $shirt30 = $this->variant($this->shirt, '30');

    $screen = Livewire::test(StockIn::class)
        ->call('start')
        ->assertSet('showForm', true)
        ->assertSet('form.entry_date', '2026-10-08')
        ->assertSet('form.store_id', (string) $this->store->id)
        ->assertSee('Sharma Stationers')
        ->assertDontSee('GRN')
        ->set('form.vendor_ledger_id', (string) $this->vendor->id)
        ->set('form.bill_no', 'SS-0457')
        // 1. An item that is not there yet, made from the search box.
        ->set('itemSearch', 'Duster')
        ->call('startQuickItem')
        ->set('quickItem.rate', '35')
        ->call('saveQuickItem')
        ->assertHasNoErrors()
        ->assertSet('lines.0.label', 'Duster')
        ->set('lines.0.qty', '4')
        // 2. Copies by the box: the rate follows the box (10 x ₹20).
        ->call('pickItem', $this->copy->id)
        ->assertSet('lines.1.rate', '20.00')
        ->set('lines.1.unit_id', $this->unit('box')->id)
        ->assertSet('lines.1.rate', '200.00')
        ->set('lines.1.qty', '3')
        // 3. A shirt picked at 28, switched to 30 on the line.
        ->call('pickItem', $shirt28->id)
        ->assertSet('lines.2.sizes', [$shirt28->id => '28', $shirt30->id => '30', $this->variant($this->shirt, '32')->id => '32'])
        ->set('lines.2.item_variant_id', $shirt30->id)
        ->assertSet('lines.2.label', 'School shirt · 30')
        ->set('lines.2.qty', '5')
        ->set('lines.2.rate', '180')
        ->assertSee('₹1,640.00')   // 140 + 600 + 900
        ->set('attachment', UploadedFile::fake()->image('bill.jpg'))
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast')
        // Ready for the next bill: same drawer, same date and store, nothing else.
        ->assertSet('showForm', true)
        ->assertSet('lines', [])
        ->assertSet('form.bill_no', '')
        ->assertSet('form.vendor_ledger_id', '')
        ->assertSet('form.entry_date', '2026-10-08')
        ->assertSet('attachment', null)
        ->assertSet('justSaved.number', 'IN/2026-27/0002')
        ->assertSee('IN/2026-27/0002');

    $entry = StockEntry::query()->where('number', 'IN/2026-27/0002')->firstOrFail();
    $duster = Item::query()->where('name', 'Duster')->firstOrFail();
    $stock = app(StockService::class);

    expect($entry->type)->toBe(StockEntry::RECEIVE)
        ->and($entry->vendor_ledger_id)->toBe($this->vendor->id)
        ->and($entry->bill_no)->toBe('SS-0457')
        ->and($entry->created_by)->toBe($this->keeper->id)
        ->and($entry->total_amount)->toBe('1640.00')
        ->and($entry->lines()->count())->toBe(3)
        ->and($entry->attachment_path)->not->toBeNull()
        ->and($stock->inStock($this->copy->id, $this->store->id))->toBe('40.000')   // 10 + 3 boxes of 10
        ->and($stock->inStock(app(InventoryMasterService::class)->defaultVariant($duster)->id, $this->store->id))->toBe('4.000')
        ->and($stock->inStock($shirt30->id, $this->store->id))->toBe('5.000')
        ->and($stock->inStock($shirt28->id, $this->store->id))->toBe('0.000');

    Storage::disk(config('uploads.disk', 'local'))->assertExists($entry->attachment_path);
    $this->get(StockBillController::urlFor($entry))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

    // Today's list under the button shows it, with its bill.
    $screen->call('close')->assertSee('IN/2026-27/0002')->assertSee('Sharma Stationers')->assertSee('SS-0457');
});

it('saves a cash purchase with no vendor and hides the store box when there is one store', function () {
    Livewire::test(StockIn::class)
        ->call('start')
        ->assertDontSee(__('Choose the store'))
        ->call('pickItem', $this->copy->id)
        ->set('lines.0.qty', '2')
        ->set('lines.0.rate', '15')
        ->call('save')
        ->assertHasNoErrors();

    $entry = StockEntry::query()->latest('id')->firstOrFail();
    expect($entry->vendor_ledger_id)->toBeNull()->and($entry->number)->toBe('IN/2026-27/0001');
});

it('offers the store picker when there are two stores, and shows that store’s stock', function () {
    $lab = app(InventoryMasterService::class)->saveStore(null, ['name' => 'Science lab']);
    $this->receive($this->copy, '7', '20', store: $lab);

    Livewire::test(StockIn::class)
        ->call('start')
        ->assertSee('Science lab')
        ->call('pickItem', $this->copy->id)
        ->assertSet('lines.0.in_stock', '0.000')
        ->set('form.store_id', (string) $lab->id)
        ->assertSet('lines.0.in_stock', '7.000');

    expect(Store::query()->count())->toBe(2);
});

it('puts validation errors on the right line and the right box', function () {
    Livewire::test(StockIn::class)
        ->call('start')
        ->call('pickItem', $this->copy->id)
        ->call('pickItem', $this->variant($this->shirt, '32')->id)
        ->set('lines.0.qty', '5')
        ->set('lines.1.qty', '0')
        ->set('lines.1.rate', '12.345')
        ->set('form.entry_date', '2026-10-09')
        ->call('save')
        ->assertHasErrors(['lines.1.qty', 'lines.1.rate', 'form.entry_date'])
        ->assertHasNoErrors(['lines.0.qty'])
        ->assertSet('showForm', true);

    // A whole-number unit refuses a fraction, on that line's quantity.
    Livewire::test(StockIn::class)
        ->call('start')
        ->call('pickItem', $this->copy->id)
        ->set('lines.0.qty', '1.5')
        ->call('save')
        ->assertHasErrors(['lines.0.qty']);

    // A file that is not a photo or a PDF is refused on the file box.
    Livewire::test(StockIn::class)
        ->call('start')
        ->set('attachment', UploadedFile::fake()->create('bill.exe', 10, 'application/x-msdownload'))
        ->assertHasErrors('attachment');

    expect(StockEntry::query()->count())->toBe(0);
});

it('keeps a teacher out of Stock in', function () {
    $this->actingAs($this->inventoryUser('teacher'));

    $this->get(route('inventory.stock-in'))->assertForbidden();
    Livewire::test(StockIn::class)->assertForbidden();
});
