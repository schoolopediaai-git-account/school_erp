<?php

use App\Jobs\SendPushMessages;
use App\Livewire\Dashboard;
use App\Livewire\Inventory\Requests;
use App\Models\Device;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockRequest;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Notifications\InventoryApprovalWaiting;
use App\Notifications\PurchaseOrderWaiting;
use App\Notifications\StockRequestAsked;
use App\Notifications\StockRequestDecided;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\PurchaseOrderService;
use App\Services\Inventory\StockCountService;
use App\Services\Inventory\StockRequestService;
use App\Services\Inventory\StockService;
use App\Services\Inventory\StoreWaitingService;
use App\Support\Access\Abilities;
use App\Support\Access\AppCatalogue;
use App\Support\Access\RoleAbilities;
use App\Support\Dashboard\DashboardSections;
use App\Support\License\LicenseModules;
use App\Support\Push\Push;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| The store's waiting things reach the people who can act (owner,
| 2026-12-13): an order to a shop waiting to be passed, items asked for, a
| damaged or lost entry above the limit and a stock count - on the bell and
| the phone (never to whoever caused it), and on the dashboard card "Store:
| waiting for you", web and app, each part only with its ability. Nothing
| with the licence's inventory module off.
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
    $this->receive($this->chalk, '20', '10');
    $this->receive($this->beaker, '10', '100');

    InventorySetting::current()->update(['order_approval_limit' => '1000.00', 'writeoff_approval_limit' => '100', 'staff_requests' => true]);
    app(RoleAbilities::class)->forget();
});

function storeWaitingOrder(object $test, string $qty = '300', ?User $by = null): PurchaseOrder
{
    $orders = app(PurchaseOrderService::class);
    $order = $orders->save(null, [
        'order_date' => now()->toDateString(), 'store_id' => $test->store->id, 'vendor_ledger_id' => $test->shop->id,
        'lines' => [['item_variant_id' => $test->chalk->id, 'qty' => $qty, 'rate' => '5']],
    ], $by ?? $test->keeper);

    return $orders->submit($order, $by ?? $test->keeper);
}

function storeWaitingAsk(object $test, array $more = []): StockRequest
{
    return app(StockRequestService::class)->ask([
        'lines' => [['item_id' => $test->chalk->item_id, 'qty' => '5'], ['item_id' => $test->beaker->item_id, 'qty' => '1']],
        ...$more,
    ], $test->teacher);
}

function storeWaitingLicence(bool $inventory): void
{
    License::fake(new LicenseState(
        reason: null,
        modules: $inventory ? LicenseModules::CODES : array_values(array_diff(LicenseModules::CODES, ['inventory'])),
        catalogue: LicenseModules::CODES,
    ));
    app(License::class)->forget();
    app(RoleAbilities::class)->forget();
}

// ------------------------------------------------------------ notifications

it('tells everybody who may pass an order that it waits - never the one who placed it', function () {
    Notification::fake();
    $blocked = $this->inventoryUser('principal');
    $blocked->forceFill(['blocked_at' => now()])->save();

    $order = storeWaitingOrder($this);

    expect($order->status)->toBe('waiting');
    Notification::assertSentTo([$this->admin, $this->principal], PurchaseOrderWaiting::class, function (PurchaseOrderWaiting $n, array $channels, User $to) use ($order) {
        $data = $n->toDatabase($to);

        return $data['kind'] === 'inventory.order.waiting'
            && $data['title'] === 'Order to Sharma Stationers for ₹1,500.00 is waiting for you to pass it'
            && str_contains($data['body'], 'placed by '.$this->keeper->name)
            && $data['url'] === route('inventory.orders', ['open' => $order->id], false)
            && $data['purchase_order_id'] === $order->id
            && $n->toFcm($to)['route'] === '/home'
            && $n->toFcm($to)['type'] === 'inventory.order.waiting';
    });
    Notification::assertNotSentTo([$this->keeper, $this->teacher, $blocked], PurchaseOrderWaiting::class);
});

