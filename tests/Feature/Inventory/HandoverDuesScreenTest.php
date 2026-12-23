<?php

use App\Livewire\Inventory\HandoverDues;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeReceipt;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockHandoverDue;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\FeeCollectionService;
use App\Services\Inventory\InventoryKitService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Still to give (M19-35): the list by student with Class and Section as two
| filters, the tiles, Give in full or in part with a size per line, a size
| the store lacks refused on its line, Keep this size, Cancel with a reason,
| Clear flag - and no way in without the stock entry permission.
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

    $this->head = $this->inventoryFeeHead('Uniform + Books');
    $this->kit = app(InventoryKitService::class)->saveKit(null, ['name' => 'Class 5 kit', 'fee_head_id' => $this->head->id, 'lines' => [
        ['item_id' => $this->shirt->id, 'qty' => '2'], ['item_id' => $this->tie->id, 'qty' => '1'],
    ]]);

    // Riya in V-A, Neha in V-B, Amit in VI-A - all paid in full.
    $this->riya = $this->inventoryStudent('V', 'Riya');
    $this->neha = $this->inventoryStudent('V', 'Neha');
    $this->amit = $this->inventoryStudent('VI', 'Amit');

    $this->classV = SchoolClass::query()->where('code', 'V')->firstOrFail();
    $this->classVI = SchoolClass::query()->where('code', 'VI')->firstOrFail();
    $this->sectionA = Section::query()->where('name', 'A')->firstOrFail();
    $this->sectionB = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->classV->sections()->attach([$this->sectionA->id => ['is_active' => true, 'school_id' => $this->school->id], $this->sectionB->id => ['is_active' => true, 'school_id' => $this->school->id]]);
    Enrollment::query()->where('student_id', $this->neha->id)->update(['section_id' => $this->sectionB->id]);

    foreach ([$this->riya, $this->neha, $this->amit] as $child) {
        $this->inventoryBill($child, $this->head, 2500);
        inventoryHandoverPay($child, 2500);
    }
});

function inventoryHandoverPay($student, float $amount): FeeReceipt
{
    return app(FeeCollectionService::class)->collect($student, $amount, ['mode_code' => 'CASH']);
}

function inventoryHandoverDue($student, $item): StockHandoverDue
{
    return StockHandoverDue::query()->where('student_id', $student->id)->where('item_id', $item->id)->where('status', StockHandoverDue::OPEN)->sole();
}

it('lists who is waiting, by student, with the tiles, and filters class and section separately', function () {
    $c = Livewire::test(HandoverDues::class)
        ->assertOk()
        ->assertSee('Riya')->assertSee('Neha')->assertSee('Amit')
        ->assertSee('School shirt')->assertSee('Class 5 kit')
        ->assertSee(FeeReceipt::query()->where('student_id', $this->riya->id)->value('receipt_no'));

    expect($c->viewData('tiles'))->toMatchArray(['students' => 3, 'items' => '9.000', 'flagged' => 0])
        ->and($c->viewData('students')->total())->toBe(3);

    // Class alone: both sections of V.
    $c->set('class', $this->classV->id);
    expect($c->viewData('students')->pluck('id')->sort()->values()->all())->toBe(collect([$this->riya->id, $this->neha->id])->sort()->values()->all())
        ->and($c->viewData('sections'))->toBe([$this->sectionA->id => 'A', $this->sectionB->id => 'B']);
    $c->assertSee('Riya')->assertSee('Neha')->assertDontSee('Amit');

    // Then the section, as its own dropdown.
    $c->set('section', $this->sectionB->id);
    expect($c->viewData('students')->pluck('id')->all())->toBe([$this->neha->id])
        ->and($c->viewData('tiles')['students'])->toBe(1);

    // Another class drops a section it does not run.
    $c->set('class', $this->classVI->id);
    expect($c->get('section'))->toBeNull()
        ->and($c->viewData('students')->pluck('id')->all())->toBe([$this->amit->id]);

    // Search by name, and the item filter.
    $c->call('clearFilters')->set('q', 'Neh');
    expect($c->viewData('students')->pluck('id')->all())->toBe([$this->neha->id]);
    $c->call('clearFilters')->set('item', $this->tie->id);
    expect($c->viewData('tiles')['items'])->toBe('3.000');
});

