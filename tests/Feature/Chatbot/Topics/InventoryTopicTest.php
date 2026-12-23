<?php

use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Store;
use App\Models\Inventory\Unit;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockRequestService;
use App\Services\Inventory\StockService;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The store's chatbot questions (Data/Topics/Inventory), in the screens' easy
| words. On Wednesday 9 September 2026 the Main store has:
|
|   Chalk         25 in, 18 given out to Administration - 7 left, remind me below 10
|   School shirt  size 28: 5 in; size 30: never stocked
|   Beaker        10 in; 6 written off as broken, waiting to be passed
*/

beforeEach(function () {
    chatbotSchool($this);
    // The store's help articles too, as on a live school (help_docs '*').
    config(['chatbot.help_docs' => [...config('chatbot.help_docs'), 'store-stock', 'store-orders-and-asks', 'store-returns-and-counts']]);
    app(DataTopics::class)->forget();
    $this->actingAs($this->admin);

    $masters = app(InventoryMasterService::class);
    $masters->ensureStarter();
    $this->store = Store::query()->where('name', 'Main store')->firstOrFail();
    $pcs = Unit::query()->where('code', 'pcs')->firstOrFail();
    InventorySetting::current()->update(['writeoff_approval_limit' => '500', 'staff_requests' => true]);

    $chalk = $masters->saveItem(null, ['name' => 'Chalk', 'unit_id' => $pcs->id, 'reorder_level' => '10']);
    $shirt = $masters->saveItem(null, ['name' => 'School shirt', 'unit_id' => $pcs->id, 'sizes' => ['28', '30']]);
    $beaker = $masters->saveItem(null, ['name' => 'Beaker', 'unit_id' => $pcs->id]);
    $this->chalk = ItemVariant::query()->where('item_id', $chalk->id)->firstOrFail();
    $shirt28 = ItemVariant::query()->where('item_id', $shirt->id)->where('size', '28')->firstOrFail();
    $beakerSize = ItemVariant::query()->where('item_id', $beaker->id)->firstOrFail();

    $stock = app(StockService::class);
    $in = fn (ItemVariant $v, string $qty) => $stock->receive(['entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $v->id, 'qty' => $qty, 'rate' => '100']]], $this->admin);
    $in($this->chalk, '25');
    $in($shirt28, '5');
    $in($beakerSize, '10');
    $stock->issue(['entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'department_code' => 'ADMIN',
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '18']]], $this->admin);
    $this->keeper = chatbotStaffUser($this, Role::where('code', 'store_keeper')->value('id'));
    // The keeper's, above the limit: it waits for the principal.
    $this->writeOff = $stock->writeOff(['entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $beakerSize->id, 'qty' => '6', 'reason_code' => 'BROKEN']]], $this->keeper);
    $this->ask = app(StockRequestService::class)->ask(['lines' => [['item_id' => $chalk->id, 'qty' => '5']], 'needed_by' => '2026-09-12'], $this->teacher);
});

if (! function_exists('inventoryTopicAsk')) {
    function inventoryTopicAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text);
    }
}

it('tells how much of an item the store holds, size by size', function () {
    $chalk = inventoryTopicAsk($this->keeper, 'stock of chalk');
    $shirts = inventoryTopicAsk($this->keeper, 'how many school shirts are in stock');

    expect($chalk->matchedKey)->toBe('intent:inventory_item_stock')
        ->and($chalk->text)->toContain('Chalk: 7 pcs', 'running low')
        ->and($shirts->text)->toContain('School shirt · 28: 5 pcs', 'School shirt · 30: 0 pcs')
        ->and(inventoryTopicAsk($this->keeper, 'stock of footballs')->text)->toContain('could not find an item called “footballs”');
});

it('lists the items running low, in the screen’s words', function () {
    $reply = inventoryTopicAsk($this->keeper, 'which items are running low in the store');

    expect($reply->matchedKey)->toBe('intent:inventory_low_stock')
        ->and($reply->text)->toContain('1 item is running low', 'Chalk: 7 pcs in Main store (remind me below 10)')
        ->not->toContain('Beaker', 'reorder level')
        ->and(collect($reply->links)->pluck('label'))->toContain('Open Stock');
});

it('lists what waits to be passed - for whoever passes it only', function () {
    $reply = inventoryTopicAsk($this->admin, 'store entries waiting for approval');

    expect($reply->matchedKey)->toBe('intent:inventory_waiting_approval')
        ->and($reply->text)->toContain('1 thing is waiting for you to pass or refuse', $this->writeOff->number.' - Damaged or lost, Main store, 09/09/2026');

    // The store keeper makes entries but does not pass them.
    expect(inventoryTopicAsk($this->keeper, 'store entries waiting for approval')->outcome)->toBe(ChatReply::DENIED);
});

it('lists the “Ask for items” requests waiting at the store', function () {
    $reply = inventoryTopicAsk($this->keeper, 'item requests waiting at the store');

    expect($reply->matchedKey)->toBe('intent:inventory_requests_waiting')
        ->and($reply->text)->toContain('1 request is waiting', $this->ask->number, 'Chalk 5 pcs, needed by 12/09/2026');
});

it('tells a teacher what happened to their own requests', function () {
    $reply = inventoryTopicAsk($this->teacher, 'status of my item requests');

    expect($reply->matchedKey)->toBe('intent:inventory_my_requests')
        ->and($reply->text)->toContain($this->ask->number, 'Chalk 5 pcs - Waiting');

    // Nobody else's: the keeper asked for nothing, and may not ask anyway.
    expect(inventoryTopicAsk($this->keeper, 'status of my item requests')->outcome)->toBe(ChatReply::DENIED)
        ->and(inventoryTopicAsk($this->teacher, 'stock of chalk')->outcome)->toBe(ChatReply::DENIED);
});

it('sums the Stock out of a month', function () {
    $reply = inventoryTopicAsk($this->keeper, 'items given out this month');

    expect($reply->matchedKey)->toBe('intent:inventory_given_month')
        ->and($reply->text)->toContain('In September 2026 the store made 1 Stock out entry', 'Chalk: 18 pcs')
        ->not->toContain('Beaker');

    expect(inventoryTopicAsk($this->keeper, 'items given out last month')->text)->toBe('The store gave nothing out (Stock out) in August 2026.');
});

it('leaves a how-to to the help articles', function () {
    expect((string) inventoryTopicAsk($this->keeper, 'how do I give items out to a department')->matchedKey)->not->toStartWith('intent:inventory_');
});

it('answers the AI tool the same way', function () {
    $this->actingAs($this->keeper);
    $run = app(AnswerTools::class)->run($this->keeper, false, 'inventory_item_stock', ['name' => 'chalk']);

    expect($run['ok'])->toBeTrue()->and($run['text'])->toContain('Chalk: 7 pcs');

    $this->actingAs($this->teacher);
    expect(app(AnswerTools::class)->run($this->teacher, false, 'inventory_low_stock', [])['ok'])->toBeFalse();
});
