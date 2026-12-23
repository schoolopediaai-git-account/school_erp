<?php

namespace Database\Seeders\Demo;

use App\Models\Accounts\Ledger;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockLoan;
use App\Models\Inventory\StockRequest;
use App\Models\Inventory\Store;
use App\Models\Inventory\Unit;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\PurchaseOrderService;
use App\Services\Inventory\StockCountService;
use App\Services\Inventory\StockRequestService;
use App\Services\Inventory\StockService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\AccountsContext;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Dummy school store data (owner, 2026-12-13): one small store whose whole
 * story - masters, opening stock, orders to a shop, Stock in, Ask for items,
 * things given to staff to bring back, Damaged or lost, stock counts - can
 * be walked through on every store page, with the vouchers Accounts posts
 * for it. Everything is named "DEMO ..." so it is easy to tell apart and to
 * take out again (database/updates/demo-store-data-remove-2026-12-13.sql).
 *
 * It drives the real services - the same calls the screens make - so the
 * numbers, the stock balances, the average cost and the vouchers come out
 * exactly as if somebody had typed it all in. The story is spread over the
 * last three weeks, ending today: each step runs with the clock set to its
 * day (Carbon::setTestNow), so dates and times read like real use.
 *
 * Nothing is sent: notifications are faked for the run, so no bell rows and
 * no pushes reach anybody's phone.
 *
 * Who does what (docs/guides/demo-store-data.md):
 *   - the store keeper: the first active user with the Store keeper role
 *     who may enter stock but not pass it; when there is none, a login
 *     "DEMO Store keeper" (demo.storekeeper@demo.invalid) is made for it.
 *     Entries by somebody who may pass would pass themselves, and the
 *     "waiting to be passed" part of the story would not happen.
 *   - the person who passes: the first active Principal, else
 *     Administrator, else Super admin, who holds "Pass or refuse store
 *     entries".
 *   - the two teachers who ask: the first two active Teacher logins with a
 *     staff record.
 *
 * Idempotent: when "DEMO Main Store" already exists it says so and stops.
 */
class DemoStoreSeeder extends Seeder
{
    public const STORE_NAME = 'DEMO Main Store';

    public const KEEPER_EMAIL = 'demo.storekeeper@demo.invalid';

    /** Which users were used, by part - read by the command and the test. */
    public array $actors = [];

    /** @var array{keeper?: int, approver?: int, teacher1?: int, teacher2?: int} the same users by part, for DemoSqlWriter */
    public array $actorIds = [];

    /** Whether it ran (false when the DEMO data was already there). */
    public bool $ran = false;

    /** @var list<int> teachers let to ask for the run (see pickActors) */
    private static array $askers = [];

    private static bool $gateHooked = false;

    private User $keeper;

    private User $approver;

    private User $teacherA;

    private User $teacherB;

    private Store $store;

    private Carbon $today;

    /** @var array<string, Item> */
    private array $items = [];

    /** @var array<string, Ledger> */
    private array $shops = [];

    public function run(): void
    {
        if (Store::query()->withTrashed()->where('name', self::STORE_NAME)->exists()) {
            $this->say('The DEMO store data is already here ("'.self::STORE_NAME.'" exists). Nothing was added.');

            return;
        }

        $faked = Notification::getFacadeRoot();
        Notification::fake();
        $before = Auth::user();
        $clock = Carbon::getTestNow();
        $this->today = Carbon::today();

        try {
            $this->pickActors();
            $this->story();
            $this->ran = true;
        } finally {
            self::$askers = [];
            Carbon::setTestNow($clock);
            CarbonImmutable::setTestNow($clock?->toImmutable());
            Notification::swap($faked);
            $before !== null ? Auth::setUser($before) : Auth::forgetUser();
        }

        $this->say('DEMO store data added. Users used:');
        foreach ($this->actors as $part => $who) {
            $this->say("  {$part}: {$who}");
        }
    }

    // ------------------------------------------------------------ actors

