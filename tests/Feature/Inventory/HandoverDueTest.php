<?php

use App\Events\FeePaymentRecorded;
use App\Events\StockHandedOver;
use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeReceipt;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockHandoverDue;
use App\Models\SchoolClass;
use App\Services\FeeCollectionService;
use App\Services\Inventory\HandoverDueService;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\StockService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\SetsUpInventory;

/*
| "Dena baaki" (M19-34): a fee head linked to a kit, paid at Collect fees,
| owes the student each item of the kit - only once fully paid when the
| setting says so; handed over part by part; a cancelled receipt takes back
| what was not given; "how much to order" is size-wise pending minus stock.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->stock = app(StockService::class);
    $this->dues = app(HandoverDueService::class);

    $this->shirt = $this->item('School shirt', ['sizes' => ['28', '30']]);
    $this->tie = $this->item('Tie');
    $this->receive($this->variant($this->shirt, '28'), '3', '200');
    $this->receive($this->variant($this->shirt, '30'), '1', '200');
    $this->receive($this->variant($this->tie), '10', '50');

    $this->head = $this->inventoryFeeHead('Uniform + Books');
    $this->kit = app(InventoryKitService::class)->saveKit(null, ['name' => 'Class 5 kit', 'fee_head_id' => $this->head->id, 'lines' => [
        ['item_id' => $this->shirt->id, 'qty' => '2'], ['item_id' => $this->tie->id, 'qty' => '1'],
    ]]);

    $this->riya = $this->inventoryStudent('V', 'Riya');
    $this->inventoryBill($this->riya, $this->head, 2500);
});

function inventoryPay($student, float $amount): FeeReceipt
{
    return app(FeeCollectionService::class)->collect($student, $amount, ['mode_code' => 'CASH']);
}

it('owes the kit once its fee head is paid in full, and not before', function () {
    inventoryPay($this->riya, 1000);
    expect(StockHandoverDue::query()->count())->toBe(0);

    $receipt = inventoryPay($this->riya, 1500);
    $dues = StockHandoverDue::query()->orderBy('id')->get();

    expect($dues)->toHaveCount(2)
        ->and($dues->pluck('item_id')->all())->toBe([$this->shirt->id, $this->tie->id])
        ->and($dues->pluck('qty_due')->all())->toBe(['2.000', '1.000'])
        ->and($dues->first()->fee_receipt_id)->toBe($receipt->id)
        ->and($dues->first()->fee_receipt_no)->toBe($receipt->receipt_no)
        ->and($dues->first()->status)->toBe(StockHandoverDue::OPEN);

    // A retried event adds nothing.
    $this->dues->recordPayment(FeePaymentRecorded::fromReceipt($receipt->fresh()));
    expect(StockHandoverDue::query()->count())->toBe(2);
});

it('owes the kit on part payment when the school allows it, and never for a head linked to no kit', function () {
    InventorySetting::current()->update(['handover_needs_full_payment' => false]);
    $other = $this->inventoryFeeHead('Tuition');
    $this->inventoryBill($this->riya, $other, 3000);

    inventoryPay($this->riya, 1000);   // pays the oldest line first: the kit head

    expect(StockHandoverDue::query()->count())->toBe(2)
        ->and(StockHandoverDue::query()->whereNot('fee_head_id', $this->head->id)->count())->toBe(0);
});

it('hands over part of the kit, keeps the rest owed, and corrects back', function () {
    Event::fake([StockHandedOver::class]);
    inventoryPay($this->riya, 2500);
    $shirtDue = StockHandoverDue::query()->where('item_id', $this->shirt->id)->sole();
    $tieDue = StockHandoverDue::query()->where('item_id', $this->tie->id)->sole();

    $entry = $this->stock->handOver([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'student_id' => $this->riya->id,
        'lines' => [
            ['stock_handover_due_id' => $shirtDue->id, 'item_variant_id' => $this->variant($this->shirt, '28')->id, 'qty' => '1'],
            ['stock_handover_due_id' => $tieDue->id, 'item_variant_id' => $this->variant($this->tie)->id, 'qty' => '1'],
        ],
    ], $this->admin);

    expect($entry->type)->toBe(StockEntry::SALE)
        ->and($entry->payment)->toBe(StockEntry::PAY_FEES_PAID)
        ->and($entry->number)->toBe('HND/2026-27/0001')
        ->and($entry->total_amount)->toBe('0.00')
        ->and($entry->cost_amount)->toBe('250.00')
        ->and($shirtDue->fresh()->status)->toBe(StockHandoverDue::OPEN)
        ->and($shirtDue->fresh()->outstanding())->toBe('1.000')
        ->and($tieDue->fresh()->status)->toBe(StockHandoverDue::CLOSED)
        ->and($this->dues->openDues()->pluck('id')->all())->toBe([$shirtDue->id])
        ->and($this->dues->openDues(['class_id' => SchoolClass::query()->where('code', 'V')->value('id')])->count())->toBe(1)
        ->and($this->dues->openDues(['class_id' => 999999])->count())->toBe(0);

    Event::assertDispatched(StockHandedOver::class, fn (StockHandedOver $e) => $e->saleAmount === '0.00' && $e->costOut === '250.00');

    // Never more than is owed, nor another item, nor a due of another child.
    $hand = fn (array $line) => fn () => $this->stock->handOver([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'student_id' => $this->riya->id, 'lines' => [$line],
    ], $this->admin);
    expect($hand(['stock_handover_due_id' => $shirtDue->id, 'item_variant_id' => $this->variant($this->shirt, '28')->id, 'qty' => '2']))->toThrow(DomainRefusal::class, 'still to be given')
        ->and($hand(['stock_handover_due_id' => $shirtDue->id, 'item_variant_id' => $this->variant($this->tie)->id, 'qty' => '1']))->toThrow(DomainRefusal::class, 'size of the item')
        ->and($hand(['stock_handover_due_id' => $tieDue->id, 'item_variant_id' => $this->variant($this->tie)->id, 'qty' => '1']))->toThrow(DomainRefusal::class, 'already been handed over');

    // A size swap of a handed-over shirt needs no money.
    $this->stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'return_from' => StockEntry::FROM_STUDENT, 'student_id' => $this->riya->id,
        'lines' => [['return_of_line_id' => $entry->lines->first()->id, 'qty' => '1', 'exchange_variant_id' => $this->variant($this->shirt, '30')->id]],
    ], $this->admin);
    expect(StockBalance::query()->where('item_variant_id', $this->variant($this->shirt, '30')->id)->value('qty'))->toBe('0.000');
});

it('owes again what a corrected handover gave', function () {
    inventoryPay($this->riya, 2500);
    $tieDue = StockHandoverDue::query()->where('item_id', $this->tie->id)->sole();
    $entry = $this->stock->handOver([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'student_id' => $this->riya->id,
        'lines' => [['stock_handover_due_id' => $tieDue->id, 'item_variant_id' => $this->variant($this->tie)->id, 'qty' => '1']],
    ], $this->admin);

    $this->stock->reverse($entry, 'Given to the wrong child', $this->admin);

    expect($tieDue->fresh()->status)->toBe(StockHandoverDue::OPEN)
        ->and($tieDue->fresh()->qty_given)->toBe('0.000');
});

it('cancels what was not given when the receipt is cancelled, and flags what was', function () {
    $receipt = inventoryPay($this->riya, 2500);
    $tieDue = StockHandoverDue::query()->where('item_id', $this->tie->id)->sole();
    $shirtDue = StockHandoverDue::query()->where('item_id', $this->shirt->id)->sole();
    $this->stock->handOver([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'student_id' => $this->riya->id,
        'lines' => [['stock_handover_due_id' => $tieDue->id, 'item_variant_id' => $this->variant($this->tie)->id, 'qty' => '1']],
    ], $this->admin);

    app(FeeCollectionService::class)->cancel($receipt->fresh(), 'Cheque bounced');

    expect($shirtDue->fresh()->status)->toBe(StockHandoverDue::CANCELLED)
        ->and($shirtDue->fresh()->cancelled_reason)->toContain('Cheque bounced')
        ->and($shirtDue->fresh()->flag)->toBeNull()
        ->and($tieDue->fresh()->status)->toBe(StockHandoverDue::CLOSED)
        ->and($tieDue->fresh()->flag)->toBe(StockHandoverDue::FLAG_RECEIPT_CANCELLED);

    // Paid again: owed again (the cancelled rows freed the key).
    inventoryPay($this->riya, 2500);
    expect(StockHandoverDue::query()->where('item_id', $this->shirt->id)->where('status', StockHandoverDue::OPEN)->count())->toBe(1);
});

it('works out how much to order: noted sizes against their stock, the rest against what is spare', function () {
    $amit = $this->inventoryStudent('V', 'Amit');
    $neha = $this->inventoryStudent('V', 'Neha');
    foreach ([$amit, $neha] as $child) {
        $this->inventoryBill($child, $this->head, 2500);
    }
    foreach ([$this->riya, $amit, $neha] as $child) {
        inventoryPay($child, 2500);
    }

    // Riya and Amit need 28, Neha's size is not noted. 28 x 4 owed against 3 held.
    foreach ([$this->riya, $amit] as $child) {
        $this->dues->noteSize(StockHandoverDue::query()->where('student_id', $child->id)->where('item_id', $this->shirt->id)->sole(), $this->variant($this->shirt, '28')->id, $this->admin);
    }

    $rows = collect($this->dues->duesShortfall($this->store->id));
    $s28 = $rows->firstWhere('item_variant_id', $this->variant($this->shirt, '28')->id);
    $shirtUnnoted = $rows->first(fn ($r) => $r['item_id'] === $this->shirt->id && $r['item_variant_id'] === null);
    $tie = $rows->first(fn ($r) => $r['item_id'] === $this->tie->id);

    expect($s28)->toMatchArray(['pending' => '4.000', 'in_stock' => '3.000', 'to_order' => '1.000'])
        // Neha's 2 shirts against the one spare 30.
        ->and($shirtUnnoted)->toMatchArray(['pending' => '2.000', 'in_stock' => '1.000', 'to_order' => '1.000'])
        ->and($tie)->toMatchArray(['pending' => '3.000', 'in_stock' => '10.000', 'to_order' => '0.000']);
});

it('carries an open due into a later session, but lists no closed one of another session and nothing into an earlier one', function () {
    inventoryPay($this->riya, 2500);
    $shirt = StockHandoverDue::query()->where('item_id', $this->shirt->id)->sole();
    $tie = StockHandoverDue::query()->where('item_id', $this->tie->id)->sole();
    $this->dues->cancelDue($tie, 'Given by the class teacher', $this->admin);

    $next = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2027-28',
        'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31', 'is_current' => false,
    ]);
    $earlier = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $pick = function (AcademicSession $s) {
        $this->admin->forceFill(['academic_session_id' => $s->id])->save();
        app(SchoolContext::class)->forget();
    };

    // The next year: the shirt still owed carries forward; the cancelled tie does not.
    $pick($next);
    expect($this->dues->openDues()->pluck('id')->all())->toBe([$shirt->id])
        ->and($this->dues->openDues(['include_closed' => true])->pluck('id')->all())->toBe([$shirt->id]);

    // The year before: none of this year's dues.
    $pick($earlier);
    expect($this->dues->openDues(['include_closed' => true])->count())->toBe(0);

    // Its own year: both, the closed one with include_closed.
    $pick($this->session);
    expect($this->dues->openDues(['include_closed' => true])->count())->toBe(2);
});
