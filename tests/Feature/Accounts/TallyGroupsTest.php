<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Ledgers;
use App\Models\AcademicSession;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\School;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\LedgerBalanceService;
use App\Services\Accounts\LedgerGroupHintService;
use App\Services\Accounts\LedgerMasterService;
use App\Services\Accounts\OpeningBalanceService;
use App\Services\Accounts\PostingService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Tally's groups (docs/design/accounts-tally-plan.md Phase T1, M10-59 to
| M10-62): a fresh chart is Tally's 28 groups; a school already on the old
| chart is converted - by the migration or by the live update SQL - without
| a single balance, Trial Balance or Balance Sheet figure moving; a second
| run changes nothing; names never carry a link.
*/

uses(SetsUpAccounts::class);

/** The chart as it was before Tally's groups (1.6.0 - 1.10.0), frozen here. */
function preTallyChart(): array
{
    return [
        ['income', 'Income', 'income', null, []],
        ['fee_income', 'Fee income', 'income', 'income', ['rte_fee_income' => 'RTE fee income']],
        ['other_income', 'Other income', 'income', 'income', [
            'late_fine' => 'Late fine', 'form_sale' => 'Form sale', 'uniform_book_sale' => 'Uniform and book sale',
            'bank_interest' => 'Bank interest', 'donation' => 'Donations', 'rent_income' => 'Rent received',
            'scrap_sale' => 'Scrap sale', 'discount_received' => 'Discount received', 'misc_income' => 'Miscellaneous income',
            'cash_excess' => 'Cash excess',
        ]],
        ['expenses', 'Expenses', 'expense', null, []],
        ['staff_expenses', 'Staff expenses', 'expense', 'expenses', [
            'salary_teaching' => 'Salary - teaching staff', 'salary_non_teaching' => 'Salary - non-teaching staff',
            'employer_pf' => 'Employer PF contribution', 'employer_esi' => 'Employer ESI contribution', 'bonus' => 'Bonus',
        ]],
        ['running_expenses', 'Running expenses', 'expense', 'expenses', [
            'electricity' => 'Electricity', 'water' => 'Water', 'phone_internet' => 'Phone and internet', 'rent_paid' => 'Rent paid',
            'repairs' => 'Repairs and maintenance', 'housekeeping' => 'Housekeeping', 'security' => 'Security', 'stationery' => 'Printing and stationery',
        ]],
        ['academic_expenses', 'Academic expenses', 'expense', 'expenses', [
            'exam_expenses' => 'Examination expenses', 'sports' => 'Sports', 'annual_function' => 'Annual function', 'lab_consumables' => 'Lab consumables',
        ]],
        ['transport_expenses', 'Transport expenses', 'expense', 'expenses', [
            'diesel' => 'Diesel and fuel', 'vehicle_repairs' => 'Vehicle repairs', 'vehicle_insurance' => 'Vehicle insurance',
        ]],
        ['admin_expenses', 'Administrative expenses', 'expense', 'expenses', [
            'audit_fee' => 'Audit fee', 'bank_charges' => 'Bank charges', 'software_amc' => 'Software and AMC', 'advertisement' => 'Advertisement',
            'depreciation' => 'Depreciation', 'concession_allowed' => 'Concession allowed', 'fee_waived' => 'Fee waived off',
            'rte_claim_short' => 'RTE claim short received', 'prior_period_expense' => 'Prior period expense', 'cash_shortage' => 'Cash shortage',
        ]],
        ['assets', 'Assets', 'asset', null, []],
        ['fixed_assets', 'Fixed assets', 'asset', 'assets', [
            'building' => 'Building', 'furniture' => 'Furniture and fixtures', 'computers' => 'Computers', 'lab_equipment' => 'Lab equipment', 'vehicles' => 'Vehicles',
        ]],
        ['current_assets', 'Current assets', 'asset', 'assets', ['staff_advance' => 'Staff advances', 'stock' => 'Stock', 'rte_receivable' => 'RTE receivable - Govt']],
        ['cash_in_hand', 'Cash in hand', 'asset', 'current_assets', ['cash' => 'Cash', 'petty_cash' => 'Petty cash']],
        ['bank_accounts', 'Bank accounts', 'asset', 'current_assets', ['bank' => 'Bank account']],
        ['liabilities', 'Liabilities', 'liability', null, []],
        ['current_liabilities', 'Current liabilities', 'liability', 'liabilities', [
            'salary_payable' => 'Salary payable', 'pf_payable' => 'PF payable', 'esi_payable' => 'ESI payable', 'tds_payable' => 'TDS payable',
            'pt_payable' => 'Professional tax payable', 'advance_fee' => 'Fees received in advance', 'caution_money' => 'Caution money deposits', 'suspense' => 'Suspense',
        ]],
        ['vendors', 'Vendors', 'liability', 'current_liabilities', []],
        ['loans', 'Loans', 'liability', 'liabilities', ['vehicle_loan' => 'Vehicle loan', 'building_loan' => 'Building loan']],
        ['funds', 'Capital and funds', 'fund', null, [
            'capital_fund' => 'Capital fund', 'building_fund' => 'Building fund', 'surplus' => 'Surplus', 'opening_difference' => 'Opening balance difference',
        ]],
        ['store_expenses', 'Store expenses', 'expense', 'expenses', [
            'stores_consumed' => 'Stores consumed', 'cost_of_store_sales' => 'Cost of store goods sold',
            'stock_written_off' => 'Stock damaged or lost', 'stock_count_difference' => 'Stock count difference',
        ]],
    ];
}

