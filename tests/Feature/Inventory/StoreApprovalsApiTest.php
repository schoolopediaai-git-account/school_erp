<?php

use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockRequest;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\PurchaseOrderService;
use App\Services\Inventory\StockCountService;
use App\Services\Inventory\StockRequestService;
use App\Services\Inventory\StockService;
use App\Support\Access\Abilities;
use App\Support\Access\AppCatalogue;
use App\Support\Access\RoleAbilities;
use App\Support\License\LicenseModules;
use Illuminate\Support\Carbon;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SetsUpInventory;

/*
| The store's approvals on the phone (owner, 2026-12-13):
| GET /api/v1/inventory/approvals - orders, requests, write-offs and counts
| waiting, a section null without its ability - and the actions on each,
| through the website's own service methods: pass / refuse an order, give /
| refuse a request, approve / reject a write-off or a count. 422 with a plain
| sentence when a rule says no.
*/

uses(SetsUpInventory::class);

afterEach(fn () => License::fake());

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();

    $this->keeper = $this->inventoryUser('store_keeper');
    $this->principal = $this->inventoryUser('principal');
    $this->teacher = User::factory()->create(['role_id' => Role::query()->where('code', 'teacher')->value('id')]);
    Staff::factory()->create(['user_id' => $this->teacher->id, 'first_name' => 'Asha', 'last_name' => 'Verma', 'department_code' => 'SCIENCE']);
    $this->teacher = $this->teacher->fresh();

    $this->shop = app(VendorService::class)->createVendor(['name' => 'Sharma Stationers']);
    $this->chalk = $this->variant($this->item('Chalk'));
    $this->beaker = $this->variant($this->item('Beaker'));
    $this->shirt = $this->item('Shirt', ['sizes' => ['28', '30']]);
    $this->receive($this->chalk, '20', '10');
    $this->receive($this->beaker, '10', '100');

    InventorySetting::current()->update(['order_approval_limit' => '1000.00', 'writeoff_approval_limit' => '100', 'staff_requests' => true]);
    app(RoleAbilities::class)->forget();
});

function approvalsAs(User $user): void
{
    app(RoleAbilities::class)->forget();
    Sanctum::actingAs($user, Abilities::for($user));
}

function approvalsOrder(object $test): PurchaseOrder
{
    $orders = app(PurchaseOrderService::class);
    $order = $orders->save(null, [
        'order_date' => now()->toDateString(), 'store_id' => $test->store->id, 'vendor_ledger_id' => $test->shop->id,
        'notes' => 'Before the exams',
        'lines' => [['item_variant_id' => $test->chalk->id, 'qty' => '300', 'rate' => '5']],
    ], $test->keeper);

    return $orders->submit($order, $test->keeper);
}

function approvalsAsk(object $test, array $lines): StockRequest
{
    return app(StockRequestService::class)->ask(['lines' => $lines, 'needed_by' => '2026-10-10', 'note' => 'For the lab'], $test->teacher);
}

function approvalsWriteOff(object $test, string $qty = '3'): StockEntry
{
    return app(StockService::class)->writeOff([
        'entry_date' => now()->toDateString(), 'store_id' => $test->store->id,
        'lines' => [['item_variant_id' => $test->beaker->id, 'qty' => $qty, 'reason_code' => 'BROKEN']],
    ], $test->keeper);
}

function approvalsCount(object $test): StockCount
{
    $counts = app(StockCountService::class);
    $count = $counts->startCount($test->store->id, $test->keeper);
    $counts->saveCountLines($count, [['item_variant_id' => $test->chalk->id, 'counted_qty' => '17', 'reason' => 'Used, not entered']], $test->keeper);

    return $counts->submit($count, $test->keeper);
}

// ------------------------------------------------------------ the list