it('gives the whole kit with a size chosen, and the student leaves the list', function () {
    $shirtDue = inventoryHandoverDue($this->riya, $this->shirt);
    $tieDue = inventoryHandoverDue($this->riya, $this->tie);

    $c = Livewire::test(HandoverDues::class)->call('startGive', $this->riya->id)
        ->assertSee('Give to')
        // A sized item with no size noted waits for one; a one-size item has it.
        ->assertSet("give.lines.{$shirtDue->id}.variant", '')
        ->assertSet("give.lines.{$tieDue->id}.variant", (string) $this->variant($this->tie)->id)
        ->assertSet("give.lines.{$shirtDue->id}.qty", '2')
        ->assertSee('3 in stock');

    // No size: refused on the line, nothing saved.
    $c->call('saveGive')->assertHasErrors(["give.lines.{$shirtDue->id}.variant"]);
    expect(StockEntry::query()->where('type', StockEntry::SALE)->count())->toBe(0);

    $c->set("give.lines.{$shirtDue->id}.variant", (string) $this->variant($this->shirt, '28')->id)
        ->call('saveGive')
        ->assertHasNoErrors()
        ->assertDispatched('toast', message: 'HND/2026-27/0001 saved. Handed over to '.$this->riya->fullName().'.')
        ->assertSet('giving', null)
        ->assertSet('savedNumber', 'HND/2026-27/0001')
        ->assertSee(route('inventory.slip', $c->get('savedId')), false);

    expect($shirtDue->fresh()->status)->toBe(StockHandoverDue::CLOSED)
        ->and($tieDue->fresh()->status)->toBe(StockHandoverDue::CLOSED)
        ->and(StockBalance::query()->where('item_variant_id', $this->variant($this->shirt, '28')->id)->value('qty'))->toBe('1.000')
        ->and($c->viewData('students')->pluck('id')->all())->not->toContain($this->riya->id);
});

it('gives part now and keeps the rest owed', function () {
    $shirtDue = inventoryHandoverDue($this->riya, $this->shirt);
    $tieDue = inventoryHandoverDue($this->riya, $this->tie);

    Livewire::test(HandoverDues::class)->call('startGive', $this->riya->id)
        ->set("give.lines.{$tieDue->id}.on", false)
        ->set("give.lines.{$shirtDue->id}.variant", (string) $this->variant($this->shirt, '30')->id)
        ->set("give.lines.{$shirtDue->id}.qty", '1')
        ->call('saveGive')
        ->assertHasNoErrors();

    expect($shirtDue->fresh()->status)->toBe(StockHandoverDue::OPEN)
        ->and($shirtDue->fresh()->outstanding())->toBe('1.000')
        ->and($tieDue->fresh()->qty_given)->toBe('0.000');

    // Back on the list with what is left.
    Livewire::test(HandoverDues::class)->assertSee('given 1 of 2');

    // Nothing ticked: said so.
    Livewire::test(HandoverDues::class)->call('startGive', $this->riya->id)
        ->set("give.lines.{$tieDue->id}.on", false)
        ->set("give.lines.{$shirtDue->id}.on", false)
        ->call('saveGive')
        ->assertHasErrors(['give.lines']);
});

it('refuses a size the store does not have, on that line, and saves nothing', function () {
    $shirtDue = inventoryHandoverDue($this->riya, $this->shirt);
    $tieDue = inventoryHandoverDue($this->riya, $this->tie);

    $c = Livewire::test(HandoverDues::class)->call('startGive', $this->riya->id)
        ->set("give.lines.{$shirtDue->id}.variant", (string) $this->variant($this->shirt, '30')->id)
        ->assertSee('Only 1 pcs of this size in Main store.')
        ->call('saveGive')
        ->assertHasErrors(["give.lines.{$shirtDue->id}.qty"]);

    expect($shirtDue->fresh()->qty_given)->toBe('0.000')
        ->and($tieDue->fresh()->qty_given)->toBe('0.000')
        ->and(StockEntry::query()->where('type', StockEntry::SALE)->count())->toBe(0)
        ->and($c->get('giving'))->toBe($this->riya->id);
});

