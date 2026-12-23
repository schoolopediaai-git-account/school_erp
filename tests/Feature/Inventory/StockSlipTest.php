<?php

use App\Http\Controllers\Inventory\StockSlipController;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\Store;
use App\Models\School;
use App\Models\Staff;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpInventory;

/*
| The Stock out slip (parchi, M19-23): a PDF behind inventory.view, from the
| stored lines, with a line for the receiver to sign; another school's entry
| is not found.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->shirt = $this->item('School shirt', ['sizes' => ['28', '30']]);
    $this->receive($this->variant($this->shirt, '28'), '20', '250');
});

function slipHtml(StockEntry $entry): string
{
    return view('pdf.inventory.slip', StockSlipController::data($entry, app(LookupCatalogue::class)))->render();
}

it('prints the slip as a PDF with the lines and a signature line', function () {
    $teacher = Staff::factory()->create(['first_name' => 'Meera', 'last_name' => 'Joshi']);
    $entry = app(StockService::class)->issue([
        'entry_date' => '2026-10-08',
        'store_id' => $this->store->id,
        'staff_id' => $teacher->id,
        'notes' => 'Sports day',
        'lines' => [['item_variant_id' => $this->variant($this->shirt, '28')->id, 'qty' => '6']],
    ], $this->admin);

    $response = $this->get(route('inventory.slip', $entry))->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');

    expect(slipHtml($entry))
        ->toContain('Test School')
        ->toContain('Stock out slip')
        ->toContain($entry->number)
        ->toContain('08/10/2026')
        ->toContain('Meera Joshi')
        ->toContain('Main store')
        ->toContain('School shirt')
        ->toContain('<td>28</td>')
        ->toContain('<td class="n">6</td>')
        ->toContain('pcs')
        ->toContain('Sports day')
        ->toContain('Given by')
        ->toContain($this->admin->name)
        ->toContain('Received by (signature)')
        ->not->toContain('₹');
});

it('prints a move with both stores, and a corrected entry marked', function () {
    $lab = app(InventoryMasterService::class)->saveStore(null, ['name' => 'Lab room']);
    $entry = app(StockService::class)->transfer([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'to_store_id' => $lab->id,
        'lines' => [['item_variant_id' => $this->variant($this->shirt, '28')->id, 'qty' => '2']],
    ], $this->admin);

    expect(slipHtml($entry))->toContain('Store to store slip')->toContain('Lab room')->toContain('Main store')
        ->not->toContain('Corrected');

    $this->get(route('inventory.slip', $entry))->assertOk();

    app(StockService::class)->reverse($entry, 'Wrong store', $this->admin);
    expect(slipHtml($entry->fresh()))->toContain('Corrected');
});

it('has no slip for a Stock in entry', function () {
    $entry = StockEntry::query()->where('type', StockEntry::RECEIVE)->firstOrFail();

    $this->get(route('inventory.slip', $entry))->assertNotFound();
});

it('does not find another school’s slip', function () {
    // School B gives out stock of its own.
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $context = app(SchoolContext::class);
    (fn () => $this->school = $other)->call($context);
    app(LookupCatalogue::class)->forget();
    app(InventoryMasterService::class)->ensureStarter();
    $theirs = app(InventoryMasterService::class)->saveItem(null, ['name' => 'Duster', 'unit_id' => $this->unit('pcs')->id]);
    $variant = app(InventoryMasterService::class)->defaultVariant($theirs);
    $store = app(InventoryMasterService::class)->storeOptions();
    $this->receive($variant, '5', '10', [], Store::query()->findOrFail(array_key_first($store)));
    $entry = $this->issue($variant, '1', Store::query()->findOrFail(array_key_first($store)));

    // Back in school A.
    $context->forget();
    app(LookupCatalogue::class)->forget();

    $this->get(route('inventory.slip', $entry->id))->assertNotFound();
});

it('is 403 for a teacher and open to the store keeper', function () {
    $entry = $this->issue($this->variant($this->shirt, '28'), '1');

    $this->actingAs($this->inventoryUser('teacher'));
    $this->get(route('inventory.slip', $entry))->assertForbidden();

    $this->actingAs($this->inventoryUser('store_keeper'));
    $this->get(route('inventory.slip', $entry))->assertOk();
});