it('lists every kind waiting for the principal, in the agreed shape', function () {
    $order = approvalsOrder($this);
    $request = approvalsAsk($this, [['item_id' => $this->chalk->item_id, 'qty' => '5']]);
    $entry = approvalsWriteOff($this);
    $count = approvalsCount($this);

    approvalsAs($this->principal);
    $data = $this->getJson('/api/v1/inventory/approvals')->assertOk()->json('data');

    expect(array_keys($data))->toBe(['orders', 'requests', 'write_offs', 'counts'])
        ->and($data['orders'][0])->toMatchArray([
            'id' => $order->id, 'kind' => 'order', 'title' => 'Order to Sharma Stationers',
            'amount' => 1500.0, 'store' => 'Main store', 'note' => 'Before the exams', 'can_approve' => true, 'can_refuse' => true,
        ])
        ->and($data['orders'][0]['by'])->toMatchArray(['id' => $this->keeper->id, 'name' => $this->keeper->name])
        ->and($data['orders'][0]['lines'][0])->toMatchArray(['item' => 'Chalk', 'size' => null, 'qty' => 300.0, 'unit' => 'pcs', 'rate' => 5.0, 'amount' => 1500.0, 'in_stock' => 20.0])
        ->and($data['requests'][0])->toMatchArray(['id' => $request->id, 'kind' => 'request', 'title' => 'Asha Verma asked for 1 item', 'needed_by' => '2026-10-10', 'note' => 'For the lab', 'amount' => null])
        ->and($data['requests'][0]['lines'][0])->toHaveKey('line_id')->toMatchArray(['item' => 'Chalk', 'qty' => 5.0, 'in_stock' => 20.0])
        ->and($data['write_offs'][0])->toMatchArray(['id' => $entry->id, 'kind' => 'write_off', 'title' => 'Write-off: 1 item', 'amount' => 300.0])
        ->and($data['counts'][0])->toMatchArray(['id' => $count->id, 'kind' => 'count', 'title' => 'Stock count: Main store'])
        ->and($data['counts'][0]['lines'][0])->toMatchArray(['item' => 'Chalk', 'qty' => 17.0, 'in_stock' => 20.0])
        ->and($data['orders'][0]['at'])->toBeString();
});

it('gives null for the sections the token may not act on, and refuses a token with neither', function () {
    approvalsOrder($this);
    approvalsAsk($this, [['item_id' => $this->chalk->item_id, 'qty' => '5']]);

    approvalsAs($this->keeper);
    $data = $this->getJson('/api/v1/inventory/approvals')->assertOk()->json('data');
    expect($data['orders'])->toBeNull()->and($data['write_offs'])->toBeNull()->and($data['counts'])->toBeNull()
        ->and($data['requests'])->toHaveCount(1);

    approvalsAs($this->teacher);
    $this->getJson('/api/v1/inventory/approvals')->assertForbidden()->assertJsonPath('code', 'missing_ability');
});

it('answers module_disabled with the inventory module off', function () {
    License::fake(new LicenseState(reason: null, modules: array_values(array_diff(LicenseModules::CODES, ['inventory'])), catalogue: LicenseModules::CODES));
    app(License::class)->forget();

    approvalsAs($this->principal);
    $this->getJson('/api/v1/inventory/approvals')->assertForbidden()->assertJsonPath('code', 'module_disabled');
});

// ------------------------------------------------------------ orders

it('passes and refuses an order, and says so plainly when it is no longer waiting', function () {
    $order = approvalsOrder($this);
    approvalsAs($this->principal);

    $this->postJson("/api/v1/inventory/approvals/orders/{$order->id}/pass")->assertOk()
        ->assertJsonPath('data.id', $order->id)->assertJsonPath('data.can_approve', false);
    expect($order->fresh()->status)->toBe(PurchaseOrder::PASSED);

    $this->postJson("/api/v1/inventory/approvals/orders/{$order->id}/pass")->assertStatus(422)->assertJsonPath('code', 'domain_refusal');

    $other = approvalsOrder($this);
    $this->postJson("/api/v1/inventory/approvals/orders/{$other->id}/refuse")->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/inventory/approvals/orders/{$other->id}/refuse", ['reason' => 'Too dear'])->assertOk();
    expect($other->fresh())->status->toBe(PurchaseOrder::REFUSED)->refused_reason->toBe('Too dear');
});

it('keeps a store keeper from passing an order', function () {
    $order = approvalsOrder($this);
    approvalsAs($this->keeper);

    $this->postJson("/api/v1/inventory/approvals/orders/{$order->id}/pass")->assertForbidden();
    expect($order->fresh()->status)->toBe(PurchaseOrder::WAITING);
});

// ------------------------------------------------------------ requests

it('gives everything still to give by default, and part when lines are named', function () {
    $request = approvalsAsk($this, [['item_id' => $this->chalk->item_id, 'qty' => '5'], ['item_id' => $this->beaker->item_id, 'qty' => '2']]);
    approvalsAs($this->keeper);
    $chalkLine = $request->lines->firstWhere('item_id', $this->chalk->item_id);

    $this->postJson("/api/v1/inventory/approvals/requests/{$request->id}/give", ['lines' => [['line_id' => $chalkLine->id, 'qty' => 2]]])
        ->assertOk()->assertJsonPath('data.can_approve', true);
    expect($request->fresh()->status)->toBe(StockRequest::PART_GIVEN);

    $this->postJson("/api/v1/inventory/approvals/requests/{$request->id}/give")->assertOk()->assertJsonPath('data.can_approve', false);
    expect($request->fresh()->status)->toBe(StockRequest::GIVEN)
        ->and(app(StockService::class)->inStock($this->chalk->id, $this->store->id))->toBe('15.000')
        ->and(app(StockService::class)->inStock($this->beaker->id, $this->store->id))->toBe('8.000');
});

