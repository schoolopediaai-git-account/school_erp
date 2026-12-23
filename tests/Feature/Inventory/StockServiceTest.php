<?php

use App\Events\StockIssued;
use App\Events\StockReceived;
use App\Events\StockReversed;
use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockMovement;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SetsUpInventory;

/*
| StockService (M19-02, M19-08, M19-10, M19-24, M19-05): stock in and out,
| weighted average cost, never below zero, transfers, reversals, packs, and
| the balances always equal to the movements.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->stock = app(StockService::class);
    $this->chalk = $this->variant($this->item('Chalk'));
});

/** Every balance row equals the sum of its movements. */
function balancesMatchMovements(): void
{
    $sums = StockMovement::query()->groupBy('store_id', 'item_variant_id')
        ->selectRaw('store_id, item_variant_id, SUM(qty) AS qty, SUM(value) AS value')->get();

    foreach ($sums as $sum) {
        $balance = StockBalance::query()->where('store_id', $sum->store_id)->where('item_variant_id', $sum->item_variant_id)->firstOrFail();
        expect(bccomp((string) $balance->qty, (string) $sum->qty, 3))->toBe(0)
            ->and(bccomp((string) $balance->value, (string) $sum->value, 2))->toBe(0);
    }

    expect(app(StockService::class)->rebuildBalances())->toBe(0);
}

it('raises stock on Stock in and keeps a weighted average cost', function () {
    $first = $this->receive($this->chalk, '10', '20');
    $this->receive($this->chalk, '10', '22');

    $balance = StockBalance::query()->where('item_variant_id', $this->chalk->id)->firstOrFail();

    expect($first->number)->toBe('IN/2026-27/0001')
        ->and($first->type)->toBe(StockEntry::RECEIVE)
        ->and($first->total_amount)->toBe('200.00')
        ->and($balance->qty)->toBe('20.000')
        ->and($balance->avg_cost)->toBe('21.0000')
        ->and($balance->value)->toBe('420.00')
        ->and($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('20.000')
        ->and($this->stock->lastPurchaseRate($this->chalk->id))->toBe('22.00');

    balancesMatchMovements();
});

it('lowers stock on Stock out, at average cost, and empties to exactly ₹0', function () {
    $this->receive($this->chalk, '2', '10');
    $this->receive($this->chalk, '1', '11');   // 3 pcs worth ₹31: ₹10.3333 each

    $out = $this->issue($this->chalk, '2');
    $balance = StockBalance::query()->where('item_variant_id', $this->chalk->id)->firstOrFail();

    expect($out->number)->toBe('OUT/2026-27/0001')
        ->and($out->total_amount)->toBe('20.67')
        ->and($out->department_id)->not->toBeNull()
        ->and($balance->qty)->toBe('1.000')
        ->and($balance->value)->toBe('10.33');

    $last = $this->issue($this->chalk, '1');
    $balance->refresh();

    expect($last->total_amount)->toBe('10.33')
        ->and($balance->qty)->toBe('0.000')
        ->and($balance->value)->toBe('0.00');

    balancesMatchMovements();
});

it('refuses to give out more than the store holds, and writes nothing', function () {
    $this->receive($this->chalk, '5', '10');
    $entries = StockEntry::query()->count();

    expect(fn () => $this->issue($this->chalk, '6'))
        ->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe('lines.0.qty')
            ->and($e->getMessage())->toContain('Only 5 pcs of Chalk in Main store'));

    $none = $this->variant($this->item('Duster'));
    expect(fn () => $this->issue($none, '1'))->toThrow(DomainRefusal::class, 'There is no Duster in Main store.');

    expect(StockEntry::query()->count())->toBe($entries)
        ->and($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('5.000');

    // The refused entry used no number: the next one is still 0001.
    expect($this->issue($this->chalk, '5')->number)->toBe('OUT/2026-27/0001');
});

it('needs a department or a member of staff to give stock to', function () {
    $this->receive($this->chalk, '5', '10');

    expect(fn () => $this->stock->issue([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '1']],
    ], $this->admin))->toThrow(ValidationException::class);
});

