<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Inventory\AskForItems;
use App\Livewire\Inventory\Requests;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockRequest;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Services\Inventory\StockRequestService;
use App\Services\Inventory\StockService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Ask for items (M19-31, inventory-module.md §5.8): a teacher asks the store,
| the store keeper gives all or part - a real Stock out, linked - or refuses
| with a reason; the teacher is told. Both the service and the two screens.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    InventorySetting::current()->update(['staff_requests' => true]);
});

/** A teacher's login with a staff record in a department. */
function inventoryAskTeacher(object $test, ?string $department = 'SCIENCE'): User
{
    $user = User::factory()->create(['role_id' => Role::query()->where('code', 'teacher')->value('id')]);
    Staff::factory()->create(['user_id' => $user->id, 'department_code' => $department]);

    return $user->fresh();
}

/** @param list<array<string, mixed>> $lines */
function inventoryAsk(User $user, array $lines, array $more = []): StockRequest
{
    return app(StockRequestService::class)->ask(['lines' => $lines, ...$more], $user);
}

function inventoryAskStaffId(User $user): int
{
    return (int) Staff::query()->where('user_id', $user->id)->value('id');
}

// ------------------------------------------------------------ asking

it('takes a teacher’s request, numbered ASK, for their staff record', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');

    $first = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '5']], ['needed_by' => '2026-10-10', 'note' => 'For class 5']);
    $second = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '1']]);

    expect($first->number)->toBe('ASK/2026-27/0001')
        ->and($second->number)->toBe('ASK/2026-27/0002')
        ->and($first->status)->toBe(StockRequest::WAITING)
        ->and($first->asked_by)->toBe($teacher->id)
        ->and($first->staff_id)->toBe(inventoryAskStaffId($teacher))
        ->and($first->department_id)->toBeNull()
        ->and($first->needed_by->toDateString())->toBe('2026-10-10')
        ->and($first->note)->toBe('For class 5')
        ->and($first->lines)->toHaveCount(1)
        // An item of one size: that size, without asking.
        ->and($first->lines[0]->item_variant_id)->toBe($this->variant($chalk)->id)
        ->and((string) $first->lines[0]->qty)->toBe('5.000')
        ->and((string) $first->lines[0]->qty_given)->toBe('0.000');
});

it('keeps the size blank when the teacher does not know it', function () {
    $teacher = inventoryAskTeacher($this);
    $shirt = $this->item('Shirt', ['sizes' => ['28', '30']]);

    $request = inventoryAsk($teacher, [
        ['item_id' => $shirt->id, 'qty' => '2'],
        ['item_id' => $shirt->id, 'item_variant_id' => $this->variant($shirt, '30')->id, 'qty' => '1'],
    ], ['department_code' => 'SPORTS']);

    expect($request->lines[0]->item_variant_id)->toBeNull()
        ->and($request->lines[1]->item_variant_id)->toBe($this->variant($shirt, '30')->id)
        ->and($request->department_id)->toBe(app(LookupCatalogue::class)->find('department', 'SPORTS'));
});

it('refuses to take requests while asking is switched off', function () {
    InventorySetting::current()->update(['staff_requests' => false]);
    $teacher = inventoryAskTeacher($this);

    expect(fn () => inventoryAsk($teacher, [['item_id' => $this->item('Chalk')->id, 'qty' => '1']]))
        ->toThrow(DomainRefusal::class);
    expect(StockRequest::query()->count())->toBe(0);
});

it('needs a department from someone with no staff record', function () {
    $chalk = $this->item('Chalk');

    try {
        inventoryAsk($this->admin, [['item_id' => $chalk->id, 'qty' => '1']]);
        $this->fail('Asked without a department or a staff record.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe('department_code');
    }

    expect(inventoryAsk($this->admin, [['item_id' => $chalk->id, 'qty' => '1']], ['department_code' => 'ADMIN'])->staff_id)->toBeNull();
});

it('checks what is asked for', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $shirt = $this->item('Shirt', ['sizes' => ['28', '30']]);

    expect(fn () => inventoryAsk($teacher, []))->toThrow(ValidationException::class)
        ->and(fn () => inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '0']]))->toThrow(ValidationException::class)
        ->and(fn () => inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => 'abc']]))->toThrow(ValidationException::class)
        ->and(fn () => inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '1']], ['needed_by' => '2026-10-01']))->toThrow(ValidationException::class);

    // A size of another item.
    try {
        inventoryAsk($teacher, [['item_id' => $chalk->id, 'item_variant_id' => $this->variant($shirt, '28')->id, 'qty' => '1']]);
        $this->fail('Took a size of another item.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe('lines.0.item_variant_id');
    }

    // pcs are counted whole.
    try {
        inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '1.5']]);
        $this->fail('Took half a piece.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe('lines.0.qty');
    }

    expect(StockRequest::query()->count())->toBe(0);
});