/** Lay the pre-Tally chart down for a school, as 1.6.0's install() did. */
function installPreTallyChart(int $schoolId): void
{
    // The school's default accounts company (multi-company, 2026-11-18): the
    // old chart's rows belong to it, as the company migration would leave them.
    app(AccountsContext::class)->forget();
    $company = app(AccountsContext::class)->defaultCompanyId();
    $ids = [];
    $order = 0;
    $now = now();

    foreach (preTallyChart() as [$key, $name, $nature, $parent, $ledgers]) {
        $ids[$key] = DB::table('account_groups')->insertGetId([
            'school_id' => $schoolId, 'company_id' => $company, 'parent_id' => $parent ? $ids[$parent] : null, 'name' => $name, 'nature' => $nature,
            'system_key' => $key, 'is_system' => true, 'sort_order' => $order += 10, 'alive' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach ($ledgers as $ledgerKey => $ledgerName) {
            DB::table('ledgers')->insert([
                'school_id' => $schoolId, 'company_id' => $company, 'account_group_id' => $ids[$key], 'name' => $ledgerName,
                'kind' => ['cash' => 'cash', 'petty_cash' => 'cash', 'bank' => 'bank'][$ledgerKey] ?? 'general',
                'system_key' => $ledgerKey, 'is_active' => true, 'alive' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
}

/** The live update SQL's conversion part, run on this database. */
function runTallyUpdateSql(): void
{
    $sql = file_get_contents(base_path('docs/design/accounts-tally-update.sql'));
    $part = Str::between($sql, '-- BEGIN TALLY CONVERSION', '-- END TALLY CONVERSION');
    expect($part)->not->toBe($sql);

    DB::unprepared($part);
}

function runTallyMigration(): void
{
    (require database_path('migrations/2026_10_14_110000_move_account_groups_to_tally_tree.php'))->up();
}

/** Every row of both chart tables, every column - to see that nothing moved. */
function chartRows(): array
{
    return [
        DB::table('account_groups')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        DB::table('ledgers')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
    ];
}

/** Every figure the plan promises stays put (§3.5, M10-62). */
function booksFigures(): array
{
    app(ChartOfAccountsService::class)->forget();
    $reports = app(AccountReportService::class);
    $tb = $reports->trialBalance('2026-09-30');
    $bs = $reports->balanceSheet('2026-09-30');
    $ie = $reports->incomeExpenditure('2026-04-01', '2026-09-30');

    return [
        'balances' => app(LedgerBalanceService::class)->balances(null, '2026-09-30'),
        'tb' => [$tb['debit'], $tb['credit'], $tb['balanced'], collect($tb['rows'])->mapWithKeys(fn ($r) => [$r['id'] => [$r['debit'], $r['credit']]])->sortKeys()->all()],
        'bs' => [$bs['assets']['total'], $bs['liabilities_total'], $bs['surplus'], $bs['difference'], $bs['balanced']],
        'ie' => [$ie['income']['total'], $ie['expense']['total'], $ie['surplus']],
        'vouchers' => DB::table('vouchers')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        'lines' => DB::table('voucher_lines')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
    ];
}

/** group key => [parent key, name, tally_name, nature, gross, primary], for the groups one company's chart defines. */
function treeShape(int $companyId): array
{
    $groups = DB::table('account_groups')->where('company_id', $companyId)->whereNull('deleted_at')->get()->keyBy('id');

    return $groups->filter(fn ($g) => $g->system_key !== null)
        ->mapWithKeys(fn ($g) => [$g->system_key => [
            $g->parent_id ? $groups[$g->parent_id]->system_key : null,
            $g->name, $g->tally_name, $g->nature, (bool) $g->affects_gross, (bool) $g->is_primary,
        ]])->sortKeys()->all();
}

/** ledger key => group key. */
function ledgerHomes(int $companyId): array
{
    return DB::table('ledgers')->join('account_groups', 'account_groups.id', '=', 'ledgers.account_group_id')
        ->where('ledgers.company_id', $companyId)->whereNotNull('ledgers.system_key')
        // Added to the chart after the Tally conversion; an older chart gets
        // it on first use (ChartOfAccountsService::systemLedger), not from
        // the conversion - so a fresh chart has it and a converted one not yet.
        ->whereNotIn('ledgers.system_key', ['lwtc_fees_recovered', 'previous_year_fees', 'fee_refund', 'fee_refund_deduction'])
        ->get(['ledgers.system_key as ledger_key', 'account_groups.system_key as group_key'])
        ->pluck('group_key', 'ledger_key')->sortKeys()->all();
}

/** A school on the old chart, with a year of entries and a few things of its own. */
function oldSchoolWithBooks(object $test): void
{
    // Bound to the test: the SetsUpAccounts properties are protected.
    (function () {
        $this->school = School::create(['name' => 'Old Books School', 'board_code' => 'CBSE']);
        AcademicSession::create([
            'school_id' => $this->school->id, 'name' => '2026-27',
            'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
        ]);
        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();
        app(RoleAbilities::class)->forget();

        installPreTallyChart($this->school->id);

        $this->chart = app(ChartOfAccountsService::class);
        $this->chart->forget();
        $this->posting = app(PostingService::class);
        $this->balances = app(LedgerBalanceService::class);
        $this->admin = $this->userWithRole('super_admin');
        $this->actingAs($this->admin);

        $id = fn (string $key) => $this->chart->ledger($key)->id;
        $group = fn (string $key) => DB::table('account_groups')->where('school_id', $this->school->id)->where('system_key', $key)->value('id');

        // Things the school made: a group under the old Expenses, a ledger
        // straight under the old Income, a group named like a Tally group.
        $hostel = AccountGroup::query()->create(['parent_id' => $group('expenses'), 'name' => 'Hostel expenses', 'nature' => 'expense', 'sort_order' => 500]);
        $this->hostelMess = Ledger::query()->create(['account_group_id' => $hostel->id, 'name' => 'Hostel mess', 'kind' => 'general', 'is_active' => true]);
        $this->canteen = Ledger::query()->create(['account_group_id' => $group('income'), 'name' => 'Canteen income', 'kind' => 'general', 'is_active' => true]);
        $this->ownDebtors = AccountGroup::query()->create(['parent_id' => $group('current_assets'), 'name' => 'Sundry Debtors', 'nature' => 'asset', 'sort_order' => 510]);
        $this->hostel = $hostel;

        // Opening balances put an amount on Opening balance difference, a fund
        // ledger before and a Suspense A/c (liability) ledger after.
        app(OpeningBalanceService::class)->post('2026-04-01', [
            $id('cash') => '10000', $id('bank') => '50000', $id('furniture') => '20000', $id('capital_fund') => '-70000',
        ]);

        $this->posting->income($id('late_fine'), '5000', $id('cash'), '2026-05-10');
        $this->posting->income($id('uniform_book_sale'), '2500', $id('cash'), '2026-05-12');
        $this->posting->income($this->canteen->id, '1500', $id('cash'), '2026-05-20');
        $this->posting->expense($id('electricity'), '8400', $id('bank'), '2026-06-10');
        $this->posting->expense($this->hostelMess->id, '3000', $id('cash'), '2026-06-15');
        $this->posting->expense($id('staff_advance'), '4000', $id('cash'), '2026-07-01');
        $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-07-31', 'narration' => 'Salary'], [
            ['ledger' => 'salary_teaching', 'debit' => '30000'], ['ledger' => 'salary_payable', 'credit' => '27000'],
            ['ledger' => 'pf_payable', 'credit' => '3000'],
        ]);
        $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-08-31', 'narration' => 'Store'], [
            ['ledger' => 'cost_of_store_sales', 'debit' => '1800'], ['ledger' => 'stock', 'credit' => '1800'],
        ]);
        $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-09-01', 'narration' => 'Loan'], [
            ['ledger' => 'bank', 'debit' => '200000'], ['ledger' => 'vehicle_loan', 'credit' => '200000'],
        ]);
        $this->posting->income($id('rte_fee_income'), '6000', $id('rte_receivable'), '2026-09-15');
    })->call($test);
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
});

