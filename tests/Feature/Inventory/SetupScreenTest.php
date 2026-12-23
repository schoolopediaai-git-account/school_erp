<?php

use App\Livewire\Inventory\Setup;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemCategory;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Store;
use App\Models\Inventory\Unit;
use App\Models\Staff;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| The Inventory setup screen (M19-19): items with sizes, categories, units
| and stores for the store keeper; the Settings tab only with
| inventory.settings. Every write goes through InventoryMasterService.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
});

it('opens for the admin with every tab, Settings included', function () {
    $this->actingAs($this->inventoryUser('admin'));

    $this->get(route('inventory.setup'))
        ->assertOk()
        ->assertSee(__('Store setup'))
        ->assertSeeHtml('dusk="tab-items"')
        ->assertSeeHtml('dusk="tab-settings"');
});

it('opens for the store keeper without the Settings tab', function () {
    $this->actingAs($this->inventoryUser('store_keeper'));

    $this->get(route('inventory.setup'))
        ->assertOk()
        ->assertSeeHtml('dusk="tab-stores"')
        ->assertDontSeeHtml('dusk="tab-settings"');
});

it('makes the starter units, categories and Main store on the first visit, and says start here', function () {
    // A school that has never opened inventory: nothing at all.
    InventorySetting::query()->delete();
    Unit::query()->withTrashed()->whereNotNull('base_unit_id')->forceDelete();
    Unit::query()->withTrashed()->forceDelete();
    ItemCategory::query()->withTrashed()->forceDelete();
    Store::query()->withTrashed()->forceDelete();

    Livewire::test(Setup::class)
        ->assertSee(__('Start here: add your first item'))
        ->assertSeeHtml('dusk="add-first-item"');

    expect(Unit::query()->pluck('code')->all())->toContain('pcs', 'box', 'kg')
        ->and(ItemCategory::query()->pluck('name')->all())->toContain('Stationery', 'Uniform')
        ->and(Store::query()->pluck('name')->all())->toBe(['Main store'])
        ->and(InventorySetting::current()->default_store_id)->toBe(Store::query()->value('id'));
});

it('lets the store keeper add an item with a category, a unit and sizes, then edit it', function () {
    $this->actingAs($this->inventoryUser('store_keeper'));
    $uniform = ItemCategory::query()->where('name', 'Uniform')->firstOrFail();

    Livewire::test(Setup::class)
        ->call('addItem')
        ->assertSet('drawer', 'item')
        ->set('itemForm.name', 'School shirt')
        ->set('itemForm.category_id', (string) $uniform->id)
        ->set('itemForm.unit_id', (string) $this->unit('pcs')->id)
        ->set('itemForm.sale_rate', '350')
        ->set('itemForm.reorder_level', '10')
        ->set('newSize', '26, 28')
        ->call('addSize')
        ->set('newSize', '30')
        ->call('addSize')
        ->set('newSize', '28')            // typed twice: kept once
        ->call('addSize')
        ->assertSet('sizes', ['26', '28', '30'])
        ->call('saveItem')
        ->assertHasNoErrors()
        ->assertSet('drawer', null)
        ->assertDispatched('toast')
        ->assertSee('School shirt');

    $shirt = Item::query()->where('name', 'School shirt')->firstOrFail();
    expect($shirt->category_id)->toBe($uniform->id)
        ->and($shirt->sale_rate)->toBe('350.00')
        ->and($shirt->variants()->pluck('size')->all())->toBe(['26', '28', '30']);

    Livewire::test(Setup::class)
        ->call('editItem', $shirt->id)
        ->assertSet('itemForm.name', 'School shirt')
        ->assertSet('itemForm.reorder_level', '10')
        ->call('removeSize', 0)
        ->set('newSize', '32')
        ->call('saveItem')                // a size typed but not added still counts
        ->assertHasNoErrors();

    expect($shirt->variants()->pluck('size')->all())->toBe(['28', '30', '32']);
});

it('needs a name and a unit, and nothing else', function () {
    Livewire::test(Setup::class)
        ->call('addItem')
        ->set('itemForm.unit_id', '')
        ->call('saveItem')
        ->assertHasErrors(['itemForm.name', 'itemForm.unit_id'])
        ->assertSet('drawer', 'item');

    Livewire::test(Setup::class)
        ->call('addItem')
        ->set('itemForm.name', 'Chalk')
        ->call('saveItem')
        ->assertHasNoErrors();

    $chalk = Item::query()->where('name', 'Chalk')->firstOrFail();
    expect($chalk->unit->code)->toBe('pcs')
        ->and($chalk->variants()->where('is_default', true)->count())->toBe(1);
});