it('refuses somebody who may not ask', function () {
    $keeper = $this->inventoryUser('store_keeper');

    expect(fn () => inventoryAsk($keeper, [['item_id' => $this->item('Chalk')->id, 'qty' => '1']], ['department_code' => 'ADMIN']))
        ->toThrow(DomainRefusal::class);
});

// ------------------------------------------------------------ giving

it('gives everything as one Stock out to the department and the teacher, and tells them', function () {
    $teacher = inventoryAskTeacher($this);
    $beaker = $this->item('Beaker');
    $this->receive($this->variant($beaker), '10', '50');
    $request = inventoryAsk($teacher, [['item_id' => $beaker->id, 'qty' => '2']], ['department_code' => 'SCIENCE']);

    $keeper = $this->inventoryUser('store_keeper');
    $entry = app(StockRequestService::class)->give($request, [
        'entry_date' => '2026-10-08',
        'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->variant($beaker)->id, 'qty' => '2', 'stock_request_line_id' => $request->lines[0]->id]],
    ], $keeper);

    $request->refresh();

    expect($entry->type)->toBe(StockEntry::ISSUE)
        ->and($entry->department_id)->toBe(app(LookupCatalogue::class)->find('department', 'SCIENCE'))
        ->and($entry->staff_id)->toBe(inventoryAskStaffId($teacher))
        ->and($entry->notes)->toBe('For '.$request->number)
        ->and(app(StockService::class)->inStock($this->variant($beaker)->id, $this->store->id))->toBe('8.000')
        ->and($request->status)->toBe(StockRequest::GIVEN)
        ->and((string) $request->lines[0]->qty_given)->toBe('2.000')
        ->and($request->entries->pluck('id')->all())->toBe([$entry->id]);

    $note = $teacher->notifications()->first();
    expect($note)->not->toBeNull()
        ->and($note->data['kind'])->toBe('inventory.request')
        ->and($note->data['title'])->toBe('The store has given your items');
});

it('gives part now and the rest later', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $duster = $this->item('Duster');
    $this->receive($this->variant($chalk), '3', '10');
    $this->receive($this->variant($duster), '5', '20');
    $request = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '5'], ['item_id' => $duster->id, 'qty' => '1']]);
    $service = app(StockRequestService::class);

    // Only 3 chalk in the store, and no duster now.
    $service->give($request, [
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->variant($chalk)->id, 'qty' => '3', 'stock_request_line_id' => $request->lines[0]->id]],
    ], $this->admin);

    expect($request->fresh()->status)->toBe(StockRequest::PART_GIVEN)
        ->and($service->waiting()->pluck('id')->all())->toBe([$request->id])
        ->and($service->stillToGive($request->fresh()))->toBe([
            ['stock_request_line_id' => $request->lines[0]->id, 'item_id' => $chalk->id, 'item_variant_id' => $this->variant($chalk)->id, 'qty' => '2'],
            ['stock_request_line_id' => $request->lines[1]->id, 'item_id' => $duster->id, 'item_variant_id' => $this->variant($duster)->id, 'qty' => '1'],
        ]);

    $this->receive($this->variant($chalk), '10', '10');
    $service->give($request->fresh(), [
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [
            ['item_variant_id' => $this->variant($chalk)->id, 'qty' => '2', 'stock_request_line_id' => $request->lines[0]->id],
            ['item_variant_id' => $this->variant($duster)->id, 'qty' => '1', 'stock_request_line_id' => $request->lines[1]->id],
        ],
    ], $this->admin);

    $request->refresh();
    expect($request->status)->toBe(StockRequest::GIVEN)
        ->and($request->entries)->toHaveCount(2)
        ->and($service->waiting()->count())->toBe(0)
        ->and($teacher->notifications()->count())->toBe(2);
});

