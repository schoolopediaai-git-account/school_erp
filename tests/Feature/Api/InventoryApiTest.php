<?php

use App\Models\Enrollment;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\ItemCategory;
use App\Models\Inventory\StockHandoverDue;
use App\Models\Inventory\StockRequest;
use App\Models\Inventory\Store;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SetsUpInventory;

/*
| /api/v1/inventory (M19-14): the store on the app, read only except for
| asking for items. Each route behind the ability its screen carries
| (Stock: inventory.view; Returns and Still to give: inventory.entry; Ask
| for items: inventory.request); what stock is worth only with
| inventory.reports; every figure the screens' own service's.
|
| Thursday 8 October 2026.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();

    $this->stationery = ItemCategory::query()->where('is_active', true)->orderBy('id')->firstOrFail();
    $this->lab = Store::create(['school_id' => $this->school->id, 'name' => 'Lab room', 'is_active' => true, 'sort_order' => 20]);

    $this->chalk = $this->variant($this->item('Chalk', ['reorder_level' => '10', 'category_id' => $this->stationery->id]));
    $this->pen = $this->variant($this->item('Blue pen'));
    $this->beaker = $this->variant($this->item('Beaker', ['is_returnable' => true]));

    $this->receive($this->chalk, '12', '20');   // 12 at ₹20 = ₹240
    $this->issue($this->chalk, '4');            // 8 left, below 10
    $this->receive($this->pen, '50', '5');      // ₹250
    $this->receive($this->beaker, '6', '100', [], $this->lab);

    $this->keeper = $this->inventoryUser('store_keeper');
    $this->token = fn (array $abilities, $user = null) => Sanctum::actingAs($user ?? $this->keeper, $abilities);
});

/** Move a student's enrolment this session to another section (made if missing). */
function inventoryApiInSection(object $test, Student $student, string $section): Student
{
    $sectionId = Section::query()->where('name', $section)->value('id')
        ?? Section::create(['school_id' => $test->school->id, 'name' => $section])->id;
    Enrollment::query()->where('student_id', $student->id)->update(['section_id' => $sectionId]);

    return $student;
}

/** A set item still to give to a student. */
function inventoryApiDue(object $test, Student $student, int $kitId, int $itemId, string $qty = '2'): StockHandoverDue
{
    return StockHandoverDue::create([
        'school_id' => $test->school->id, 'academic_session_id' => $test->session->id, 'student_id' => $student->id,
        'item_kit_id' => $kitId, 'item_id' => $itemId, 'qty_due' => $qty, 'qty_given' => '0',
        'fee_receipt_no' => 'R/2026-27/0007', 'status' => StockHandoverDue::OPEN,
    ]);
}

// ------------------------------------------------------------------ access

it('turns down a request with no token', function () {
    auth()->logout();

    $this->getJson('/api/v1/inventory/stock')->assertUnauthorized();
});

it('refuses each route without its own ability, naming it', function () {
    ($this->token)(['inventory.entry']);
    foreach (['/api/v1/inventory/stock', '/api/v1/inventory/stock/low', "/api/v1/inventory/stock/items/{$this->chalk->id}/movements?store={$this->store->id}"] as $url) {
        $this->getJson($url)->assertForbidden()->assertJsonPath('code', 'missing_ability')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'inventory.view'));
    }

    // An accountant sees the stock and its value, but does not run Returns or Still to give.
    ($this->token)(['inventory.view', 'inventory.reports'], $this->inventoryUser('accountant'));
    $this->getJson('/api/v1/inventory/still-out')->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->getJson('/api/v1/inventory/still-to-give')->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->getJson('/api/v1/inventory/my-asks')->assertForbidden()
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'inventory.request'));
});

// ------------------------------------------------------------------- stock

