<?php

use App\Livewire\Accounts\Gateway;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\User;
use App\Services\Accounts\GatewayService;
use App\Services\Accounts\VoucherEntryService;
use App\Support\Access\Abilities;
use App\Support\Access\AccountsAbilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Navigation\Menu;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Tally plan Phase T2 (M10-63, M10-65): the sidebar's Accounts group in
| Tally's layout, the old entry desk's address sending people on to the
| voucher screen, the clerk out of Accounts (section 8 q5), and the Gateway
| of Accounts.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
});

// ------------------------------------------------------------------ the menu

it('shows the accountant the Accounts group in Tally’s layout', function () {
    $this->actingAs($this->userWithRole('accountant'));

    $this->get(route('accounts.gateway'))->assertOk()
        ->assertSeeInOrder(['Gateway of Accounts', 'Vouchers', 'Payment', 'Receipt', 'Contra', 'Journal', 'Sales', 'Purchase',
            'Debit Note', 'Credit Note', 'Purchase bill', 'Donations', 'Recurring expenses',
            'Masters', 'Groups &amp; Ledgers', 'Sundry Creditors', 'Bank accounts', 'Opening balances', 'Opening bills', 'Fixed assets', 'Budgets',
            'Display', 'Balance Sheet', 'Income &amp; Expenditure', 'Trial Balance', 'Group Summary', 'Day Book', 'Cash Book', 'Bank Book',
            'Ledger Vouchers', 'Columnar', 'Receipts &amp; Payments', 'Outstanding payables', 'Outstanding receivables', 'Cash Flow',
            'Funds Flow', 'Ratio Analysis', 'Budget vs Actual', 'Charts', 'Accounts dashboard',
            'Banking', 'Bank reconciliation', 'Cheque register', 'Cash closing', 'Petty cash',
            'Setup', 'Accounts settings', 'Year-end'], false)
        ->assertSee(route('accounts.voucher', ['type' => 'RV']), false)
        ->assertSee(route('accounts.voucher', ['type' => 'DN']), false)
        ->assertSee(route('accounts.reports', ['report' => 'ratios']), false)
        ->assertSee(route('accounts.bank', ['tab' => 'reconcile']), false)
        // The layman's dropdowns of 2026-10-11 are gone.
        ->assertDontSee('Add income')
        ->assertDontSee('Add expense')
        ->assertDontSee('Accounts setup')
        ->assertDontSee(route('accounts.entry'), false);
});

it('lights the type being entered, and Payment on the bare voucher screen', function () {
    $this->actingAs($this->userWithRole('accountant'));

    $current = fn (string $html) => preg_match('/<a href="([^"]+)"[^>]*\baria-current="page"/s', $html, $m) ? html_entity_decode($m[1]) : null;

    expect($current($this->get(route('accounts.voucher'))->getContent()))->toBe(route('accounts.voucher'))
        ->and($current($this->get(route('accounts.voucher', ['type' => 'JV']))->getContent()))->toBe(route('accounts.voucher', ['type' => 'JV']))
        ->and($current($this->get(route('accounts.reports', ['report' => 'trial']))->getContent()))->toBe(route('accounts.reports', ['report' => 'trial']))
        ->and($current($this->get(route('accounts.budgets', ['tab' => 'set']))->getContent()))->toBe(route('accounts.budgets', ['tab' => 'set']));
});

it('shows each page only to who may open it: the auditor reads, never enters', function () {
    $this->actingAs($this->userWithRole('auditor'));

    $this->get(route('accounts.gateway'))->assertOk()
        ->assertSee('Display')
        ->assertSee(route('accounts.reports', ['report' => 'balance']), false)
        ->assertDontSee(route('accounts.voucher', ['type' => 'RV']), false)
        ->assertDontSee(route('accounts.bank', ['tab' => 'reconcile']), false)
        ->assertDontSee(route('accounts.settings'), false);
});

it('keeps the clerk out of Accounts: no group, no page, no entry', function () {
    $clerk = $this->userWithRole('clerk');

    expect(Abilities::for($clerk))->not->toContain('accounts.entry')
        ->and(collect(Abilities::for($clerk))->filter(fn ($a) => str_starts_with($a, 'accounts.'))->all())->toBe([]);

    $this->actingAs($clerk);

    $html = $this->get(route('dashboard'))->assertOk()->getContent();
    expect($html)->not->toContain('Gateway of Accounts')
        ->and($html)->not->toContain(route('accounts.voucher'));

    foreach (['accounts.gateway', 'accounts.voucher', 'accounts.entry', 'accounts.daybook', 'accounts.donations', 'accounts.recurring', 'accounts.dashboard'] as $route) {
        $this->get(route($route))->assertForbidden();
    }

    Livewire::test(Gateway::class)->assertForbidden();
});

