<?php

use App\Http\Controllers\Inventory\PurchaseOrderPdfController;
use App\Http\Controllers\Inventory\StockBillController;
use App\Http\Controllers\Inventory\StockSlipController;
use App\Livewire\Inventory;
use Illuminate\Support\Facades\Route;

/*
| The inventory module's screens (M19, docs/design/inventory-module.md).
| Required from routes/web.php inside the authenticated group, so everything
| here already needs a signed-in user; each route still names its own ability
| with `can:` - the same name as its menu entry (Support\Navigation\Menu).
| The licence's `inventory` module takes every inventory.* ability away when
| it is off (Support\License\LicenseModules), which shuts these too.
|
| Route names start with "inventory.".
*/

Route::prefix('inventory')->name('inventory.')->group(function () {
    // What each store holds, low stock first (M19-04).
    Route::get('/', Inventory\StockList::class)->middleware('can:inventory.view')->name('stock');
    // Stock in (Maal aaya, M19-22) and Stock out (Maal diya, M19-23).
    Route::get('/stock-in', Inventory\StockIn::class)->middleware('can:inventory.entry')->name('stock-in');
    Route::get('/stock-out', Inventory\StockOut::class)->middleware('can:inventory.entry')->name('stock-out');
    // Every entry, with "Correct a mistake" (M19-24).
    Route::get('/entries', Inventory\Entries::class)->middleware('can:inventory.view')->name('entries');
    // A Stock in entry's bill photo or PDF - signed, short-lived (M19-22).
    Route::get('/entries/{entry}/bill', StockBillController::class)->middleware(['can:inventory.view', 'signed'])->whereNumber('entry')->name('bill');
    // Categories, units, stores, items (M19-19) - the store keeper's own; the
    // Settings tab inside needs inventory.settings.
    Route::get('/setup', Inventory\Setup::class)->middleware('can:inventory.entry')->name('setup');
    // Opening stock from Excel (M19-21).
    Route::get('/opening-stock', Inventory\OpeningImport::class)->middleware('can:inventory.settings')->name('opening');
    // The slip (parchi) of a Stock out or a move, for the receiver to sign (M19-23).
    Route::get('/entries/{entry}/slip', [StockSlipController::class, 'show'])->middleware('can:inventory.view')->whereNumber('entry')->name('slip');
    // Doosra hissa (docs/design/inventory-tasks.md): selling to a student
    // (M19-26), returns (M19-27), damaged or lost, stock counts and their
    // approvals (M19-28), what is still to give against a paid kit (M19-35)
    // and what to order for it (M19-36).
    Route::get('/sale', Inventory\Sale::class)->middleware('can:inventory.entry')->name('sale');
    Route::get('/returns', Inventory\Returns::class)->middleware('can:inventory.entry')->name('returns');
    Route::get('/write-offs', Inventory\WriteOffs::class)->middleware('can:inventory.entry')->name('write-offs');
    Route::get('/stock-counts', Inventory\StockCounts::class)->middleware('can:inventory.entry')->name('counts');
    Route::get('/approvals', Inventory\Approvals::class)->middleware('can:inventory.approve')->name('approvals');
    Route::get('/still-to-give', Inventory\HandoverDues::class)->middleware('can:inventory.entry')->name('handover');
    Route::get('/what-to-order', Inventory\Shortfall::class)->middleware('can:inventory.view')->name('shortfall');
    // Teesra hissa: reports (M19-13), orders to shops (M19-09), and items a
    // teacher asks for (M19-31) - the teacher's own page and the store's list.
    Route::get('/reports', Inventory\Reports::class)->middleware('can:inventory.view')->name('reports');
    Route::get('/orders', Inventory\PurchaseOrders::class)->middleware('can:inventory.entry')->name('orders');
    Route::get('/orders/{order}/pdf', PurchaseOrderPdfController::class)->middleware('can:inventory.view')->whereNumber('order')->name('orders.pdf');
    Route::get('/asked-for', Inventory\Requests::class)->middleware('can:inventory.entry')->name('requests');
    Route::get('/ask', Inventory\AskForItems::class)->middleware('can:inventory.request')->name('ask');
});
