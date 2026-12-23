<?php

use App\Livewire\Inventory\WriteOffs;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Services\Inventory\StockService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| The Damaged or lost screen (M19-28): a reason per line, the live "This will
| need approval" above the limit, a pending write-off moving nothing, and
| the list's states in words.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->keeper = $this->inventoryUser('store_keeper');
    $this->chalk = $this->variant($this->item('Chalk'));
    $this->beaker = $this->variant($this->item('Beaker'));
    $this->receive($this->chalk, '20', '10');     // ₹200
    $this->receive($this->beaker, '10', '100');   // ₹1,000
    InventorySetting::current()->update(['writeoff_approval_limit' => '500']);
});

function inventoryWriteOffsQty($variant): string
{
    return (string) StockBalance::query()->where('item_variant_id', $variant->id)->value('qty');
}

it('writes off under the limit at once, with a reason per line', function () {
    $this->actingAs($this->keeper);

    Livewire::test(WriteOffs::class)
        ->assertSee('Nothing damaged or lost yet')
        ->call('start')
        ->assertSet('showForm', true)
        ->call('pickItem', $this->chalk->id)
        ->set('lines.0.qty', '5')
        ->assertSee('Worth about ₹50.00')
        ->assertDontSee('This must be passed first')
        ->call('save')
        ->assertHasErrors('lines.0.reason_code')
        ->assertSee('Choose why it is damaged or lost.')
        ->set('lines.0.reason_code', 'BROKEN')
        ->set('lines.0.notes', 'Dropped')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showForm', false)
        ->assertSee('WO/2026-27/0001')
        ->assertSee('Done');

    $entry = StockEntry::query()->where('type', StockEntry::WRITEOFF)->sole();
    expect($entry->status)->toBe(StockEntry::POSTED)
        ->and($entry->lines->first()->notes)->toBe('Dropped')
        ->and(inventoryWriteOffsQty($this->chalk))->toBe('15.000');
});

it('says live that it will need approval over the limit, and holds it without moving stock', function () {
    $this->actingAs($this->keeper);
    Storage::fake('local');

    Livewire::test(WriteOffs::class)
        ->call('start')
        ->call('pickItem', $this->beaker->id)
        ->call('pickItem', $this->chalk->id)
        ->set('lines.0.qty', '6')
        ->set('lines.1.qty', '1')
        ->assertSee('This must be passed first')
        ->assertSee('Worth about ₹610.00')
        ->assertSee('Send to be passed')
        ->set('allReason', 'BROKEN')
        ->assertSet('lines.0.reason_code', 'BROKEN')
        ->assertSet('lines.1.reason_code', 'BROKEN')
        ->set('attachment', UploadedFile::fake()->image('broken.jpg'))
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Waiting to be passed');

    $entry = StockEntry::query()->where('type', StockEntry::WRITEOFF)->sole();
    expect($entry->status)->toBe(StockEntry::PENDING)
        ->and($entry->total_amount)->toBe('610.00')
        ->and($entry->attachment_path)->not->toBeNull()
        ->and(inventoryWriteOffsQty($this->beaker))->toBe('10.000');
});

it('tells someone who may approve that it posts at once, and it does', function () {
    Livewire::test(WriteOffs::class)
        ->call('start')
        ->call('pickItem', $this->beaker->id)
        ->set('lines.0.qty', '6')
        ->assertDontSee('This must be passed first')
        ->assertSee('You can pass these yourself')
        ->set('lines.0.reason_code', 'LOST')
        ->call('save')
        ->assertHasNoErrors();

    expect(StockEntry::query()->where('type', StockEntry::WRITEOFF)->sole()->status)->toBe(StockEntry::POSTED)
        ->and(inventoryWriteOffsQty($this->beaker))->toBe('4.000');
});

it('refuses more than the store holds on the line, and lists a refused write-off with why', function () {
    $this->actingAs($this->keeper);
    $entry = app(StockService::class)->writeOff([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->beaker->id, 'qty' => '8', 'reason_code' => 'BROKEN']],
    ], $this->keeper);
    app(StockService::class)->reject($entry, 'Only two broke', $this->admin);

    Livewire::test(WriteOffs::class)
        ->assertSee('Refused')
        ->assertSee('Only two broke')
        ->set('status', 'pending')
        ->assertSee('Nothing damaged or lost matches this.')
        ->call('start')
        ->call('pickItem', $this->chalk->id)
        ->set('lines.0.qty', '21')
        ->assertSee('Only 20 pcs in stock.')
        ->set('lines.0.reason_code', 'BROKEN')
        ->call('save')
        ->assertHasErrors('lines.0.qty');
});

it('keeps a teacher out of the screen', function () {
    $this->actingAs($this->inventoryUser('teacher'));
    $this->get(route('inventory.write-offs'))->assertForbidden();
    Livewire::test(WriteOffs::class)->assertForbidden();
});