it('notes a size without giving, and opens with it next time', function () {
    $shirtDue = inventoryHandoverDue($this->riya, $this->shirt);
    $size30 = $this->variant($this->shirt, '30');

    Livewire::test(HandoverDues::class)->call('startGive', $this->riya->id)
        ->set("give.lines.{$shirtDue->id}.variant", (string) $size30->id)
        ->call('keepSize', $shirtDue->id)
        ->assertDispatched('toast', message: 'Size 30 noted for School shirt.');

    expect($shirtDue->fresh()->item_variant_id)->toBe($size30->id)
        ->and($shirtDue->fresh()->qty_given)->toBe('0.000');

    Livewire::test(HandoverDues::class)->assertSee('size 30')
        ->call('startGive', $this->riya->id)
        ->assertSet("give.lines.{$shirtDue->id}.variant", (string) $size30->id)
        ->assertSee('Size noted for this child');
});

it('cancels a due with a reason, in the app’s own dialog', function () {
    $tieDue = inventoryHandoverDue($this->amit, $this->tie);

    $c = Livewire::test(HandoverDues::class)->call('askCancel', $tieDue->id)
        ->assertSet('cancelling', $tieDue->id)
        ->assertSee('will no longer be owed to')
        ->call('cancelDue')
        ->assertHasErrors(['reason']);

    expect($tieDue->fresh()->status)->toBe(StockHandoverDue::OPEN);

    $c->set('reason', 'Left the school')->call('cancelDue')
        ->assertHasNoErrors()
        ->assertSet('cancelling', null);

    expect($tieDue->fresh()->status)->toBe(StockHandoverDue::CANCELLED)
        ->and($tieDue->fresh()->cancelled_reason)->toBe('Left the school');
});

it('shows flags in amber with the note, filters them, and clears one', function () {
    $tieDue = inventoryHandoverDue($this->riya, $this->tie);
    $shirtDue = inventoryHandoverDue($this->neha, $this->shirt);
    $tieDue->update(['flag' => StockHandoverDue::FLAG_REFUNDED, 'flagged_at' => now(), 'flag_note' => 'A fee refund of ₹500 was made.']);
    // Given in full, then the receipt cancelled: closed, still flagged.
    $shirtDue->update(['status' => StockHandoverDue::CLOSED, 'qty_given' => '2', 'flag' => StockHandoverDue::FLAG_RECEIPT_CANCELLED, 'flagged_at' => now(), 'flag_note' => '2 already given before the receipt was cancelled.']);

    $c = Livewire::test(HandoverDues::class)
        ->assertSee('Refund made')->assertSee('A fee refund of ₹500 was made.');
    expect($c->viewData('tiles')['flagged'])->toBe(2);

    $c->call('showFlagged');
    expect($c->viewData('students')->pluck('id')->sort()->values()->all())->toBe(collect([$this->riya->id, $this->neha->id])->sort()->values()->all());
    $c->assertSee('Receipt cancelled')->assertSee('Given in full');

    $c->call('clearFlag', $shirtDue->id)->assertDispatched('toast');
    expect($shirtDue->fresh()->flag)->toBeNull()
        ->and($shirtDue->fresh()->flag_note)->toBeNull()
        ->and($c->viewData('tiles')['flagged'])->toBe(1);
});

it('is the store keeper’s, with no money on it, and turns a teacher away', function () {
    $this->actingAs($this->inventoryUser('store_keeper'));
    $this->get(route('inventory.handover'))->assertOk()->assertSee('Still to give')->assertSee('Riya');
    Livewire::test(HandoverDues::class)->assertOk()->assertSee('Riya')->assertDontSee('₹')
        ->call('startGive', $this->riya->id)->assertDontSee('₹');

    $this->actingAs($this->inventoryUser('teacher'));
    $this->get(route('inventory.handover'))->assertForbidden();
    Livewire::test(HandoverDues::class)->assertForbidden();
});

it('names each due’s session, a carried one from an earlier session included', function () {
    $next = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2027-28',
        'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31', 'is_current' => false,
    ]);
    $this->admin->forceFill(['academic_session_id' => $next->id])->save();
    app(SchoolContext::class)->forget();

    $c = Livewire::test(HandoverDues::class)->assertOk()
        ->assertSee('Riya')
        ->assertSee('Session 2026-27');

    expect($c->viewData('sessionNames'))->toBe([$this->session->id => '2026-27'])
        ->and($c->viewData('tiles')['students'])->toBe(3);
});
