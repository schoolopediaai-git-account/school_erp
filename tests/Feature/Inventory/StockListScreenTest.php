<?php

use App\Livewire\Inventory\StockList;
use App\Models\Inventory\ItemCategory;
use App\Models\Inventory\Store;
use App\Models\School;
use App\Services\Inventory\StockListService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Stock (M19-04): what each store holds, low stock first and red, the store /
| category / low-only filters, the tiles, a line's movements in the drawer,
| the Excel export - and money only for someone with inventory.reports.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
});

/** The workbook a StreamedResponse would send, read back. @return list<list<mixed>> */
function stockSheetRows($response): array
{
    ob_start();
    $response->sendContent();
    $bytes = (string) ob_get_clean();
    $file = tempnam(sys_get_temp_dir(), 'stk').'.xlsx';
    file_put_contents($file, $bytes);
    $rows = iterator_to_array(Sheet::rows($file));
    @unlink($file);

    return array_values($rows);
}

it('points to Setup and Opening stock when nothing is set up', function () {
    Livewire::test(StockList::class)
        ->assertSee('No items yet')
        ->assertSee(route('inventory.setup'))
        ->assertSee(route('inventory.opening'))
        ->assertViewHas('rows', null);
});

it('lists low stock first and marks it, and filters to low only', function () {
    $apple = $this->variant($this->item('Apple paper'));
    $chalk = $this->variant($this->item('Chalk', ['reorder_level' => '10']));
    $zebra = $this->variant($this->item('Zebra pen', ['reorder_level' => '5']));
    $this->variant($this->item('Duster'));

    $this->receive($apple, '50', '2');
    $this->receive($chalk, '12', '20');
    $this->issue($chalk, '4');            // 8 left, below 10
    $this->receive($zebra, '20', '10');

    $component = Livewire::test(StockList::class);
    $rows = collect($component->viewData('rows')->items());

    expect($rows->pluck('item')->all())->toBe(['Chalk', 'Apple paper', 'Duster', 'Zebra pen'])
        ->and($rows->first()['low'])->toBeTrue()
        ->and($rows->first()['qty'])->toBe('8.000')
        ->and($rows->where('low', true)->count())->toBe(1)
        ->and($rows->firstWhere('item', 'Duster')['store'])->toBeNull();

    $component->assertSeeHtml('data-low="1"')->assertSee('Low');

    expect($component->viewData('tiles'))->toMatchArray(['items' => 4, 'low' => 1, 'zero' => 1]);

    $component->set('low', true);
    expect(collect($component->viewData('rows')->items())->pluck('item')->all())->toBe(['Chalk']);

    $component->call('clearFilters')->call('showLow');
    expect($component->get('low'))->toBeTrue();

    // The Stock value tile lists only what holds something; Items shows all again.
    $component->call('showInStock');
    expect($component->get('low'))->toBeFalse()
        ->and($component->instance()->cardLabel())->toBe('In stock')
        ->and(collect($component->viewData('rows')->items())->pluck('item')->sort()->values()->all())->toBe(['Apple paper', 'Chalk', 'Zebra pen']);

    $component->call('showAll');
    expect($component->get('instock'))->toBeFalse()
        ->and($component->viewData('rows')->total())->toBe(4);
});

it('filters by store, category and search', function () {
    $lab = Store::query()->create(['name' => 'Lab room', 'sort_order' => 20]);
    $stationery = ItemCategory::query()->where('name', 'Stationery')->value('id');
    $chalk = $this->variant($this->item('Chalk', ['category_id' => $stationery]));
    $beaker = $this->variant($this->item('Beaker'));

    $this->receive($chalk, '10', '20');
    $this->receive($beaker, '4', '100', [], $lab);

    $c = Livewire::test(StockList::class);
    expect($c->viewData('rows')->total())->toBe(2);

    $c->set('store', (string) $lab->id);
    $rows = collect($c->viewData('rows')->items());
    // With a store chosen every size shows once, for that store.
    expect($rows->firstWhere('item', 'Beaker')['qty'])->toBe('4.000')
        ->and($rows->firstWhere('item', 'Chalk')['qty'])->toBe('0.000');

    $c->set('store', '')->set('category', (string) $stationery);
    expect(collect($c->viewData('rows')->items())->pluck('item')->all())->toBe(['Chalk']);

    $c->set('category', '')->set('search', 'beak');
    expect(collect($c->viewData('rows')->items())->pluck('item')->all())->toBe(['Beaker']);
});

it('shows the value of stock only to someone with the reports permission', function () {
    $chalk = $this->variant($this->item('Chalk'));
    $this->receive($chalk, '10', '123.45');

    Livewire::test(StockList::class)
        ->assertSee('Stock value')
        ->assertSee('₹1,234.50')
        ->assertViewHas('canSeeValue', true);

    $this->actingAs($this->inventoryUser('store_keeper'));

    $keeper = Livewire::test(StockList::class)
        ->assertDontSee('Stock value')
        ->assertDontSee('₹1,234.50')
        ->assertViewHas('canSeeValue', false);

    $keeper->call('open', $chalk->id, $this->store->id)->assertDontSee('₹1,234.50');

    // The export leaves the column out for them too.
    $export = app(StockListService::class)->export([], false, 'x.xlsx');
    expect(stockSheetRows($export)[0])->not->toContain('Value');
    $withValue = app(StockListService::class)->export([], true, 'x.xlsx');
    $rows = stockSheetRows($withValue);
    expect($rows[0])->toContain('Value')
        ->and($rows[1][0])->toBe('Chalk')
        ->and((float) $rows[1][4])->toBe(10.0);
});

it('opens a line with its recent movements and the balance after each', function () {
    $chalk = $this->variant($this->item('Chalk'));
    $in = $this->receive($chalk, '10', '20');
    $out = $this->issue($chalk, '3');

    $c = Livewire::test(StockList::class)->call('open', $chalk->id, $this->store->id);
    $line = $c->viewData('line');

    expect($line['row']['qty'])->toBe('7.000')
        ->and($line['movements'])->toHaveCount(2)
        ->and($line['movements'][0])->toMatchArray(['number' => $out->number, 'qty' => '-3.000', 'balance' => '7.000'])
        ->and($line['movements'][1])->toMatchArray(['number' => $in->number, 'qty' => '10.000', 'balance' => '10.000']);

    $c->assertSee($out->number)->assertSee('Recent movements');

    $c->call('close')->assertViewHas('line', null);
});

it('exports the current view to Excel', function () {
    $this->variant($this->item('Chalk'));

    Livewire::test(StockList::class)->call('export')->assertFileDownloaded('stock-2026-10-08.xlsx');
});

it('turns away a login without the stock permission', function () {
    $this->actingAs($this->inventoryUser('teacher'));

    $this->get(route('inventory.stock'))->assertForbidden();
});

it('shows no other school’s stock', function () {
    $chalk = $this->variant($this->item('Chalk'));
    $this->receive($chalk, '10', '20');

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    (fn () => $this->school = $other)->call(app(SchoolContext::class));
    app(LookupCatalogue::class)->forget();

    $service = app(StockListService::class);
    expect($service->hasItems())->toBeFalse()
        ->and($service->page([])->total())->toBe(0)
        ->and($service->tiles(null))->toMatchArray(['items' => 0, 'value' => '0.00', 'low' => 0, 'zero' => 0])
        ->and($service->line($chalk->id, $this->store->id))->toBeNull();
});