it('lists the stock, low first, with no money for a store keeper', function () {
    ($this->token)(['inventory.view']);

    $response = $this->getJson('/api/v1/inventory/stock')
        ->assertOk()
        ->assertJsonPath('data.0.item.name', 'Chalk')
        ->assertJsonPath('data.0.low', true)
        ->assertJsonPath('data.0.qty', '8.000')
        ->assertJsonPath('data.0.remind_below', '10.000')
        ->assertJsonPath('data.0.store.name', 'Main store')
        ->assertJsonPath('data.0.unit', 'pcs')
        ->assertJsonPath('data.0.last_moved_on', '2026-10-08')
        ->assertJsonPath('summary.low', 1)
        ->assertJsonPath('summary.items', 3)
        ->assertJsonStructure(['data' => [['item_variant_id', 'item' => ['id', 'name', 'code'], 'size', 'category', 'unit', 'store', 'qty', 'remind_below', 'low', 'last_moved_on']], 'links', 'meta', 'stores' => [['id', 'name']], 'categories']);

    // No rupees anywhere: not on a row, not in the summary.
    expect(collect($response->json('data'))->every(fn (array $row) => ! array_key_exists('value', $row)))->toBeTrue()
        ->and($response->json('summary'))->not->toHaveKey('value')
        ->and(collect($response->json('stores'))->pluck('name')->all())->toBe(['Main store', 'Lab room']);
});

it('sends what stock is worth only with inventory.reports', function () {
    ($this->token)(['inventory.view', 'inventory.reports'], $this->admin);

    $response = $this->getJson('/api/v1/inventory/stock?store='.$this->store->id)->assertOk();
    $chalk = collect($response->json('data'))->firstWhere('item.name', 'Chalk');

    expect($chalk['value'])->toBe('160.00')   // 8 at ₹20
        ->and($response->json('summary.value'))->toBe('410.00');
});

it('filters by store, category, low only and a search, and pages', function () {
    ($this->token)(['inventory.view']);

    $this->getJson('/api/v1/inventory/stock?store='.$this->lab->id.'&q=beak')
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.item.name', 'Beaker')->assertJsonPath('data.0.qty', '6.000');

    $this->getJson('/api/v1/inventory/stock?category='.$this->stationery->id)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.item.name', 'Chalk');

    $this->getJson('/api/v1/inventory/stock?low=1')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/inventory/stock?q=nothing-like-this')->assertOk()->assertJsonCount(0, 'data');

    $this->getJson('/api/v1/inventory/stock?per_page=2')
        ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 2);
    $this->getJson('/api/v1/inventory/stock?per_page=5000')->assertOk()->assertJsonPath('meta.per_page', 100);

    $this->getJson('/api/v1/inventory/stock?store=abc&low=maybe')
        ->assertStatus(422)->assertJson(['code' => 'validation_failed'])
        ->assertJsonStructure(['errors' => ['store', 'low']]);
});

it('lists only what is running low', function () {
    ($this->token)(['inventory.view']);

    $this->getJson('/api/v1/inventory/stock/low')
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.item.name', 'Chalk')->assertJsonPath('data.0.low', true);

    $this->getJson('/api/v1/inventory/stock/low?store='.$this->lab->id)->assertOk()->assertJsonCount(0, 'data');
});

it('gives one line with its movements, newest first, and the balance after each', function () {
    ($this->token)(['inventory.view']);

    $this->getJson("/api/v1/inventory/stock/items/{$this->chalk->id}/movements?store={$this->store->id}")
        ->assertOk()
        ->assertJsonPath('data.qty', '8.000')
        ->assertJsonCount(2, 'data.movements')
        ->assertJsonPath('data.movements.0.type', 'Stock out')
        ->assertJsonPath('data.movements.0.qty', '-4.000')
        ->assertJsonPath('data.movements.0.balance_after', '8.000')
        ->assertJsonPath('data.movements.0.date', '2026-10-08')
        ->assertJsonPath('data.movements.1.type', 'Stock in')
        ->assertJsonPath('data.movements.1.balance_after', '12.000')
        ->assertJsonPath('data.movements.1.corrected', false);

    // A store that never held it, a size that does not exist, no store at all.
    $this->getJson("/api/v1/inventory/stock/items/{$this->chalk->id}/movements?store={$this->lab->id}")->assertNotFound();
    $this->getJson("/api/v1/inventory/stock/items/999999/movements?store={$this->store->id}")->assertNotFound();
    $this->getJson("/api/v1/inventory/stock/items/{$this->chalk->id}/movements")
        ->assertStatus(422)->assertJsonStructure(['errors' => ['store']]);
});

it('marks a movement that was corrected', function () {
    $wrong = $this->receive($this->pen, '5', '5');
    app(StockService::class)->reverse($wrong, 'Counted twice', $this->admin);

    ($this->token)(['inventory.view']);

    $movements = $this->getJson("/api/v1/inventory/stock/items/{$this->pen->id}/movements?store={$this->store->id}")
        ->assertOk()->json('data.movements');

    expect(collect($movements)->where('corrected', true)->count())->toBeGreaterThanOrEqual(1)
        ->and($movements[0]['balance_after'])->toBe('50.000');
});