    private function pickActors(): void
    {
        app(RoleAbilities::class)->forget();

        $this->approver = $this->firstWithRole(['principal', 'admin', 'super_admin'], fn (User $u) => Abilities::allows($u, 'inventory.approve') && Abilities::allows($u, 'inventory.entry'))
            ?? throw new RuntimeException('No active Principal, Administrator or Super admin who may pass store entries.');

        $teachers = $this->withRole(['teacher'])
            ->filter(fn (User $u) => Staff::query()->where('user_id', $u->id)->exists())
            ->take(2)->values();

        if ($teachers->count() < 2) {
            throw new RuntimeException('Two active Teacher logins with a staff record are needed to ask the store for items.');
        }

        [$this->teacherA, $this->teacherB] = [$teachers[0], $teachers[1]];

        // A school may have taken "Ask for items" away from its teachers on
        // Settings -> Permissions. The two still ask in the story: allowed
        // for this run only, in memory - no permission is saved.
        self::$askers = $teachers->reject(fn (User $u) => Abilities::allows($u, 'inventory.request'))->pluck('id')->all();
        if (self::$askers !== [] && ! self::$gateHooked) {
            self::$gateHooked = true;
            Gate::before(fn (?User $user, string $ability) => $ability === 'inventory.request' && $user !== null && in_array($user->id, self::$askers, true) ? true : null);
        }

        // Last, so a run refused above leaves no login behind.
        $this->keeper = $this->firstWithRole(['store_keeper'], fn (User $u) => Abilities::allows($u, 'inventory.entry') && ! Abilities::allows($u, 'inventory.approve'))
            ?? $this->makeKeeper();

        $this->actorIds = [
            'keeper' => $this->keeper->id,
            'approver' => $this->approver->id,
            'teacher1' => $this->teacherA->id,
            'teacher2' => $this->teacherB->id,
        ];

        $this->actors = [
            'Store keeper (entries)' => $this->describe($this->keeper),
            'Passes orders, write-offs, counts' => $this->describe($this->approver),
            'Teacher who asks (1)' => $this->describe($this->teacherA).(in_array($this->teacherA->id, self::$askers, true) ? ' - may not ask on this school; allowed for this run only' : ''),
            'Teacher who asks (2)' => $this->describe($this->teacherB).(in_array($this->teacherB->id, self::$askers, true) ? ' - may not ask on this school; allowed for this run only' : ''),
        ];
    }

