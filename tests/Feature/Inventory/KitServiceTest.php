<?php

use App\Exceptions\DomainRefusal;
use App\Models\FeeHead;
use App\Models\Inventory\ItemKit;
use App\Models\Inventory\ItemKitLine;
use App\Models\Inventory\StockHandoverDue;
use App\Models\SchoolClass;
use App\Services\Inventory\InventoryKitService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpInventory;

/*
| Kits and sets (M19-25): a kit names items, not sizes; choosing it gives
| every line with its sizes; a fee head may be linked; remove is a soft
| delete, refused while a child is still owed it.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->kits = app(InventoryKitService::class);
    $this->shirt = $this->item('School shirt', ['sizes' => ['28', '30'], 'sale_rate' => '350']);
    $this->tie = $this->item('Tie', ['sale_rate' => '80']);
});

it('saves a kit of items and gives its lines with the sizes to choose from', function () {
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $kit = $this->kits->saveKit(null, [
        'name' => '  Class 5   uniform set ', 'class_id' => $class->id,
        'lines' => [['item_id' => $this->shirt->id, 'qty' => '2'], ['item_id' => $this->tie->id, 'qty' => '1']],
    ]);

    $filled = $this->kits->kitLines($kit);

    expect($kit->name)->toBe('Class 5 uniform set')
        ->and($kit->lines)->toHaveCount(2)
        ->and($filled['skipped'])->toBe([])
        ->and($filled['lines'][0])->toMatchArray(['name' => 'School shirt', 'qty' => '2.000', 'default_variant_id' => null])
        ->and(collect($filled['lines'][0]['variants'])->pluck('size')->all())->toBe(['28', '30'])
        ->and($filled['lines'][1]['default_variant_id'])->toBe($this->variant($this->tie)->id)
        ->and($this->kits->kits($class->id)->first()->id)->toBe($kit->id);

    // Saving again replaces the lines.
    $this->kits->saveKit($kit, ['name' => 'Class 5 uniform set', 'lines' => [['item_id' => $this->tie->id, 'qty' => '3']]]);
    expect(ItemKitLine::query()->where('item_kit_id', $kit->id)->pluck('qty')->all())->toBe(['3.000']);
});

it('refuses an item twice, a fraction of a counted item, a missing item and a system fee head', function () {
    $twice = fn () => $this->kits->saveKit(null, ['name' => 'Twice', 'lines' => [['item_id' => $this->tie->id, 'qty' => 1], ['item_id' => $this->tie->id, 'qty' => 1]]]);
    $half = fn () => $this->kits->saveKit(null, ['name' => 'Half', 'lines' => [['item_id' => $this->tie->id, 'qty' => '0.5']]]);
    $none = fn () => $this->kits->saveKit(null, ['name' => 'None', 'lines' => [['item_id' => 999999, 'qty' => 1]]]);

    $system = FeeHead::create(['code' => 'SYS', 'name' => 'System', 'system_key' => 'inventory_sale', 'is_active' => true,
        'kind_id' => app(LookupCatalogue::class)->id('fee_head_kind', 'OTHER')]);
    $linked = fn () => $this->kits->saveKit(null, ['name' => 'Linked', 'fee_head_id' => $system->id, 'lines' => [['item_id' => $this->tie->id, 'qty' => 1]]]);

    expect($twice)->toThrow(DomainRefusal::class, 'twice')
        ->and($half)->toThrow(DomainRefusal::class, 'whole')
        ->and($none)->toThrow(DomainRefusal::class, 'Choose the item')
        ->and($linked)->toThrow(DomainRefusal::class, 'fee head');
});

it('links a fee head, and removes a kit only when nobody is owed it, freeing the name', function () {
    $head = $this->inventoryFeeHead('Uniform + Books');
    $kit = $this->kits->saveKit(null, ['name' => 'Kit', 'fee_head_id' => $head->id, 'lines' => [['item_id' => $this->tie->id, 'qty' => 1]]]);

    expect($this->kits->kitsForFeeHead($head->id)->pluck('id')->all())->toBe([$kit->id])
        ->and($this->kits->feeHeadOptions())->toHaveKey($head->id);

    $due = StockHandoverDue::query()->create(['academic_session_id' => $this->session->id, 'student_id' => $this->inventoryStudent()->id,
        'item_kit_id' => $kit->id, 'item_id' => $this->tie->id, 'qty_due' => 1]);
    expect(fn () => $this->kits->removeKit($kit))->toThrow(DomainRefusal::class, 'still owed');

    $due->update(['status' => StockHandoverDue::CANCELLED]);
    $this->kits->removeKit($kit);

    expect(ItemKit::query()->find($kit->id))->toBeNull()
        ->and(ItemKit::withTrashed()->find($kit->id))->not->toBeNull()
        ->and($this->kits->saveKit(null, ['name' => 'Kit', 'lines' => [['item_id' => $this->tie->id, 'qty' => 1]]])->id)->not->toBe($kit->id);
});
