<?php

use App\Livewire\Inventory\StockCounts;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Services\Inventory\StockCountService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| The Stock count screen (Ginti karo, M19-28): start a count, type what was
| found, save progress, the reason a difference needs, submit, and approve
| (the stock put right) or reject - with "moved since you started".
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->keeper = $this->inventoryUser('store_keeper');
    $this->chalk = $this->variant($this->item('Chalk'));
    $this->beaker = $this->variant($this->item('Beaker'));
    $this->receive($this->chalk, '20', '10');
    $this->receive($this->beaker, '10', '100');
});

function inventoryCountsQty($variant): string
{
    return (string) StockBalance::query()->where('item_variant_id', $variant->id)->value('qty');
}

it('starts a count, saves progress and asks why for a difference before it submits', function () {
    $this->actingAs($this->keeper);

    $screen = Livewire::test(StockCounts::class)
        ->assertSee('No counts yet')
        ->call('askStart')
        ->assertSet('starting', true)
        ->call('startCount')
        ->assertHasNoErrors();

    $count = StockCount::query()->sole();
    $chalk = 'v'.$this->chalk->id;
    $beaker = 'v'.$this->beaker->id;

    $screen->assertSet('open', $count->id)
        ->assertSee('Computer: 20 pcs')
        ->assertSee('0 of 2 counted')
        ->call('submit')
        ->assertHasErrors('sheet')
        ->assertSee('Nothing has been counted yet.')
        ->set("counted.{$chalk}", '18')
        ->set("counted.{$beaker}", '10')
        ->call('saveProgress')
        ->assertHasNoErrors()
        ->assertSee('2 of 2 counted · 1 differ')
        ->assertSee('2 less')
        ->call('submit')
        ->assertHasErrors('sheet')
        ->assertSee('One item counted differently has no reason.')
        ->set("reasons.{$chalk}", 'Two broke')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSee('Sent to be passed');

    expect($count->fresh()->status)->toBe(StockCount::SUBMITTED)
        ->and(inventoryCountsQty($this->chalk))->toBe('20.000');

    // A store keeper cannot approve it.
    $screen->assertDontSeeHtml('dusk="count-approve"')
        ->call('askApprove')
        ->assertSet('approving', false);
});

it('hides the computer figures when counting blind', function () {
    $count = app(StockCountService::class)->startCount($this->store->id, $this->admin);

    Livewire::test(StockCounts::class)
        ->call('openCount', $count->id)
        ->assertSee('Computer: 20 pcs')
        ->set('blind', true)
        ->assertDontSee('Computer: 20 pcs')
        ->assertSee('Hidden');
});

it('refuses a negative count on its box, and keeps typing that would not save when the sheet closes', function () {
    $count = app(StockCountService::class)->startCount($this->store->id, $this->admin);
    $chalk = 'v'.$this->chalk->id;

    Livewire::test(StockCounts::class)
        ->call('openCount', $count->id)
        ->set("counted.{$chalk}", '-3')
        ->call('saveProgress')
        ->assertHasErrors("counted.{$chalk}")
        ->call('closeSheet')
        ->assertSet('open', null)
        ->assertSet('unsavedFor', $count->id)
        ->call('openCount', $count->id)
        ->assertSet("counted.{$chalk}", '-3')
        ->assertHasErrors("counted.{$chalk}")
        ->set("counted.{$chalk}", '19')
        ->call('closeSheet')
        ->assertSet('open', null);

    expect($count->lines()->where('item_variant_id', $this->chalk->id)->value('counted_qty'))->toBe('19.000');
});

it('shows what moved since the count began, and approval puts the stock right', function () {
    $counts = app(StockCountService::class);
    $count = $counts->startCount($this->store->id, $this->admin);
    $counts->saveCountLines($count, [
        ['item_variant_id' => $this->chalk->id, 'counted_qty' => '17', 'reason' => 'Three broke'],
        ['item_variant_id' => $this->beaker->id, 'counted_qty' => '11', 'reason' => 'One found in the lab'],
    ], $this->admin);
    $counts->submit($count, $this->admin);
    $this->travel(1)->minutes();
    $this->issue($this->chalk, '1');

    Livewire::test(StockCounts::class)
        ->assertSee('Waiting to be passed')
        ->call('openCount', $count->id)
        ->assertSee('1 item moved since you started')
        ->assertSee('Moved since you started')
        ->assertSee('3 less')
        ->assertSee('1 more')
        ->assertSee('Three broke')
        ->call('askApprove')
        ->assertSee('2 items in Main store will be put right - 1 found more, 1 found less')
        ->call('approve')
        ->assertHasNoErrors()
        ->assertSee('Passed. The stock is put right to match the count');

    expect($count->fresh()->status)->toBe(StockCount::APPROVED)
        ->and(StockEntry::query()->where('type', StockEntry::ADJUSTMENT)->count())->toBe(1)
        ->and(inventoryCountsQty($this->chalk))->toBe('16.000')
        ->and(inventoryCountsQty($this->beaker))->toBe('11.000');
});

it('rejects a count with a reason, moving nothing', function () {
    $counts = app(StockCountService::class);
    $count = $counts->startCount($this->store->id, $this->admin);
    $counts->saveCountLines($count, [['item_variant_id' => $this->chalk->id, 'counted_qty' => '5', 'reason' => 'Lost']], $this->admin);
    $counts->submit($count, $this->admin);

    Livewire::test(StockCounts::class)
        ->call('openCount', $count->id)
        ->call('askReject')
        ->assertSet('rejecting', true)
        ->call('reject')
        ->assertHasErrors('rejectReason')
        ->set('rejectReason', 'Count again with the store shut')
        ->call('reject')
        ->assertHasNoErrors()
        ->assertSee('Refused: Count again with the store shut');

    expect($count->fresh()->status)->toBe(StockCount::REJECTED)->and(inventoryCountsQty($this->chalk))->toBe('20.000');
});

it('refuses a second count of a store while one is going on', function () {
    app(StockCountService::class)->startCount($this->store->id, $this->admin);

    Livewire::test(StockCounts::class)
        ->call('askStart')
        ->call('startCount')
        ->assertHasErrors('start.store_id')
        ->assertSee('A count of Main store is already going on.');
});

it('keeps a teacher out of the screen', function () {
    $this->actingAs($this->inventoryUser('teacher'));
    $this->get(route('inventory.counts'))->assertForbidden();
    Livewire::test(StockCounts::class)->assertForbidden();
});
