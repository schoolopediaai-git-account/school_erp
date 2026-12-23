<?php

use App\Livewire\Inventory\StockOut;
use App\Models\Inventory\StockEntry;
use App\Models\Staff;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| The Stock out screen (Maal diya, M19-23): give to a department or a member
| of staff, move to another store, never more than the store holds, the
| saved number with "Print slip", and today's entries on the page.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->chalk = $this->variant($this->item('Chalk box'));
    $this->receive($this->chalk, '45', '20');
    $this->stock = app(StockService::class);
});

it('gives to a department, lowers the stock and offers the slip', function () {
    $screen = Livewire::test(StockOut::class)
        ->call('start')
        ->assertSet('form.kind', 'give')
        ->assertSee('Give to department / staff')
        ->assertSee('Move to another store')
        ->set('form.department_code', 'ADMIN')
        ->call('pickItem', $this->chalk->id)
        ->assertSee('In stock: 45 pcs')
        ->set('lines.0.qty', '5')
        ->set('form.notes', 'For the office')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast')
        ->assertSet('showForm', false);

    $entry = StockEntry::query()->where('type', StockEntry::ISSUE)->sole();
    expect($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('40.000')
        ->and($entry->number)->toBe('OUT/2026-27/0001')
        ->and($entry->department_id)->not->toBeNull()
        ->and($entry->staff_id)->toBeNull()
        ->and($entry->notes)->toBe('For the office');

    $screen->assertSet('savedNumber', 'OUT/2026-27/0001')
        ->assertSee('Print slip')
        ->assertSee(route('inventory.slip', $entry->id), false)
        ->assertSee('Given out today')
        ->assertSee('Chalk box × 5 pcs');
});

it('gives to a member of staff found by name, and sends only the staff', function () {
    $teacher = Staff::factory()->create(['first_name' => 'Meera', 'last_name' => 'Joshi']);
    Staff::factory()->create(['first_name' => 'Ravi', 'last_name' => 'Kumar']);

    $screen = Livewire::test(StockOut::class)
        ->call('start')
        ->set('form.department_code', 'ADMIN')
        ->set('form.to', 'staff')
        ->assertSet('form.department_code', '')
        ->set('staffSearch', 'mee');

    expect($screen->instance()->staffMatches())->toBe([$teacher->id => 'Meera Joshi']);

    $screen->assertSee('Meera Joshi')->assertDontSee('Ravi Kumar')
        ->call('pickStaff', $teacher->id)
        ->assertSet('form.staff_id', (string) $teacher->id)
        ->assertSee('Change')
        ->call('pickItem', $this->chalk->id)
        ->set('lines.0.qty', '3')
        ->call('save')
        ->assertHasNoErrors();

    $entry = StockEntry::query()->where('type', StockEntry::ISSUE)->sole();
    expect($entry->staff_id)->toBe($teacher->id)
        ->and($entry->department_id)->toBeNull()
        ->and($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('42.000');
});

it('asks who it is for when nobody is chosen', function () {
    Livewire::test(StockOut::class)
        ->call('start')
        ->set('form.to', 'staff')
        ->call('pickItem', $this->chalk->id)
        ->set('lines.0.qty', '1')
        ->call('save')
        ->assertHasErrors('form.staff_id')
        ->assertSee('Choose the department or the member of staff it is given to.');

    expect(StockEntry::query()->where('type', StockEntry::ISSUE)->count())->toBe(0);
});

it('refuses more than the store holds, with the error on the line', function () {
    Livewire::test(StockOut::class)
        ->call('start')
        ->set('form.department_code', 'ADMIN')
        ->call('pickItem', $this->chalk->id)
        ->set('lines.0.qty', '46')
        ->assertSee('Only 45 pcs in stock.')
        ->call('save')
        ->assertHasErrors('lines.0.qty')
        ->assertSet('showForm', true);

    expect(StockEntry::query()->where('type', StockEntry::ISSUE)->count())->toBe(0)
        ->and($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('45.000');
});

it('keeps a "back by" date for something that comes back', function () {
    $microscope = $this->variant($this->item('Microscope', ['is_returnable' => true]));
    $this->receive($microscope, '4', '1500');

    Livewire::test(StockOut::class)
        ->call('start')
        ->set('form.department_code', 'ADMIN')
        ->call('pickItem', $microscope->id)
        ->assertSee('Back by')
        ->set('lines.0.qty', '2')
        ->set('lines.0.due_back_date', '2026-10-15')
        ->call('save')
        ->assertHasNoErrors();

    $line = StockEntry::query()->where('type', StockEntry::ISSUE)->sole()->lines()->sole();
    expect($line->due_back_date?->toDateString())->toBe('2026-10-15');
});

it('moves stock from one store to another', function () {
    $lab = app(InventoryMasterService::class)->saveStore(null, ['name' => 'Lab room']);

    $screen = Livewire::test(StockOut::class)
        ->call('start', 'move')
        ->assertSet('form.kind', 'move')
        ->assertSee('To store')
        ->call('pickItem', $this->chalk->id)
        ->set('lines.0.qty', '10');

    // Same store both sides is refused.
    $screen->set('form.to_store_id', (string) $this->store->id)->call('save')->assertHasErrors('form.to_store_id');

    $screen->set('form.to_store_id', (string) $lab->id)->call('save')->assertHasNoErrors();

    $entry = StockEntry::query()->where('type', StockEntry::TRANSFER)->sole();
    expect($entry->number)->toStartWith('TRF/2026-27/')
        ->and($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('35.000')
        ->and($this->stock->inStock($this->chalk->id, $lab->id))->toBe('10.000');

    $screen->assertSee($entry->number)->assertSee('Moved')->assertSee('Lab room');
});

it('does not offer a move with only one store', function () {
    Livewire::test(StockOut::class)
        ->call('start', 'move')
        ->assertSet('form.kind', 'give')
        ->assertDispatched('toast')
        ->assertSee('Moving needs a second store.');
});

it('says so when nothing went out today', function () {
    Livewire::test(StockOut::class)->assertSee('Nothing has gone out of the store today.');
});

it('is 403 for a teacher', function () {
    $this->actingAs($this->inventoryUser('teacher'));

    $this->get(route('inventory.stock-out'))->assertForbidden();
    Livewire::test(StockOut::class)->assertForbidden();
});

it('lets the store keeper give stock', function () {
    $this->actingAs($this->inventoryUser('store_keeper'));

    $this->get(route('inventory.stock-out'))->assertOk()->assertSee('Stock out (Maal diya)');

    Livewire::test(StockOut::class)
        ->call('start')
        ->set('form.department_code', 'ADMIN')
        ->call('pickItem', $this->chalk->id)
        ->set('lines.0.qty', '1')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('44.000');
});
