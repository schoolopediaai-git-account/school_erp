<?php

use App\Livewire\Inventory\Shortfall;
use App\Models\FeeReceipt;
use App\Models\Inventory\StockHandoverDue;
use App\Services\FeeCollectionService;
use App\Services\Inventory\HandoverDueService;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\InventoryMasterService;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| What to order (M19-36): size-wise still to give minus stock, only what
| needs ordering by default, every size on the toggle, the store filter,
| the plain-words line on top, the Excel export - pieces only, no money.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();

    $this->shirt = $this->item('School shirt', ['sizes' => ['28', '30']]);
    $this->tie = $this->item('Tie');
    $this->receive($this->variant($this->shirt, '28'), '3', '200');
    $this->receive($this->variant($this->shirt, '30'), '1', '200');
    $this->receive($this->variant($this->tie), '10', '50');

    $head = $this->inventoryFeeHead('Uniform + Books');
    app(InventoryKitService::class)->saveKit(null, ['name' => 'Class 5 kit', 'fee_head_id' => $head->id, 'lines' => [
        ['item_id' => $this->shirt->id, 'qty' => '2'], ['item_id' => $this->tie->id, 'qty' => '1'],
    ]]);

    $this->children = collect(['Riya', 'Amit', 'Neha'])->map(fn ($n) => $this->inventoryStudent('V', $n));
    foreach ($this->children as $child) {
        $this->inventoryBill($child, $head, 2500);
        inventoryHandoverShortfallPay($child, 2500);
    }

    // Riya and Amit need 28; Neha's size is not noted.
    foreach ($this->children->take(2) as $child) {
        app(HandoverDueService::class)->noteSize(
            StockHandoverDue::query()->where('student_id', $child->id)->where('item_id', $this->shirt->id)->sole(),
            $this->variant($this->shirt, '28')->id,
            $this->admin,
        );
    }
});

function inventoryHandoverShortfallPay($student, float $amount): FeeReceipt
{
    return app(FeeCollectionService::class)->collect($student, $amount, ['mode_code' => 'CASH']);
}

/** @return list<list<mixed>> */
function inventoryHandoverSheetRows($response): array
{
    ob_start();
    $response->sendContent();
    $bytes = (string) ob_get_clean();
    $file = tempnam(sys_get_temp_dir(), 'sho').'.xlsx';
    file_put_contents($file, $bytes);
    $rows = iterator_to_array(Sheet::rows($file));
    @unlink($file);

    return array_values($rows);
}

it('shows only what needs ordering, with every size on the toggle, and says it in plain words', function () {
    $c = Livewire::test(Shortfall::class)->assertOk();

    // 28: 4 owed, 3 held -> 1. Not noted: Neha's 2 against the spare 30 -> 1. Tie: enough.
    $rows = collect($c->viewData('rows'));
    expect($rows)->toHaveCount(2)
        ->and($rows->firstWhere('item_variant_id', $this->variant($this->shirt, '28')->id))->toMatchArray(['pending' => '4.000', 'in_stock' => '3.000', 'to_order' => '1.000'])
        ->and($rows->first(fn ($r) => $r['item_variant_id'] === null))->toMatchArray(['pending' => '2.000', 'in_stock' => '1.000', 'to_order' => '1.000'])
        ->and($c->viewData('summary'))->toMatchArray(['students' => 3, 'to_order' => '2.000', 'sizes' => 2]);

    $c->assertSee('3 students are waiting for their set.')
        ->assertSee('To give everyone, order 2 pcs more, across 2 sizes.')
        ->assertSee('Size not noted')
        ->assertDontSee('Tie');

    $c->set('all', true);
    expect($c->viewData('rows'))->toHaveCount(3);
    $c->assertSee('Tie');
});

it('counts against one store when one is chosen', function () {
    $lab = app(InventoryMasterService::class)->saveStore(null, ['name' => 'Uniform room']);
    $this->receive($this->variant($this->shirt, '28'), '5', '200', [], $lab);

    // Every store: 8 of 28 held, enough for the 4 noted.
    $all = Livewire::test(Shortfall::class);
    expect(collect($all->viewData('rows'))->firstWhere('item_variant_id', $this->variant($this->shirt, '28')->id))->toBeNull();

    $one = Livewire::test(Shortfall::class)->set('store', (string) $this->store->id);
    expect(collect($one->viewData('rows'))->firstWhere('item_variant_id', $this->variant($this->shirt, '28')->id)['to_order'])->toBe('1.000');
    $one->assertSee('Uniform room');
});

it('exports what to order to Excel', function () {
    Livewire::test(Shortfall::class)->call('export')->assertFileDownloaded('what-to-order-2026-10-08.xlsx');

    $rows = inventoryHandoverSheetRows((new Shortfall)->export(app(HandoverDueService::class)));
    expect($rows[0])->toBe(['Item', 'Size', 'Still to give', 'In stock', 'To order', 'Unit'])
        ->and($rows)->toHaveCount(3)
        ->and($rows[1][0])->toBe('School shirt')
        ->and((float) $rows[1][4])->toBe(1.0);
});

it('says so when nothing needs ordering or nobody is waiting', function () {
    $this->receive($this->variant($this->shirt, '28'), '10', '200');
    $this->receive($this->variant($this->shirt, '30'), '10', '200');

    Livewire::test(Shortfall::class)->assertSee('has enough to give everyone now')->assertSee('There is enough in stock');

    StockHandoverDue::query()->update(['status' => StockHandoverDue::CANCELLED, 'cancelled_at' => now(), 'cancelled_reason' => 'Test']);
    Livewire::test(Shortfall::class)->assertSee('Nobody is waiting for a set.')->assertSee('No set is waiting to be given.');
});

it('shows a store keeper pieces and never money, and turns a teacher away', function () {
    $this->actingAs($this->inventoryUser('store_keeper'));
    $this->get(route('inventory.shortfall'))->assertOk()->assertSee('What to order')->assertSee('School shirt');
    Livewire::test(Shortfall::class)->assertOk()->assertSee('School shirt')->assertDontSee('₹');

    $this->actingAs($this->inventoryUser('teacher'));
    $this->get(route('inventory.shortfall'))->assertForbidden();
    Livewire::test(Shortfall::class)->assertForbidden();
});
