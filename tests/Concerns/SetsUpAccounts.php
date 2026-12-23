<?php

namespace Tests\Concerns;

use App\Models\AcademicSession;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Ledger;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Accounts\AccountCompanyService;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\LedgerBalanceService;
use App\Services\Accounts\PostingService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;

/**
 * A school with its chart of accounts, ready to post to - for any accounts
 * test. In a Pest file:
 *
 *     uses(Tests\Concerns\SetsUpAccounts::class);
 *     beforeEach(fn () => $this->setUpAccounts());
 *
 * Then $this->school, $this->admin (super admin, signed in), $this->chart,
 * $this->posting, $this->balances, and $this->ledger('cash') for any
 * system key.
 *
 * Companies (accounts multi-company contract §6): $this->company is the
 * school's default company, current unless a test says otherwise;
 * makeCompany() adds another (with its own chart), and inCompany() runs a
 * closure with that company current.
 */
trait SetsUpAccounts
{
    protected School $school;

    protected AccountCompany $company;

    protected User $admin;

    protected ChartOfAccountsService $chart;

    protected PostingService $posting;

    protected LedgerBalanceService $balances;

    protected function setUpAccounts(): void
    {
        $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

        AcademicSession::create([
            'school_id' => $this->school->id, 'name' => '2026-27',
            'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
        ]);

        app(SchoolContext::class)->forget();
        app(AccountsContext::class)->forget();
        app(LookupCatalogue::class)->forget();
        app(RoleAbilities::class)->forget();

        $this->company = app(AccountsContext::class)->company();

        $this->chart = app(ChartOfAccountsService::class);
        $this->chart->forget();
        $this->chart->install();

        $this->posting = app(PostingService::class);
        $this->balances = app(LedgerBalanceService::class);

        $this->admin = $this->userWithRole('super_admin');
        $this->actingAs($this->admin);
    }

    /**
     * Another accounts company of this school, with its own chart ('school'
     * unless $attrs['chart'] says 'tally').
     *
     * @param  array<string, mixed>  $attrs
     */
    protected function makeCompany(array $attrs = []): AccountCompany
    {
        static $n = 0;
        $n++;

        return app(AccountCompanyService::class)->create($attrs + ['name' => 'Company '.($n + 1), 'short_name' => 'C'.($n + 1)]);
    }

    /**
     * Run $fn with $company as the current accounts company.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    protected function inCompany(AccountCompany $company, callable $fn): mixed
    {
        return app(AccountsContext::class)->forCompany($company->id, $fn);
    }

    /** The chart's ledger with this system key: 'cash', 'bank', 'electricity'. */
    protected function ledger(string $systemKey): Ledger
    {
        return $this->chart->ledger($systemKey);
    }

    /** A user holding a role by code: 'accountant', 'clerk', 'auditor'. */
    protected function userWithRole(string $code): User
    {
        return User::factory()->create(['role_id' => Role::query()->where('code', $code)->value('id')]);
    }

    /**
     * A cashier: a role of the school's own with accounts.entry and nothing
     * else of Accounts - the clerk no longer has it (Tally plan section 8
     * q5), but a school may still make such a role on Settings -> Permissions.
     */
    protected function cashier(): User
    {
        $role = Role::query()->where('code', 'cashier')->first() ?? Role::query()->forceCreate([
            'code' => 'cashier', 'name' => 'Cashier', 'scope' => 'staff', 'is_system' => false, 'abilities_configured_at' => now(),
        ]);
        DB::table('role_abilities')->insertOrIgnore(['role_id' => $role->id, 'ability' => 'accounts.entry', 'created_at' => now(), 'updated_at' => now()]);
        app(RoleAbilities::class)->forget();

        return User::factory()->create(['role_id' => $role->id]);
    }
}
