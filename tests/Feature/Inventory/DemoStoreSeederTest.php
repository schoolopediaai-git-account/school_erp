<?php

use App\Listeners\Accounts\StockPoster;
use App\Models\Accounts\Voucher;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLoan;
use App\Models\Inventory\StockRequest;
use App\Models\Inventory\Store;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Inventory\StoreWaitingService;
use Database\Seeders\Demo\DemoStoreSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\SetsUpInventory;

/*
| The dummy store data (owner, 2026-12-13): DemoStoreSeeder drives the real
| services through the whole store story. Its figures are what the guide
| (docs/guides/demo-store-data.md) tells people to expect on the screens, and
| the vouchers it makes must balance.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-13 18:00:00'));
    $this->setUpInventory();
    app(ChartOfAccountsService::class)->forget();

    $teacher = Role::query()->where('code', 'teacher')->value('id');
    foreach (['Asha', 'Bina'] as $name) {
        $user = User::factory()->create(['name' => "Teacher {$name}", 'role_id' => $teacher]);
        Staff::factory()->create(['user_id' => $user->id, 'first_name' => $name, 'department_code' => 'SCIENCE']);
    }

    Notification::fake();
});

/** The DEMO store's stock of an item (a size of it), as a 3-place string. */
function demoStock(string $item, string $size = ''): string
{
    $variant = ItemVariant::query()->whereHas('item', fn ($q) => $q->where('name', 'DEMO '.$item))->where('size', $size)->firstOrFail();

    return (string) StockBalance::query()
        ->where('store_id', Store::query()->where('name', DemoStoreSeeder::STORE_NAME)->value('id'))
        ->where('item_variant_id', $variant->id)
        ->value('qty');
}

function demoSeed(): DemoStoreSeeder
{
    $seeder = new DemoStoreSeeder;
    $seeder->setContainer(app());
    $seeder->__invoke();

    return $seeder;
}

it('tells the whole store story through the real services', function () {
    $seeder = demoSeed();

    expect($seeder->ran)->toBeTrue()
        ->and(User::query()->find($seeder->actorIds['keeper'])->email)->toBe(DemoStoreSeeder::KEEPER_EMAIL)
        ->and($seeder->actorIds['approver'])->toBe($this->admin->id);

    $store = Store::query()->where('name', DemoStoreSeeder::STORE_NAME)->firstOrFail();

    // Stock: one item running low (chalk 15, remind below 20), glue run out.
    expect(demoStock('Notebook 200 pages'))->toBe('88.000')
        ->and(demoStock('Chalk box'))->toBe('15.000')
        ->and(demoStock('Whiteboard marker'))->toBe('70.000')
        ->and(demoStock('A4 paper ream'))->toBe('20.000')
        ->and(demoStock('Glue stick'))->toBe('0.000')
        ->and(demoStock('School tie', 'S'))->toBe('40.000')
        ->and(demoStock('School tie', 'M'))->toBe('60.000')
        ->and(demoStock('School tie', 'L'))->toBe('20.000')
        ->and(demoStock('Beaker 250 ml'))->toBe('23.000')
        ->and(demoStock('Microscope'))->toBe('3.000')
        ->and((string) StockBalance::query()->where('store_id', $store->id)->sum('value'))->toBe('39209.50');

    // Orders to a shop: all came, part came, one waiting to be passed.
    expect(PurchaseOrder::query()->where('store_id', $store->id)->orderBy('id')->pluck('status')->all())
        ->toBe([PurchaseOrder::RECEIVED, PurchaseOrder::PART_RECEIVED, PurchaseOrder::WAITING]);

    // Ask for items: given, part given, refused with a reason, waiting.
    $requests = StockRequest::query()->whereHas('lines.item', fn ($q) => $q->where('name', 'like', 'DEMO %'))->orderBy('id')->get();
    expect($requests->pluck('status')->all())->toBe([StockRequest::GIVEN, StockRequest::PART_GIVEN, StockRequest::REFUSED, StockRequest::WAITING])
        ->and($requests[2]->refused_reason)->not->toBeNull();

    // Damaged or lost: one posted at once, one waiting; counts: one passed, one waiting; loans: one back, one out.
    expect(StockEntry::query()->where('store_id', $store->id)->where('type', StockEntry::WRITEOFF)->orderBy('id')->pluck('status')->all())
        ->toBe([StockEntry::POSTED, StockEntry::PENDING])
        ->and(StockCount::query()->where('store_id', $store->id)->orderBy('id')->pluck('status')->all())->toBe([StockCount::APPROVED, StockCount::SUBMITTED])
        ->and(StockLoan::query()->where('store_id', $store->id)->orderBy('id')->pluck('status')->all())->toBe([StockLoan::CLOSED, StockLoan::OPEN]);

    // "Store: waiting for you": 1 order, 2 requests still to give (part given and waiting), 2 on Approvals.
    $waiting = app(StoreWaitingService::class)->summary(fn () => true);
    expect($waiting['orders']['count'])->toBe(1)
        ->and($waiting['requests']['count'])->toBe(2)
        ->and($waiting['approvals']['count'])->toBe(2)
        ->and($waiting['total'])->toBe(5);

    // Accounts: 11 vouchers (3 PU, 8 JV), each balanced; opening stock and pending entries post nothing.
    $entryIds = StockEntry::query()->where('store_id', $store->id)->pluck('id');
    $vouchers = Voucher::query()->whereIn('source_key', $entryIds->map(fn ($id) => StockPoster::key((int) $id)))->with('lines')->get();
    expect($vouchers)->toHaveCount(11)
        ->and($vouchers->where('type', Voucher::PURCHASE))->toHaveCount(3)
        ->and($vouchers->where('type', Voucher::JOURNAL))->toHaveCount(8);

    $debit = '0.00';
    $credit = '0.00';
    foreach ($vouchers as $voucher) {
        $dr = $voucher->lines->reduce(fn ($s, $l) => bcadd($s, (string) $l->debit_amount, 2), '0.00');
        $cr = $voucher->lines->reduce(fn ($s, $l) => bcadd($s, (string) $l->credit_amount, 2), '0.00');
        expect($dr)->toBe($cr);
        $debit = bcadd($debit, $dr, 2);
        $credit = bcadd($credit, $cr, 2);
    }
    expect($debit)->toBe('36590.50')->and($credit)->toBe('36590.50')
        ->and((string) $vouchers->where('type', Voucher::PURCHASE)->sum('total_amount'))->toBe('13910');

    // Nobody was told: no bell rows, no pushes.
    Notification::assertNothingSent();
});

it('stops when the DEMO data is already there', function () {
    demoSeed();
    $entries = StockEntry::query()->count();
    $vouchers = Voucher::query()->count();

    $again = demoSeed();

    expect($again->ran)->toBeFalse()
        ->and(StockEntry::query()->count())->toBe($entries)
        ->and(Voucher::query()->count())->toBe($vouchers)
        ->and(Store::query()->where('name', DemoStoreSeeder::STORE_NAME)->count())->toBe(1);
});
