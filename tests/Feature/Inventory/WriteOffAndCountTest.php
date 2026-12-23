<?php

use App\Events\StockAdjusted;
use App\Events\StockWrittenOff;
use App\Exceptions\DomainRefusal;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockCountLine;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockMovement;
use App\Services\Inventory\StockCountService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\SetsUpInventory;

/*
| Write-offs with approval, and stock counts (M19-12): under the limit posts
| at once; over it waits, moving nothing, until approved (or rejected);
| approval checks the store again. A count snapshots the store and its
| approval posts the differences as one adjustment.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->stock = app(StockService::class);
    $this->keeper = $this->inventoryUser('store_keeper');
    $this->chalk = $this->variant($this->item('Chalk'));
    $this->beaker = $this->variant($this->item('Beaker'));
    $this->receive($this->chalk, '20', '10');     // ₹200
    $this->receive($this->beaker, '10', '100');   // ₹1,000
    InventorySetting::current()->update(['writeoff_approval_limit' => '500']);
});

function inventoryWriteOff($test, $variant, string $qty, $user = null): StockEntry
{
    return app(StockService::class)->writeOff([
        'entry_date' => now()->toDateString(), 'store_id' => $test->store->id,
        'lines' => [['item_variant_id' => $variant->id, 'qty' => $qty, 'reason_code' => 'BROKEN']],
    ], $user ?? $test->keeper);
}

function inventoryQty($variant): string
{
    return (string) StockBalance::query()->where('item_variant_id', $variant->id)->value('qty');
}

it('posts a write-off under the limit straight away, with its reason', function () {
    Event::fake([StockWrittenOff::class]);
    $entry = inventoryWriteOff($this, $this->chalk, '5');

    expect($entry->status)->toBe(StockEntry::POSTED)
        ->and($entry->number)->toBe('WO/2026-27/0001')
        ->and($entry->total_amount)->toBe('50.00')
        ->and($entry->lines->first()->reason_id)->not->toBeNull()
        ->and(inventoryQty($this->chalk))->toBe('15.000');

    Event::assertDispatched(StockWrittenOff::class, fn (StockWrittenOff $e) => $e->costOut === '50.00' && $e->lines[0]['reason_code'] === 'BROKEN');
});

it('holds a write-off over the limit, moving nothing, until it is approved', function () {
    Event::fake([StockWrittenOff::class]);
    $pending = inventoryWriteOff($this, $this->beaker, '6');   // ₹600 > ₹500

    expect($pending->status)->toBe(StockEntry::PENDING)
        ->and($pending->total_amount)->toBe('600.00')
        ->and(StockMovement::query()->where('stock_entry_id', $pending->id)->count())->toBe(0)
        ->and(inventoryQty($this->beaker))->toBe('10.000')
        ->and($this->stock->pendingOut($this->store->id, [$this->beaker->id]))->toBe([$this->beaker->id => '6.000'])
        ->and($this->stock->pendingApprovals()['total'])->toBe(1);
    Event::assertNotDispatched(StockWrittenOff::class);

    // What it holds back cannot be written off again meanwhile.
    expect(fn () => inventoryWriteOff($this, $this->beaker, '5'))->toThrow(DomainRefusal::class, 'waiting to be passed');

    // Only someone who may approve.
    expect(fn () => $this->stock->approve($pending, $this->keeper))->toThrow(DomainRefusal::class, 'permission');

    $posted = $this->stock->approve($pending, $this->admin);

    expect($posted->status)->toBe(StockEntry::POSTED)
        ->and($posted->approved_by)->toBe($this->admin->id)
        ->and($posted->total_amount)->toBe('600.00')
        ->and(inventoryQty($this->beaker))->toBe('4.000')
        ->and(fn () => $this->stock->approve($posted, $this->admin))->toThrow(DomainRefusal::class, 'not waiting');
    Event::assertDispatched(StockWrittenOff::class);
});

it('posts an over-limit write-off at once for someone who may approve it', function () {
    $entry = inventoryWriteOff($this, $this->beaker, '6', $this->admin);

    expect($entry->status)->toBe(StockEntry::POSTED)
        ->and($entry->approved_by)->toBe($this->admin->id)
        ->and(inventoryQty($this->beaker))->toBe('4.000');
});

it('leaves stock alone when a write-off is rejected, and refuses to approve once the stock is gone', function () {
    $first = inventoryWriteOff($this, $this->beaker, '6');
    $rejected = $this->stock->reject($first, 'Not broken - found it', $this->admin);

    expect($rejected->status)->toBe(StockEntry::REJECTED)
        ->and($rejected->rejected_reason)->toBe('Not broken - found it')
        ->and(inventoryQty($this->beaker))->toBe('10.000')
        ->and(fn () => $this->stock->reverse($rejected, 'x', $this->admin))->toThrow(DomainRefusal::class, 'refused');

    $second = inventoryWriteOff($this, $this->beaker, '6');
    $this->issue($this->beaker, '7');   // used meanwhile: only 3 left

    expect(fn () => $this->stock->approve($second, $this->admin))->toThrow(DomainRefusal::class, 'cannot be passed')
        ->and($second->fresh()->status)->toBe(StockEntry::PENDING)
        ->and(inventoryQty($this->beaker))->toBe('3.000');
});

it('snapshots a store for a count, and approval posts the differences as one adjustment', function () {
    Event::fake([StockAdjusted::class]);
    $counts = app(StockCountService::class);
    $count = $counts->startCount($this->store->id, $this->keeper);

    expect($count->status)->toBe(StockCount::DRAFT)
        ->and(StockCountLine::query()->where('stock_count_id', $count->id)->where('item_variant_id', $this->chalk->id)->value('system_qty'))->toBe('20.000')
        ->and(fn () => $counts->startCount($this->store->id, $this->keeper))->toThrow(DomainRefusal::class, 'already going on');

    $counts->saveCountLines($count, [
        ['item_variant_id' => $this->chalk->id, 'counted_qty' => '17', 'reason' => 'Used, not entered'],
        ['item_variant_id' => $this->beaker->id, 'counted_qty' => '12', 'reason' => 'Found in the lab'],
    ], $this->keeper);

    expect(fn () => $counts->approve($count, $this->admin))->toThrow(DomainRefusal::class, 'not waiting');
    $counts->submit($count, $this->keeper);
    expect(fn () => $counts->approve($count, $this->keeper))->toThrow(DomainRefusal::class, 'permission');

    $approved = $counts->approve($count, $this->admin);
    $entry = StockEntry::query()->findOrFail($approved->stock_entry_id);

    expect($approved->status)->toBe(StockCount::APPROVED)
        ->and($entry->type)->toBe(StockEntry::ADJUSTMENT)
        ->and($entry->number)->toBe('ADJ/2026-27/0001')
        ->and(inventoryQty($this->chalk))->toBe('17.000')
        ->and(inventoryQty($this->beaker))->toBe('12.000')
        ->and(StockMovement::query()->where('stock_entry_id', $entry->id)->pluck('qty')->sort()->values()->all())->toBe(['-3.000', '2.000'])
        ->and(StockBalance::query()->where('item_variant_id', $this->beaker->id)->value('value'))->toBe('1200.00');

    Event::assertDispatched(StockAdjusted::class, fn (StockAdjusted $e) => $e->costIn === '200.00' && $e->costOut === '30.00');

    // The store can be counted again.
    expect($counts->startCount($this->store->id, $this->keeper)->status)->toBe(StockCount::DRAFT);
});

it('will not submit a count with nothing counted or a difference without a reason, and a rejected count posts nothing', function () {
    $counts = app(StockCountService::class);
    $count = $counts->startCount($this->store->id, $this->keeper);

    expect(fn () => $counts->submit($count, $this->keeper))->toThrow(DomainRefusal::class, 'Nothing has been counted');

    $counts->saveCountLines($count, [['item_variant_id' => $this->chalk->id, 'counted_qty' => '19']], $this->keeper);
    expect(fn () => $counts->submit($count, $this->keeper))->toThrow(DomainRefusal::class, 'no reason');

    $counts->saveCountLines($count, [['item_variant_id' => $this->chalk->id, 'counted_qty' => '19', 'reason' => 'Lost']], $this->keeper);
    $counts->submit($count, $this->keeper);
    $counts->reject($count, 'Count again', $this->admin);

    expect($count->fresh()->status)->toBe(StockCount::REJECTED)
        ->and(inventoryQty($this->chalk))->toBe('20.000')
        ->and(StockEntry::query()->where('type', StockEntry::ADJUSTMENT)->count())->toBe(0);
});