it('moves stock from one store to another at the source’s cost', function () {
    $lab = app(InventoryMasterService::class)->saveStore(null, ['name' => 'Lab room']);
    $this->receive($this->chalk, '10', '20');

    $entry = $this->stock->transfer([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'to_store_id' => $lab->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '4']],
    ], $this->admin);

    expect($entry->number)->toBe('TRF/2026-27/0001')
        ->and($entry->total_amount)->toBe('80.00')
        ->and($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('6.000')
        ->and($this->stock->inStock($this->chalk->id, $lab->id))->toBe('4.000')
        ->and(StockBalance::query()->where('store_id', $lab->id)->value('avg_cost'))->toBe('20.0000')
        ->and($entry->movements()->count())->toBe(2);

    expect(fn () => $this->stock->transfer([
        'entry_date' => '2026-10-08', 'store_id' => $lab->id, 'to_store_id' => $lab->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '1']],
    ], $this->admin))->toThrow(ValidationException::class);

    balancesMatchMovements();
});

it('reverses an entry: stock back, both entries linked, the original never edited', function () {
    Event::fake([StockReversed::class]);
    $this->receive($this->chalk, '10', '20');
    $wrong = $this->receive($this->chalk, '10', '30');

    $reversal = $this->stock->reverse($wrong, 'Typed the wrong rate', $this->admin);
    $wrong->refresh();

    expect($reversal->type)->toBe(StockEntry::REVERSAL)
        ->and($reversal->number)->toBe('REV/2026-27/0001')
        ->and($reversal->reversal_of_id)->toBe($wrong->id)
        ->and($wrong->status)->toBe(StockEntry::REVERSED)
        ->and($wrong->reversed_by_id)->toBe($reversal->id)
        ->and($wrong->reversal_reason)->toBe('Typed the wrong rate')
        ->and($wrong->total_amount)->toBe('300.00')
        ->and($reversal->lines()->count())->toBe(1)
        ->and($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('10.000')
        ->and(StockBalance::query()->where('item_variant_id', $this->chalk->id)->value('value'))->toBe('200.00')
        ->and(StockBalance::query()->where('item_variant_id', $this->chalk->id)->value('avg_cost'))->toBe('20.0000');

    Event::assertDispatched(StockReversed::class, fn (StockReversed $e) => $e->originalId === $wrong->id && $e->reversalId === $reversal->id);

    expect(fn () => $this->stock->reverse($wrong->fresh(), 'Again', $this->admin))->toThrow(DomainRefusal::class, 'already been corrected')
        ->and(fn () => $this->stock->reverse($reversal, 'Undo the undo', $this->admin))->toThrow(DomainRefusal::class, 'itself a correction')
        ->and(fn () => $this->stock->reverse($wrong->fresh(), ' ', $this->admin))->toThrow(DomainRefusal::class);

    balancesMatchMovements();
});

it('reverses Stock out, and refuses to take back stock that has already gone out', function () {
    $in = $this->receive($this->chalk, '10', '20');
    $out = $this->issue($this->chalk, '8');

    expect(fn () => $this->stock->reverse($in, 'Wrong bill', $this->admin))
        ->toThrow(DomainRefusal::class, 'Only 2 pcs of Chalk are left');

    $this->stock->reverse($out, 'Not given after all', $this->admin);
    expect($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('10.000');

    $this->stock->reverse($in, 'Wrong bill', $this->admin);
    expect($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('0.000')
        ->and(StockBalance::query()->where('item_variant_id', $this->chalk->id)->value('value'))->toBe('0.00');

    balancesMatchMovements();
});

it('turns boxes into pieces: 2 boxes of 10 at ₹50 a box are 20 pcs at ₹5', function () {
    $entry = $this->receive($this->chalk, '2', '50', ['unit_id' => $this->unit('box')->id]);
    $line = $entry->lines()->firstOrFail();

    expect($line->qty)->toBe('2.000')
        ->and($line->factor)->toBe('10.000')
        ->and($line->base_qty)->toBe('20.000')
        ->and($line->amount)->toBe('100.00')
        ->and($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('20.000')
        ->and(StockBalance::query()->where('item_variant_id', $this->chalk->id)->value('avg_cost'))->toBe('5.0000')
        ->and($this->stock->lastPurchaseRate($this->chalk->id))->toBe('5.00')
        ->and($this->stock->lastPurchaseRate($this->chalk->id, $this->unit('box')->id))->toBe('50.00');

    // A pack of another unit is refused, and pcs are whole.
    $sugar = $this->variant($this->item('Sugar', ['unit_id' => $this->unit('kg')->id]));
    expect(fn () => $this->receive($sugar, '1', '40', ['unit_id' => $this->unit('box')->id]))
        ->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe('lines.0.unit_id'))
        ->and(fn () => $this->receive($this->chalk, '1.5', '5'))
        ->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe('lines.0.qty'));

    expect($this->receive($sugar, '1.5', '40')->total_amount)->toBe('60.00');
});

it('counts each size of an item on its own', function () {
    $shirt = $this->item('School shirt', ['sizes' => ['28', '30', '32']]);
    expect($shirt->variants()->pluck('size')->all())->toBe(['28', '30', '32']);

    $this->receive($this->variant($shirt, '28'), '5', '300');
    $this->receive($this->variant($shirt, '30'), '7', '320');

    expect($this->stock->inStock($this->variant($shirt, '28')->id, $this->store->id))->toBe('5.000')
        ->and($this->stock->inStock($this->variant($shirt, '30')->id, $this->store->id))->toBe('7.000')
        ->and($this->stock->inStock($this->variant($shirt, '32')->id, $this->store->id))->toBe('0.000');

    // A size holding stock cannot be taken off the item; an empty one can.
    expect(fn () => app(InventoryMasterService::class)->saveItem($shirt, ['name' => 'School shirt', 'unit_id' => $this->unit('pcs')->id, 'sizes' => ['30', '32']]))
        ->toThrow(DomainRefusal::class, 'size 28 is still in stock');

    app(InventoryMasterService::class)->saveItem($shirt, ['name' => 'School shirt', 'unit_id' => $this->unit('pcs')->id, 'sizes' => ['28', '30']]);
    expect($shirt->variants()->pluck('size')->all())->toBe(['28', '30']);
});

it('never edits or deletes a movement, a line or a posted entry', function () {
    $entry = $this->receive($this->chalk, '10', '20');
    $movement = StockMovement::query()->firstOrFail();

    expect(fn () => $movement->update(['qty' => 99]))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $movement->delete())->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $entry->lines()->firstOrFail()->update(['qty' => 1]))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $entry->update(['total_amount' => '1.00']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $entry->delete())->toThrow(LedgerIsAppendOnly::class);
});