it('will not give more than is still to give, and then nothing moves', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $this->receive($this->variant($chalk), '20', '10');
    $request = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '2']]);

    try {
        app(StockRequestService::class)->give($request, [
            'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
            'lines' => [['item_variant_id' => $this->variant($chalk)->id, 'qty' => '3', 'stock_request_line_id' => $request->lines[0]->id]],
        ], $this->admin);
        $this->fail('Gave more than was asked for.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe('lines.0.qty');
    }

    expect(StockEntry::query()->where('type', StockEntry::ISSUE)->count())->toBe(0)
        ->and(app(StockService::class)->inStock($this->variant($chalk)->id, $this->store->id))->toBe('20.000')
        ->and($request->fresh()->status)->toBe(StockRequest::WAITING)
        ->and($teacher->notifications()->count())->toBe(0);
});

it('lets the store keeper choose the size the teacher did not know, but only of that item', function () {
    $teacher = inventoryAskTeacher($this);
    $shirt = $this->item('Shirt', ['sizes' => ['28', '30']]);
    $chalk = $this->item('Chalk');
    $this->receive($this->variant($shirt, '30'), '5', '300');
    $this->receive($this->variant($chalk), '5', '10');
    $request = inventoryAsk($teacher, [['item_id' => $shirt->id, 'qty' => '1']]);
    $line = $request->lines[0]->id;

    expect(fn () => app(StockRequestService::class)->give($request, [
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->variant($chalk)->id, 'qty' => '1', 'stock_request_line_id' => $line]],
    ], $this->admin))->toThrow(DomainRefusal::class);

    app(StockRequestService::class)->give($request, [
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->variant($shirt, '30')->id, 'qty' => '1', 'stock_request_line_id' => $line]],
    ], $this->admin);

    expect($request->fresh()->status)->toBe(StockRequest::GIVEN);
});

it('needs at least one line of the request, and the store permission, to give', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $this->receive($this->variant($chalk), '5', '10');
    $request = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '1']]);
    $data = ['entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'lines' => [['item_variant_id' => $this->variant($chalk)->id, 'qty' => '1']]];

    expect(fn () => app(StockRequestService::class)->give($request, $data, $this->admin))->toThrow(DomainRefusal::class)
        ->and(fn () => app(StockRequestService::class)->give($request, [...$data, 'lines' => [[...$data['lines'][0], 'stock_request_line_id' => $request->lines[0]->id]]], $teacher))->toThrow(DomainRefusal::class)
        ->and(StockEntry::query()->where('type', StockEntry::ISSUE)->count())->toBe(0);
});

it('will not give a request twice from a stale screen', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $this->receive($this->variant($chalk), '10', '10');
    $request = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '2']]);
    $data = ['entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'lines' => [['item_variant_id' => $this->variant($chalk)->id, 'qty' => '2', 'stock_request_line_id' => $request->lines[0]->id]]];

    app(StockRequestService::class)->give($request, $data, $this->admin);

    // The same, still-"waiting" model a second counter had open.
    expect(fn () => app(StockRequestService::class)->give($request, $data, $this->admin))->toThrow(DomainRefusal::class)
        ->and(app(StockService::class)->inStock($this->variant($chalk)->id, $this->store->id))->toBe('8.000');
});

// ------------------------------------------------------------ refusing and cancelling

it('refuses with a reason, tells the teacher why, and gives nothing after', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $request = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '2']]);
    $service = app(StockRequestService::class);

    try {
        $service->refuse($request, '   ', $this->admin);
        $this->fail('Refused without a reason.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe('reason');
    }

    $service->refuse($request, 'None left this term', $this->admin);
    $request->refresh();

    expect($request->status)->toBe(StockRequest::REFUSED)
        ->and($request->refused_reason)->toBe('None left this term')
        ->and($request->refused_by)->toBe($this->admin->id)
        ->and($request->statusLabel())->toBe('Refused')
        ->and($teacher->notifications()->first()->data['body'])->toContain('None left this term');

    $this->receive($this->variant($chalk), '5', '10');
    expect(fn () => $service->give($request, [
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->variant($chalk)->id, 'qty' => '1', 'stock_request_line_id' => $request->lines[0]->id]],
    ], $this->admin))->toThrow(DomainRefusal::class);
});

