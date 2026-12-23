<?php

use App\Events\StockSold;
use App\Exceptions\DomainRefusal;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeReceipt;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\SetsUpInventory;

/*
| Sale to a student (M19-11): paid now, or added to the fees through the Fees
| module's own service; corrected, the fee line goes with it - refused once
| paid; switched off by the settings; a size exchange (M19-27).
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->stock = app(StockService::class);
    $this->shirt = $this->item('School shirt', ['sizes' => ['28', '30', '32'], 'sale_rate' => '350']);
    $this->s28 = $this->variant($this->shirt, '28');
    $this->s30 = $this->variant($this->shirt, '30');
    $this->s32 = $this->variant($this->shirt, '32');
    $this->s32->update(['sale_rate' => '400']);
    foreach ([$this->s28, $this->s30, $this->s32] as $v) {
        $this->receive($v, '10', '200');
    }
    $this->riya = $this->inventoryStudent('V', 'Riya');
});

/** @param array<string, mixed> $extra */
function inventorySale($test, string $payment, array $lines, array $extra = []): StockEntry
{
    return app(StockService::class)->sell([
        'entry_date' => now()->toDateString(),
        'store_id' => $test->store->id,
        'student_id' => $test->riya->id,
        'payment' => $payment,
        'payment_mode_code' => $payment === StockEntry::PAY_NOW ? 'CASH' : null,
        'lines' => $lines,
        ...$extra,
    ], $test->admin);
}

it('sells for money now: stock out at cost, the student charged the sale rate, a receipt number', function () {
    Event::fake([StockSold::class]);

    $sale = inventorySale($this, StockEntry::PAY_NOW, [
        ['item_variant_id' => $this->s28->id, 'qty' => '2'],
        ['item_variant_id' => $this->s30->id, 'qty' => '1', 'rate' => '300'],
    ], ['payment_ref' => 'UPI-123']);

    expect($sale->number)->toBe('SALE/2026-27/0001')
        ->and($sale->total_amount)->toBe('1000.00')
        ->and($sale->cost_amount)->toBe('600.00')
        ->and($sale->payment_mode_id)->not->toBeNull()
        ->and($sale->payment_ref)->toBe('UPI-123')
        ->and($sale->fee_demand_id)->toBeNull()
        ->and($sale->lines->pluck('amount')->all())->toBe(['700.00', '300.00'])
        ->and($sale->lines->pluck('cost_amount')->all())->toBe(['400.00', '200.00'])
        ->and(StockBalance::query()->where('item_variant_id', $this->s28->id)->value('qty'))->toBe('8.000')
        ->and(FeeDemand::query()->where('student_id', $this->riya->id)->exists())->toBeFalse();

    Event::assertDispatched(StockSold::class, fn (StockSold $e) => $e->entryId === $sale->id && $e->saleAmount === '1000.00'
        && $e->costOut === '600.00' && $e->paymentModeCode === 'CASH' && $e->studentId === $this->riya->id
        && count($e->lines) === 2 && $e->lines[0]['qty'] === '-2.000' && $e->lines[0]['sale_amount'] === '700.00');
});

it('adds a sale to the fees as a one-off line that Collect fees owes, and correcting it takes the line back', function () {
    $sale = inventorySale($this, StockEntry::PAY_FEE_DUES, [['item_variant_id' => $this->s28->id, 'qty' => '2']]);

    $demand = FeeDemand::query()->findOrFail($sale->fee_demand_id);
    $owed = app(FeeLedgerService::class)->outstanding($this->riya);

    expect($demand->head->system_key)->toBe(StockService::FEE_SYSTEM_KEY)
        ->and($demand->isOneOff())->toBeTrue()
        ->and($demand->balance())->toBe(700.0)
        ->and($owed->pluck('id')->all())->toContain($demand->id)
        ->and($demand->entries()->value('reason'))->toContain('SALE/2026-27/0001')
        ->and(FeeHead::query()->chargeable()->where('system_key', StockService::FEE_SYSTEM_KEY)->exists())->toBeFalse();

    $this->stock->reverse($sale, 'Wrong child', $this->admin);

    expect($demand->fresh()->status)->toBe(FeeDemand::CANCELLED)
        ->and($demand->fresh()->balance())->toBe(0.0)
        ->and(app(FeeLedgerService::class)->outstanding($this->riya->fresh()))->toHaveCount(0)
        ->and(StockBalance::query()->where('item_variant_id', $this->s28->id)->value('qty'))->toBe('10.000');

    // A second sale reuses the same system head.
    $again = inventorySale($this, StockEntry::PAY_FEE_DUES, [['item_variant_id' => $this->s30->id, 'qty' => '1']]);
    expect(FeeDemand::query()->find($again->fee_demand_id)->fee_head_id)->toBe($demand->fee_head_id)
        ->and(FeeHead::query()->where('system_key', StockService::FEE_SYSTEM_KEY)->count())->toBe(1);
});

it('refuses to correct a fee-dues sale once it is paid, until the receipt is cancelled', function () {
    $sale = inventorySale($this, StockEntry::PAY_FEE_DUES, [['item_variant_id' => $this->s28->id, 'qty' => '1']]);
    $receipt = app(FeeCollectionService::class)->collect($this->riya, 350.0, ['mode_code' => 'CASH']);

    expect(fn () => $this->stock->reverse($sale, 'Changed mind', $this->admin))->toThrow(DomainRefusal::class, 'already been paid')
        ->and($sale->fresh()->status)->toBe(StockEntry::POSTED)
        ->and(StockBalance::query()->where('item_variant_id', $this->s28->id)->value('qty'))->toBe('9.000');

    app(FeeCollectionService::class)->cancel(FeeReceipt::query()->findOrFail($receipt->id), 'Wrong receipt');
    $this->stock->reverse($sale->fresh(), 'Changed mind', $this->admin);

    expect($sale->fresh()->status)->toBe(StockEntry::REVERSED)
        ->and(FeeDemand::query()->find($sale->fee_demand_id)->status)->toBe(FeeDemand::CANCELLED);
});