// ------------------------------------------------------------- fresh chart

it('lays a fresh chart down on Tally’s 28 groups', function () {
    $this->setUpAccounts();

    $primary = AccountGroup::query()->where('is_primary', true)->get();
    expect($primary)->toHaveCount(28)
        ->and($primary->every(fn (AccountGroup $g) => $g->tally_name === $g->name && $g->is_system))->toBeTrue()
        ->and(AccountGroup::query()->where('is_primary', true)->whereNull('parent_id')->count())->toBe(15)
        ->and(AccountGroup::query()->whereIn('system_key', ['income', 'expenses', 'assets', 'liabilities'])->exists())->toBeFalse();

    // Every group carries its root's nature and gross flag.
    $byId = AccountGroup::query()->get()->keyBy('id');
    foreach ($byId as $group) {
        $root = $group;
        while ($root->parent_id !== null) {
            $root = $byId[$root->parent_id];
        }
        expect($group->nature)->toBe($root->nature, $group->name)
            ->and($group->affects_gross)->toBe($root->affects_gross, $group->name);
    }

    expect(AccountGroup::query()->where('affects_gross', true)->whereNull('parent_id')->pluck('name')->sort()->values()->all())
        ->toBe(['Direct Expenses', 'Direct Incomes', 'Purchase Accounts', 'Sales Accounts']);

    $shape = treeShape(app(AccountsContext::class)->defaultCompanyId());
    expect($shape['vendors'])->toBe(['current_liabilities', 'Sundry Creditors', 'Sundry Creditors', 'liability', false, true])
        ->and($shape['fee_income'])->toBe(['tally_direct_incomes', 'Fee income', null, 'income', true, false])
        ->and($shape['funds'][1])->toBe('Capital Account')
        ->and($shape['tally_suspense'][3])->toBe('liability');

    $homes = ledgerHomes(app(AccountsContext::class)->defaultCompanyId());
    expect($homes['opening_difference'])->toBe('tally_suspense')
        ->and($homes['cost_of_store_sales'])->toBe('tally_direct_expenses')
        ->and($homes['uniform_book_sale'])->toBe('store_sales')
        ->and($homes['rte_receivable'])->toBe('tally_sundry_debtors')
        ->and($homes['interest_paid'])->toBe('tally_indirect_expenses')
        ->and($homes)->not->toHaveKey('bank_od');
});

