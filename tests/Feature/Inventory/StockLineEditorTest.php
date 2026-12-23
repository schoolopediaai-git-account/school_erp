<?php

use App\Livewire\Inventory\StockIn;
use App\Livewire\Inventory\StockOut;
use App\Models\Inventory\Item;
use App\Models\Inventory\StockEntry;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| The shared line editor (EditsStockLines) on the Stock in and Stock out
| bases: search by two letters, stock on every line, the rate from the last
| purchase, "+ New item", the total, and the red "only N in stock".
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->copy = $this->variant($this->item('Copy 100 page', ['code' => 'C100']));
    $this->item('Copy 200 page');
    $this->item('Chalk');
});

it('finds items by two letters of the name or the code, with what the store holds', function () {
    $this->receive($this->copy, '45', '20');

    $screen = Livewire::test(StockIn::class)->call('start');

    expect($screen->instance()->stockLineMatches())->toBe([]);

    $matches = $screen->set('itemSearch', 'cop')->instance()->stockLineMatches();
    expect(array_column($matches, 'name'))->toBe(['Copy 100 page', 'Copy 200 page'])
        ->and($matches[0]['label'])->toBe('C100 · In stock: 45 pcs');

    expect(array_column($screen->set('itemSearch', 'c10')->instance()->stockLineMatches(), 'name'))->toBe(['Copy 100 page']);

    $screen->set('itemSearch', 'cop')->assertSee('Copy 200 page')->assertSee('New item');
});

it('adds a line with the last purchase rate, totals it, and saves Stock in', function () {
    $this->receive($this->copy, '10', '20');

    Livewire::test(StockIn::class)
        ->call('start')
        ->call('pickItem', $this->copy->id)
        ->assertDispatched('stock-line-added', index: 0)
        ->assertSet('lines.0.rate', '20.00')
        ->assertSet('lines.0.in_stock', '10.000')
        ->assertSet('itemSearch', '')
        ->set('lines.0.qty', '5')
        ->assertSee('₹100.00')
        ->set('lines.0.unit_id', $this->unit('box')->id)
        ->assertSet('lines.0.rate', '200.00')
        ->set('lines.0.qty', '2')
        ->assertSee('₹400.00')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('lines', [])
        ->assertDispatched('toast');

    expect(app(StockService::class)->inStock($this->copy->id, $this->store->id))->toBe('30.000')
        ->and(StockEntry::query()->latest('id')->value('number'))->toBe('IN/2026-27/0002');
});

it('makes a new item from the search box and puts it on a line', function () {
    Livewire::test(StockIn::class)
        ->call('start')
        ->set('itemSearch', 'Whiteboard marker')
        ->call('startQuickItem')
        ->assertSet('quickAdding', true)
        ->assertSet('quickItem.name', 'Whiteboard marker')
        ->set('quickItem.rate', '25')
        ->call('saveQuickItem')
        ->assertHasNoErrors()
        ->assertSet('quickAdding', false)
        ->assertSet('lines.0.label', 'Whiteboard marker')
        ->assertSet('lines.0.rate', '25.00');

    expect(Item::query()->where('name', 'Whiteboard marker')->value('purchase_rate'))->toBe('25.00');

    // A name already there is refused on the name box.
    Livewire::test(StockIn::class)
        ->call('start')
        ->set('itemSearch', 'Chalk')
        ->call('startQuickItem')
        ->call('saveQuickItem')
        ->assertHasErrors('quickItem.name');
});

it('shows “only N in stock” on Stock out and will not save it', function () {
    $this->receive($this->copy, '4', '20');

    $screen = Livewire::test(StockOut::class)
        ->call('start')
        ->set('form.department_code', 'ADMIN')
        ->call('pickItem', $this->copy->id)
        ->set('lines.0.qty', '6')
        ->assertSee('Only 4 pcs in stock.')
        ->assertDontSee('₹')
        ->call('save')
        ->assertHasErrors('lines.0.qty');

    expect(StockEntry::query()->where('type', StockEntry::ISSUE)->count())->toBe(0);

    $screen->set('lines.0.qty', '4')->call('save')->assertHasNoErrors();
    expect(app(StockService::class)->inStock($this->copy->id, $this->store->id))->toBe('0.000');
});

it('puts a refusal from the service on the right box', function () {
    Livewire::test(StockOut::class)
        ->call('start')
        ->call('pickItem', $this->copy->id)
        ->set('lines.0.qty', '0')
        ->call('save')
        ->assertHasErrors(['lines.0.qty', 'form.department_code']);

    Livewire::test(StockIn::class)
        ->call('start')
        ->call('save')
        ->assertHasErrors('lines');
});

it('switches a line between sizes of its item, and refuses another item’s size', function () {
    $shirt = $this->item('School shirt', ['sizes' => ['28', '30']]);
    $s28 = $this->variant($shirt, '28');
    $s30 = $this->variant($shirt, '30');
    $this->receive($s30, '6', '150');

    Livewire::test(StockIn::class)
        ->call('start')
        ->call('pickItem', $s28->id)
        ->assertSet('lines.0.name', 'School shirt')
        ->assertSet('lines.0.in_stock', '0.000')
        ->set('lines.0.item_variant_id', $s30->id)
        ->assertSet('lines.0.label', 'School shirt · 30')
        ->assertSet('lines.0.in_stock', '6.000')
        ->assertSet('lines.0.rate', '150.00')
        ->set('lines.0.item_variant_id', $this->copy->id)
        ->assertSet('lines.0.item_variant_id', $s30->id)
        ->assertSet('lines.0.label', 'School shirt · 30');

    // An item with one size gets no size box.
    Livewire::test(StockIn::class)->call('start')->call('pickItem', $this->copy->id)->assertSet('lines.0.sizes', []);
});
