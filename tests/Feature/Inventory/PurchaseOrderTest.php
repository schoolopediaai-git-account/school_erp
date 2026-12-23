<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Inventory\PurchaseOrders;
use App\Livewire\Inventory\StockIn;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockEntry;
use App\Models\User;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\PurchaseOrderService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Orders to shops (M19-09): an order is written, placed (passed straight
| away, or waiting to be passed above the order limit), passed or refused,
| sent, and ticked off as the goods come in through Stock in - partly, then
| fully - with a corrected Stock in putting the figures back. "Order these"
| fills a new order from the low stock list and from What to order. Easy
| English on screen: no PO, vendor or GRN.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();

    $this->orders = app(PurchaseOrderService::class);
    $this->keeper = $this->inventoryUser('store_keeper');
    $this->principal = $this->inventoryUser('principal');
    $this->shop = app(VendorService::class)->createVendor(['name' => 'Sharma Stationers']);
    $this->otherShop = app(VendorService::class)->createVendor(['name' => 'Gupta Traders']);
    $this->chalk = $this->variant($this->item('Chalk', ['reorder_level' => '10']));
    $this->copy = $this->variant($this->item('Copy 100 page'));

    InventorySetting::current()->update(['order_approval_limit' => '1000.00']);
});

/**
 * A draft order to the shop, through the service.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function inventoryOrderDraft($test, array $lines, ?User $by = null, array $extra = []): PurchaseOrder
{
    return $test->orders->save(null, [
        'order_date' => now()->toDateString(),
        'store_id' => $test->store->id,
        'vendor_ledger_id' => $test->shop->id,
        'lines' => $lines,
        ...$extra,
    ], $by ?? $test->admin);
}

/** A placed (passed) order of 20 chalk at ₹5 and 10 copies at ₹30 - ₹400, under the limit. */
function inventoryOrderPassed($test): PurchaseOrder
{
    $order = inventoryOrderDraft($test, [
        ['item_variant_id' => $test->chalk->id, 'qty' => '20', 'rate' => '5'],
        ['item_variant_id' => $test->copy->id, 'qty' => '10', 'rate' => '30'],
    ], $test->keeper);

    return $test->orders->submit($order, $test->keeper);
}

/** Goods in against an order, through the service. */
function inventoryOrderReceive($test, PurchaseOrder $order, array $lines, ?int $vendorId = null): StockEntry
{
    return $test->orders->receive($order, [
        'entry_date' => now()->toDateString(),
        'store_id' => $test->store->id,
        'vendor_ledger_id' => $vendorId,
        'bill_no' => 'SS-1',
        'lines' => $lines,
    ], $test->keeper);
}

function inventoryOrderInStock(ItemVariant $variant, $store): string
{
    return app(StockService::class)->inStock($variant->id, $store->id);
}

// ------------------------------------------------------------ writing and placing

it('saves a draft with its number, lines, packs and total', function () {
    $order = inventoryOrderDraft($this, [
        ['item_variant_id' => $this->chalk->id, 'qty' => '2', 'unit_id' => $this->unit('box')->id, 'rate' => '45'],
        ['item_variant_id' => $this->copy->id, 'qty' => '10', 'rate' => '30.50'],
    ], $this->keeper, ['expected_on' => '2026-10-15', 'notes' => 'Deliver before 10 am']);

    expect($order->number)->toBe('ORD/2026-27/0001')
        ->and($order->status)->toBe(PurchaseOrder::DRAFT)
        ->and((string) $order->total_amount)->toBe('395.00')   // 2 x 45 + 10 x 30.50
        ->and($order->expected_on->toDateString())->toBe('2026-10-15')
        ->and($order->lines)->toHaveCount(2)
        ->and((string) $order->lines[0]->base_qty)->toBe('20.000')
        ->and((string) $order->lines[0]->factor)->toBe('10.000')
        ->and((string) $order->lines[1]->qty_received)->toBe('0.000');

    expect(inventoryOrderDraft($this, [['item_variant_id' => $this->copy->id, 'qty' => '1']])->number)->toBe('ORD/2026-27/0002');
});