// ------------------------------------------------------------- conversion

it('converts an old chart without moving a single figure', function () {
    oldSchoolWithBooks($this);
    $before = booksFigures();
    expect($before['bs'][4])->toBeTrue()->and($before['tb'][2])->toBeTrue();

    runTallyMigration();

    expect(booksFigures())->toBe($before);

    // The tree is the fresh chart's tree, group for group and ledger for ledger.
    // A fresh chart to compare with: a second company of the same school.
    $fresh = $this->makeCompany(['name' => 'Fresh School']);

    $converted = treeShape(app(AccountsContext::class)->defaultCompanyId());
    $installed = treeShape($fresh->id);
    expect($converted)->toBe($installed)
        ->and(ledgerHomes(app(AccountsContext::class)->defaultCompanyId()))->toBe(ledgerHomes($fresh->id));

    // The old top-level groups are gone; the school's own things moved with them.
    expect(AccountGroup::query()->whereIn('system_key', ['income', 'expenses', 'assets', 'liabilities'])->count())->toBe(0)
        ->and(AccountGroup::withTrashed()->whereIn('system_key', ['income', 'expenses', 'assets', 'liabilities'])->count())->toBe(4)
        ->and($this->hostel->fresh()->parent_id)->toBe($this->chart->group('tally_indirect_expenses')->id)
        ->and($this->canteen->fresh()->account_group_id)->toBe($this->chart->group('tally_indirect_incomes')->id)
        ->and($this->ownDebtors->fresh()->name)->toBe('Sundry Debtors (old)')
        ->and($this->ownDebtors->fresh()->parent_id)->toBe($this->chart->group('current_assets')->id)
        ->and($this->chart->group('tally_sundry_debtors')->name)->toBe('Sundry Debtors');
});

