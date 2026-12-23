<?php

use App\Http\Controllers\Inventory\StockSlipController;
use App\Livewire\Inventory\Sale;
use App\Models\FeeDemand;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockHandoverDue;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Services\FeeOneOffChargeService;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\StockService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Sell to a student (Becha, M19-26): the student by Class then Section then
| name, or by a name typed; a set adds its lines, each needing its size;
| the sale price read-only for the store keeper; paid now (mode, number,
| receipt) or added to the fees (a one-off fee line); settings hide what
| they switch off; teachers are kept out.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();

    $this->shirt = $this->item('School shirt', ['sizes' => ['28', '30'], 'sale_rate' => '350']);
    $this->s28 = $this->variant($this->shirt, '28');
    $this->s30 = $this->variant($this->shirt, '30');
    $this->tie = $this->item('School tie', ['sale_rate' => '80']);
    $this->tieV = $this->variant($this->tie);
    $this->receive($this->s28, '10', '200');
    $this->receive($this->s30, '10', '200');
    $this->receive($this->tieV, '20', '40');

    $this->riya = $this->inventoryStudent('V', 'Riya');
    $this->classV = SchoolClass::query()->where('code', 'V')->firstOrFail();
    $this->sectionA = Section::query()->where('name', 'A')->firstOrFail();
    $this->classV->sections()->attach($this->sectionA->id, ['is_active' => true, 'school_id' => $this->school->id]);
    $this->aman = $this->inventoryStudent('VI', 'Aman');
});

/** A set for Class V: shirt x 2 and a tie. */
function inventorySaleScreenKit($test, ?int $classId = null, string $name = 'Class 5 uniform set')
{
    return app(InventoryKitService::class)->saveKit(null, [
        'name' => $name,
        'class_id' => $classId,
        'lines' => [['item_id' => $test->shirt->id, 'qty' => '2'], ['item_id' => $test->tie->id, 'qty' => '1']],
    ]);
}

it('finds the student by Class, then Section, then the name - two separate dropdowns', function () {
    $screen = Livewire::test(Sale::class)
        ->call('start')
        ->assertSee('Choose the class first')
        ->set('classId', (string) $this->classV->id)
        ->assertSet('sectionId', '')
        ->assertSee('Riya')
        ->assertDontSee('Aman')
        ->set('sectionId', (string) $this->sectionA->id)
        ->assertSee('Riya')
        ->call('pickStudent', $this->riya->id)
        ->assertSet('form.student_id', (string) $this->riya->id)
        ->assertSee('Change')
        ->assertSee('Class V');

    // Changing the student keeps the class, so the next child is one tap away.
    $screen->call('changeStudent')
        ->assertSet('form.student_id', '')
        ->assertSet('classId', (string) $this->classV->id);
});

it('finds the student by a name typed, and refuses one not enrolled this session', function () {
    $outsider = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Rohan']);

    Livewire::test(Sale::class)
        ->call('start')
        ->set('studentSearch', 'ama')
        ->assertSee('Aman')
        ->assertDontSee('Riya')
        ->set('studentSearch', 'roh')
        ->assertSee('No student this session matches')
        ->call('pickStudent', $outsider->id)
        ->assertSet('form.student_id', '')
        ->assertDispatched('toast');
});

it('adds a set: its lines arrive, sizes are asked for, and the total follows', function () {
    $kit = inventorySaleScreenKit($this, $this->classV->id);
    $other = inventorySaleScreenKit($this, null, 'Diary pack');
    $sixth = inventorySaleScreenKit($this, $this->aman->enrollments()->value('school_class_id'), 'Class 6 set');

    $screen = Livewire::test(Sale::class)
        ->call('start')
        ->call('pickStudent', $this->riya->id)
        ->assertSee('Class 5 uniform set')
        ->assertSee('Diary pack')
        ->assertDontSee('Class 6 set')
        ->call('addKit', $kit->id)
        ->assertCount('lines', 2)
        ->assertSet('lines.0.item_variant_id', null)
        ->assertSet('lines.0.qty', '2')
        ->assertSet('lines.1.item_variant_id', $this->tieV->id)
        ->assertSee('Choose the size.');

    expect($screen->instance()->stockLineMissingSizes())->toBe([0])
        ->and($screen->instance()->stockLinesTotal())->toBe('80.00');

    // Saving with a size missing is refused on that line, nothing is sold.
    $screen->call('save')->assertHasErrors('lines.0.item_variant_id');
    expect(StockEntry::query()->where('type', StockEntry::SALE)->count())->toBe(0);

    $screen->set('lines.0.item_variant_id', $this->s30->id)
        ->assertSet('lines.0.rate', '350.00')
        ->assertSet('lines.0.in_stock', '10.000');

    expect($screen->instance()->stockLineMissingSizes())->toBe([])
        ->and($screen->instance()->stockLinesTotal())->toBe('780.00');
});

