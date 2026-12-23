<?php

use App\Livewire\Dashboard;
use App\Livewire\Inventory\StockList;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\StockHandoverDue;
use App\Models\Staff;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\StockListService;
use App\Services\Inventory\StockService;
use App\Support\Dashboard\DashboardSections;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Inventory dashboard (M19-29, inventory-module.md §6): the Stock page's
| "needs doing" tiles - waiting for approval, still out past the due date,
| still to give, entries today - each opening its page and shown only to
| whoever may open it; and the Low stock card on the main dashboard.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-01 10:00:00'));
    $this->setUpInventory();
    $this->stock = app(StockService::class);
    $this->keeper = $this->inventoryUser('store_keeper');

    $this->chalk = $this->variant($this->item('Chalk', ['reorder_level' => '10']));
    $this->beaker = $this->variant($this->item('Beaker', ['is_returnable' => true]));
    $this->receive($this->chalk, '20', '10');
    $this->receive($this->beaker, '10', '100');

    // A loan due back on the 5th, never returned.
    $teacher = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $this->stock->issue([
        'entry_date' => '2026-10-01', 'store_id' => $this->store->id, 'staff_id' => $teacher->id,
        'lines' => [['item_variant_id' => $this->beaker->id, 'qty' => '2', 'due_back_date' => '2026-10-05']],
    ], $this->admin);

    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));

    // A write-off over the limit, waiting for the principal.
    InventorySetting::current()->update(['writeoff_approval_limit' => '100']);
    $this->stock->writeOff([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->beaker->id, 'qty' => '3', 'reason_code' => 'BROKEN']],
    ], $this->keeper);

    // Chalk down to 8 of a level of 10: low.
    $this->issue($this->chalk, '12');

    // Two children paid for a kit and wait for it.
    $head = $this->inventoryFeeHead('Uniform + Books');
    $kit = app(InventoryKitService::class)->saveKit(null, ['name' => 'Class 5 kit', 'fee_head_id' => $head->id, 'lines' => [['item_id' => $this->chalk->item_id, 'qty' => '1']]]);
    foreach (['Riya', 'Kabir'] as $name) {
        StockHandoverDue::query()->create([
            'academic_session_id' => $this->session->id, 'student_id' => $this->inventoryStudent('V', $name)->id,
            'item_kit_id' => $kit->id, 'item_id' => $this->chalk->item_id, 'qty_due' => '1', 'status' => StockHandoverDue::OPEN,
        ]);
    }
});

it('counts what needs doing', function () {
    expect(app(StockListService::class)->alerts())->toBe(['approvals' => 1, 'overdue' => 1, 'to_give' => 2, 'today' => 2]);
});

it('shows the admin every tile, each opening its page', function () {
    Livewire::test(StockList::class)
        ->assertSeeHtml('data-tile="approvals"')->assertSeeHtml(route('inventory.approvals'))
        ->assertSeeHtml('data-tile="overdue"')->assertSeeHtml(route('inventory.returns'))
        ->assertSeeHtml('data-tile="to-give"')->assertSeeHtml(route('inventory.handover'))
        ->assertSeeHtml('data-tile="today"')->assertSeeHtml(e(route('inventory.entries', ['period' => 'today'])))
        ->assertSee('Waiting to be passed')->assertSee('Still out past due date')->assertSee('Still to give')
        ->assertSee('Children paid with the fees, not handed over');
});

it('keeps the approval tile from a store keeper, and both loan tiles from a viewer', function () {
    $this->actingAs($this->keeper);
    Livewire::test(StockList::class)
        ->assertDontSeeHtml('data-tile="approvals"')
        ->assertSeeHtml('data-tile="overdue"')->assertSeeHtml('data-tile="to-give"')->assertSeeHtml('data-tile="today"');

    $this->actingAs($this->inventoryUser('accountant'));
    Livewire::test(StockList::class)
        ->assertDontSeeHtml('data-tile="approvals"')->assertDontSeeHtml('data-tile="overdue"')->assertDontSeeHtml('data-tile="to-give"')
        ->assertSeeHtml('data-tile="today"');
});

it('lists the lowest items for the dashboard card', function () {
    $low = app(StockListService::class)->lowStock();

    expect($low['count'])->toBe(1)
        ->and($low['items'][0])->toMatchArray(['item' => 'Chalk', 'qty' => '8.000', 'reorder' => '10.000', 'unit' => 'pcs']);
});

it('puts a Low stock card on the principal’s dashboard, opening the low stock list', function () {
    $this->actingAs($this->inventoryUser('principal'));

    Livewire::test(Dashboard::class)
        ->assertSeeHtml('data-section="dashboard.inventory"')
        ->assertSee('Low stock')
        ->assertSee('Chalk')
        ->assertSeeHtml(e(route('inventory.stock', ['low' => 1])));
});

it('says so when nothing is low', function () {
    $this->receive($this->chalk, '10', '10');
    $this->actingAs($this->inventoryUser('principal'));

    Livewire::test(Dashboard::class)
        ->assertSeeHtml('data-low-stock="none"')
        ->assertSee('Nothing is running low.');
});

it('shows no Low stock card without the Stock page, or with the card switched off', function () {
    $teacher = $this->inventoryUser('teacher');
    $this->actingAs($teacher);
    expect(DashboardSections::visible($teacher))->not->toContain('dashboard.inventory');
    Livewire::test(Dashboard::class)->assertDontSeeHtml('data-section="dashboard.inventory"');

    $principal = $this->inventoryUser('principal');
    expect(DashboardSections::visible($principal))->toContain('dashboard.inventory');
});

it('opens Stock filtered to low stock from the card’s address', function () {
    $this->get(route('inventory.stock', ['low' => 1]))->assertOk()->assertSee('Chalk')->assertDontSee('Beaker');
});