it('rebuilds the balances from the movements', function () {
    $this->receive($this->chalk, '10', '20');
    $this->issue($this->chalk, '3');

    // Something went round StockService: the cache is wrong.
    StockBalance::query()->update(['qty' => 500, 'value' => 1]);

    expect($this->stock->rebuildBalances())->toBe(1);
    $balance = StockBalance::query()->firstOrFail();
    expect($balance->qty)->toBe('7.000')
        ->and($balance->value)->toBe('140.00')
        ->and($balance->avg_cost)->toBe('20.0000');

    $this->artisan('inventory:rebuild-balances')->expectsOutput('Stock balances already match the movements.')->assertSuccessful();
});

it('raises plain events after the entry commits', function () {
    Event::fake([StockReceived::class, StockIssued::class]);

    $in = $this->receive($this->chalk, '10', '20');
    $this->issue($this->chalk, '2');
    app(StockService::class)->openingStock([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '1', 'rate' => '20']],
    ], $this->admin);

    Event::assertDispatchedTimes(StockReceived::class, 1);
    Event::assertDispatched(StockReceived::class, fn (StockReceived $e) => $e->entryId === $in->id && $e->amount === '200.00');
    Event::assertDispatched(StockIssued::class, fn (StockIssued $e) => $e->amount === '40.00');
});

it('takes the number prefix from the settings, for the next entry', function () {
    InventorySetting::current()->update(['receive_prefix' => 'GR']);

    expect($this->receive($this->chalk, '1', '1')->number)->toBe('GR/2026-27/0001');

    expect(fn () => app(InventoryMasterService::class)->saveSettings([
        'writeoff_approval_limit' => '500', 'receive_prefix' => 'IN', 'issue_prefix' => 'IN',
        'transfer_prefix' => 'TRF', 'opening_prefix' => 'OPN', 'reversal_prefix' => 'REV',
    ]))->toThrow(DomainRefusal::class);
});

it('refuses a store keeper’s entry into a switched-off store and a person without the permission', function () {
    $closed = app(InventoryMasterService::class)->saveStore(null, ['name' => 'Old store', 'is_active' => false]);

    expect(fn () => $this->receive($this->chalk, '1', '1', [], $closed))
        ->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe('store_id'));

    $teacher = $this->inventoryUser('teacher');
    expect(fn () => app(StockService::class)->receive([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '1', 'rate' => '1']],
    ], $teacher))->toThrow(DomainRefusal::class, 'permission');
});

it('does not let two issues take the same last pieces', function () {
    $this->receive($this->chalk, '5', '10');

    // The balance row is taken FOR UPDATE; after one issue of 5 nothing is left for the next.
    $this->issue($this->chalk, '5');
    expect(fn () => $this->issue($this->chalk, '1'))->toThrow(DomainRefusal::class);
    expect(DB::table('stock_balances')->where('qty', '<', 0)->count())->toBe(0);
});
