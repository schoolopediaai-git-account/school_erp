<?php

use App\Livewire\Accounts\YearEnd;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockHandoverDue;
use App\Models\Inventory\Store;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\YearEndService;
use App\Services\Inventory\HandoverDueService;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\StockCountService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| The store at the year end (M19-32): "Store count done" on Accounts →
| Year-end warns - never blocks - while an active store that has held stock
| has no passed count from 45 days before 31 March (14/02/2027 for
| 2026-27), and links to Store → Stock count for whoever may open it. A
| session rollover leaves "Still to give" with the student.
|
| Wednesday 25 March 2027.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2027-03-25 10:00:00'));
    $this->setUpInventory();

    $this->fy = app(FinancialYearService::class)->forDate('2026-06-01');
    $this->yearEnd = app(YearEndService::class);
    $this->lab = Store::create(['school_id' => $this->school->id, 'name' => 'Lab room', 'is_active' => true, 'sort_order' => 20]);
    $this->chalk = $this->variant($this->item('Chalk'));
});

/** The checklist's "Store count done" line, or null when it is left out. @return array<string, mixed>|null */
function inventoryYearEndItem(object $test): ?array
{
    return collect($test->yearEnd->checklist($test->fy->fresh())['items'])->firstWhere('key', 'store_count');
}

/** Count a store on a day, send it and pass it - the whole Stock count flow. */
function inventoryYearEndCount(object $test, Store $store, string $on, bool $pass = true): StockCount
{
    $counts = app(StockCountService::class);
    $count = $counts->startCount($store->id, $test->admin, $on);
    $counts->saveCountLines($count, [['item_variant_id' => $test->chalk->id, 'counted_qty' => '10', 'reason' => null]], $test->admin);
    $counts->submit($count, $test->admin);

    return $pass ? $counts->approve($count, $test->admin) : $count->fresh();
}

it('asks nothing of a school whose stores have never held stock', function () {
    expect(inventoryYearEndItem($this))->toBeNull();
});

it('warns, without blocking, for each store with stock and no passed count since mid-February', function () {
    $this->receive($this->chalk, '10', '20');
    $this->receive($this->chalk, '10', '20', [], $this->lab);

    $item = inventoryYearEndItem($this);

    expect($item['status'])->toBe('warning')
        ->and($item['blocking'])->toBeFalse()
        ->and($item['count'])->toBe(2)
        ->and($item['label'])->toBe('Store count done')
        ->and($item['detail'])->toContain('14/02/2027')->toContain('Main store, Lab room')
        ->and($item['link'])->toBe(route('inventory.counts'))
        ->and($item['link_ability'])->toBe('inventory.entry');

    // It does not stand in the way of closing - only the year's own items do.
    $blocking = collect($this->yearEnd->checklist($this->fy->fresh())['items'])->where('blocking', true)->pluck('key')->all();
    expect($blocking)->not->toContain('store_count');
});

it('counts only a passed count on or after the cut-off day, store by store', function () {
    $this->receive($this->chalk, '10', '20');
    $this->receive($this->chalk, '10', '20', [], $this->lab);

    // Main store: passed on 20 March - done.
    inventoryYearEndCount($this, $this->store, '2027-03-20');
    // Lab room: passed, but on 13 February - one day too early.
    inventoryYearEndCount($this, $this->lab, '2027-02-13');

    $item = inventoryYearEndItem($this);
    expect($item['status'])->toBe('warning')->and($item['count'])->toBe(1)
        ->and($item['detail'])->toContain('Lab room')->not->toContain('Main store');

    // Lab room again, sent but not passed yet: still not done.
    $waiting = inventoryYearEndCount($this, $this->lab, '2027-03-24', pass: false);
    expect($waiting->status)->toBe(StockCount::SUBMITTED)
        ->and(inventoryYearEndItem($this)['count'])->toBe(1);

    app(StockCountService::class)->approve($waiting, $this->admin);

    $item = inventoryYearEndItem($this);
    expect($item['status'])->toBe('ok')
        ->and($item['count'])->toBe(0)
        ->and($item['detail'])->toContain('14/02/2027');
});

it('takes a count made after 31 March for the year just gone, and leaves out a store switched off', function () {
    $this->receive($this->chalk, '10', '20');
    $this->receive($this->chalk, '10', '20', [], $this->lab);
    $this->lab->update(['is_active' => false]);

    $this->travelTo(Carbon::parse('2027-04-06 10:00:00'));
    inventoryYearEndCount($this, $this->store, '2027-04-05');

    expect(inventoryYearEndItem($this)['status'])->toBe('ok');
});

it('shows the warning on the Year-end screen, with the Stock count link only for someone who may open it', function () {
    $this->receive($this->chalk, '10', '20');

    Livewire::test(YearEnd::class)
        ->set('yearId', $this->fy->id)
        ->assertSee('Store count done')
        ->assertSee('Open Stock count')
        ->assertSeeHtml('href="'.route('inventory.counts').'"');

    // An accountant reads the books and the store's figures, but does not count stock.
    $accountant = $this->inventoryUser('accountant');
    $this->actingAs($accountant);

    Livewire::test(YearEnd::class)
        ->set('yearId', $this->fy->id)
        ->assertSee('Store count done')
        ->assertDontSee('Open Stock count');
});

it('keeps a set still to give with the student across a session rollover', function () {
    $shirt = $this->item('School shirt', ['sizes' => ['28']]);
    $kit = app(InventoryKitService::class)->saveKit(null, ['name' => 'Class 5 kit', 'lines' => [['item_id' => $shirt->id, 'qty' => '2']]]);
    $riya = $this->inventoryStudent('V', 'Riya');

    $due = StockHandoverDue::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $riya->id,
        'item_kit_id' => $kit->id, 'item_id' => $shirt->id, 'qty_due' => '2', 'qty_given' => '0', 'status' => StockHandoverDue::OPEN,
    ]);

    // The next session becomes the current one, and Riya goes up to VI-A.
    $this->session->update(['is_current' => false]);
    $next = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2027-28',
        'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31', 'is_current' => true,
    ]);
    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $next->id, 'student_id' => $riya->id,
        'school_class_id' => $six->id, 'section_id' => Section::query()->where('name', 'A')->value('id'), 'status' => 'ACTIVE',
    ]);
    app(SchoolContext::class)->forget();

    $dues = app(HandoverDueService::class);

    expect(app(SchoolContext::class)->sessionId())->toBe($next->id)
        ->and($dues->openDues()->pluck('id')->all())->toBe([$due->id])
        ->and($dues->openDues(['class_id' => $six->id])->pluck('id')->all())->toBe([$due->id])
        ->and($dues->duesFor($riya->id)->pluck('id')->all())->toBe([$due->id])
        ->and($due->fresh()->status)->toBe(StockHandoverDue::OPEN);
});