it('leaves a system ledger the accountant moved where he put it', function () {
    oldSchoolWithBooks($this);
    $mine = AccountGroup::query()->create(['parent_id' => $this->chart->group('current_assets')->id, 'name' => 'Stores', 'nature' => 'asset']);
    $this->chart->ledger('stock')->update(['account_group_id' => $mine->id]);

    runTallyMigration();

    expect($this->chart->ledger('stock')->account_group_id)->toBe($mine->id)
        ->and($this->chart->ledger('rte_receivable')->account_group_id)->toBe($this->chart->group('tally_sundry_debtors')->id);
});

it('changes nothing when the migration runs a second time', function () {
    oldSchoolWithBooks($this);
    runTallyMigration();
    $once = chartRows();

    $this->travel(1)->hours();
    runTallyMigration();

    expect(chartRows())->toBe($once);
});

it('converts the same way with the live update SQL, and that too is safe to run twice', function () {
    // docs/design/accounts-tally-update.sql is for databases from before the
    // Tally tree - and so from before accounts companies: its INSERTs carry no
    // company_id and cannot run on today's schema. A live school imports it
    // first, then database/accounts-multi-company-update.sql.
    $this->markTestSkipped('The Tally update SQL predates company_id (accounts multi-company, 2026-11-18).');

    oldSchoolWithBooks($this);
    $before = booksFigures();

    runTallyUpdateSql();
    expect(booksFigures())->toBe($before);
    $once = chartRows();

    $this->travel(1)->hours();
    runTallyUpdateSql();
    expect(chartRows())->toBe($once);

    // The migration finds nothing left to do: the SQL left the same tree.
    runTallyMigration();
    expect(chartRows())->toBe($once);

    // A fresh chart to compare with: a second company of the same school.
    $fresh = $this->makeCompany(['name' => 'Fresh School']);
    expect(treeShape(app(AccountsContext::class)->defaultCompanyId()))->toBe(treeShape($fresh->id))
        ->and(ledgerHomes(app(AccountsContext::class)->defaultCompanyId()))->toBe(ledgerHomes($fresh->id))
        ->and($this->ownDebtors->fresh()->name)->toBe('Sundry Debtors (old)');
});

it('leaves a school without a chart alone', function () {
    $this->setUpAccounts();
    $bare = School::create(['name' => 'No Accounts Yet', 'board_code' => 'CBSE']);

    runTallyMigration();
    runTallyUpdateSql();

    expect(DB::table('account_groups')->where('school_id', $bare->id)->count())->toBe(0)
        ->and(DB::table('ledgers')->where('school_id', $bare->id)->count())->toBe(0);
});

// ------------------------------------------------------------- names are not links

it('renames a group without moving a ledger or a figure', function () {
    oldSchoolWithBooks($this);
    runTallyMigration();
    $before = booksFigures();
    $homes = DB::table('ledgers')->orderBy('id')->pluck('account_group_id', 'id')->all();
    $fees = $this->chart->group('fee_income');

    Livewire::test(Ledgers::class)
        ->call('editGroup', $fees->id)
        ->set('groupForm.name', 'Tuition and other fees')
        ->call('saveGroup')
        ->assertHasNoErrors();

    expect($fees->fresh()->name)->toBe('Tuition and other fees')
        ->and(DB::table('ledgers')->orderBy('id')->pluck('account_group_id', 'id')->all())->toBe($homes)
        ->and(booksFigures())->toBe($before);
});

it('keeps Tally’s groups as Tally names them, and lets the school move only its own', function () {
    $this->setUpAccounts();
    $creditors = $this->chart->group('vendors');
    $master = app(LedgerMasterService::class);

    expect(fn () => $master->saveGroup($creditors, null, 'Vendors'))->toThrow(DomainRefusal::class);
    expect(fn () => $master->removeGroup($this->chart->group('tally_investments')))->toThrow(DomainRefusal::class);

    Livewire::test(Ledgers::class)
        ->call('editGroup', $creditors->id)
        ->assertSet('editingGroup', null)
        ->assertDispatched('toast', variant: 'error');

    // A group of the school's moves within its nature, never across.
    $hostel = $master->saveGroup(null, $this->chart->group('tally_indirect_expenses')->id, 'Hostel expenses');
    expect($hostel->affects_gross)->toBeFalse();

    Livewire::test(Ledgers::class)
        ->call('editGroup', $hostel->id)
        ->set('groupForm.parent_id', (string) $this->chart->group('fixed_assets')->id)
        ->call('saveGroup')
        ->assertHasErrors('groupForm.parent_id')
        ->set('groupForm.parent_id', (string) $this->chart->group('tally_direct_expenses')->id)
        ->call('saveGroup')
        ->assertHasNoErrors();

    expect($hostel->fresh()->parent_id)->toBe($this->chart->group('tally_direct_expenses')->id)
        ->and($hostel->fresh()->affects_gross)->toBeTrue();

    // A system sub-group is renamed, never moved.
    expect(fn () => $master->saveGroup($this->chart->group('fee_income'), $this->chart->group('tally_indirect_incomes')->id, 'Fee income'))
        ->toThrow(DomainRefusal::class);
});