// --------------------------------------------------------------- still out

it('lists what is still out, late first, with its filters', function () {
    $asha = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $stock = app(StockService::class);
    $stock->issue([
        'entry_date' => '2026-10-08', 'store_id' => $this->lab->id, 'staff_id' => $asha->id,
        'lines' => [['item_variant_id' => $this->beaker->id, 'qty' => '2', 'due_back_date' => '2026-10-10']],
    ], $this->admin);
    $stock->issue([
        'entry_date' => '2026-10-08', 'store_id' => $this->lab->id, 'department_code' => 'ADMIN',
        'lines' => [['item_variant_id' => $this->beaker->id, 'qty' => '1', 'due_back_date' => '2026-10-20']],
    ], $this->admin);

    // Monday 12 October: Asha's beakers were due back on Saturday.
    $this->travelTo(Carbon::parse('2026-10-12 10:00:00'));
    ($this->token)(['inventory.entry']);

    $this->getJson('/api/v1/inventory/still-out')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.staff.name', fn ($n) => str_contains($n, 'Asha'))
        ->assertJsonPath('data.0.department', null)
        ->assertJsonPath('data.0.late', true)
        ->assertJsonPath('data.0.due_back_on', '2026-10-10')
        ->assertJsonPath('data.0.given_on', '2026-10-08')
        ->assertJsonPath('data.0.still_out', '2.000')
        ->assertJsonPath('data.0.store.name', 'Lab room')
        ->assertJsonPath('data.1.department.code', 'ADMIN')
        ->assertJsonPath('data.1.late', false)
        ->assertJsonStructure(['data' => [['id', 'item' => ['id', 'name'], 'item_variant_id', 'size', 'unit', 'store', 'staff', 'department', 'given_on', 'due_back_on', 'late', 'qty_given', 'qty_back', 'still_out', 'entry' => ['id', 'number']]], 'links', 'meta']);

    $this->getJson('/api/v1/inventory/still-out?late=1')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/inventory/still-out?staff='.$asha->id)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/inventory/still-out?department=ADMIN')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/inventory/still-out?store='.$this->store->id)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/inventory/still-out?q=chalk')->assertOk()->assertJsonCount(0, 'data');
});

// ----------------------------------------------------------- still to give

it('lists what is still to give, with class and section as two filters', function () {
    $shirt = $this->item('School shirt', ['sizes' => ['28', '30']]);
    $kit = app(InventoryKitService::class)->saveKit(null, ['name' => 'Class 5 kit', 'lines' => [['item_id' => $shirt->id, 'qty' => '2']]]);

    // inventoryStudent() is the test case's own (protected), so it is called here.
    $riya = $this->inventoryStudent('V', 'Riya');
    $aman = inventoryApiInSection($this, $this->inventoryStudent('V', 'Aman'), 'B');
    $kabir = $this->inventoryStudent('VI', 'Kabir');
    foreach ([$riya, $aman, $kabir] as $student) {
        inventoryApiDue($this, $student, $kit->id, $shirt->id);
    }
    // One already given in full: not listed.
    inventoryApiDue($this, $riya, $kit->id, $this->pen->item_id, '1')->update(['qty_given' => '1', 'status' => StockHandoverDue::CLOSED]);

    $classV = Enrollment::query()->where('student_id', $riya->id)->value('school_class_id');
    $sectionA = Section::query()->where('name', 'A')->value('id');
    $sectionB = Section::query()->where('name', 'B')->value('id');

    ($this->token)(['inventory.entry']);

    $this->getJson('/api/v1/inventory/still-to-give')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.set.name', 'Class 5 kit')
        ->assertJsonPath('data.0.item.name', 'School shirt')
        ->assertJsonPath('data.0.size', null)
        ->assertJsonPath('data.0.still_to_give', '2.000')
        ->assertJsonPath('data.0.fee_receipt_no', 'R/2026-27/0007')
        ->assertJsonStructure(['data' => [['id', 'student' => ['id', 'name', 'admission_no', 'class' => ['id', 'name'], 'section' => ['id', 'name']], 'set', 'item', 'unit', 'item_variant_id', 'size', 'qty_due', 'qty_given', 'still_to_give', 'fee_receipt_no', 'flag', 'flag_note']], 'links', 'meta']);

    $ids = fn (string $query) => collect($this->getJson('/api/v1/inventory/still-to-give'.$query)->assertOk()->json('data'))->pluck('student.id')->sort()->values()->all();

    expect($ids('?class='.$classV))->toBe(collect([$riya->id, $aman->id])->sort()->values()->all())
        ->and($ids('?class='.$classV.'&section='.$sectionB))->toBe([$aman->id])
        // Section on its own: A of every class.
        ->and($ids('?section='.$sectionA))->toBe(collect([$riya->id, $kabir->id])->sort()->values()->all())
        ->and($ids('?q=Kabir'))->toBe([$kabir->id]);

    $this->getJson('/api/v1/inventory/still-to-give?class=V')
        ->assertStatus(422)->assertJsonStructure(['errors' => ['class']]);
});