it('saves a sale paid now with its mode and number, and offers the receipt', function () {
    $kit = inventorySaleScreenKit($this, $this->classV->id);

    $screen = Livewire::test(Sale::class)
        ->call('start')
        ->call('pickStudent', $this->riya->id)
        ->call('addKit', $kit->id)
        ->set('lines.0.item_variant_id', $this->s28->id)
        ->set('form.payment_mode_code', 'UPI')
        ->set('form.payment_ref', 'UPI-778')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast')
        ->assertSet('showForm', false)
        ->assertSet('savedNumber', 'SALE/2026-27/0001')
        ->assertSet('savedPaidNow', true);

    $sale = StockEntry::query()->where('type', StockEntry::SALE)->sole();
    expect($sale->payment)->toBe(StockEntry::PAY_NOW)
        ->and($sale->student_id)->toBe($this->riya->id)
        ->and($sale->total_amount)->toBe('780.00')
        ->and($sale->payment_ref)->toBe('UPI-778')
        ->and(app(LookupCatalogue::class)->code($sale->payment_mode_id))->toBe('UPI')
        ->and($sale->fee_demand_id)->toBeNull()
        ->and(app(StockService::class)->inStock($this->s28->id, $this->store->id))->toBe('8.000');

    $screen->assertSee('Print receipt')
        ->assertSee(route('inventory.slip', $sale->id), false)
        ->assertSee('Sold today')
        ->assertSee('School shirt · 28 × 2');

    // The receipt prints; a sale to the fees has none.
    $this->get(route('inventory.slip', $sale->id))->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('adds a sale to the fee dues: a one-off fee line, seen through the Fees service', function () {
    $screen = Livewire::test(Sale::class)
        ->call('start')
        ->call('pickStudent', $this->riya->id)
        ->assertSee('Add to fee dues')
        ->call('pickItem', $this->tieV->id)
        ->set('lines.0.qty', '2')
        ->set('form.payment', 'fee_dues')
        ->assertSee('No money is taken now.')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('savedPaidNow', false)
        ->assertDontSee('Print receipt');

    $sale = StockEntry::query()->where('type', StockEntry::SALE)->sole();
    $standing = app(FeeOneOffChargeService::class)->standing($sale->fee_demand_id);

    expect($sale->payment)->toBe(StockEntry::PAY_FEE_DUES)
        ->and($sale->fee_demand_id)->not->toBeNull()
        ->and(FeeDemand::query()->find($sale->fee_demand_id)?->student_id)->toBe($this->riya->id)
        ->and($standing)->toBeArray()
        ->and($sale->total_amount)->toBe('160.00');

    $this->get(route('inventory.slip', $sale->id))->assertNotFound();
});

it('asks how it was paid, and keeps the price read-only for the store keeper', function () {
    $this->actingAs($this->inventoryUser('store_keeper'));

    $screen = Livewire::test(Sale::class)
        ->call('start')
        ->call('pickStudent', $this->riya->id)
        ->call('pickItem', $this->tieV->id)
        ->set('lines.0.qty', '1')
        ->set('lines.0.rate', '1')   // typed through the browser - not sent
        ->set('form.payment_mode_code', '')
        ->call('save')
        ->assertHasErrors('form.payment_mode_code');

    expect($screen->instance()->stockLinePayload()[0])->not->toHaveKey('rate');

    $screen->set('form.payment_mode_code', 'CASH')->call('save')->assertHasNoErrors();
    expect(StockEntry::query()->where('type', StockEntry::SALE)->sole()->total_amount)->toBe('80.00');
});

it('lets someone with inventory.settings type over the price', function () {
    $screen = Livewire::test(Sale::class)
        ->call('start')
        ->call('pickStudent', $this->riya->id)
        ->call('pickItem', $this->tieV->id)
        ->set('lines.0.qty', '1')
        ->set('lines.0.rate', '70')
        ->call('save')
        ->assertHasNoErrors();

    expect(StockEntry::query()->where('type', StockEntry::SALE)->sole()->total_amount)->toBe('70.00');
});

it('refuses more than the store holds, on the line', function () {
    Livewire::test(Sale::class)
        ->call('start')
        ->call('pickStudent', $this->riya->id)
        ->call('pickItem', $this->tieV->id)
        ->set('lines.0.qty', '21')
        ->assertSee('Only 20 pcs in stock.')
        ->call('save')
        ->assertHasErrors('lines.0.qty');

    expect(StockEntry::query()->where('type', StockEntry::SALE)->count())->toBe(0);
});

it('hides “Add to fee dues” when settings switch it off, and the whole form when selling is off', function () {
    $settings = InventorySetting::current();
    $settings->update(['allow_sale_to_fee_dues' => false]);

    $screen = Livewire::test(Sale::class)
        ->call('start')
        ->call('pickStudent', $this->riya->id)
        ->assertDontSee('Add to fee dues')
        ->set('form.payment', 'fee_dues')
        ->assertSet('form.payment', 'now');

    $settings->update(['sells_to_students' => false]);

    Livewire::test(Sale::class)
        ->assertSee('Selling is switched off')
        ->assertDontSeeHtml('dusk="sale-start"')
        ->call('start')
        ->assertSet('showForm', false);
});

it('offers no “+ New item” at the counter', function () {
    Livewire::test(Sale::class)
        ->call('start')
        ->call('pickStudent', $this->riya->id)
        ->set('itemSearch', 'zzz')
        ->assertSee('No item matches')
        ->assertDontSeeHtml('dusk="stock-quick-item"');
});

it('keeps a teacher out of the screen', function () {
    $this->actingAs($this->inventoryUser('teacher'));

    $this->get(route('inventory.sale'))->assertForbidden();
    Livewire::test(Sale::class)->assertForbidden();
});

it('opens for the store keeper', function () {
    $this->actingAs($this->inventoryUser('store_keeper'));

    $this->get(route('inventory.sale'))->assertOk()->assertSee('Sell (Becha)');
});

it('prints a handover against paid fees, and a size exchange, as a slip with no money', function () {
    $kit = inventorySaleScreenKit($this, $this->classV->id);
    $due = StockHandoverDue::query()->create([
        'academic_session_id' => $this->session->id, 'student_id' => $this->riya->id, 'item_kit_id' => $kit->id,
        'item_id' => $this->tie->id, 'qty_due' => '1', 'qty_given' => '0', 'status' => StockHandoverDue::OPEN,
    ]);
    $stock = app(StockService::class);

    $handover = $stock->handOver([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'student_id' => $this->riya->id,
        'lines' => [['stock_handover_due_id' => $due->id, 'item_variant_id' => $this->tieV->id, 'qty' => '1']],
    ], $this->admin);

    expect($handover->payment)->toBe(StockEntry::PAY_FEES_PAID);
    $this->get(route('inventory.slip', $handover->id))->assertOk()->assertHeader('content-type', 'application/pdf');

    $html = view('pdf.inventory.handover-slip', StockSlipController::receiptData($handover, app(LookupCatalogue::class)))->render();
    expect($html)->toContain('Handover slip')
        ->toContain('Paid through fees - no money due')
        ->toContain('Riya')
        ->toContain('Class V · A')
        ->toContain($handover->number)
        ->not->toContain('₹');

    // A size exchange: the new size goes out on a sale with no money.
    $sale = $stock->sell([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'student_id' => $this->riya->id,
        'payment' => StockEntry::PAY_NOW, 'payment_mode_code' => 'CASH',
        'lines' => [['item_variant_id' => $this->s28->id, 'qty' => '1']],
    ], $this->admin);
    $stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'return_from' => StockEntry::FROM_STUDENT,
        'student_id' => $this->riya->id,
        'lines' => [['return_of_line_id' => $sale->lines->first()->id, 'qty' => '1', 'exchange_variant_id' => $this->s30->id]],
    ], $this->admin);
    $exchange = StockEntry::query()->where('type', StockEntry::SALE)->where('payment', StockEntry::PAY_EXCHANGE)->sole();

    $this->get(route('inventory.slip', $exchange->id))->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(view('pdf.inventory.handover-slip', StockSlipController::receiptData($exchange, app(LookupCatalogue::class)))->render())
        ->toContain('Size exchange - no money');

    Livewire::test(Sale::class)
        ->assertSee('Paid through fees')
        ->assertSee('Size exchange')
        ->assertSee(route('inventory.slip', $handover->id), false);
});