it('refuses an order without a shop, without items, or for a date it should come before the order', function () {
    expect(fn () => $this->orders->save(null, ['order_date' => '2026-10-08', 'store_id' => $this->store->id, 'lines' => [['item_variant_id' => $this->copy->id, 'qty' => '1']]], $this->keeper))
        ->toThrow(ValidationException::class);
    expect(fn () => inventoryOrderDraft($this, []))->toThrow(ValidationException::class);
    expect(fn () => inventoryOrderDraft($this, [['item_variant_id' => $this->copy->id, 'qty' => '1']], null, ['expected_on' => '2026-10-01']))
        ->toThrow(ValidationException::class);
    expect(PurchaseOrder::query()->count())->toBe(0);
});

it('passes an order under the limit straight away, with nobody named as passing it', function () {
    $order = inventoryOrderPassed($this);

    expect($order->status)->toBe(PurchaseOrder::PASSED)
        ->and($order->approved_by)->toBeNull()
        ->and($order->submitted_by)->toBe($this->keeper->id);
});

it('makes an order above the limit wait, and only someone who may pass orders passes it', function () {
    $order = inventoryOrderDraft($this, [['item_variant_id' => $this->copy->id, 'qty' => '50', 'rate' => '30']], $this->keeper);   // ₹1,500
    $order = $this->orders->submit($order, $this->keeper);

    expect($order->status)->toBe(PurchaseOrder::WAITING)
        ->and($this->orders->waitingCount())->toBe(1);

    expect(fn () => $this->orders->pass($order, $this->keeper))->toThrow(DomainRefusal::class);
    expect(fn () => inventoryOrderReceive($this, $order, [['item_variant_id' => $this->copy->id, 'qty' => '5', 'rate' => '30']]))
        ->toThrow(DomainRefusal::class);

    $order = $this->orders->pass($order, $this->principal);
    expect($order->status)->toBe(PurchaseOrder::PASSED)
        ->and($order->approved_by)->toBe($this->principal->id)
        ->and($this->orders->waitingCount())->toBe(0);
});

it('passes an order above the limit at once when its writer may pass orders', function () {
    $order = inventoryOrderDraft($this, [['item_variant_id' => $this->copy->id, 'qty' => '50', 'rate' => '30']], $this->principal);
    $order = $this->orders->submit($order, $this->principal);

    expect($order->status)->toBe(PurchaseOrder::PASSED)
        ->and($order->approved_by)->toBe($this->principal->id);
});

it('refuses with a reason, and a refused order can be changed and placed again', function () {
    $order = $this->orders->submit(inventoryOrderDraft($this, [['item_variant_id' => $this->copy->id, 'qty' => '50', 'rate' => '30']], $this->keeper), $this->keeper);

    expect(fn () => $this->orders->refuse($order, '  ', $this->principal))->toThrow(DomainRefusal::class);

    $order = $this->orders->refuse($order, 'Too many - order 20', $this->principal);
    expect($order->status)->toBe(PurchaseOrder::REFUSED)
        ->and($order->refused_reason)->toBe('Too many - order 20');

    $order = $this->orders->save($order, [
        'order_date' => '2026-10-08', 'store_id' => $this->store->id, 'vendor_ledger_id' => $this->shop->id,
        'lines' => [['item_variant_id' => $this->copy->id, 'qty' => '20', 'rate' => '30']],
    ], $this->keeper);
    expect($order->status)->toBe(PurchaseOrder::DRAFT)
        ->and((string) $order->total_amount)->toBe('600.00')
        ->and($order->number)->toBe('ORD/2026-27/0001');

    expect($this->orders->submit($order, $this->keeper)->status)->toBe(PurchaseOrder::PASSED);
});

it('will not change an order once it is placed, and takes a waiting one back to a draft', function () {
    $passed = inventoryOrderPassed($this);
    expect(fn () => $this->orders->save($passed, [
        'order_date' => '2026-10-08', 'store_id' => $this->store->id, 'vendor_ledger_id' => $this->shop->id,
        'lines' => [['item_variant_id' => $this->copy->id, 'qty' => '1']],
    ], $this->keeper))->toThrow(DomainRefusal::class);

    $waiting = $this->orders->submit(inventoryOrderDraft($this, [['item_variant_id' => $this->copy->id, 'qty' => '50', 'rate' => '30']], $this->keeper), $this->keeper);
    expect($this->orders->takeBack($waiting, $this->keeper)->status)->toBe(PurchaseOrder::DRAFT);
});