it('obeys the settings, and refuses a sale with no price or more than the store holds', function () {
    $settings = InventorySetting::current();

    $settings->update(['allow_sale_to_fee_dues' => false]);
    expect(fn () => inventorySale($this, StockEntry::PAY_FEE_DUES, [['item_variant_id' => $this->s28->id, 'qty' => '1']]))
        ->toThrow(DomainRefusal::class, 'switched off');

    $settings->update(['sells_to_students' => false]);
    expect(fn () => inventorySale($this, StockEntry::PAY_NOW, [['item_variant_id' => $this->s28->id, 'qty' => '1']]))
        ->toThrow(DomainRefusal::class, 'switched off');

    $settings->update(['sells_to_students' => true]);
    $chalk = $this->variant($this->item('Chalk'));
    $this->receive($chalk, '5', '2');

    expect(fn () => inventorySale($this, StockEntry::PAY_NOW, [['item_variant_id' => $chalk->id, 'qty' => '1']]))->toThrow(DomainRefusal::class, 'no sale price')
        ->and(fn () => inventorySale($this, StockEntry::PAY_NOW, [['item_variant_id' => $this->s28->id, 'qty' => '11']]))->toThrow(DomainRefusal::class, 'Only 10')
        ->and(StockEntry::query()->where('type', StockEntry::SALE)->count())->toBe(0);
});

it('exchanges a size: the old back in at its cost, the new out on a sale with no money', function () {
    $sale = inventorySale($this, StockEntry::PAY_NOW, [['item_variant_id' => $this->s28->id, 'qty' => '2']]);
    $line = $sale->lines->first();

    $return = $this->stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'return_from' => StockEntry::FROM_STUDENT, 'student_id' => $this->riya->id,
        'lines' => [['return_of_line_id' => $line->id, 'qty' => '1', 'exchange_variant_id' => $this->s30->id]],
    ], $this->admin);

    $exchange = StockEntry::query()->where('linked_entry_id', $return->id)->firstOrFail();

    expect($return->number)->toBe('RET/2026-27/0001')
        ->and($return->payment)->toBeNull()
        ->and($return->total_amount)->toBe('0.00')
        ->and($return->cost_amount)->toBe('200.00')
        ->and($exchange->payment)->toBe(StockEntry::PAY_EXCHANGE)
        ->and($exchange->total_amount)->toBe('0.00')
        ->and($exchange->lines->first()->item_variant_id)->toBe($this->s30->id)
        ->and(StockBalance::query()->where('item_variant_id', $this->s28->id)->value('qty'))->toBe('9.000')
        ->and(StockBalance::query()->where('item_variant_id', $this->s30->id)->value('qty'))->toBe('9.000')
        ->and(collect($this->stock->returnableLines($this->riya->id))->firstWhere('line_id', $line->id)['qty_left'])->toBe('1.000');

    // A size at another price is a new sale, not an exchange.
    expect(fn () => $this->stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'return_from' => StockEntry::FROM_STUDENT, 'student_id' => $this->riya->id,
        'lines' => [['return_of_line_id' => $line->id, 'qty' => '1', 'exchange_variant_id' => $this->s32->id]],
    ], $this->admin))->toThrow(DomainRefusal::class, 'sells at');

    // Never more back than was sold; the sale cannot be corrected while a return stands on it.
    expect(fn () => $this->stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'return_from' => StockEntry::FROM_STUDENT, 'student_id' => $this->riya->id, 'refund_mode_code' => 'CASH',
        'lines' => [['return_of_line_id' => $line->id, 'qty' => '2']],
    ], $this->admin))->toThrow(DomainRefusal::class, 'Only 1')
        ->and(fn () => $this->stock->reverse($sale->fresh(), 'Oops', $this->admin))->toThrow(DomainRefusal::class, 'came back on')
        ->and(fn () => $this->stock->reverse($return->fresh(), 'Oops', $this->admin))->toThrow(DomainRefusal::class, 'Correct the exchange first');
});

it('hands money back on a plain return of a sale paid now, but not on a fee-dues sale', function () {
    $paid = inventorySale($this, StockEntry::PAY_NOW, [['item_variant_id' => $this->s28->id, 'qty' => '2']]);
    $dues = inventorySale($this, StockEntry::PAY_FEE_DUES, [['item_variant_id' => $this->s30->id, 'qty' => '1']]);

    $refund = $this->stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'return_from' => StockEntry::FROM_STUDENT, 'student_id' => $this->riya->id, 'refund_mode_code' => 'CASH',
        'lines' => [['return_of_line_id' => $paid->lines->first()->id, 'qty' => '1']],
    ], $this->admin);

    expect($refund->payment)->toBe(StockEntry::PAY_REFUND)
        ->and($refund->total_amount)->toBe('350.00')
        ->and($refund->cost_amount)->toBe('200.00')
        ->and(fn () => $this->stock->receiveReturn([
            'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
            'return_from' => StockEntry::FROM_STUDENT, 'student_id' => $this->riya->id, 'refund_mode_code' => 'CASH',
            'lines' => [['return_of_line_id' => $dues->lines->first()->id, 'qty' => '1']],
        ], $this->admin))->toThrow(DomainRefusal::class, 'added to the fees');
});
