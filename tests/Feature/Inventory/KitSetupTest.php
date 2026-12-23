<?php

use App\Livewire\Inventory\Setup;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\ItemKit;
use App\Models\Inventory\StockHandoverDue;
use App\Models\SchoolClass;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\PurchaseOrderService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| The Sets tab of Inventory setup (M19-25): list, add and edit a set with a
| class and a fee head, its items with how many and no size; Remove is a soft
| delete behind the app's confirm, refused while a student is still owed the
| set. Changing a set needs inventory.settings. And the Settings tab's new
| number prefixes (sale, return, write-off, count difference, handover), and
| those of orders (ORD) and Ask for items (ASK) with the order limit.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->shirt = $this->item('School shirt', ['sizes' => ['28', '30']]);
    $this->tie = $this->item('School tie');
    $this->classV = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->head = $this->inventoryFeeHead('Uniform + Books');
});

it('adds a set with a class, a fee head and its items, then lists it', function () {
    $screen = Livewire::test(Setup::class)
        ->call('showTab', 'kits')
        ->assertSee('No set yet')
        ->call('addKit')
        ->assertSet('drawer', 'kit')
        ->assertSee('Leave empty if the set is only sold at the counter')
        ->set('kitForm.name', 'Class 5 uniform set')
        ->set('kitForm.class_id', (string) $this->classV->id)
        ->set('kitForm.fee_head_id', (string) $this->head->id)
        ->assertSee('appear on “Still to give” for this set')
        ->set('kitItemSearch', 'shi')
        ->assertSee('School shirt')
        ->call('addKitItem', $this->shirt->id)
        ->set('kitLines.0.qty', '2')
        ->set('kitItemSearch', 'tie')
        ->call('addKitItem', $this->tie->id)
        ->call('saveKit')
        ->assertHasNoErrors()
        ->assertSet('drawer', null)
        ->assertDispatched('toast');

    $kit = ItemKit::query()->with('lines')->sole();
    expect($kit->name)->toBe('Class 5 uniform set')
        ->and($kit->class_id)->toBe($this->classV->id)
        ->and($kit->fee_head_id)->toBe($this->head->id)
        ->and($kit->lines->pluck('qty', 'item_id')->all())->toBe([$this->shirt->id => '2.000', $this->tie->id => '1.000']);

    $screen->assertSee('Class 5 uniform set')
        ->assertSee('Class V')
        ->assertSee('Uniform + Books')
        ->assertSee('School shirt × 2');
});

it('edits a set: the lines are replaced, an item already in it is not offered again', function () {
    $kit = app(InventoryKitService::class)->saveKit(null, [
        'name' => 'Tie pack', 'lines' => [['item_id' => $this->tie->id, 'qty' => '1']],
    ]);

    $screen = Livewire::test(Setup::class)
        ->call('showTab', 'kits')
        ->call('editKit', $kit->id)
        ->assertSet('kitForm.name', 'Tie pack')
        ->assertSet('kitLines.0.qty', '1')
        ->set('kitItemSearch', 'school');

    expect(array_column($screen->instance()->kitItemMatches(), 'id'))->toBe([$this->shirt->id]);

    $screen->call('removeKitItem', 0)
        ->call('addKitItem', $this->shirt->id)
        ->set('kitLines.0.qty', '3')
        ->call('saveKit')
        ->assertHasNoErrors();

    expect($kit->fresh()->lines->pluck('qty', 'item_id')->all())->toBe([$this->shirt->id => '3.000']);
});

it('puts the service’s refusals on the right box', function () {
    Livewire::test(Setup::class)
        ->call('addKit')
        ->set('kitForm.name', 'Empty set')
        ->call('saveKit')
        ->assertHasErrors('kitLines')
        ->call('addKitItem', $this->tie->id)
        ->set('kitLines.0.qty', '0')
        ->call('saveKit')
        ->assertHasErrors('kitLines.0.qty')
        ->set('kitLines.0.qty', '1.5')
        ->call('saveKit')
        ->assertHasErrors('kitLines.0.qty');

    expect(ItemKit::query()->count())->toBe(0);
});

it('removes a set softly behind the confirm, and refuses while a student is owed it', function () {
    $kits = app(InventoryKitService::class);
    $owed = $kits->saveKit(null, ['name' => 'Owed set', 'fee_head_id' => $this->head->id, 'lines' => [['item_id' => $this->tie->id, 'qty' => '1']]]);
    $free = $kits->saveKit(null, ['name' => 'Free set', 'lines' => [['item_id' => $this->tie->id, 'qty' => '1']]]);

    $student = $this->inventoryStudent('V', 'Riya');
    StockHandoverDue::query()->create([
        'academic_session_id' => $this->session->id, 'student_id' => $student->id, 'item_kit_id' => $owed->id,
        'item_id' => $this->tie->id, 'qty_due' => '1', 'qty_given' => '0', 'status' => StockHandoverDue::OPEN,
    ]);

    $screen = Livewire::test(Setup::class)
        ->call('showTab', 'kits')
        ->call('editKit', $owed->id)
        ->call('confirmRemove')
        ->assertSet('confirmingRemove', true)
        ->assertSee('A set a student is still owed cannot be removed.')
        ->call('remove')
        ->assertDispatched('toast', fn ($name, $params) => str_contains($params['message'] ?? '', 'still owed'));

    expect($owed->fresh()->trashed())->toBeFalse();

    $screen->call('editKit', $free->id)->call('confirmRemove')->call('remove')->assertSet('drawer', null);

    expect(ItemKit::query()->find($free->id))->toBeNull()
        ->and(ItemKit::query()->withTrashed()->find($free->id)?->trashed())->toBeTrue();
});

