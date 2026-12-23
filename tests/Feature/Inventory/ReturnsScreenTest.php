<?php

use App\Livewire\Inventory\Returns;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLoan;
use App\Models\Staff;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| The Returns screen (Wapas aaya, M19-27 UI): the Still out list and taking
| back from one holder (part returns), Mark lost through the app's dialog,
| a student's refund and size exchange, and back to the vendor.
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
    $this->teacher = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
});

function inventoryReturnsLend($test, string $qty, ?string $due = '2026-10-15'): StockEntry
{
    return app(StockService::class)->issue([
        'entry_date' => now()->toDateString(), 'store_id' => $test->store->id, 'staff_id' => $test->teacher->id,
        'lines' => [['item_variant_id' => $test->beaker->id, 'qty' => $qty, 'due_back_date' => $due]],
    ], $test->admin);
}

function inventoryReturnsQty($variant): string
{
    return (string) StockBalance::query()->where('item_variant_id', $variant->id)->value('qty');
}

it('shows the three choices and the Still out list, overdue marked in words', function () {
    $this->travelTo(Carbon::parse('2026-10-01 10:00:00'));
    inventoryReturnsLend($this, '3', '2026-10-05');
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));

    Livewire::test(Returns::class)
        ->assertSee('From staff / department')
        ->assertSee('From a student')
        ->assertSee('Back to the shop')
        ->assertSee('Still out')
        ->assertSee('Asha Rao')
        ->assertSee('Beaker')
        ->assertSee('05/10/2026')
        ->assertSee('Late')
        ->set('overdue', true)
        ->assertSee('Asha Rao')
        ->set('q', 'zzz')
        ->assertSee('Nothing matches');
});

it('shows an empty state when nothing is out', function () {
    Livewire::test(Returns::class)
        ->assertSee('Nothing is out')
        ->assertSee('Nothing has come back or gone back to a shop today.');
});

it('takes back part of a loan from the holder, and the rest later closes it', function () {
    inventoryReturnsLend($this, '3');
    $loan = StockLoan::query()->sole();

    $screen = Livewire::test(Returns::class)
        ->call('startTakeBack', 'staff:'.$this->teacher->id)
        ->assertSet('showTakeBack', true)
        ->assertSet("loanQty.{$loan->id}", '3')
        ->assertSee('Back from Asha Rao')
        ->set("loanQty.{$loan->id}", '1')
        ->call('saveTakeBack')
        ->assertHasNoErrors()
        ->assertSet('showTakeBack', false);

    expect($loan->fresh()->status)->toBe(StockLoan::OPEN)
        ->and($loan->fresh()->outstanding())->toBe('2.000')
        ->and(inventoryReturnsQty($this->beaker))->toBe('8.000');

    $screen->assertSee('Returns today')->assertSee('RET/2026-27/0001')
        ->call('startTakeBack', 'staff:'.$this->teacher->id)
        ->assertSet("loanQty.{$loan->id}", '2')
        ->set("loanQty.{$loan->id}", '5')
        ->call('saveTakeBack')
        ->assertHasErrors("loanQty.{$loan->id}")
        ->assertSee('Only 2 pcs')
        ->set("loanQty.{$loan->id}", '2')
        ->call('saveTakeBack')
        ->assertHasNoErrors();

    expect($loan->fresh()->status)->toBe(StockLoan::CLOSED)
        ->and(inventoryReturnsQty($this->beaker))->toBe('10.000');
});

it('asks who is giving it back, and for at least one quantity', function () {
    inventoryReturnsLend($this, '2');
    $loan = StockLoan::query()->sole();

    Livewire::test(Returns::class)
        ->call('startTakeBack')
        ->assertSee('Choose who is giving it back.')
        ->call('saveTakeBack')
        ->assertHasErrors('holder')
        ->set('holder', 'staff:'.$this->teacher->id)
        ->assertSet("loanQty.{$loan->id}", '2')
        ->set("loanQty.{$loan->id}", '')
        ->call('saveTakeBack')
        ->assertHasErrors('back.lines');

    expect(StockEntry::query()->where('type', StockEntry::RETURN)->count())->toBe(0);
});