it('needs the stock entry permission to write an order', function () {
    $accountant = $this->inventoryUser('accountant');

    expect(fn () => inventoryOrderDraft($this, [['item_variant_id' => $this->copy->id, 'qty' => '1']], $accountant))
        ->toThrow(DomainRefusal::class);
});

// ------------------------------------------------------------ goods in

it('ticks off goods as they come: some, then the rest, always from the order’s shop', function () {
    $order = $this->orders->markSent(inventoryOrderPassed($this), $this->keeper);
    expect($order->status)->toBe(PurchaseOrder::SENT);

    // Some came - the bill names another shop, the order's shop wins.
    $first = inventoryOrderReceive($this, $order, [
        ['item_variant_id' => $this->chalk->id, 'qty' => '12', 'rate' => '5'],
        ['item_variant_id' => $this->copy->id, 'qty' => '10', 'rate' => '30'],
    ], $this->otherShop->id);

    $order->refresh()->load('lines');
    expect($first->purchase_order_id)->toBe($order->id)
        ->and($first->vendor_ledger_id)->toBe($this->shop->id)
        ->and($order->status)->toBe(PurchaseOrder::PART_RECEIVED)
        ->and((string) $order->lines[0]->qty_received)->toBe('12.000')
        ->and($order->lines[0]->stillDue())->toBe('8.000')
        ->and($order->lines[1]->stillDue())->toBe('0.000')
        ->and(inventoryOrderInStock($this->chalk, $this->store))->toBe('12.000');

    $due = $this->orders->outstanding($order);
    expect($due)->toHaveCount(1)
        ->and($due[0]['line']->item_variant_id)->toBe($this->chalk->id)
        ->and($due[0]['due'])->toBe('8.000');

    // The rest.
    inventoryOrderReceive($this, $order, [['item_variant_id' => $this->chalk->id, 'qty' => '8', 'rate' => '5']]);
    $order->refresh();
    expect($order->status)->toBe(PurchaseOrder::RECEIVED)
        ->and($order->received_at)->not->toBeNull()
        ->and($this->orders->outstanding($order))->toBe([]);

    // Nothing more comes in against it.
    expect(fn () => inventoryOrderReceive($this, $order, [['item_variant_id' => $this->chalk->id, 'qty' => '1', 'rate' => '5']]))
        ->toThrow(DomainRefusal::class);
});

it('counts goods in packs against the order in its own unit', function () {
    $order = $this->orders->submit(inventoryOrderDraft($this, [
        ['item_variant_id' => $this->chalk->id, 'qty' => '3', 'unit_id' => $this->unit('box')->id, 'rate' => '40'],
    ], $this->keeper), $this->keeper);

    // 15 pieces came - one and a half boxes.
    inventoryOrderReceive($this, $order, [['item_variant_id' => $this->chalk->id, 'qty' => '15', 'rate' => '4']]);

    $line = $order->refresh()->lines()->first();
    expect((string) $line->qty_received)->toBe('1.500')
        ->and($line->stillDue())->toBe('1.500')
        ->and($order->status)->toBe(PurchaseOrder::PART_RECEIVED);
});

it('fills two lines of one size in order, the last taking anything extra', function () {
    $order = $this->orders->submit(inventoryOrderDraft($this, [
        ['item_variant_id' => $this->copy->id, 'qty' => '5', 'rate' => '30'],
        ['item_variant_id' => $this->copy->id, 'qty' => '5', 'rate' => '31'],
    ], $this->keeper), $this->keeper);

    inventoryOrderReceive($this, $order, [['item_variant_id' => $this->copy->id, 'qty' => '12', 'rate' => '30']]);

    $lines = $order->refresh()->lines()->get();
    expect((string) $lines[0]->qty_received)->toBe('5.000')
        ->and((string) $lines[1]->qty_received)->toBe('7.000')
        ->and($order->status)->toBe(PurchaseOrder::RECEIVED);
});

