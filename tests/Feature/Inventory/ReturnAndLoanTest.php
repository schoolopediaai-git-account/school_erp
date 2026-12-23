<?php

use App\Events\StockReturned;
use App\Exceptions\DomainRefusal;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLoan;
use App\Models\Staff;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\SetsUpInventory;

/*
| Returns and loans (M19-27): a returnable item given out opens a loan; it
| closes when all of it is back (part returns allowed); a Stock out cannot be
| corrected once some came back; back to a vendor is stock out at cost.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->stock = app(StockService::class);
    $this->beaker = $this->variant($this->item('Beaker', ['is_returnable' => true]));
    $this->chalk = $this->variant($this->item('Chalk'));
    $this->receive($this->beaker, '10', '40');
    $this->receive($this->chalk, '10', '5');
    $this->teacher = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
});

function inventoryLend($test, string $qty, ?string $dueBack = '2026-10-15'): StockEntry
{
    return app(StockService::class)->issue([
        'entry_date' => now()->toDateString(), 'store_id' => $test->store->id, 'staff_id' => $test->teacher->id,
        'lines' => [
            ['item_variant_id' => $test->beaker->id, 'qty' => $qty, 'due_back_date' => $dueBack],
            ['item_variant_id' => $test->chalk->id, 'qty' => '2'],
        ],
    ], $test->admin);
}

function inventoryGiveBack($test, StockLoan $loan, string $qty): StockEntry
{
    return app(StockService::class)->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $test->store->id, 'return_from' => StockEntry::FROM_STAFF,
        'lines' => [['stock_loan_id' => $loan->id, 'qty' => $qty]],
    ], $test->admin);
}

it('opens a loan for a returnable item given out, and none for chalk', function () {
    $out = inventoryLend($this, '3');
    $loan = StockLoan::query()->sole();

    expect($loan->stock_entry_id)->toBe($out->id)
        ->and($loan->item_variant_id)->toBe($this->beaker->id)
        ->and($loan->staff_id)->toBe($this->teacher->id)
        ->and($loan->qty_out)->toBe('3.000')
        ->and($loan->unit_cost)->toBe('40.0000')
        ->and($loan->due_back_date->toDateString())->toBe('2026-10-15')
        ->and($this->stock->openLoans()->pluck('id')->all())->toBe([$loan->id])
        ->and($this->stock->openLoans(['overdue' => true])->count())->toBe(0);

    $this->travelTo(Carbon::parse('2026-10-20 10:00:00'));
    expect($this->stock->openLoans(['overdue' => true])->count())->toBe(1)
        ->and($loan->fresh()->isOverdue())->toBeTrue();
});

it('closes a loan when all of it is back, part by part, at the cost it went out at', function () {
    Event::fake([StockReturned::class]);
    inventoryLend($this, '3');
    $loan = StockLoan::query()->sole();

    $first = inventoryGiveBack($this, $loan, '1');
    expect($loan->fresh()->status)->toBe(StockLoan::OPEN)
        ->and($loan->fresh()->outstanding())->toBe('2.000')
        ->and($first->total_amount)->toBe('40.00')
        ->and($first->staff_id)->toBe($this->teacher->id)
        ->and($first->return_from)->toBe(StockEntry::FROM_STAFF);

    expect(fn () => inventoryGiveBack($this, $loan->fresh(), '3'))->toThrow(DomainRefusal::class, 'Only 2');

    inventoryGiveBack($this, $loan->fresh(), '2');
    expect($loan->fresh()->status)->toBe(StockLoan::CLOSED)
        ->and($this->stock->openLoans()->count())->toBe(0)
        ->and(StockBalance::query()->where('item_variant_id', $this->beaker->id)->value('qty'))->toBe('10.000')
        ->and(StockBalance::query()->where('item_variant_id', $this->beaker->id)->value('value'))->toBe('400.00');

    Event::assertDispatched(StockReturned::class, fn (StockReturned $e) => $e->returnFrom === 'staff' && $e->costIn === '80.00');
});

it('refuses a return from the wrong kind of holder, and to correct a Stock out once some came back', function () {
    $out = inventoryLend($this, '2');
    $loan = StockLoan::query()->sole();

    expect(fn () => app(StockService::class)->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'return_from' => StockEntry::FROM_DEPARTMENT,
        'lines' => [['stock_loan_id' => $loan->id, 'qty' => '1']],
    ], $this->admin))->toThrow(DomainRefusal::class, 'member of staff');

    $back = inventoryGiveBack($this, $loan, '1');
    expect(fn () => $this->stock->reverse($out->fresh(), 'Wrong teacher', $this->admin))->toThrow(DomainRefusal::class, 'come back already');

    // Correct the return first: the loan opens again; then the Stock out cancels it.
    $this->stock->reverse($back, 'Not returned after all', $this->admin);
    expect($loan->fresh()->status)->toBe(StockLoan::OPEN)->and($loan->fresh()->qty_returned)->toBe('0.000');

    $this->stock->reverse($out->fresh(), 'Wrong teacher', $this->admin);
    expect($loan->fresh()->status)->toBe(StockLoan::CANCELLED)
        ->and(StockBalance::query()->where('item_variant_id', $this->beaker->id)->value('qty'))->toBe('10.000');
});

it('closes a loan that will never come back, moving no stock', function () {
    inventoryLend($this, '2');
    $loan = StockLoan::query()->sole();

    $this->stock->closeLoan($loan, 'Broken in the lab', $this->admin);

    expect($loan->fresh()->status)->toBe(StockLoan::LOST)
        ->and($loan->fresh()->closed_note)->toBe('Broken in the lab')
        ->and(StockBalance::query()->where('item_variant_id', $this->beaker->id)->value('qty'))->toBe('8.000')
        ->and(fn () => inventoryGiveBack($this, $loan->fresh(), '1'))->toThrow(DomainRefusal::class, 'already come back');
});

it('sends stock back to a vendor at average cost', function () {
    $vendor = app(VendorService::class)->createVendor(['name' => 'Sharma Traders']);

    $entry = $this->stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'return_from' => StockEntry::FROM_VENDOR,
        'vendor_ledger_id' => $vendor->id, 'bill_no' => 'CN-7',
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '4']],
    ], $this->admin);

    expect($entry->type)->toBe(StockEntry::RETURN)
        ->and($entry->vendor_ledger_id)->toBe($vendor->id)
        ->and($entry->total_amount)->toBe('20.00')
        ->and(StockBalance::query()->where('item_variant_id', $this->chalk->id)->value('qty'))->toBe('6.000')
        ->and(fn () => $this->stock->receiveReturn([
            'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'return_from' => StockEntry::FROM_VENDOR,
            'vendor_ledger_id' => $vendor->id, 'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '7']],
        ], $this->admin))->toThrow(DomainRefusal::class, 'Only 6');
});