it('lets the teacher cancel their own request while nothing is given - nobody else’s', function () {
    $teacher = inventoryAskTeacher($this);
    $other = inventoryAskTeacher($this, 'MATHS');
    $chalk = $this->item('Chalk');
    $this->receive($this->variant($chalk), '5', '10');
    $service = app(StockRequestService::class);

    $mine = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '1']]);
    expect(fn () => $service->cancel($mine, $other))->toThrow(DomainRefusal::class);

    $service->cancel($mine, $teacher);
    expect($mine->fresh()->status)->toBe(StockRequest::CANCELLED);

    // Once a part is given, it cannot be cancelled.
    $part = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '3']]);
    $service->give($part, [
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->variant($chalk)->id, 'qty' => '1', 'stock_request_line_id' => $part->lines[0]->id]],
    ], $this->admin);

    expect(fn () => $service->cancel($part->fresh(), $teacher))->toThrow(DomainRefusal::class);

    // Refusing the rest keeps what was given.
    $service->refuse($part->fresh(), 'Rest is not needed', $this->admin);
    expect($part->fresh(['lines'])->statusLabel())->toBe('Part given, rest refused');
});

it('lists only the person’s own requests as theirs', function () {
    $teacher = inventoryAskTeacher($this);
    $other = inventoryAskTeacher($this, 'MATHS');
    $chalk = $this->item('Chalk');

    $mine = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '1']]);
    inventoryAsk($other, [['item_id' => $chalk->id, 'qty' => '1']]);

    expect(app(StockRequestService::class)->mine($teacher)->pluck('id')->all())->toBe([$mine->id]);
});

// ------------------------------------------------------------ correcting a give

/** One give of $qty on the request's line $line, as the store keeper. */
function inventoryAskGive(object $test, StockRequest $request, int $line, int $variantId, string $qty): StockEntry
{
    return app(StockRequestService::class)->give($request->fresh(), [
        'entry_date' => '2026-10-08', 'store_id' => $test->store->id,
        'lines' => [['item_variant_id' => $variantId, 'qty' => $qty, 'stock_request_line_id' => $request->lines[$line]->id]],
    ], $test->admin);
}

it('puts a fully given request back to waiting when its Stock out is corrected', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $this->receive($this->variant($chalk), '10', '10');
    $request = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '2']]);
    $entry = inventoryAskGive($this, $request, 0, $this->variant($chalk)->id, '2');

    expect($request->fresh()->status)->toBe(StockRequest::GIVEN);

    app(StockService::class)->reverse($entry, 'Given to the wrong teacher', $this->admin);
    $request->refresh();

    expect($request->status)->toBe(StockRequest::WAITING)
        ->and($request->given_at)->toBeNull()
        ->and((string) $request->lines[0]->qty_given)->toBe('0.000')
        ->and(app(StockRequestService::class)->waiting()->pluck('id')->all())->toBe([$request->id])
        // It can be given again, in full.
        ->and(inventoryAskGive($this, $request, 0, $this->variant($chalk)->id, '2')->type)->toBe(StockEntry::ISSUE)
        ->and($request->fresh()->status)->toBe(StockRequest::GIVEN);
});

it('keeps the part that still stands when one of two gives is corrected', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $duster = $this->item('Duster');
    $this->receive($this->variant($chalk), '10', '10');
    $this->receive($this->variant($duster), '10', '20');
    $request = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '5'], ['item_id' => $duster->id, 'qty' => '1']]);

    $first = inventoryAskGive($this, $request, 0, $this->variant($chalk)->id, '3');
    $second = app(StockRequestService::class)->give($request->fresh(), [
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [
            ['item_variant_id' => $this->variant($chalk)->id, 'qty' => '2', 'stock_request_line_id' => $request->lines[0]->id],
            ['item_variant_id' => $this->variant($duster)->id, 'qty' => '1', 'stock_request_line_id' => $request->lines[1]->id],
        ],
    ], $this->admin);

    expect($request->fresh()->status)->toBe(StockRequest::GIVEN);

    app(StockService::class)->reverse($first, 'Counted wrong', $this->admin);
    $request->refresh();

    expect($request->status)->toBe(StockRequest::PART_GIVEN)
        ->and($request->given_at)->not->toBeNull()
        ->and((string) $request->lines[0]->qty_given)->toBe('2.000')
        ->and((string) $request->lines[1]->qty_given)->toBe('1.000')
        ->and(app(StockRequestService::class)->stillToGive($request))->toBe([
            ['stock_request_line_id' => $request->lines[0]->id, 'item_id' => $chalk->id, 'item_variant_id' => $this->variant($chalk)->id, 'qty' => '3'],
        ]);

    app(StockService::class)->reverse($second, 'Counted wrong', $this->admin);
    expect($request->fresh()->status)->toBe(StockRequest::WAITING);
});