// ------------------------------------------------------------- suggestion + group check

it('suggests a group from the ledger’s name, from the hints table', function () {
    $this->setUpAccounts();
    $hints = app(LedgerGroupHintService::class);

    expect($hints->groupKeyFor('Office Rent'))->toBe('running_expenses')
        ->and($hints->groupKeyFor('Rent received - hall'))->toBe('other_income')
        ->and($hints->groupKeyFor('Fees received in advance 2027'))->toBe('current_liabilities')
        ->and($hints->groupKeyFor('Vehicle loan - HDFC'))->toBe('tally_secured_loans')
        ->and($hints->groupKeyFor('Coffee'))->toBeNull()
        ->and($hints->groupKeyFor(''))->toBeNull();

    // A new phrase is a row, not code.
    DB::table('ledger_group_hints')->insert(['phrase' => 'canteen', 'group_key' => 'other_income']);
    expect(app(LedgerGroupHintService::class)->groupKeyFor('Canteen collection'))->toBe('other_income');

    // On the screen the typed name fills the group in, until one is picked.
    $running = $this->chart->group('running_expenses');
    Livewire::test(Ledgers::class)
        ->call('startAdding')
        ->set('form.name', 'Office rent')
        ->assertSet('form.account_group_id', (string) $running->id)
        ->assertSet('groupFromHint', true)
        ->set('form.name', 'Office rent received')
        ->assertSet('form.account_group_id', (string) $this->chart->group('other_income')->id)
        ->set('form.account_group_id', (string) $running->id)
        ->set('form.name', 'Office rent received again')
        ->assertSet('form.account_group_id', (string) $running->id)
        ->assertSee('The name suggests')
        ->call('useSuggestedGroup')
        ->assertSet('form.account_group_id', (string) $this->chart->group('other_income')->id);
});

it('lists what the school made in the group check until it is confirmed or moved', function () {
    oldSchoolWithBooks($this);
    runTallyMigration();
    $this->chart->forget();

    $vendor = Ledger::query()->create(['account_group_id' => $this->chart->group('vendors')->id, 'name' => 'Sharma Stationers', 'kind' => 'party', 'is_active' => true]);
    $items = collect(app(LedgerMasterService::class)->groupCheck(app(LedgerGroupHintService::class)));

    expect($items->pluck('name')->all())->toContain('Hostel mess', 'Canteen income', 'Hostel expenses', 'Sundry Debtors (old)')
        ->and($items->pluck('name')->all())->not->toContain($vendor->name, 'Cash', 'Electricity')
        ->and($items->firstWhere('name', 'Canteen income')['tally'])->toBe('Indirect Incomes')
        ->and($items->firstWhere('name', 'Hostel mess')['tally'])->toBe('Indirect Expenses');

    Livewire::test(Ledgers::class)
        ->assertSee('Group check: 4 to look at')
        ->call('confirmGroupCheck', 'ledger', $this->canteen->id)
        ->assertDispatched('toast', variant: 'success')
        ->assertSee('Group check: 3 to look at')
        ->call('confirmGroupCheck', 'group', $this->hostel->id)
        ->assertSee('Group check: 2 to look at');

    // Saving a ledger from its form is the accountant's choice: it leaves the list.
    Livewire::test(Ledgers::class)
        ->call('edit', $this->hostelMess->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Group check: 1 to look at');

    // An auditor reads the chart but gets no to-do list and cannot confirm.
    $auditor = $this->userWithRole('auditor');
    Livewire::actingAs($auditor)->test(Ledgers::class)
        ->assertDontSee('Group check')
        ->call('confirmGroupCheck', 'group', $this->ownDebtors->id)
        ->assertDispatched('toast', variant: 'error');
    expect($this->ownDebtors->fresh()->group_checked_at)->toBeNull();
});