it('takes the goods off the order again when their Stock in is corrected', function () {
    $order = $this->orders->markSent(inventoryOrderPassed($this), $this->keeper);
    $entry = inventoryOrderReceive($this, $order, [['item_variant_id' => $this->chalk->id, 'qty' => '20', 'rate' => '5']]);
    expect($order->refresh()->status)->toBe(PurchaseOrder::PART_RECEIVED);

    app(StockService::class)->reverse($entry, 'Wrong bill', $this->admin);

    $order->refresh();
    expect($order->status)->toBe(PurchaseOrder::SENT)
        ->and((string) $order->lines()->first()->qty_received)->toBe('0.000');
});

it('cancels with a reason, and nothing comes in against a cancelled or draft order', function () {
    $draft = inventoryOrderDraft($this, [['item_variant_id' => $this->copy->id, 'qty' => '1', 'rate' => '30']]);
    expect(fn () => inventoryOrderReceive($this, $draft, [['item_variant_id' => $this->copy->id, 'qty' => '1', 'rate' => '30']]))
        ->toThrow(DomainRefusal::class);

    $order = inventoryOrderPassed($this);
    expect(fn () => $this->orders->cancel($order, '', $this->keeper))->toThrow(DomainRefusal::class);

    $order = $this->orders->cancel($order, 'Bought elsewhere', $this->keeper);
    expect($order->status)->toBe(PurchaseOrder::CANCELLED)
        ->and($order->cancel_reason)->toBe('Bought elsewhere');

    expect(fn () => inventoryOrderReceive($this, $order, [['item_variant_id' => $this->copy->id, 'qty' => '1', 'rate' => '30']]))
        ->toThrow(DomainRefusal::class);
    expect(fn () => $this->orders->cancel($order, 'Again', $this->keeper))->toThrow(DomainRefusal::class);
});

// ------------------------------------------------------------ "Order these"

it('suggests the sizes running low, enough to reach twice their remind-me-below number', function () {
    $this->receive($this->chalk, '4', '5');   // remind below 10, holds 4 -> order 16

    $suggested = $this->orders->suggest('low', $this->store->id);

    expect($suggested['store_id'])->toBe($this->store->id)
        ->and($suggested['lines'])->toBe([['item_id' => $this->chalk->item_id, 'item_variant_id' => $this->chalk->id, 'qty' => '16']]);
});

// ------------------------------------------------------------ the screen

it('writes and places an order from the drawer, in easy words', function () {
    $this->actingAs($this->keeper);

    Livewire::test(PurchaseOrders::class)
        ->assertSee('Orders to shops')
        ->assertDontSee('Purchase order')
        ->assertDontSee('Vendor')
        ->call('start')
        ->assertSet('showForm', true)
        ->assertSee('Order to a shop')
        ->set('form.vendor_ledger_id', (string) $this->shop->id)
        ->call('pickItem', $this->copy->id)
        ->set('lines.0.qty', '10')
        ->set('lines.0.rate', '30')
        ->assertSee('Place the order')
        ->call('savePlace')
        ->assertHasNoErrors()
        ->assertDispatched('toast')
        ->assertSet('showForm', false)
        ->assertSee('ORD/2026-27/0001')
        ->assertSee('Passed - not sent yet');

    $order = PurchaseOrder::query()->sole();
    expect($order->status)->toBe(PurchaseOrder::PASSED)
        ->and((string) $order->total_amount)->toBe('300.00');
});

it('says beforehand that a big order will wait to be passed, and lists it under the waiting filter', function () {
    $this->actingAs($this->keeper);

    Livewire::test(PurchaseOrders::class)
        ->call('start')
        ->set('form.vendor_ledger_id', (string) $this->shop->id)
        ->call('pickItem', $this->copy->id)
        ->set('lines.0.qty', '50')
        ->set('lines.0.rate', '30')
        ->assertSee('Send to be passed')
        ->call('savePlace')
        ->assertHasNoErrors()
        ->set('status', PurchaseOrder::WAITING)
        ->assertSee('ORD/2026-27/0001')
        ->assertSee('Waiting to be passed');
});

it('shows the shop error on the box and saves nothing', function () {
    $this->actingAs($this->keeper);

    Livewire::test(PurchaseOrders::class)
        ->call('start')
        ->call('pickItem', $this->copy->id)
        ->set('lines.0.qty', '1')
        ->call('saveDraft')
        ->assertHasErrors(['form.vendor_ledger_id'])
        ->assertSet('showForm', true);

    expect(PurchaseOrder::query()->count())->toBe(0);
});