// ---------------------------------------------------------- ask for items

it('lets a teacher ask for items, see them, and take a request back', function () {
    InventorySetting::current()->update(['staff_requests' => true]);
    $teacher = $this->inventoryUser('teacher');
    ($this->token)(['inventory.request'], $teacher);

    $this->getJson('/api/v1/inventory/my-asks/items?q=chal')
        ->assertOk()->assertJsonPath('data.0.name', 'Chalk')->assertJsonPath('data.0.sizes', []);

    $created = $this->postJson('/api/v1/inventory/my-asks', [
        'department_code' => 'ADMIN',
        'needed_by' => '2026-10-12',
        'note' => 'For the board in 7-B',
        'lines' => [['item_id' => $this->chalk->item_id, 'qty' => '3']],
    ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'waiting')
        ->assertJsonPath('data.status_label', 'Waiting')
        ->assertJsonPath('data.number', fn ($n) => str_ends_with($n, '/0001'))
        ->assertJsonPath('data.department.code', 'ADMIN')
        ->assertJsonPath('data.lines.0.item.name', 'Chalk')
        ->assertJsonPath('data.lines.0.qty', '3.000')
        ->assertJsonPath('data.lines.0.still_to_give', '3.000')
        ->assertJsonPath('data.can_cancel', true);

    $this->getJson('/api/v1/inventory/my-asks')
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('asking_is_on', true)
        ->assertJsonPath('data.0.id', $created->json('data.id'));

    // Somebody else's request is not theirs to cancel.
    $other = $this->inventoryUser('teacher');
    ($this->token)(['inventory.request'], $other);
    $this->postJson('/api/v1/inventory/my-asks/'.$created->json('data.id').'/cancel')
        ->assertStatus(422)->assertJsonPath('code', 'domain_refusal');
    $this->getJson('/api/v1/inventory/my-asks')->assertOk()->assertJsonCount(0, 'data');

    ($this->token)(['inventory.request'], $teacher);
    $this->postJson('/api/v1/inventory/my-asks/'.$created->json('data.id').'/cancel')
        ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.can_cancel', false);

    expect(StockRequest::query()->sole()->status)->toBe(StockRequest::CANCELLED);
});

it('refuses a bad ask with the fields named, and any ask while the school has asking switched off', function () {
    ($this->token)(['inventory.request'], $this->inventoryUser('teacher'));

    // Switched off (the default).
    $this->postJson('/api/v1/inventory/my-asks', ['department_code' => 'ADMIN', 'lines' => [['item_id' => $this->chalk->item_id, 'qty' => '1']]])
        ->assertStatus(422)->assertJsonPath('code', 'domain_refusal');

    InventorySetting::current()->update(['staff_requests' => true]);

    $this->postJson('/api/v1/inventory/my-asks', ['department_code' => 'ADMIN', 'needed_by' => '2026-10-01', 'lines' => [['item_id' => $this->chalk->item_id, 'qty' => '0']]])
        ->assertStatus(422)->assertJson(['code' => 'validation_failed'])
        ->assertJsonStructure(['errors' => ['needed_by', 'lines.0.qty']]);

    $this->postJson('/api/v1/inventory/my-asks', ['department_code' => 'ADMIN', 'lines' => []])
        ->assertStatus(422)->assertJsonStructure(['errors' => ['lines']]);

    $this->getJson('/api/v1/inventory/my-asks/items?q=c')->assertStatus(422)->assertJsonStructure(['errors' => ['q']]);

    expect(StockRequest::query()->count())->toBe(0);
});