it('lists, searches and filters items by category', function () {
    $stationery = ItemCategory::query()->where('name', 'Stationery')->firstOrFail();
    $this->item('Copy 100 page', ['code' => 'C100', 'category_id' => $stationery->id]);
    $this->item('Chalk');

    Livewire::test(Setup::class)
        ->assertSee(['Copy 100 page', 'Chalk'])
        ->set('search', 'c100')
        ->assertSee('Copy 100 page')->assertDontSee('Chalk')
        ->set('search', '')
        ->set('categoryFilter', (string) $stationery->id)
        ->assertSee('Copy 100 page')->assertDontSee('Chalk')
        ->call('clearFilters')
        ->assertSee('Chalk');
});

it('lets the store keeper add a category, a box unit and a store with its in charge', function () {
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ramesh', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $this->actingAs($this->inventoryUser('store_keeper'));

    Livewire::test(Setup::class)
        ->call('showTab', 'categories')
        ->call('addCategory')
        ->set('categoryForm.name', 'Art')
        ->call('saveCategory')
        ->assertHasNoErrors()
        ->assertSee('Art')
        ->call('showTab', 'units')
        ->call('addUnit')
        ->set('unitForm.code', 'pk5')
        ->set('unitForm.name', 'Pack of 5')
        ->set('unitForm.base_unit_id', (string) $this->unit('pcs')->id)
        ->assertSee('1 pk5 = how many pcs?')
        ->set('unitForm.factor', '5')
        ->assertSee('1 pk5 = 5 pcs')
        ->call('saveUnit')
        ->assertHasNoErrors()
        ->call('showTab', 'stores')
        ->call('addStore')
        ->assertSee('Ramesh')
        ->set('storeForm.name', 'Lab room')
        ->set('storeForm.incharge_staff_id', (string) $staff->id)
        ->call('saveStore')
        ->assertHasNoErrors()
        ->assertSee('Lab room');

    expect(ItemCategory::query()->where('name', 'Art')->exists())->toBeTrue()
        ->and(Unit::query()->where('code', 'pk5')->firstOrFail()->describe())->toBe('pk5 (5 pcs)')
        ->and(Store::query()->where('name', 'Lab room')->value('incharge_staff_id'))->toBe($staff->id);
});

it('asks how many a pack holds before saving it', function () {
    Livewire::test(Setup::class)
        ->call('addUnit')
        ->set('unitForm.code', 'crate')
        ->set('unitForm.name', 'Crate')
        ->set('unitForm.base_unit_id', (string) $this->unit('pcs')->id)
        ->call('saveUnit')
        ->assertHasErrors('unitForm.factor');

    expect(Unit::query()->where('code', 'crate')->exists())->toBeFalse();
});

it('says why a second store cannot be added while the school keeps one', function () {
    InventorySetting::current()->update(['multiple_stores' => false]);

    Livewire::test(Setup::class)
        ->call('showTab', 'stores')
        ->assertSee(__('This school keeps one store. To add another, switch on “Several stores” on the Settings tab.'))
        ->call('addStore')
        ->set('storeForm.name', 'Sports room')
        ->call('saveStore')
        ->assertHasErrors('storeForm.name')
        ->assertDispatched('toast');
});

it('keeps the store keeper out of Settings - the tab, the drawer and the save', function () {
    $this->actingAs($this->inventoryUser('store_keeper'));
    $before = InventorySetting::current()->writeoff_approval_limit;

    Livewire::withQueryParams(['tab' => 'settings'])->test(Setup::class)
        ->assertSet('tab', 'items')
        ->call('showTab', 'settings')
        ->assertSet('tab', 'items')
        ->assertDispatched('toast')
        ->call('editSettings')
        ->assertSet('drawer', null)
        ->set('settingsForm', ['writeoff_approval_limit' => '1', 'receive_prefix' => 'X1', 'issue_prefix' => 'X2', 'transfer_prefix' => 'X3', 'opening_prefix' => 'X4', 'reversal_prefix' => 'X5'])
        ->call('saveSettings');

    expect(InventorySetting::current()->writeoff_approval_limit)->toBe($before)
        ->and(InventorySetting::current()->receive_prefix)->not->toBe('X1');
});