it('shows the sets to the store keeper but keeps the changes to inventory.settings', function () {
    $kit = app(InventoryKitService::class)->saveKit(null, ['name' => 'Tie pack', 'lines' => [['item_id' => $this->tie->id, 'qty' => '1']]]);
    $this->actingAs($this->inventoryUser('store_keeper'));

    Livewire::test(Setup::class)
        ->call('showTab', 'kits')
        ->assertSee('Tie pack')
        ->assertDontSeeHtml('dusk="edit-kit-'.$kit->id.'"')
        ->call('editKit', $kit->id)
        ->assertSet('drawer', null)
        ->call('addKit')
        ->assertSet('drawer', null)
        ->set('kitForm', ['name' => 'Sneaky', 'class_id' => '', 'fee_head_id' => '', 'is_active' => true, 'notes' => ''])
        ->set('kitLines', [['item_id' => $this->tie->id, 'name' => 'School tie', 'unit' => 'pcs', 'qty' => '1']])
        ->call('saveKit')
        ->assertDispatched('toast');

    expect(ItemKit::query()->count())->toBe(1);
});

it('shows and saves the second part’s number prefixes in Settings', function () {
    Livewire::test(Setup::class)
        ->call('showTab', 'settings')
        ->assertSee('Sale to a student')
        ->assertSee('SALE')
        ->assertSee('Handed over (paid through fees)')
        ->call('editSettings')
        ->assertSet('settingsForm.sale_prefix', 'SALE')
        ->set('settingsForm.sale_prefix', 'shop')
        ->set('settingsForm.writeoff_prefix', 'DMG')
        ->call('saveSettings')
        ->assertHasNoErrors();

    $settings = InventorySetting::current()->fresh();
    expect($settings->sale_prefix)->toBe('SHOP')
        ->and($settings->writeoff_prefix)->toBe('DMG')
        ->and($settings->return_prefix)->toBe('RET');

    Livewire::test(Setup::class)
        ->call('editSettings')
        ->set('settingsForm.handover_prefix', 'SHOP')
        ->call('saveSettings')
        ->assertHasErrors('settingsForm.receive_prefix');
});

it('shows and saves the order and request prefixes and the order limit in Settings', function () {
    Livewire::test(Setup::class)
        ->call('showTab', 'settings')
        ->assertSee('Orders above this need to be passed')
        ->assertSee('Order to a shop')
        ->assertSee('ORD')
        ->assertSee('Ask for items')
        ->assertSee('ASK')
        ->call('editSettings')
        ->assertSet('settingsForm.order_prefix', 'ORD')
        ->assertSet('settingsForm.request_prefix', 'ASK')
        ->assertSet('settingsForm.order_approval_limit', '10000')
        ->set('settingsForm.order_prefix', 'buy')
        ->set('settingsForm.request_prefix', 'need')
        ->set('settingsForm.order_approval_limit', '2500.50')
        ->call('saveSettings')
        ->assertHasNoErrors();

    $settings = InventorySetting::current()->fresh();
    expect($settings->order_prefix)->toBe('BUY')
        ->and($settings->request_prefix)->toBe('NEED')
        ->and((string) $settings->order_approval_limit)->toBe('2500.50')
        ->and(app(PurchaseOrderService::class)->limit())->toBe('2500.50');

    // Orders and requests may not share letters with an entry kind either.
    Livewire::test(Setup::class)
        ->call('editSettings')
        ->set('settingsForm.order_prefix', 'IN')
        ->call('saveSettings')
        ->assertHasErrors('settingsForm.receive_prefix');

    // The limit is a sum of money, not left blank.
    Livewire::test(Setup::class)
        ->call('editSettings')
        ->set('settingsForm.order_approval_limit', '')
        ->call('saveSettings')
        ->assertHasErrors('settingsForm.order_approval_limit');

    // A caller that leaves them out (an older form, the API) keeps them as they are.
    app(InventoryMasterService::class)->saveSettings([
        'writeoff_approval_limit' => '500', 'receive_prefix' => 'IN', 'issue_prefix' => 'OUT',
        'transfer_prefix' => 'TRF', 'opening_prefix' => 'OPN', 'reversal_prefix' => 'REV',
    ]);
    expect(InventorySetting::current()->fresh()->order_prefix)->toBe('BUY')
        ->and((string) InventorySetting::current()->fresh()->order_approval_limit)->toBe('2500.50');
});