it('fixes what was given on a refused request but leaves it refused', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $this->receive($this->variant($chalk), '10', '10');
    $request = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '3']]);
    $entry = inventoryAskGive($this, $request, 0, $this->variant($chalk)->id, '1');
    app(StockRequestService::class)->refuse($request->fresh(), 'Rest is not needed', $this->admin);

    app(StockService::class)->reverse($entry, 'Wrong item', $this->admin);
    $request->refresh();

    expect($request->status)->toBe(StockRequest::REFUSED)
        ->and((string) $request->lines[0]->qty_given)->toBe('0.000')
        ->and($request->statusLabel())->toBe('Refused');
});

it('counts a size the store keeper chose when working out the figures again', function () {
    $teacher = inventoryAskTeacher($this);
    $shirt = $this->item('Shirt', ['sizes' => ['28', '30']]);
    $this->receive($this->variant($shirt, '30'), '5', '300');
    $request = inventoryAsk($teacher, [['item_id' => $shirt->id, 'qty' => '2']]);
    inventoryAskGive($this, $request, 0, $this->variant($shirt, '30')->id, '1');

    // Twice, to show it starts from nought every time.
    $service = app(StockRequestService::class);
    $service->syncGiven($request);
    $service->syncGiven($request);
    $request->refresh();

    expect($request->status)->toBe(StockRequest::PART_GIVEN)
        ->and((string) $request->lines[0]->qty_given)->toBe('1.000');
});

it('leaves requests alone when a Stock out not made from one is corrected', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $this->receive($this->variant($chalk), '10', '10');
    $request = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '2']]);
    inventoryAskGive($this, $request, 0, $this->variant($chalk)->id, '1');

    $other = app(StockService::class)->issue([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'department_code' => 'SCIENCE',
        'lines' => [['item_variant_id' => $this->variant($chalk)->id, 'qty' => '1']],
    ], $this->admin);
    app(StockService::class)->reverse($other, 'Not needed', $this->admin);
    $request->refresh();

    expect($request->status)->toBe(StockRequest::PART_GIVEN)
        ->and((string) $request->lines[0]->qty_given)->toBe('1.000');
});

// ------------------------------------------------------------ the screens

it('asks from the teacher’s screen and shows it under What I asked for', function () {
    $teacher = inventoryAskTeacher($this);
    $this->actingAs($teacher);
    $chalk = $this->item('Chalk');
    $shirt = $this->item('Shirt', ['sizes' => ['28', '30']]);

    $screen = Livewire::test(AskForItems::class)
        ->call('start')
        ->assertSet('showForm', true)
        ->assertSet('form.department_code', 'SCIENCE')
        ->set('itemSearch', 'Cha')
        ->assertSee('Chalk')
        ->call('addItem', $chalk->id)
        ->call('addItem', $chalk->id)
        ->call('addItem', $shirt->id)
        ->assertCount('askLines', 2)
        ->assertSet('askLines.0.qty', '2')
        ->set('askLines.1.qty', '3')
        ->set('form.note', 'For the science fair')
        ->call('send')
        ->assertHasNoErrors()
        ->assertSet('showForm', false);

    $request = StockRequest::query()->sole();
    expect($request->lines)->toHaveCount(2)
        ->and((string) $request->lines[0]->qty)->toBe('2.000')
        ->and($request->lines[1]->item_variant_id)->toBeNull()
        ->and($request->department_id)->toBe(app(LookupCatalogue::class)->find('department', 'SCIENCE'));

    $screen->assertSee('ASK/2026-27/0001')->assertSee('Waiting')
        // No stock figures and no money on a teacher's page.
        ->assertDontSee('In stock');
});