it('lets the admin change the settings', function () {
    $this->actingAs($this->inventoryUser('admin'));

    Livewire::test(Setup::class)
        ->call('showTab', 'settings')
        ->assertSet('tab', 'settings')
        ->call('editSettings')
        ->assertSet('drawer', 'settings')
        ->set('settingsForm.writeoff_approval_limit', '2500')
        ->set('settingsForm.multiple_stores', false)
        ->set('settingsForm.sells_to_students', false)
        ->set('settingsForm.receive_prefix', 'grn')
        ->call('saveSettings')
        ->assertHasNoErrors()
        ->assertSet('drawer', null)
        ->assertSee('₹2,500.00');

    $settings = InventorySetting::current();
    expect($settings->writeoff_approval_limit)->toBe('2500.00')
        ->and($settings->multiple_stores)->toBeFalse()
        ->and($settings->sells_to_students)->toBeFalse()
        ->and($settings->receive_prefix)->toBe('GRN');

    // Two kinds of entry on one prefix is refused on the field.
    Livewire::test(Setup::class)
        ->call('showTab', 'settings')
        ->call('editSettings')
        ->set('settingsForm.issue_prefix', 'GRN')
        ->call('saveSettings')
        ->assertHasErrors('settingsForm.receive_prefix')
        ->assertSet('drawer', 'settings');
});

it('removes softly: the row leaves the list and the record is kept', function () {
    $chalk = $this->item('Chalk');
    $this->actingAs($this->inventoryUser('store_keeper'));

    Livewire::test(Setup::class)
        ->assertSee('Chalk')
        ->call('editItem', $chalk->id)
        ->call('confirmRemove')
        ->assertSet('confirmingRemove', true)
        ->assertSee(__('Remove :name?', ['name' => 'Chalk']))
        ->call('remove')
        ->assertSet('drawer', null)
        ->assertDispatched('toast')
        ->assertDontSee('Chalk');

    expect(Item::query()->find($chalk->id))->toBeNull()
        ->and(Item::query()->withTrashed()->find($chalk->id)?->trashed())->toBeTrue();
});

it('refuses to remove an item, a store or a category still in use, and says why', function () {
    $stationery = ItemCategory::query()->where('name', 'Stationery')->firstOrFail();
    $chalk = $this->item('Chalk', ['category_id' => $stationery->id]);
    $this->receive($this->variant($chalk), '5', '10');

    Livewire::test(Setup::class)
        ->call('editItem', $chalk->id)
        ->call('confirmRemove')
        ->call('remove')
        ->assertDispatched('toast', message: __('“:name” is still in stock. Give it out or mark it damaged or lost first.', ['name' => 'Chalk']), variant: 'error')
        ->call('showTab', 'categories')
        ->call('editCategory', $stationery->id)
        ->call('confirmRemove')
        ->call('remove')
        ->assertDispatched('toast', variant: 'error')
        ->call('showTab', 'stores')
        ->call('editStore', $this->store->id)
        ->call('confirmRemove')
        ->call('remove')
        ->assertDispatched('toast', variant: 'error');

    expect(Item::query()->find($chalk->id))->not->toBeNull()
        ->and(ItemCategory::query()->find($stationery->id))->not->toBeNull()
        ->and(Store::query()->find($this->store->id))->not->toBeNull();
});

it('will not take off a size that still holds stock', function () {
    $shirt = $this->item('School shirt', ['sizes' => ['28', '30']]);
    $this->receive($this->variant($shirt, '28'), '4', '300');

    // The chip says so straight away...
    Livewire::test(Setup::class)
        ->call('editItem', $shirt->id)
        ->assertSet('stockedSizes', ['28'])
        ->assertSee(__('In stock'))
        ->call('removeSize', 0)
        ->assertHasErrors('sizes')
        ->assertSet('sizes', ['28', '30'])
        // ...and a list sent without it anyway is refused by the service.
        ->set('sizes', ['30'])
        ->call('saveItem')
        ->assertHasErrors('sizes')
        ->assertSet('drawer', 'item');

    expect(ItemVariant::query()->where('item_id', $shirt->id)->pluck('size')->all())->toBe(['28', '30']);
});

it('refuses master writes to somebody without inventory.entry', function () {
    $this->actingAs($this->inventoryUser('accountant'));

    Livewire::test(Setup::class)->assertForbidden();
    $this->get(route('inventory.setup'))->assertForbidden();
});
