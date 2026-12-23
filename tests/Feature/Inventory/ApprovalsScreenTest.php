<?php

use App\Livewire\Inventory\Approvals;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Services\Inventory\StockCountService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Inventory approvals (M19-28): pending write-offs and submitted counts in
| one list, each opened in a drawer; approve, refuse with a reason, the
| plain-words refusal when the stock is gone; inventory.approve only.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->keeper = $this->inventoryUser('store_keeper');
    $this->beaker = $this->variant($this->item('Beaker'));
    $this->receive($this->beaker, '10', '100');   // ₹1,000
    InventorySetting::current()->update(['writeoff_approval_limit' => '500']);
});

function inventoryApprovalsWriteOff($test, string $qty): StockEntry
{
    return app(StockService::class)->writeOff([
        'entry_date' => now()->toDateString(), 'store_id' => $test->store->id,
        'lines' => [['item_variant_id' => $test->beaker->id, 'qty' => $qty, 'reason_code' => 'BROKEN', 'notes' => 'Shelf fell']],
    ], $test->keeper);
}

function inventoryApprovalsQty($variant): string
{
    return (string) StockBalance::query()->where('item_variant_id', $variant->id)->value('qty');
}

it('lists write-offs and counts together, and approves a write-off from its drawer', function () {
    $entry = inventoryApprovalsWriteOff($this, '6');
    $counts = app(StockCountService::class);
    $count = $counts->startCount($this->store->id, $this->admin);
    $counts->saveCountLines($count, [['item_variant_id' => $this->beaker->id, 'counted_qty' => '9', 'reason' => 'One missing']], $this->admin);
    $counts->submit($count, $this->admin);

    Livewire::test(Approvals::class)
        ->assertSee($entry->number)
        ->assertSee('Count of Main store')
        ->assertSee('1 difference')
        ->call('show', 'entry-'.$entry->id)
        ->assertSee('Shelf fell')
        ->assertSee('Worth about ₹600.00')
        ->call('askApprove')
        ->assertSee('goes off Main store now')
        ->call('approve')
        ->assertHasNoErrors()
        ->assertSet('open', '')
        ->assertDontSee($entry->number);

    expect($entry->fresh()->status)->toBe(StockEntry::POSTED)
        ->and(inventoryApprovalsQty($this->beaker))->toBe('4.000');
});

it('refuses a write-off with a reason, moving nothing', function () {
    $entry = inventoryApprovalsWriteOff($this, '6');

    Livewire::test(Approvals::class)
        ->call('show', 'entry-'.$entry->id)
        ->call('askReject')
        ->call('reject')
        ->assertHasErrors('rejectReason')
        ->set('rejectReason', 'Only two broke')
        ->call('reject')
        ->assertHasNoErrors()
        ->assertSee('All clear');

    expect($entry->fresh()->status)->toBe(StockEntry::REJECTED)
        ->and($entry->fresh()->rejected_reason)->toBe('Only two broke')
        ->and(inventoryApprovalsQty($this->beaker))->toBe('10.000');
});

it('says in plain words when the stock is gone before approval', function () {
    $entry = inventoryApprovalsWriteOff($this, '6');
    $this->issue($this->beaker, '8');

    Livewire::test(Approvals::class)
        ->call('show', 'entry-'.$entry->id)
        ->call('askApprove')
        ->call('approve')
        ->assertHasErrors('approve')
        ->assertSee('The stock is no longer there')
        ->assertSet('approving', true);

    expect($entry->fresh()->status)->toBe(StockEntry::PENDING);
});

it('approves a count with its differences, marking what moved', function () {
    $counts = app(StockCountService::class);
    $count = $counts->startCount($this->store->id, $this->admin);
    $counts->saveCountLines($count, [['item_variant_id' => $this->beaker->id, 'counted_qty' => '12', 'reason' => 'Two found']], $this->admin);
    $counts->submit($count, $this->admin);
    $this->travel(1)->minutes();
    $this->receive($this->beaker, '1', '100');

    Livewire::test(Approvals::class)
        ->call('show', 'count-'.$count->id)
        ->assertSee('2 more')
        ->assertSee('Two found')
        ->assertSee('1 item moved since the count began')
        ->call('askApprove')
        ->call('approve')
        ->assertHasNoErrors();

    expect($count->fresh()->status)->toBe(StockCount::APPROVED)
        ->and(inventoryApprovalsQty($this->beaker))->toBe('13.000');
});

it('keeps a store keeper and a teacher out', function () {
    $this->actingAs($this->keeper);
    $this->get(route('inventory.approvals'))->assertForbidden();
    Livewire::test(Approvals::class)->assertForbidden();

    $this->actingAs($this->inventoryUser('teacher'));
    $this->get(route('inventory.approvals'))->assertForbidden();
});