it('says nothing for an order passed at once', function () {
    Notification::fake();

    expect(storeWaitingOrder($this, '10')->status)->toBe('passed');
    Notification::assertNothingSent();
});

it('tells an approver without Stock in / Stock out too - orders are passed on the app - with no web link on the card', function () {
    Notification::fake();
    // A role with "Pass or refuse store entries" but not "Stock in / Stock out".
    $role = Role::query()->create(['code' => 'store_head', 'name' => 'Store head', 'scope' => 'staff', 'abilities_configured_at' => now()]);
    $role->abilities()->createMany([['ability' => 'inventory.view'], ['ability' => 'inventory.approve']]);
    $head = User::factory()->create(['role_id' => $role->id]);
    app(RoleAbilities::class)->forget();

    storeWaitingOrder($this);
    Notification::assertSentTo($head, PurchaseOrderWaiting::class);

    $summary = app(StoreWaitingService::class)->summary(fn (string $a) => Abilities::allows($head, $a));
    expect($summary['orders']['count'])->toBe(1)
        ->and($summary['orders']['oldest'][0]['url'])->toBeNull()
        ->and($summary)->not->toHaveKey('requests');

    app(StockService::class)->writeOff([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->beaker->id, 'qty' => '3', 'reason_code' => 'BROKEN']],
    ], $this->keeper);
    Notification::assertSentTo($head, InventoryApprovalWaiting::class);
});

it('tells whoever may give items that somebody asked - never the asker', function () {
    Notification::fake();

    $request = storeWaitingAsk($this, ['needed_by' => '2026-10-10']);

    Notification::assertSentTo([$this->admin, $this->principal, $this->keeper], StockRequestAsked::class, function (StockRequestAsked $n, array $channels, User $to) use ($request) {
        $data = $n->toDatabase($to);

        return $data['kind'] === 'inventory.request.asked'
            && $data['title'] === 'Asha Verma asked for 2 items (needed by 10/10/2026)'
            && str_contains($data['body'], $request->number)
            && str_contains($data['body'], 'Chalk')
            && $data['url'] === route('inventory.requests', ['give' => $request->id], false)
            && $data['stock_request_id'] === $request->id
            && $n->toFcm($to)['type'] === 'inventory.request.asked';
    });
    Notification::assertNotSentTo($this->teacher, StockRequestAsked::class);
});

it('tells the asker the answer, with a push that opens Ask the store on the app', function () {
    $request = storeWaitingAsk($this);
    Notification::fake();

    app(StockRequestService::class)->refuse($request, 'None left this term', $this->keeper);

    Notification::assertSentTo($this->teacher, StockRequestDecided::class, function (StockRequestDecided $n, array $channels, User $to) use ($request) {
        $push = $n->toFcm($to);

        return $n->toDatabase($to)['kind'] === 'inventory.request'
            && $push['type'] === 'inventory.request.decided'
            && $push['route'] === '/my-asks'
            && $push['id'] === (string) $request->id
            && $push['title'] === 'The store could not give your items'
            && str_contains($push['body'], 'None left this term');
    });
});

it('tells the approvers of a write-off above the limit and of a stock count, never the one who entered it', function () {
    Notification::fake();

    $entry = app(StockService::class)->writeOff([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->beaker->id, 'qty' => '3', 'reason_code' => 'BROKEN']],
    ], $this->keeper);

    expect($entry->status)->toBe('pending');
    Notification::assertSentTo([$this->admin, $this->principal], InventoryApprovalWaiting::class, function (InventoryApprovalWaiting $n, array $channels, User $to) use ($entry) {
        $data = $n->toDatabase($to);

        return $data['kind'] === 'inventory.approval.waiting'
            && $data['what'] === 'writeoff'
            && $data['stock_entry_id'] === $entry->id
            && $data['title'] === 'Damaged or lost entry for ₹300.00 is waiting for you to pass it'
            && $data['url'] === route('inventory.approvals', ['open' => 'entry-'.$entry->id], false);
    });
    Notification::assertNotSentTo($this->keeper, InventoryApprovalWaiting::class);

    $counts = app(StockCountService::class);
    $count = $counts->startCount($this->store->id, $this->keeper);
    $counts->saveCountLines($count, [['item_variant_id' => $this->chalk->id, 'counted_qty' => '19', 'reason' => 'Lost']], $this->keeper);
    $counts->submit($count, $this->keeper);

    Notification::assertSentTo($this->principal, InventoryApprovalWaiting::class, fn (InventoryApprovalWaiting $n, array $c, User $to) => $n->toDatabase($to)['what'] === 'count'
        && $n->toDatabase($to)['stock_count_id'] === $count->id
        && $n->toDatabase($to)['title'] === 'Stock count of Main store is waiting for you to pass it'
        && str_contains($n->toDatabase($to)['body'], '1 item counted differently'));
    Notification::assertSentToTimes($this->keeper, InventoryApprovalWaiting::class, 0);
});