it('marks a loan lost through the app dialog, with a note, moving no stock', function () {
    inventoryReturnsLend($this, '2');
    $loan = StockLoan::query()->sole();

    Livewire::test(Returns::class)
        ->call('askLost', $loan->id)
        ->assertSet('losing', $loan->id)
        ->assertSee('Mark “Beaker” lost?')
        ->assertSee('The store’s stock does not change')
        ->call('markLost')
        ->assertHasErrors('lostNote')
        ->set('lostNote', 'Broken in the lab')
        ->call('markLost')
        ->assertHasNoErrors()
        ->assertSet('losing', null)
        ->assertSee('Nothing is out');

    expect($loan->fresh()->status)->toBe(StockLoan::LOST)
        ->and($loan->fresh()->closed_note)->toBe('Broken in the lab')
        ->and(inventoryReturnsQty($this->beaker))->toBe('8.000');
});

it('finds a student by class and section, refunds a sale paid now and exchanges a size', function () {
    $shirt = $this->item('School shirt', ['sizes' => ['28', '30', '32'], 'sale_rate' => '350']);
    [$s28, $s30, $s32] = [$this->variant($shirt, '28'), $this->variant($shirt, '30'), $this->variant($shirt, '32')];
    $s32->update(['sale_rate' => '400']);
    foreach ([$s28, $s30, $s32] as $v) {
        $this->receive($v, '10', '200');
    }
    $riya = $this->inventoryStudent('V', 'Riya');
    $other = $this->inventoryStudent('VI', 'Kabir');
    $sale = $this->stock->sell([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'student_id' => $riya->id,
        'payment' => StockEntry::PAY_NOW, 'payment_mode_code' => 'CASH',
        'lines' => [['item_variant_id' => $s28->id, 'qty' => '3']],
    ], $this->admin);
    $line = $sale->lines->first();
    $classId = $riya->enrollments()->value('school_class_id');
    $sectionId = $riya->enrollments()->value('section_id');

    $screen = Livewire::test(Returns::class)
        ->call('choose', 'student')
        ->assertSee('Choose the class and section')
        ->set('class', $classId)
        ->set('section', $sectionId)
        ->assertSee('Riya')
        ->assertDontSee('Kabir')
        ->call('pickStudent', $riya->id)
        ->assertSee($sale->number)
        ->assertSee('Money back - ₹350.00 each')
        ->assertSee('Exchange for 30')
        // 32 sells at ₹400, not ₹350: not offered.
        ->assertDontSee('Exchange for 32')
        ->assertSet("studentLines.{$line->id}.action", 'refund')
        ->set("studentLines.{$line->id}.qty", '1')
        ->assertSee('To hand back')
        ->call('saveStudent')
        ->assertHasErrors('studentForm.refund_mode_code')
        ->set('studentForm.refund_mode_code', 'CASH')
        ->call('saveStudent')
        ->assertHasNoErrors()
        ->assertSet('studentId', null);

    $refund = StockEntry::query()->where('type', StockEntry::RETURN)->sole();
    expect($refund->payment)->toBe(StockEntry::PAY_REFUND)
        ->and($refund->total_amount)->toBe('350.00')
        ->and(inventoryReturnsQty($s28))->toBe('8.000');

    $screen->call('pickStudent', $riya->id)
        ->set("studentLines.{$line->id}.qty", '1')
        ->set("studentLines.{$line->id}.action", (string) $s30->id)
        ->assertDontSee('To hand back')
        ->call('saveStudent')
        ->assertHasNoErrors();

    $exchange = StockEntry::query()->where('payment', StockEntry::PAY_EXCHANGE)->sole();
    expect($exchange->lines->first()->item_variant_id)->toBe($s30->id)
        ->and(inventoryReturnsQty($s28))->toBe('9.000')
        ->and(inventoryReturnsQty($s30))->toBe('9.000');

    // Never more back than is left on the sale.
    $screen->call('pickStudent', $riya->id)
        ->set("studentLines.{$line->id}.qty", '5')
        ->set('studentForm.refund_mode_code', 'CASH')
        ->call('saveStudent')
        ->assertHasErrors("studentLines.{$line->id}.qty")
        ->assertSee('Only 1 pcs');
});