it('lets the principal pass and refuse from the order drawer, never the store keeper', function () {
    $order = $this->orders->submit(inventoryOrderDraft($this, [['item_variant_id' => $this->copy->id, 'qty' => '50', 'rate' => '30']], $this->keeper), $this->keeper);

    $this->actingAs($this->keeper);
    Livewire::test(PurchaseOrders::class)
        ->call('show', $order->id)
        ->assertDontSee('order-view-pass')
        ->call('pass')
        ->assertForbidden();

    $this->actingAs($this->principal);
    Livewire::test(PurchaseOrders::class)
        ->call('show', $order->id)
        ->call('ask', 'refuse')
        ->call('refuse')
        ->assertHasErrors(['reason'])
        ->set('reason', 'Not needed now')
        ->call('refuse')
        ->assertHasNoErrors()
        ->assertSee('Refused');

    expect($order->refresh()->status)->toBe(PurchaseOrder::REFUSED);
});

it('opens a new order filled from Running low', function () {
    $this->receive($this->chalk, '4', '5');
    $this->actingAs($this->keeper);

    Livewire::withQueryParams(['from' => 'low', 'store' => (string) $this->store->id])
        ->test(PurchaseOrders::class)
        ->assertSet('showForm', true)
        ->assertSet('form.store_id', (string) $this->store->id)
        ->assertSet('lines.0.item_variant_id', $this->chalk->id)
        ->assertSet('lines.0.qty', '16')
        ->assertSet('lines.0.rate', '5.00');   // the last purchase
});

it('shows “Order these” on the Stock page’s running low list and on What to order', function () {
    $this->receive($this->chalk, '4', '5');
    $this->actingAs($this->keeper);

    $this->get(route('inventory.stock', ['low' => 1]))->assertOk()->assertSee('Order these');
    $this->get(route('inventory.stock'))->assertOk()->assertDontSee('Order these');
});

it('opens Stock in from “Got the goods” with what is still to come, and ticks it off', function () {
    $order = inventoryOrderPassed($this);
    inventoryOrderReceive($this, $order, [['item_variant_id' => $this->copy->id, 'qty' => '4', 'rate' => '30']]);
    $this->actingAs($this->keeper);

    Livewire::withQueryParams(['order' => (string) $order->id])
        ->test(StockIn::class)
        ->assertSet('showForm', true)
        ->assertSet('orderId', $order->id)
        ->assertSet('form.vendor_ledger_id', (string) $this->shop->id)
        ->assertSee($order->number)
        ->assertSet('lines.0.item_variant_id', $this->chalk->id)
        ->assertSet('lines.0.qty', '20')
        ->assertSet('lines.0.rate', '5.00')
        ->assertSet('lines.1.qty', '6')
        ->set('lines.0.qty', '20')
        ->set('lines.1.qty', '6')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('orderId', null);

    expect($order->refresh()->status)->toBe(PurchaseOrder::RECEIVED)
        ->and(StockEntry::query()->where('purchase_order_id', $order->id)->count())->toBe(2);
});

it('will not open Stock in against a draft order', function () {
    $draft = inventoryOrderDraft($this, [['item_variant_id' => $this->copy->id, 'qty' => '1', 'rate' => '30']]);
    $this->actingAs($this->keeper);

    Livewire::withQueryParams(['order' => (string) $draft->id])
        ->test(StockIn::class)
        ->assertSet('showForm', false)
        ->assertSet('orderId', null)
        ->assertDispatched('toast');
});

it('keeps the page and the printed order to those allowed', function () {
    $order = inventoryOrderPassed($this);

    $this->actingAs($this->inventoryUser('accountant'));
    $this->get(route('inventory.orders'))->assertForbidden();

    $this->actingAs($this->inventoryUser('teacher'));
    $this->get(route('inventory.orders.pdf', $order))->assertForbidden();

    $this->actingAs($this->keeper);
    $this->get(route('inventory.orders'))->assertOk()->assertSee($order->number);
    $response = $this->get(route('inventory.orders.pdf', $order));
    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('pdf');
});