it('shows a teacher’s screen errors on the right boxes', function () {
    $this->actingAs(inventoryAskTeacher($this));
    $chalk = $this->item('Chalk');

    Livewire::test(AskForItems::class)
        ->call('start')
        ->call('send')
        ->assertHasErrors('askLines')
        ->call('addItem', $chalk->id)
        ->set('askLines.0.qty', '0')
        ->call('send')
        ->assertHasErrors('askLines.0.qty');

    expect(StockRequest::query()->count())->toBe(0);
});

it('cancels from the teacher’s screen through the app’s own dialog', function () {
    $teacher = inventoryAskTeacher($this);
    $this->actingAs($teacher);
    $request = inventoryAsk($teacher, [['item_id' => $this->item('Chalk')->id, 'qty' => '1']]);

    Livewire::test(AskForItems::class)
        ->call('askCancel', $request->id)
        ->assertSee('Cancel '.$request->number.'?')
        ->call('cancelRequest')
        ->assertSet('cancelling', null)
        ->assertSee('Cancelled');

    expect($request->fresh()->status)->toBe(StockRequest::CANCELLED);
});

it('says plainly on the teacher’s screen when asking is switched off', function () {
    InventorySetting::current()->update(['staff_requests' => false]);
    $this->actingAs(inventoryAskTeacher($this));

    Livewire::test(AskForItems::class)
        ->assertSee('Not switched on')
        ->call('start')
        ->assertSet('showForm', false);
});

it('gives from the store keeper’s screen, filled from the request', function () {
    $teacher = inventoryAskTeacher($this);
    $chalk = $this->item('Chalk');
    $this->receive($this->variant($chalk), '10', '10');
    $request = inventoryAsk($teacher, [['item_id' => $chalk->id, 'qty' => '4']]);

    $this->actingAs($this->inventoryUser('store_keeper'));

    Livewire::test(Requests::class)
        ->assertSee($request->number)
        ->call('give', $request->id)
        ->assertSet('giving', $request->id)
        ->assertCount('lines', 1)
        ->assertSet('lines.0.qty', '4')
        // Give 3 now.
        ->set('lines.0.qty', '3')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('giving', null)
        ->assertSee('Part given');

    expect($request->fresh()->status)->toBe(StockRequest::PART_GIVEN)
        ->and(app(StockService::class)->inStock($this->variant($chalk)->id, $this->store->id))->toBe('7.000');
});

it('waits for the size on the store keeper’s screen when the teacher did not give one', function () {
    $teacher = inventoryAskTeacher($this);
    $shirt = $this->item('Shirt', ['sizes' => ['28', '30']]);
    $this->receive($this->variant($shirt, '28'), '5', '300');
    $request = inventoryAsk($teacher, [['item_id' => $shirt->id, 'qty' => '1']]);

    $this->actingAs($this->inventoryUser('store_keeper'));

    Livewire::test(Requests::class)
        ->call('give', $request->id)
        ->assertSet('lines.0.item_variant_id', null)
        ->call('save')
        ->assertHasErrors('lines.0.item_variant_id')
        ->set('lines.0.item_variant_id', $this->variant($shirt, '28')->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($request->fresh()->status)->toBe(StockRequest::GIVEN);
});

it('refuses from the store keeper’s screen, asking why first', function () {
    $teacher = inventoryAskTeacher($this);
    $request = inventoryAsk($teacher, [['item_id' => $this->item('Chalk')->id, 'qty' => '1']]);

    $this->actingAs($this->inventoryUser('store_keeper'));

    Livewire::test(Requests::class)
        ->call('askRefuse', $request->id)
        ->assertSee('Refuse '.$request->number.'?')
        ->call('refuse')
        ->assertHasErrors('refuseReason')
        ->set('refuseReason', 'Not in the budget')
        ->call('refuse')
        ->assertHasNoErrors()
        ->assertSet('refusing', null)
        ->call('filter', 'done')
        ->assertSee('Not in the budget');

    expect($request->fresh()->status)->toBe(StockRequest::REFUSED);
});

it('keeps the store keeper’s list to this page’s ability', function () {
    $this->actingAs(inventoryAskTeacher($this));
    Livewire::test(Requests::class)->assertForbidden();
    $this->get(route('inventory.requests'))->assertForbidden();

    $this->actingAs($this->inventoryUser('store_keeper'));
    Livewire::test(AskForItems::class)->assertForbidden();
    $this->get(route('inventory.ask'))->assertForbidden();
    $this->get(route('inventory.requests'))->assertOk();
});