it('takes accounts.entry away from an edited clerk role, and from no other role', function () {
    $clerk = Role::query()->where('code', 'clerk')->firstOrFail();
    $accountant = Role::query()->where('code', 'accountant')->firstOrFail();
    $custom = Role::query()->forceCreate(['code' => 'cashier', 'name' => 'Cashier', 'scope' => 'staff', 'is_system' => false, 'abilities_configured_at' => now()]);
    $clerk->forceFill(['is_system' => true, 'abilities_configured_at' => now()])->save();
    $accountant->forceFill(['abilities_configured_at' => now()])->save();

    foreach ([$clerk, $accountant, $custom] as $role) {
        DB::table('role_abilities')->insertOrIgnore(['role_id' => $role->id, 'ability' => 'accounts.entry', 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table('role_abilities')->insertOrIgnore(['role_id' => $clerk->id, 'ability' => 'students.tc', 'created_at' => now(), 'updated_at' => now()]);

    $migration = require database_path('migrations/2026_10_14_400000_revoke_accounts_entry_from_clerk.php');
    $migration->up();
    $migration->up(); // again: nothing more goes

    $has = fn (Role $role, string $ability) => DB::table('role_abilities')->where('role_id', $role->id)->where('ability', $ability)->exists();

    expect($has($clerk, 'accounts.entry'))->toBeFalse()
        ->and($has($clerk, 'students.tc'))->toBeTrue()
        ->and($has($accountant, 'accounts.entry'))->toBeTrue()
        ->and($has($custom, 'accounts.entry'))->toBeTrue();

    $migration->down();
    expect($has($clerk, 'accounts.entry'))->toBeTrue();
});

// ----------------------------------------------------- the old entry desk

it('sends the old entry desk on to the voucher screen with the matching type', function () {
    $this->actingAs($this->userWithRole('accountant'));

    $this->get('/accounts/entry?kind=expense')->assertRedirect(route('accounts.voucher', ['type' => 'PV']));
    $this->get('/accounts/entry?kind=income')->assertRedirect(route('accounts.voucher', ['type' => 'RV']));
    $this->get('/accounts/entry?kind=transfer')->assertRedirect(route('accounts.voucher', ['type' => 'CV']));
    $this->get('/accounts/entry?kind=journal')->assertRedirect(route('accounts.voucher', ['type' => 'JV']));
    $this->get('/accounts/entry')->assertRedirect(route('accounts.voucher'));
    $this->get('/accounts/entry?kind=nonsense')->assertRedirect(route('accounts.voucher'));

    $this->followingRedirects()->get('/accounts/entry?kind=expense')->assertOk()->assertSee('Payment');
});

// --------------------------------------------------------------- the Gateway

it('shows the year, the period and Cash-in-Hand and the banks in Dr / Cr', function () {
    $this->posting->income($this->ledger('donation')->id, '12500', $this->ledger('cash')->id, '2026-10-01');
    $this->posting->expense($this->ledger('electricity')->id, '1200.50', $this->ledger('cash')->id, '2026-10-02');
    $this->posting->expense($this->ledger('repairs')->id, '20000', $this->ledger('cash')->id, '2026-10-02', null, ['status' => 'pending']);

    $o = app(GatewayService::class)->overview(CarbonImmutable::parse('2026-10-02'));

    expect($o['year']['name'])->toBe('2026-27')
        ->and($o['year']['closed'])->toBeFalse()
        ->and($o['period'])->toBe(['from' => '2026-04-01', 'to' => '2026-10-02'])
        ->and($o['cash_total'])->toBe('11,299.50 Dr')
        ->and(collect($o['cash'])->firstWhere('id', $this->ledger('cash')->id)['balance'])->toBe('11,299.50 Dr')
        ->and($o['vouchers_today'])->toBe(1)
        ->and($o['pending'])->toBe(1);

    $this->actingAs($this->userWithRole('accountant'));

    $this->get(route('accounts.gateway'))->assertOk()
        ->assertSee('01/04/2026 to 02/10/2026')
        ->assertSee('2026-27')
        ->assertSee('Cash-in-Hand')
        ->assertSee('Bank Accounts')
        ->assertSee('11,299.50 Dr')
        ->assertSee('Vouchers today')
        ->assertSee('Waiting for approval')
        ->assertSee(e(route('accounts.daybook', ['from' => '2026-04-01', 'to' => '2026-10-02', 'status' => 'pending'])), false);
});

it('reads an overdrawn bank as Cr', function () {
    $bank = $this->ledger('bank');
    $this->posting->expense($this->ledger('electricity')->id, '300', $bank->id, '2026-10-02');

    $o = app(GatewayService::class)->overview(CarbonImmutable::parse('2026-10-02'));

    expect(collect($o['bank'])->firstWhere('id', $bank->id)['balance'])->toBe('300.00 Cr')
        ->and($o['bank_total'])->toBe('300.00 Cr');
});

it('offers each key only for a page the person may open', function () {
    $this->actingAs($this->userWithRole('accountant'));

    $keys = fn () => collect(Livewire::test(Gateway::class)->instance()->menu())->flatten(1)->pluck('key')->all();

    expect($keys())->toBe(['H', 'V', 'D', 'B', 'I', 'T', 'L', 'G', 'O', 'R']);

    Livewire::test(Gateway::class)->assertOk()
        ->assertSee('data-key="V"', false)
        ->assertSee('aria-keyshortcuts="B"', false)
        ->assertSee(route('accounts.reports', ['report' => 'balance']), false)
        ->assertSee(route('accounts.reports', ['report' => 'payables']), false);

    // The auditor: no Vouchers (V) and no Bank Reconciliation (R).
    $this->actingAs($this->userWithRole('auditor'));
    expect($keys())->toBe(['H', 'D', 'B', 'I', 'T', 'L', 'G', 'O']);
});

it('opens with nothing posted yet', function () {
    $this->actingAs($this->userWithRole('accountant'));

    $this->get(route('accounts.gateway'))->assertOk()
        ->assertSee('0.00 Dr')
        ->assertSee('Vouchers today');
});

// ------------------------------------------------------------- Permissions

it('lists every accounts page on Permissions once, under Accounts', function () {
    $accounts = collect(Abilities::catalogue()[__('Accounts')]);

    // Each voucher type, master, report, banking tab and setup page is its
    // own tick (owner, 2026-12-12), with Approve under Day Book, Lock under
    // Year-end and "every company" under Companies. The old broad ticks are
    // held, never ticked (AccountsAbilities::DERIVED).
    expect($accounts->pluck('ability')->duplicates()->all())->toBe([])
        ->and($accounts->pluck('ability')->sort()->values()->all())->toBe(collect([
            ...AccountsAbilities::pages(), 'accounts.approve', 'accounts.lock', 'accounts.companies.all',
        ])->sort()->values()->all())
        ->and($accounts->pluck('ability')->intersect(AccountsAbilities::DERIVED)->all())->toBe([])
        ->and(array_column($accounts->firstWhere('ability', 'accounts.voucher.journal')['actions'], 'ability'))
        ->toBe(['accounts.voucher.journal:add', 'accounts.voucher.journal:edit', 'accounts.voucher.journal:delete'])
        ->and($accounts->firstWhere('ability', 'accounts.report.trial')['actions'])->toBe([])
        ->and($accounts->firstWhere('ability', 'accounts.approve')['inside'])->toBe('Day Book');

    // Every page the Accounts menu reaches is a hidden one-tick entry too,
    // and each dropdown entry asks for its own tick.
    $items = collect(Menu::sections()[__('Accounts')]);
    $hidden = $items->where('sidebar', false)->pluck('ability')->all();
    $kids = $items->pluck('children')->filter()->flatten(1);

    expect(array_values(array_diff($kids->pluck('ability')->unique()->all(), $hidden)))->toBe([])
        ->and($kids->pluck('ability')->intersect(AccountsAbilities::DERIVED)->all())->toBe([]);
});

it('opens each accounts page with its own tick only', function () {
    $role = Role::query()->forceCreate(['code' => 'cashier_only', 'name' => 'Cashier only', 'scope' => 'staff', 'is_system' => false, 'abilities_configured_at' => now()]);
    foreach (['accounts.voucher.receipt', 'accounts.voucher.receipt:add', 'accounts.report.cash'] as $ability) {
        DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now()]);
    }
    $user = User::factory()->create(['role_id' => $role->id]);
    app(RoleAbilities::class)->forget();

    $this->actingAs($user);
    $this->get(route('accounts.voucher', ['type' => 'RV']))->assertOk();
    $this->get(route('accounts.reports', ['report' => 'cash']))->assertOk();
    $this->get(route('accounts.reports', ['report' => 'trial']))->assertOk(); // falls back to Cash Book
    $this->get(route('accounts.daybook'))->assertForbidden();
    $this->get(route('accounts.ledgers'))->assertForbidden();
    $this->get(route('accounts.bank'))->assertForbidden();

    expect(Abilities::for($user))->toContain('accounts.view', 'accounts.entry', 'accounts.reports')
        ->and(Abilities::for($user))->not->toContain('accounts.journal', 'accounts.bank')
        ->and(Gate::forUser($user)->allows(VoucherEntryService::abilityFor('RV', 'add')))->toBeTrue()
        ->and(Gate::forUser($user)->allows(VoucherEntryService::abilityFor('RV', 'edit')))->toBeFalse()
        ->and(Gate::forUser($user)->allows(VoucherEntryService::abilityFor('PV')))->toBeFalse();
});

it('reads an old broad accounts tick still stored as the ticks it became', function () {
    $role = Role::query()->forceCreate(['code' => 'old_reader', 'name' => 'Old reader', 'scope' => 'staff', 'is_system' => false, 'abilities_configured_at' => now()]);
    DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => 'accounts.reports', 'created_at' => now(), 'updated_at' => now()]);
    app(RoleAbilities::class)->forget();

    expect(app(RoleAbilities::class)->forRole($role))->toContain('accounts.report.balance', 'accounts.report.budget-actual')
        ->and(app(RoleAbilities::class)->forRole($role))->not->toContain('accounts.daybook');
});

it('reads the overview as on the last day of an old session picked in the top bar', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    Livewire::test(Gateway::class)->assertViewHas('overview', fn (array $o) => $o['today'] === '2026-10-02');

    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(Gateway::class)->assertViewHas('overview', fn (array $o) => $o['today'] === '2026-03-31' && $o['period']['from'] === '2025-04-01');
});