    /**
     * @param  list<string>  $roles  in order of preference
     * @param  callable(User): bool  $fits
     */
    private function firstWithRole(array $roles, callable $fits): ?User
    {
        foreach ($roles as $role) {
            $found = $this->withRole([$role])->first($fits);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Active users of these roles, oldest first.
     *
     * @param  list<string>  $roles
     * @return Collection<int, User>
     */
    private function withRole(array $roles): Collection
    {
        return User::query()
            ->whereHas('role', fn ($q) => $q->whereIn('code', $roles))
            ->whereNull('blocked_at')
            ->orderBy('id')
            ->get();
    }

    private function makeKeeper(): User
    {
        $user = User::query()->create([
            'name' => 'DEMO Store keeper',
            'email' => self::KEEPER_EMAIL,
            'role_id' => Role::query()->where('code', 'store_keeper')->value('id')
                ?? throw new RuntimeException('The Store keeper role is missing.'),
            'password' => Hash::make(Str::random(40)),
            'web_access' => true,
            'app_access' => false,
            'must_change_password' => true,
        ]);

        app(RoleAbilities::class)->forget();

        if (! Abilities::allows($user, 'inventory.entry') || Abilities::allows($user, 'inventory.approve')) {
            throw new RuntimeException('The Store keeper role must enter stock but not pass it (Settings -> Permissions).');
        }

        return $user;
    }

    private function describe(User $user): string
    {
        return sprintf('#%d %s <%s> (%s)', $user->id, $user->name, $user->email, $user->role?->code ?? '-');
    }

    // ------------------------------------------------------------ the story

    private function story(): void
    {
        $masters = app(InventoryMasterService::class);
        $stock = app(StockService::class);
        $orders = app(PurchaseOrderService::class);
        $asks = app(StockRequestService::class);
        $counts = app(StockCountService::class);

        // ---- Day 1 (20 days ago): settings, store, categories, items, shops.
        $this->at(20, '09:30', $this->approver);
        $settings = $masters->ensureStarter();
        $switch = [];
        if (! $settings->staff_requests) {
            $switch['staff_requests'] = true;
        }
        if (! $settings->multiple_stores) {
            $switch['multiple_stores'] = true;
        }
        if ($switch !== []) {
            // saveSettings validates every field: send the row back with the switches flipped.
            $masters->saveSettings([...$settings->only([
                'writeoff_approval_limit', 'order_approval_limit', 'sells_to_students', 'allow_sale_to_fee_dues', 'sells_uniforms',
                'multiple_stores', 'staff_requests', 'handover_needs_full_payment', 'default_store_id', ...InventorySetting::PREFIX_COLUMNS,
            ]), ...$switch]);
        }

        $this->store = $masters->saveStore(null, ['name' => self::STORE_NAME, 'notes' => 'Dummy data to show how the store works. Safe to remove.', 'is_active' => true, 'sort_order' => 900]);

        $category = [];
        foreach (['Stationery' => 910, 'Uniform' => 920, 'Lab' => 930] as $name => $order) {
            $category[$name] = $masters->saveCategory(null, ['name' => 'DEMO '.$name, 'is_active' => true, 'sort_order' => $order])->id;
        }

        $pcs = $this->unit('pcs');
        $ream = $this->unit('ream');
        $item = fn (string $name, string $cat, array $more) => $this->items[$name] = $masters->saveItem(null, [
            'name' => 'DEMO '.$name, 'category_id' => $category[$cat], 'unit_id' => $pcs, 'is_active' => true, ...$more,
        ]);

        $item('Notebook 200 pages', 'Stationery', ['purchase_rate' => '44', 'reorder_level' => '50']);
        $item('Chalk box', 'Stationery', ['purchase_rate' => '30', 'reorder_level' => '20']);
        $item('Whiteboard marker', 'Stationery', ['purchase_rate' => '23', 'reorder_level' => '30']);
        $item('A4 paper ream', 'Stationery', ['unit_id' => $ream, 'purchase_rate' => '260', 'reorder_level' => '10']);
        $item('Glue stick', 'Stationery', ['purchase_rate' => '15', 'reorder_level' => '20']);
        $item('School tie', 'Uniform', ['purchase_rate' => '60', 'sale_rate' => '90', 'reorder_level' => '10', 'sizes' => ['S', 'M', 'L']]);
        $item('School belt', 'Uniform', ['purchase_rate' => '80', 'sale_rate' => '120', 'reorder_level' => '10']);
        $item('Beaker 250 ml', 'Lab', ['purchase_rate' => '110', 'reorder_level' => '10']);
        $item('Microscope', 'Lab', ['purchase_rate' => '6200', 'reorder_level' => '2', 'is_returnable' => true, 'notes' => 'Given to a teacher and brought back.']);

        $accounts = app(AccountsContext::class);
        $vendors = app(VendorService::class);
        $accounts->forCompany($accounts->defaultCompanyId(), function () use ($vendors) {
            $this->shops['sharma'] = $vendors->createVendor(['name' => 'DEMO Sharma Stationers', 'phone' => '9000000001', 'address' => 'Main Bazaar']);
            $this->shops['uniforms'] = $vendors->createVendor(['name' => 'DEMO City Uniforms', 'phone' => '9000000002', 'address' => 'Station Road']);
        });

        // Opening stock: what the store already held on day one (no voucher - Accounts takes it as an opening balance).
        $this->at(20, '10:15', $this->keeper);
        $stock->openingStock([
            'entry_date' => $this->day(20), 'store_id' => $this->store->id, 'notes' => 'DEMO opening stock',
            'lines' => [
                $this->line('Notebook 200 pages', '120', '42'),
                $this->line('Chalk box', '40', '28'),
                $this->line('Whiteboard marker', '60', '22'),
                $this->line('Beaker 250 ml', '30', '110'),
                $this->line('Microscope', '4', '6200'),
            ],
        ], $this->keeper);

        // ---- Order 1, below the limit: placed (passed at once), sent, all goods came.
        $this->at(18, '11:00', $this->keeper);
        $order1 = $orders->save(null, [
            'order_date' => $this->day(18), 'expected_on' => $this->day(15), 'store_id' => $this->store->id,
            'vendor_ledger_id' => $this->shops['sharma']->id, 'notes' => 'DEMO paper and glue for the term',
            'lines' => [$this->line('A4 paper ream', '20', '260'), $this->line('Glue stick', '50', '15')],
        ], $this->keeper);
        $order1 = $orders->submit($order1, $this->keeper);

        $this->at(17, '10:00', $this->keeper);
        $order1 = $orders->markSent($order1, $this->keeper);

        $this->at(15, '12:30', $this->keeper);
        $orders->receive($order1, [
            'entry_date' => $this->day(15), 'store_id' => $this->store->id, 'bill_no' => 'DEMO-SS-1123', 'bill_date' => $this->day(15),
            'notes' => 'DEMO goods came against the order',
            'lines' => [$this->line('A4 paper ream', '20', '260'), $this->line('Glue stick', '50', '15')],
        ], $this->keeper);

        // ---- Order 2, above the limit: waits, is passed, sent, part of the goods came.
        $this->at(16, '11:30', $this->keeper);
        $order2 = $orders->save(null, [
            'order_date' => $this->day(16), 'expected_on' => $this->day(9), 'store_id' => $this->store->id,
            'vendor_ledger_id' => $this->shops['uniforms']->id, 'notes' => 'DEMO ties and belts for new admissions',
            'lines' => [
                $this->line('School tie', '40', '60', 'S'),
                $this->line('School tie', '60', '60', 'M'),
                $this->line('School tie', '40', '60', 'L'),
                $this->line('School belt', '50', '80'),
            ],
        ], $this->keeper);
        $order2 = $orders->submit($order2, $this->keeper);

        $this->at(14, '09:45', $this->approver);
        $order2 = $orders->pass($order2, $this->approver);

        $this->at(13, '10:30', $this->keeper);
        $order2 = $orders->markSent($order2, $this->keeper);

        $this->at(10, '13:00', $this->keeper);
        $orders->receive($order2, [
            'entry_date' => $this->day(10), 'store_id' => $this->store->id, 'bill_no' => 'DEMO-CU-778', 'bill_date' => $this->day(10),
            'notes' => 'DEMO first lot - belts and the rest of size L still to come',
            'lines' => [
                $this->line('School tie', '40', '60', 'S'),
                $this->line('School tie', '60', '60', 'M'),
                $this->line('School tie', '20', '60', 'L'),
            ],
        ], $this->keeper);

        // ---- Bought for cash at the counter, no shop: 2 boxes of 10 markers and 10 chalk boxes.
        $this->at(12, '16:00', $this->keeper);
        $stock->receive([
            'entry_date' => $this->day(12), 'store_id' => $this->store->id, 'bill_no' => 'DEMO-CASH-01', 'bill_date' => $this->day(12),
            'notes' => 'DEMO bought for cash from the market',
            'lines' => [
                [...$this->line('Whiteboard marker', '2', '230'), 'unit_id' => $this->unit('box')],
                $this->line('Chalk box', '10', '30'),
            ],
        ], $this->keeper);

        // ---- Given to staff to bring back: a microscope each to two teachers; one comes back.
        $this->at(9, '09:15', $this->keeper);
        $stock->issue([
            'entry_date' => $this->day(9), 'store_id' => $this->store->id, 'staff_id' => $this->staffId($this->teacherA),
            'notes' => 'DEMO for the class 9 biology practical',
            'lines' => [[...$this->line('Microscope', '1'), 'due_back_date' => $this->day(4)]],
        ], $this->keeper);
        $stock->issue([
            'entry_date' => $this->day(9), 'store_id' => $this->store->id, 'staff_id' => $this->staffId($this->teacherB),
            'notes' => 'DEMO for the science exhibition',
            'lines' => [[...$this->line('Microscope', '1'), 'due_back_date' => $this->ahead(14)]],
        ], $this->keeper);

        // ---- Ask for items, request 1 (teacher 1): given in full.
        $this->at(9, '11:00', $this->teacherA);
        $ask1 = $asks->ask([
            'needed_by' => $this->day(8), 'note' => 'DEMO for the class 8 monthly test',
            'lines' => [$this->askLine('Notebook 200 pages', '30'), $this->askLine('Whiteboard marker', '10')],
        ], $this->teacherA);

        $this->at(8, '10:00', $this->keeper);
        $this->give($asks, $ask1, ['Notebook 200 pages' => '30', 'Whiteboard marker' => '10'], 8);

        // ---- Stock out to a department: all the glue sticks for art week, so glue runs out; chalk for the term.
        $this->at(6, '09:30', $this->keeper);
        $stock->issue([
            'entry_date' => $this->day(6), 'store_id' => $this->store->id, 'department_code' => $this->departmentOf($this->teacherA),
            'notes' => 'DEMO art week and chalk for the term',
            'lines' => [$this->line('Glue stick', '50'), $this->line('Chalk box', '20')],
        ], $this->keeper);

        // ---- Request 2 (teacher 2): given in part - 15 of the 20 chalk boxes.
        $this->at(7, '12:00', $this->teacherB);
        $ask2 = $asks->ask([
            'needed_by' => $this->day(5), 'note' => 'DEMO for the class 6 and 7 rooms and the lab',
            'lines' => [$this->askLine('Chalk box', '20'), $this->askLine('Beaker 250 ml', '5')],
        ], $this->teacherB);

        $this->at(5, '10:30', $this->keeper);
        $this->give($asks, $ask2, ['Chalk box' => '15', 'Beaker 250 ml' => '5'], 5);

        // ---- Request 3 (teacher 1): refused with a reason.
        $this->at(5, '14:00', $this->teacherA);
        $ask3 = $asks->ask([
            'note' => 'DEMO two more microscopes for my room',
            'lines' => [$this->askLine('Microscope', '2')],
        ], $this->teacherA);

        $this->at(4, '09:00', $this->keeper);
        $asks->refuse($ask3, 'DEMO Microscopes stay in the lab. Book the lab period instead.', $this->keeper);

        // ---- Damaged or lost: 2 beakers (below the limit, posted at once) and 6 beakers (above it, waiting).
        $this->at(4, '15:30', $this->keeper);
        $stock->writeOff([
            'entry_date' => $this->day(4), 'store_id' => $this->store->id, 'notes' => 'DEMO dropped during the practical',
            'lines' => [[...$this->line('Beaker 250 ml', '2'), 'reason_code' => 'BROKEN']],
        ], $this->keeper);

        // ---- The microscope given to teacher 1 comes back.
        $this->at(3, '11:00', $this->keeper);
        $loan = StockLoan::query()->where('store_id', $this->store->id)->where('staff_id', $this->staffId($this->teacherA))->where('status', StockLoan::OPEN)->firstOrFail();
        $stock->receiveReturn([
            'entry_date' => $this->day(3), 'store_id' => $this->store->id, 'return_from' => 'staff',
            'notes' => 'DEMO microscope back after the practical',
            'lines' => [['stock_loan_id' => $loan->id, 'item_variant_id' => $loan->item_variant_id, 'qty' => '1']],
        ], $this->keeper);

        // ---- Stock count 1: two notebooks fewer than the books say; sent and passed.
        $this->at(3, '16:00', $this->keeper);
        $count1 = $counts->startCount($this->store->id, $this->keeper, $this->day(3));
        $counts->saveCountLines($count1, [
            ['item_variant_id' => $this->variant('Notebook 200 pages'), 'counted_qty' => '88', 'reason' => 'DEMO 2 found torn and thrown away'],
            ['item_variant_id' => $this->variant('Whiteboard marker'), 'counted_qty' => '70'],
            ['item_variant_id' => $this->variant('A4 paper ream'), 'counted_qty' => '20'],
        ], $this->keeper);
        $count1 = $counts->submit($count1, $this->keeper);

        $this->at(2, '10:00', $this->approver);
        $counts->approve($count1, $this->approver);

        // ---- Order 3, above the limit: left waiting to be passed.
        $this->at(2, '12:00', $this->keeper);
        $order3 = $orders->save(null, [
            'order_date' => $this->day(2), 'expected_on' => $this->ahead(7), 'store_id' => $this->store->id,
            'vendor_ledger_id' => $this->shops['sharma']->id, 'notes' => 'DEMO notebooks for the next term',
            'lines' => [$this->line('Notebook 200 pages', '300', '44')],
        ], $this->keeper);
        $orders->submit($order3, $this->keeper);

        // ---- Damaged or lost above the limit: waits on the Approvals page.
        $this->at(1, '15:00', $this->keeper);
        $stock->writeOff([
            'entry_date' => $this->day(1), 'store_id' => $this->store->id, 'notes' => 'DEMO lab cupboard leaked over the weekend',
            'lines' => [[...$this->line('Beaker 250 ml', '6'), 'reason_code' => 'DAMAGED']],
        ], $this->keeper);

        // ---- Request 4 (teacher 2): still waiting - and glue is out of stock.
        $this->at(1, '17:00', $this->teacherB);
        $asks->ask([
            'needed_by' => $this->ahead(3), 'note' => 'DEMO for the class 3 craft period',
            'lines' => [$this->askLine('Glue stick', '20')],
        ], $this->teacherB);

        // ---- Stock count 2 (today): one A4 ream short; sent, waiting to be passed.
        $this->at(0, '09:30', $this->keeper);
        $count2 = $counts->startCount($this->store->id, $this->keeper, $this->day(0));
        $counts->saveCountLines($count2, [
            ['item_variant_id' => $this->variant('A4 paper ream'), 'counted_qty' => '19', 'reason' => 'DEMO one ream used at the office, not entered'],
            ['item_variant_id' => $this->variant('Chalk box'), 'counted_qty' => '15'],
        ], $this->keeper);
        $counts->submit($count2, $this->keeper);
    }

    // ------------------------------------------------------------ helpers

    /** Set the clock to $daysAgo before the day it started, at $time, signed in as $user. */
    private function at(int $daysAgo, string $time, User $user): void
    {
        $now = $this->today->copy()->subDays($daysAgo)->setTimeFromTimeString($time);
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now->toImmutable());
        Auth::setUser($user);
    }

    /** The date $daysAgo days before the day it started, Y-m-d. */
    private function day(int $daysAgo): string
    {
        return $this->today->copy()->subDays($daysAgo)->toDateString();
    }

    /** A date $days after the day it started, Y-m-d. */
    private function ahead(int $days): string
    {
        return $this->today->copy()->addDays($days)->toDateString();
    }

    /** @return array<string, mixed> */
    private function line(string $item, string $qty, ?string $rate = null, ?string $size = null): array
    {
        return array_filter([
            'item_variant_id' => $this->variant($item, $size),
            'qty' => $qty,
            'rate' => $rate,
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> */
    private function askLine(string $item, string $qty): array
    {
        return ['item_id' => $this->items[$item]->id, 'item_variant_id' => $this->variant($item), 'qty' => $qty];
    }

    private function variant(string $item, ?string $size = null): int
    {
        return (int) ItemVariant::query()->where('item_id', $this->items[$item]->id)->where('size', $size ?? '')->value('id');
    }

    private function unit(string $code): int
    {
        return (int) (Unit::query()->where('code', $code)->value('id')
            ?? throw new RuntimeException("Unit {$code} is missing - open Store setup once first."));
    }

    private function staffId(User $user): int
    {
        return (int) Staff::query()->where('user_id', $user->id)->value('id');
    }

    private function departmentOf(User $user): string
    {
        $id = Staff::query()->where('user_id', $user->id)->value('department_id');
        $code = $id !== null ? app(LookupCatalogue::class)->code((int) $id) : null;

        return $code ?? throw new RuntimeException("{$user->name} has no department on their staff record.");
    }

    /**
     * Give a request: each line of it, by item name, the quantity given.
     *
     * @param  array<string, string>  $given
     */
    private function give(StockRequestService $asks, StockRequest $request, array $given, int $daysAgo): void
    {
        $lines = [];
        foreach ($request->lines()->with('item')->orderBy('sort_order')->get() as $line) {
            $name = Str::after((string) $line->item->name, 'DEMO ');
            if (! isset($given[$name])) {
                continue;
            }
            $lines[] = [
                'stock_request_line_id' => $line->id,
                'item_variant_id' => $line->item_variant_id ?? $this->variant($name),
                'qty' => $given[$name],
            ];
        }

        $asks->give($request, ['entry_date' => $this->day($daysAgo), 'store_id' => $this->store->id, 'lines' => $lines], $this->keeper);
    }

    private function say(string $line): void
    {
        $this->command?->getOutput()->writeln($line);
    }
}