it('writes a real bell row, and sends nothing with the inventory module off', function () {
    storeWaitingOrder($this);
    expect($this->principal->notifications()->where('type', PurchaseOrderWaiting::class)->count())->toBe(1);

    Notification::fake();
    storeWaitingLicence(false);

    expect(app(StoreWaitingService::class)->holders([StoreWaitingService::APPROVE]))->toBeEmpty();
    app(StoreWaitingService::class)->orderWaiting(PurchaseOrder::query()->firstOrFail());
    Notification::assertNothingSent();
});

it('pushes to the phone of whoever has the app, opening the app’s home', function () {
    $key = storage_path('framework/testing-store-waiting-push-key.json');
    @mkdir(dirname($key), 0777, true);
    file_put_contents($key, json_encode(['project_id' => 'store-test']));
    config(['push.enabled' => true, 'push.project_id' => 'store-test', 'firebase.projects.app.credentials' => $key]);
    Push::forget();
    Device::create(['user_id' => $this->keeper->id, 'token' => 'store-tok-keeper', 'platform' => 'android']);
    Bus::fake();

    try {
        $request = storeWaitingAsk($this, ['needed_by' => '2026-10-10']);

        $messages = collect(Bus::dispatchedSync(SendPushMessages::class))->flatMap(fn ($job) => $job->messages);
        expect($messages)->toHaveCount(1)
            ->and($messages->first())->toMatchArray([
                'user_id' => $this->keeper->id, 'title' => 'Items asked for',
                'body' => 'Asha Verma asked for 2 items (needed by 10/10/2026).',
                'route' => '/home', 'type' => 'inventory.request.asked', 'id' => (string) $request->id,
            ]);
    } finally {
        @unlink($key);
        Push::forget();
    }
});

// ------------------------------------------------------------ dashboard

it('counts what waits, each part only with its ability', function () {
    $order = storeWaitingOrder($this);
    $request = storeWaitingAsk($this);
    app(StockService::class)->writeOff([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->beaker->id, 'qty' => '3', 'reason_code' => 'BROKEN']],
    ], $this->keeper);

    $service = app(StoreWaitingService::class);
    $all = $service->summary(fn () => true);

    expect($all['total'])->toBe(3)
        ->and($all['orders']['count'])->toBe(1)
        ->and($all['orders']['oldest'][0])->toMatchArray(['id' => $order->id, 'shop' => 'Sharma Stationers', 'amount' => '1500.00', 'by' => $this->keeper->name])
        ->and($all['requests']['count'])->toBe(1)
        ->and($all['requests']['oldest'][0])->toMatchArray(['id' => $request->id, 'by' => 'Asha Verma', 'items' => 2])
        ->and($all['approvals']['count'])->toBe(1)
        ->and($all['approvals']['oldest'][0])->toMatchArray(['kind' => 'writeoff', 'amount' => '300.00']);

    $giveOnly = $service->summary(fn (string $a) => $a === StoreWaitingService::GIVE);
    expect($giveOnly)->toHaveKeys(['requests', 'total'])->not->toHaveKeys(['orders', 'approvals'])
        ->and($giveOnly['total'])->toBe(1);

    // Refused, a request no longer waits.
    app(StockRequestService::class)->refuse($request, 'Out of stock', $this->keeper);
    expect($service->summary(fn () => true)['requests']['count'])->toBe(0);
});

