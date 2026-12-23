<?php

use App\Models\Concerns\BelongsToSchool;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemCategory;
use App\Models\Inventory\ItemKit;
use App\Models\Inventory\ItemKitLine;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderLine;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockCountLine;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\Inventory\StockHandoverDue;
use App\Models\Inventory\StockImport;
use App\Models\Inventory\StockImportReject;
use App\Models\Inventory\StockLoan;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\StockRequest;
use App\Models\Inventory\StockRequestLine;
use App\Models\Inventory\Store;
use App\Models\Inventory\Unit;
use App\Models\School;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\PurchaseOrderService;
use App\Services\Inventory\StockCountService;
use App\Services\Inventory\StockRequestService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpInventory;

/*
| Scoping registry for the inventory module (M19-05, ADR-012, R-7). MySQL has
| no row-level security, so every inventory model must carry BelongsToSchool
| and show no other school's rows. A new inventory model goes in
| INVENTORY_MODELS below, or this file fails.
*/

uses(SetsUpInventory::class);

const INVENTORY_MODELS = [
    ItemCategory::class,
    Unit::class,
    Store::class,
    Item::class,
    ItemVariant::class,
    InventorySetting::class,
    StockEntry::class,
    StockEntryLine::class,
    StockMovement::class,
    StockBalance::class,
    StockImport::class,
    ItemKit::class,
    ItemKitLine::class,
    StockLoan::class,
    StockHandoverDue::class,
    StockCount::class,
    StockCountLine::class,
    StockRequest::class,
    StockRequestLine::class,
    PurchaseOrder::class,
    PurchaseOrderLine::class,
];

/** Reached only through a scoped parent, so no school_id of their own. */
const INVENTORY_CHILD_MODELS = [
    StockImportReject::class,
];

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
});

it('registers every inventory model, and each is school scoped', function () {
    $onDisk = collect(glob(app_path('Models/Inventory/*.php')))
        ->map(fn ($f) => 'App\\Models\\Inventory\\'.basename($f, '.php'))
        ->sort()->values()->all();

    expect($onDisk)->toBe(collect([...INVENTORY_MODELS, ...INVENTORY_CHILD_MODELS])->sort()->values()->all());

    foreach (INVENTORY_MODELS as $model) {
        expect(class_uses_recursive($model))->toHaveKey(BelongsToSchool::class);
    }
});

it('shows one school none of another school’s stock', function () {
    // School A: a row in every table.
    $chalk = $this->variant($this->item('Chalk', ['category_id' => ItemCategory::query()->value('id')]));
    $entry = $this->receive($chalk, '10', '20');
    StockImport::query()->create(['store_id' => $this->store->id, 'original_name' => 'a.xlsx', 'disk' => 'local', 'path' => 'x', 'stock_entry_id' => $entry->id]);
    // The second part's tables: a kit, a loan, a count and a kit owed.
    $item = $this->item('Beaker', ['is_returnable' => true]);
    $this->receive($this->variant($item), '2', '50');
    $this->issue($this->variant($item), '1');
    $kit = app(InventoryKitService::class)->saveKit(null, ['name' => 'Lab kit', 'lines' => [['item_id' => $item->id, 'qty' => '1']]]);
    app(StockCountService::class)->startCount($this->store->id, $this->admin);
    StockHandoverDue::query()->create(['academic_session_id' => $this->session->id, 'student_id' => $this->inventoryStudent()->id, 'item_kit_id' => $kit->id, 'item_id' => $item->id, 'qty_due' => 1]);
    // Ask for items (M19-31): a request and its line.
    InventorySetting::current()->update(['staff_requests' => true]);
    app(StockRequestService::class)->ask(['department_code' => 'ADMIN', 'lines' => [['item_id' => $item->id, 'qty' => '1']]], $this->admin);
    // Orders to shops (M19-09): an order and its line.
    app(PurchaseOrderService::class)->save(null, [
        'order_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'vendor_ledger_id' => app(VendorService::class)->createVendor(['name' => 'Scoping Stationers'])->id,
        'lines' => [['item_variant_id' => $chalk->id, 'qty' => '5', 'rate' => '20']],
    ], $this->admin);

    foreach (INVENTORY_MODELS as $model) {
        expect($model::query()->count())->toBeGreaterThan(0, $model.' has no row in school A');
    }

    // School B sees nothing of it.
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $context = app(SchoolContext::class);
    (fn () => $this->school = $other)->call($context);
    app(LookupCatalogue::class)->forget();

    foreach (INVENTORY_MODELS as $model) {
        expect($model::query()->count())->toBe(0, $model.' leaks into another school');
    }

    // And starts its own inventory without touching A's.
    app(InventoryMasterService::class)->ensureStarter();
    expect(Store::query()->pluck('name')->all())->toBe(['Main store'])
        ->and(Store::query()->value('school_id'))->toBe($other->id);
});