it('offers a fee-dues sale only as an exchange, never money back', function () {
    $shirt = $this->item('School shirt', ['sizes' => ['28', '30'], 'sale_rate' => '350']);
    [$s28, $s30] = [$this->variant($shirt, '28'), $this->variant($shirt, '30')];
    $this->receive($s28, '5', '200');
    $this->receive($s30, '5', '200');
    $riya = $this->inventoryStudent('V', 'Riya');
    $sale = $this->stock->sell([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'student_id' => $riya->id,
        'payment' => StockEntry::PAY_FEE_DUES, 'lines' => [['item_variant_id' => $s28->id, 'qty' => '1']],
    ], $this->admin);
    $line = $sale->lines->first();

    Livewire::test(Returns::class)
        ->call('choose', 'student')
        ->set('studentSearch', 'Riy')
        ->assertSee('Riya')
        ->call('pickStudent', $riya->id)
        ->assertSee('Added to the fees')
        ->assertSee('Exchange only')
        ->assertDontSee('Money back')
        ->assertSet("studentLines.{$line->id}.action", '')
        ->set("studentLines.{$line->id}.qty", '1')
        ->call('saveStudent')
        ->assertHasErrors("studentLines.{$line->id}.action")
        ->set("studentLines.{$line->id}.action", 'refund')
        ->call('saveStudent')
        ->assertHasErrors("studentLines.{$line->id}.action")
        ->set("studentLines.{$line->id}.action", (string) $s30->id)
        ->call('saveStudent')
        ->assertHasNoErrors();

    expect(inventoryReturnsQty($s28))->toBe('5.000')->and(inventoryReturnsQty($s30))->toBe('4.000');
});

it('sends stock back to a vendor through the line editor', function () {
    $vendor = app(VendorService::class)->createVendor(['name' => 'Sharma Traders']);

    Livewire::test(Returns::class)
        ->call('choose', 'vendor')
        ->call('startVendor')
        ->assertSet('showVendor', true)
        ->assertSee('Sharma Traders')
        ->call('pickItem', $this->chalk->id)
        ->set('lines.0.qty', '11')
        ->assertSee('Only 10 pcs in stock.')
        ->set('lines.0.qty', '4')
        ->call('saveVendor')
        ->assertHasErrors('form.vendor_ledger_id')
        ->set('form.vendor_ledger_id', (string) $vendor->id)
        ->set('form.bill_no', 'CN-7')
        ->call('saveVendor')
        ->assertHasNoErrors()
        ->assertSet('showVendor', false)
        ->assertSee('To Sharma Traders');

    $entry = StockEntry::query()->where('type', StockEntry::RETURN)->sole();
    expect($entry->return_from)->toBe(StockEntry::FROM_VENDOR)
        ->and($entry->bill_no)->toBe('CN-7')
        ->and($entry->total_amount)->toBe('20.00')
        ->and(inventoryReturnsQty($this->chalk))->toBe('6.000');
});

it('lets a store keeper in, and keeps a teacher out of the screen and its actions', function () {
    $this->actingAs($this->inventoryUser('store_keeper'));
    Livewire::test(Returns::class)->assertOk();

    $this->actingAs($this->inventoryUser('teacher'));
    $this->get(route('inventory.returns'))->assertForbidden();
    Livewire::test(Returns::class)->assertForbidden();
});