it('refuses a give that needs a size, or more than is left, or more than the store has', function () {
    $request = approvalsAsk($this, [['item_id' => $this->shirt->id, 'qty' => '1']]);
    approvalsAs($this->keeper);

    $this->postJson("/api/v1/inventory/approvals/requests/{$request->id}/give")->assertStatus(422)
        ->assertJsonPath('code', 'domain_refusal')->assertJsonFragment(['message' => 'Choose the size on the website: Shirt comes in more than one size.']);

    $big = approvalsAsk($this, [['item_id' => $this->chalk->item_id, 'qty' => '50']]);
    $line = $big->lines->first();
    $this->postJson("/api/v1/inventory/approvals/requests/{$big->id}/give", ['lines' => [['line_id' => $line->id, 'qty' => 60]]])->assertStatus(422);
    $this->postJson("/api/v1/inventory/approvals/requests/{$big->id}/give")->assertStatus(422);
    expect($big->fresh()->status)->toBe(StockRequest::WAITING);
});

it('refuses a request with a reason, and keeps it from a token without inventory.entry', function () {
    $request = approvalsAsk($this, [['item_id' => $this->chalk->item_id, 'qty' => '5']]);

    approvalsAs($this->keeper);
    $this->postJson("/api/v1/inventory/approvals/requests/{$request->id}/refuse", ['reason' => 'Out of stock'])->assertOk()
        ->assertJsonPath('data.kind', 'request')->assertJsonPath('data.can_refuse', false);
    expect($request->fresh()->status)->toBe(StockRequest::REFUSED);

    $another = approvalsAsk($this, [['item_id' => $this->chalk->item_id, 'qty' => '1']]);
    approvalsAs($this->teacher);
    $this->postJson("/api/v1/inventory/approvals/requests/{$another->id}/refuse", ['reason' => 'x'])->assertForbidden();
});

// ------------------------------------------------------------ write-offs and counts

it('approves and rejects a write-off, and 422s when the stock is gone', function () {
    $entry = approvalsWriteOff($this);
    approvalsAs($this->principal);

    $this->postJson("/api/v1/inventory/approvals/write-offs/{$entry->id}/approve")->assertOk()->assertJsonPath('data.kind', 'write_off');
    expect($entry->fresh()->status)->toBe(StockEntry::POSTED);

    $second = approvalsWriteOff($this, '5');
    $this->postJson("/api/v1/inventory/approvals/write-offs/{$second->id}/reject")->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/inventory/approvals/write-offs/{$second->id}/reject", ['reason' => 'Count again'])->assertOk();
    expect($second->fresh()->status)->toBe(StockEntry::REJECTED);

    // The stock goes elsewhere before the write-off is passed.
    $third = approvalsWriteOff($this, '7');
    $this->issue($this->beaker, '7');
    $this->postJson("/api/v1/inventory/approvals/write-offs/{$third->id}/approve")->assertStatus(422)->assertJsonPath('code', 'domain_refusal');

    // Any other entry is not a write-off.
    $stockIn = StockEntry::query()->where('type', StockEntry::RECEIVE)->firstOrFail();
    $this->postJson("/api/v1/inventory/approvals/write-offs/{$stockIn->id}/approve")->assertNotFound();
});

it('approves and rejects a stock count', function () {
    $count = approvalsCount($this);
    approvalsAs($this->principal);

    $this->postJson("/api/v1/inventory/approvals/counts/{$count->id}/approve")->assertOk()->assertJsonPath('data.can_approve', false);
    expect($count->fresh()->status)->toBe(StockCount::APPROVED)
        ->and(app(StockService::class)->inStock($this->chalk->id, $this->store->id))->toBe('17.000');

    $again = approvalsCount($this);
    $this->postJson("/api/v1/inventory/approvals/counts/{$again->id}/reject", ['reason' => 'Count again'])->assertOk();
    expect($again->fresh()->status)->toBe(StockCount::REJECTED);
    $this->postJson("/api/v1/inventory/approvals/counts/{$again->id}/approve")->assertStatus(422);
});

// ------------------------------------------------------------ permissions

it('offers both ticks on the School ERP and the Mobile app tabs, and /auth/me carries them', function () {
    $web = collect(Abilities::catalogue(false))->flatten(1)->pluck('ability')->all();
    $app = collect(AppCatalogue::app(Abilities::catalogue(false), false))->flatten(1)->pluck('ability')->all();

    expect($web)->toContain('inventory.approve', 'inventory.entry')
        ->and($app)->toContain('inventory.approve', 'inventory.entry', 'dashboard.store-waiting');

    approvalsAs($this->principal);
    expect($this->getJson('/api/v1/auth/me')->assertOk()->json('data.abilities'))
        ->toContain('inventory.approve', 'inventory.entry');
});