it('puts the card on the principal’s dashboard with every part, linking each row', function () {
    $order = storeWaitingOrder($this);
    $request = storeWaitingAsk($this);
    $this->actingAs($this->principal);

    Livewire::test(Dashboard::class)
        ->assertSeeHtml('data-section="dashboard.store-waiting"')
        ->assertSee('Store: waiting for you')
        ->assertSeeHtml('data-store-waiting="orders"')
        ->assertSeeHtml('data-store-waiting="requests"')
        ->assertSeeHtml('data-store-waiting="approvals"')
        ->assertSee('Sharma Stationers')
        ->assertSee('Asha Verma')
        ->assertSee('Nothing waiting')
        ->assertSeeHtml(e(route('inventory.orders', ['open' => $order->id])))
        ->assertSeeHtml(e(route('inventory.requests', ['give' => $request->id])));
});

it('shows a store keeper only the items asked for, and a teacher no card', function () {
    storeWaitingOrder($this);
    storeWaitingAsk($this);

    $this->actingAs($this->keeper);
    expect(DashboardSections::visible($this->keeper))->toContain('dashboard.store-waiting');
    Livewire::test(Dashboard::class)
        ->assertSeeHtml('data-store-waiting="requests"')
        ->assertDontSeeHtml('data-store-waiting="orders"')
        ->assertDontSeeHtml('data-store-waiting="approvals"');

    $this->actingAs($this->teacher);
    expect(DashboardSections::visible($this->teacher))->not->toContain('dashboard.store-waiting');
    Livewire::test(Dashboard::class)->assertDontSeeHtml('data-section="dashboard.store-waiting"');
});

it('hides the card with the inventory module off', function () {
    storeWaitingLicence(false);

    expect(DashboardSections::visible($this->principal->fresh()))->not->toContain('dashboard.store-waiting');
    $this->actingAs($this->principal);
    Livewire::test(Dashboard::class)->assertDontSeeHtml('data-section="dashboard.store-waiting"');
});

it('sends the same block to the app, by the token’s abilities', function () {
    storeWaitingOrder($this);
    storeWaitingAsk($this);

    Sanctum::actingAs($this->principal, Abilities::for($this->principal));
    $data = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');

    expect($data['sections'])->toContain('dashboard.store-waiting')
        ->and($data['store_waiting']['total'])->toBe(2)
        ->and($data['store_waiting']['orders']['oldest'][0]['shop'])->toBe('Sharma Stationers')
        ->and($data['store_waiting']['requests']['count'])->toBe(1)
        ->and($data['store_waiting']['approvals']['count'])->toBe(0);

    app(RoleAbilities::class)->forget();
    Sanctum::actingAs($this->keeper, Abilities::for($this->keeper));
    $keeper = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');
    expect($keeper['store_waiting'])->toHaveKey('requests')->not->toHaveKeys(['orders', 'approvals']);

    app(RoleAbilities::class)->forget();
    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));
    expect($this->getJson('/api/v1/dashboard')->assertOk()->json('data'))->not->toHaveKey('store_waiting');
});

it('opens the Give drawer of a request from its link', function () {
    $request = storeWaitingAsk($this);
    $this->actingAs($this->keeper);

    Livewire::withQueryParams(['give' => $request->id])->test(Requests::class)
        ->assertSet('giving', $request->id);

    $this->get(route('inventory.requests', ['give' => $request->id]))->assertOk();
});

it('lists the card on Settings -> Permissions and among the app’s home cards', function () {
    expect(DashboardSections::GROUPS['Dashboard · store'])->toContain('dashboard.store-waiting')
        ->and(Abilities::defaults('store_keeper'))->toContain('dashboard.store-waiting')
        ->and(collect(AppCatalogue::app(Abilities::catalogue(false), false))->flatten(1)->pluck('ability')->all())->toContain('dashboard.store-waiting');
});
