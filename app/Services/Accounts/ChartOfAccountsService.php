<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\PaymentModeLedger;
use App\Models\FeeHead;
use App\Models\Lookup;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;

/**
 * The ready chart of accounts, and how code finds the ledgers it needs
 * (M10-14, M10-15).
 *
 * install() lays the chart (Tally's groups, definition()) down for a school and can be run any
 * number of times - every group and ledger is matched on its `system_key`, so
 * a second run adds only what is missing and never undoes a rename. The
 * resolvers below call ensureInstalled() first, so a brand-new school gets its
 * chart the first time anything asks for a ledger, with no setup step.
 *
 * Code always finds a ledger by `system_key` ('cash', 'late_fine',
 * 'fee_head:12'), never by name: the school may rename anything.
 *
 * Each accounts company has its own chart (multi-company contract §4):
 * everything here acts on the current company (AccountsContext), and the
 * caches are kept per company. `$schoolId` is still accepted and still pins
 * the school. A company made with the 'tally' chart (AccountCompany::chart)
 * gets only Tally's 28 groups and the few ledgers the books cannot work
 * without (TALLY_ESSENTIALS); any other group or ledger of definition() is
 * laid down on its own the first time something asks for it.
 */
class ChartOfAccountsService
{
    /** Ledger kinds by system key, for the few that are not 'general'. */
    private const KINDS = ['cash' => Ledger::CASH, 'petty_cash' => Ledger::CASH, 'bank' => Ledger::BANK];

    /**
     * The ledgers a 'tally' chart starts with besides Tally's groups: what
     * posting, opening balances and the year-end close cannot do without
     * (cash and a bank account for payment modes, suspense for unplaced
     * refunds, the opening difference, the surplus the year closes into).
     */
    public const TALLY_ESSENTIALS = ['cash', 'bank', 'suspense', 'opening_difference', 'surplus'];

    /** @var array<int, true> companies whose chart is known to be in place */
    private array $installed = [];

    /** @var array<int, string> company id => its chart kind */
    private array $charts = [];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AccountsContext $companies,
    ) {}

    /**
     * The chart (docs/design/accounts-tally-plan.md §3.2-3.3): Tally's 15
     * primary groups, each followed by the groups under it - Tally's own 13
     * sub-groups and the school's (Fee income, Running expenses...) - and
     * each group's ledgers as system_key => name. A parent always comes
     * before its children.
     *
     * `tally` is Tally's exact name for one of its 28 predefined groups
     * (is_primary: never renamed or removed); null on the school's own
     * sub-groups. `nature` and `gross` (affects_gross: Sales, Purchase and
     * the Direct groups, the first half of Income & Expenditure) are the
     * primary group's, carried down to every group under it.
     *
     * Groups that existed before Tally's tree kept their system_key when
     * they became the Tally group ('vendors' is Sundry Creditors, 'funds' is
     * Capital Account); the Tally groups that are new carry a 'tally_' key.
     *
     * @return list<array{key: string, name: string, tally: ?string, nature: string, gross: bool, parent: ?string, ledgers: array<string, string>}>
     */
    public static function definition(): array
    {
        $fund = AccountGroup::FUND;
        $liability = AccountGroup::LIABILITY;
        $asset = AccountGroup::ASSET;
        $income = AccountGroup::INCOME;
        $expense = AccountGroup::EXPENSE;

        return [
            self::tally('funds', 'Capital Account', $fund, null, [
                'capital_fund' => 'Capital fund',
                'building_fund' => 'Building fund',
            ]),
            self::tally('tally_reserves_surplus', 'Reserves & Surplus', $fund, 'funds', [
                'surplus' => 'Surplus',
            ]),

            self::tally('loans', 'Loans (Liability)', $liability, null),
            // No Bank OD ledger: only a school that has an overdraft adds one.
            self::tally('tally_bank_od', 'Bank OD A/c', $liability, 'loans'),
            self::tally('tally_secured_loans', 'Secured Loans', $liability, 'loans', [
                'vehicle_loan' => 'Vehicle loan',
                'building_loan' => 'Building loan',
            ]),
            self::tally('tally_unsecured_loans', 'Unsecured Loans', $liability, 'loans'),

            self::tally('current_liabilities', 'Current Liabilities', $liability, null, [
                'advance_fee' => 'Fees received in advance',
                'caution_money' => 'Caution money deposits',
            ]),
            self::tally('tally_duties_taxes', 'Duties & Taxes', $liability, 'current_liabilities', [
                'pf_payable' => 'PF payable',
                'esi_payable' => 'ESI payable',
                'tds_payable' => 'TDS payable',
                'pt_payable' => 'Professional tax payable',
            ]),
            self::tally('tally_provisions', 'Provisions', $liability, 'current_liabilities', [
                'salary_payable' => 'Salary payable',
                'audit_fee_payable' => 'Audit fees payable',
            ]),
            // Vendors are party ledgers made by the vendors screen (M10-19).
            self::tally('vendors', 'Sundry Creditors', $liability, 'current_liabilities'),

            // Tally calls the opening difference "Difference in opening balances".
            self::tally('tally_suspense', 'Suspense A/c', $liability, null, [
                'suspense' => 'Suspense',
                'opening_difference' => 'Opening balance difference',
            ]),
            self::tally('tally_branch_divisions', 'Branch / Divisions', $liability, null),

            self::tally('fixed_assets', 'Fixed Assets', $asset, null, [
                'building' => 'Building',
                'furniture' => 'Furniture and fixtures',
                'computers' => 'Computers',
                'lab_equipment' => 'Lab equipment',
                'vehicles' => 'Vehicles',
            ]),
            // Fixed deposits go here.
            self::tally('tally_investments', 'Investments', $asset, null),

            self::tally('current_assets', 'Current Assets', $asset, null),
            self::tally('bank_accounts', 'Bank Accounts', $asset, 'current_assets', [
                'bank' => 'Bank account',
            ]),
            self::tally('cash_in_hand', 'Cash-in-Hand', $asset, 'current_assets', [
                'cash' => 'Cash',
                'petty_cash' => 'Petty cash',
            ]),
            self::tally('tally_deposits_asset', 'Deposits (Asset)', $asset, 'current_assets', [
                'security_deposit' => 'Electricity / security deposit',
            ]),
            self::tally('tally_loans_advances', 'Loans & Advances (Asset)', $asset, 'current_assets', [
                'staff_advance' => 'Staff advances',
                'prepaid_expenses' => 'Prepaid expenses',
                'tds_receivable' => 'TDS receivable',
                'vendor_advance' => 'Advance to vendors',
            ]),
            // Inventory (M19-03, PostStockToAccounts) posts the store's stock here.
            self::tally('tally_stock_in_hand', 'Stock-in-Hand', $asset, 'current_assets', [
                'stock' => 'Stock',
            ]),
            // No student ledgers: fees are kept in the Fees module.
            self::tally('tally_sundry_debtors', 'Sundry Debtors', $asset, 'current_assets', [
                'rte_receivable' => 'RTE receivable - Govt',
            ]),
            self::tally('tally_misc_expenses_asset', 'Misc. Expenses (ASSET)', $asset, null),

            self::tally('tally_sales_accounts', 'Sales Accounts', $income, null, gross: true),
            self::own('store_sales', 'Store sales', $income, 'tally_sales_accounts', [
                'uniform_book_sale' => 'Uniform and book sale',
            ], gross: true),

            self::tally('tally_direct_incomes', 'Direct Incomes', $income, null, gross: true),
            self::own('fee_income', 'Fee income', $income, 'tally_direct_incomes', [
                'rte_fee_income' => 'RTE fee income',
                // Money recovered from students who left without a TC
                // (LwtcPoster). Installed on first use for older charts.
                'lwtc_fees_recovered' => 'LWTC fees recovered',
                // What a student owed from an earlier year, collected on this
                // year's fees (PreviousYearDuesService, FEE_HEAD_LEDGERS).
                // Installed on first use for older charts.
                'previous_year_fees' => 'Previous year fees',
            ], gross: true),

            self::tally('tally_indirect_incomes', 'Indirect Incomes', $income, null),
            self::own('other_income', 'Other income', $income, 'tally_indirect_incomes', [
                'late_fine' => 'Late fine',
                'form_sale' => 'Form sale',
                'bank_interest' => 'Bank interest',
                'donation' => 'Donations',
                'rent_income' => 'Rent received',
                'scrap_sale' => 'Scrap sale',
                'discount_received' => 'Discount received',
                'misc_income' => 'Miscellaneous income',
                'cash_excess' => 'Cash excess',
                // What the school kept when it refunded instalments
                // (FeeRefundPoster). Installed on first use for older charts.
                'fee_refund_deduction' => 'Fee refund deduction',
            ]),

            // Empty: the store's purchases go to Stock-in-Hand.
            self::tally('tally_purchase_accounts', 'Purchase Accounts', $expense, null, gross: true),

            self::tally('tally_direct_expenses', 'Direct Expenses', $expense, null, [
                'cost_of_store_sales' => 'Cost of store goods sold',
            ], gross: true),

            self::tally('tally_indirect_expenses', 'Indirect Expenses', $expense, null, [
                'interest_paid' => 'Interest paid',
                // Instalments handed back to students, before what the school
                // kept (FeeRefundPoster). Installed on first use for older charts.
                'fee_refund' => 'Fees refund',
            ]),
            self::own('staff_expenses', 'Staff expenses', $expense, 'tally_indirect_expenses', [
                'salary_teaching' => 'Salary - teaching staff',
                'salary_non_teaching' => 'Salary - non-teaching staff',
                'employer_pf' => 'Employer PF contribution',
                'employer_esi' => 'Employer ESI contribution',
                'bonus' => 'Bonus',
            ]),
            self::own('running_expenses', 'Running expenses', $expense, 'tally_indirect_expenses', [
                'electricity' => 'Electricity',
                'water' => 'Water',
                'phone_internet' => 'Phone and internet',
                'rent_paid' => 'Rent paid',
                'repairs' => 'Repairs and maintenance',
                'housekeeping' => 'Housekeeping',
                'security' => 'Security',
                'stationery' => 'Printing and stationery',
            ]),
            self::own('academic_expenses', 'Academic expenses', $expense, 'tally_indirect_expenses', [
                'exam_expenses' => 'Examination expenses',
                'sports' => 'Sports',
                'annual_function' => 'Annual function',
                'lab_consumables' => 'Lab consumables',
            ]),
            self::own('transport_expenses', 'Transport expenses', $expense, 'tally_indirect_expenses', [
                'diesel' => 'Diesel and fuel',
                'vehicle_repairs' => 'Vehicle repairs',
                'vehicle_insurance' => 'Vehicle insurance',
            ]),
            self::own('admin_expenses', 'Administrative expenses', $expense, 'tally_indirect_expenses', [
                'audit_fee' => 'Audit fee',
                'bank_charges' => 'Bank charges',
                'software_amc' => 'Software and AMC',
                'advertisement' => 'Advertisement',
                'depreciation' => 'Depreciation',
                'concession_allowed' => 'Concession allowed',
                'fee_waived' => 'Fee waived off',
                'rte_claim_short' => 'RTE claim short received',
                'prior_period_expense' => 'Prior period expense',
                'cash_shortage' => 'Cash shortage',
            ]),
            // What the stores cost the school other than goods sold (that is
            // Direct Expenses).
            self::own('store_expenses', 'Store expenses', $expense, 'tally_indirect_expenses', [
                'stores_consumed' => 'Stores consumed',
                'stock_written_off' => 'Stock damaged or lost',
                'stock_count_difference' => 'Stock count difference',
            ]),
        ];
    }

    /**
     * One of Tally's 28 predefined groups.
     *
     * @param  array<string, string>  $ledgers
     * @return array{key: string, name: string, tally: ?string, nature: string, gross: bool, parent: ?string, ledgers: array<string, string>}
     */
    private static function tally(string $key, string $name, string $nature, ?string $parent, array $ledgers = [], bool $gross = false): array
    {
        return ['key' => $key, 'name' => $name, 'tally' => $name, 'nature' => $nature, 'gross' => $gross, 'parent' => $parent, 'ledgers' => $ledgers];
    }

    /**
     * A school sub-group under a Tally group: renamed freely, never removed.
     *
     * @param  array<string, string>  $ledgers
     * @return array{key: string, name: string, tally: ?string, nature: string, gross: bool, parent: ?string, ledgers: array<string, string>}
     */
    private static function own(string $key, string $name, string $nature, string $parent, array $ledgers = [], bool $gross = false): array
    {
        return ['key' => $key, 'name' => $name, 'tally' => null, 'nature' => $nature, 'gross' => $gross, 'parent' => $parent, 'ledgers' => $ledgers];
    }

    /**
     * Fee heads the system made for another module, and the chart ledger
     * their income belongs to instead of a ledger of their own: the store's
     * "Store sale" head (Inventory, StockService::FEE_SYSTEM_KEY) is store
     * sales income, whether the parent paid at the counter or with the fees;
     * the "Previous year pending fees" head is previous year fees income.
     *
     * @var array<string, string> fee_heads.system_key => ledger system_key
     */
    public const FEE_HEAD_LEDGERS = [
        'inventory_sale' => 'uniform_book_sale',
        // "Previous year pending fees" (PreviousYearDuesService): last
        // year's fees received this year are previous year fees income.
        'previous_year_dues' => 'previous_year_fees',
    ];

    /** @var array<string, int> "school:head" => ledger id, for FEE_HEAD_LEDGERS heads */
    private array $mappedHeads = [];

    /**
     * ledger(), but a system ledger added to definition() after the school's
     * chart was laid down is put in place on first use (install() is
     * idempotent) instead of being reported missing. A ledger the school
     * removed stays removed and is still refused.
     */
    public function systemLedger(string $systemKey, ?int $schoolId = null): Ledger
    {
        $schoolId ??= $this->context->schoolId();

        try {
            return $this->ledger($systemKey, $schoolId);
        } catch (DomainRefusal $missing) {
            if (! $this->isDefined($systemKey)) {
                throw $missing;
            }

            $this->isTallyChart() ? $this->installPiece($systemKey, (int) $schoolId) : $this->install($schoolId);

            return $this->ledger($systemKey, $schoolId);
        }
    }

    private function isDefined(string $systemKey): bool
    {
        foreach (self::definition() as $group) {
            if (array_key_exists($systemKey, $group['ledgers'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lay the chart down for a school. Idempotent: adds what is missing,
     * leaves what is there - renamed or not - alone.
     */
    public function install(?int $schoolId = null): void
    {
        $schoolId ??= $this->context->schoolId();
        $companyId = $this->companies->companyId();
        $tally = $this->isTallyChart();

        DB::transaction(function () use ($schoolId, $tally) {
            $groups = [];
            $order = 0;

            foreach (self::definition() as $def) {
                $order += 10;

                // A 'tally' chart: Tally's own groups only (the school's
                // sub-groups come on first use - installPiece()).
                if ($tally && $def['tally'] === null) {
                    continue;
                }

                $group = $this->layGroup((int) $schoolId, $def, $def['parent'] !== null ? $groups[$def['parent']]->id : null, $order);
                $groups[$def['key']] = $group;

                foreach ($def['ledgers'] as $key => $name) {
                    if ($tally && ! in_array($key, self::TALLY_ESSENTIALS, true)) {
                        continue;
                    }

                    $this->layLedger((int) $schoolId, $group, $key, $name);
                }
            }
        });

        $this->installed[$companyId] = true;
    }

    /**
     * One group or ledger of definition() with the groups above it, and
     * nothing else - how a 'tally' chart grows: "Fee income" appears the
     * first time a fee posts. Idempotent like install().
     */
    public function installPiece(string $systemKey, ?int $schoolId = null): void
    {
        $schoolId ??= (int) $this->context->schoolId();
        $definition = self::definition();
        $byKey = [];
        $order = [];
        $ledgerOf = null;

        foreach ($definition as $i => $def) {
            $byKey[$def['key']] = $def;
            $order[$def['key']] = ($i + 1) * 10;

            if (array_key_exists($systemKey, $def['ledgers'])) {
                $ledgerOf = $def['key'];
            }
        }

        $groupKey = $ledgerOf ?? (isset($byKey[$systemKey]) ? $systemKey : null);
        if ($groupKey === null) {
            return;
        }

        // The chain from the primary group down to this one.
        $chain = [];
        for ($key = $groupKey; $key !== null; $key = $byKey[$key]['parent']) {
            array_unshift($chain, $byKey[$key]);
        }

        DB::transaction(function () use ($schoolId, $chain, $order, $ledgerOf, $systemKey) {
            $parentId = null;
            $group = null;

            foreach ($chain as $def) {
                $group = $this->layGroup($schoolId, $def, $parentId, $order[$def['key']]);
                $parentId = $group->id;
            }

            if ($ledgerOf !== null && $group !== null) {
                $this->layLedger($schoolId, $group, $systemKey, $chain[array_key_last($chain)]['ledgers'][$systemKey]);
            }
        });
    }

    /**
     * @param  array{key: string, name: string, tally: ?string, nature: string, gross: bool, parent: ?string, ledgers: array<string, string>}  $def
     */
    private function layGroup(int $schoolId, array $def, ?int $parentId, int $sortOrder): AccountGroup
    {
        return AccountGroup::withTrashed()->firstOrCreate(
            ['school_id' => $schoolId, 'system_key' => $def['key']],
            [
                'parent_id' => $parentId,
                'name' => $this->freeGroupName($schoolId, $def['name']),
                'tally_name' => $def['tally'],
                'nature' => $def['nature'],
                'affects_gross' => $def['gross'],
                'is_system' => true,
                'is_primary' => $def['tally'] !== null,
                'sort_order' => $sortOrder,
            ],
        );
    }

    private function layLedger(int $schoolId, AccountGroup $group, string $key, string $name): Ledger
    {
        return Ledger::withTrashed()->firstOrCreate(
            ['school_id' => $schoolId, 'system_key' => $key],
            [
                'account_group_id' => $group->id,
                'name' => $this->freeName($schoolId, $name),
                'kind' => self::KINDS[$key] ?? Ledger::GENERAL,
                'is_active' => true,
            ],
        );
    }

    /** Whether the current company was given the 'tally' chart. */
    private function isTallyChart(): bool
    {
        $companyId = $this->companies->companyIdOrNull();

        if ($companyId === null) {
            return false;
        }

        // scope-exempt: the id came from AccountsContext, which only hands out this school's companies.
        return ($this->charts[$companyId] ??= (string) (AccountCompany::query()->withoutGlobalScopes()->whereKey($companyId)->value('chart') ?? AccountCompany::CHART_SCHOOL))
            === AccountCompany::CHART_TALLY;
    }

    /** install(), but only the first time this request asks for a company. */
    public function ensureInstalled(?int $schoolId = null): void
    {
        $schoolId ??= $this->context->schoolId();
        $companyId = $this->companies->companyIdOrNull();

        if ($schoolId === null || $companyId === null || isset($this->installed[$companyId])) {
            return;
        }

        $present = AccountGroup::query()->where('school_id', $schoolId)->where('system_key', 'funds')->exists()
            && Ledger::query()->where('school_id', $schoolId)->where('system_key', 'opening_difference')->exists();

        $present ? $this->installed[$companyId] = true : $this->install($schoolId);
    }

    /** Forget what this request remembered - for tests that make schools or companies. */
    public function forget(): void
    {
        $this->installed = [];
        $this->mappedHeads = [];
        $this->charts = [];
    }

    /**
     * The ledger with this system key: 'cash', 'late_fine', 'fee_head:12'.
     *
     * @throws DomainRefusal when the school has removed it
     */
    public function ledger(string $systemKey, ?int $schoolId = null): Ledger
    {
        $this->ensureInstalled($schoolId);

        if (str_starts_with($systemKey, 'fee_head:')) {
            return $this->ledgerForFeeHead((int) substr($systemKey, 9), schoolId: $schoolId);
        }

        $find = fn () => Ledger::query()
            ->where('school_id', $schoolId ?? $this->context->schoolId())
            ->where('system_key', $systemKey)
            ->first();

        $ledger = $find();

        // A 'tally' chart lays a ledger of definition() down the first time it
        // is asked for - unless the school removed it.
        if ($ledger === null && $this->isTallyChart() && $this->isDefined($systemKey)
            && ! Ledger::withTrashed()->where('system_key', $systemKey)->exists()) {
            $this->installPiece($systemKey, $schoolId ?? (int) $this->context->schoolId());
            $ledger = $find();
        }

        return $ledger ?? throw new DomainRefusal(__('The ledger “:key” is missing from the chart of accounts.', ['key' => $systemKey]));
    }

    public function ledgerId(string $systemKey, ?int $schoolId = null): int
    {
        return $this->ledger($systemKey, $schoolId)->id;
    }

    /** The group with this system key: 'vendors', 'fee_income', 'bank_accounts'. */
    public function group(string $systemKey, ?int $schoolId = null): AccountGroup
    {
        $this->ensureInstalled($schoolId);

        $find = fn () => AccountGroup::query()
            ->where('school_id', $schoolId ?? $this->context->schoolId())
            ->where('system_key', $systemKey);

        // A 'tally' chart lays the school's own groups ("Fee income") down on first use.
        if ($this->isTallyChart() && ! $find()->exists()) {
            $this->installPiece($systemKey, $schoolId ?? (int) $this->context->schoolId());
        }

        return $find()->firstOrFail();
    }

    /**
     * The income ledger of a fee head, made under "Fee income" the first time
     * it is needed - so a fee head added tomorrow posts without any setup.
     * `$name` saves a read when the caller already has it (an event payload).
     */
    public function ledgerForFeeHead(int $feeHeadId, ?string $name = null, ?int $schoolId = null): Ledger
    {
        $schoolId ??= $this->context->schoolId();
        $key = 'fee_head:'.$feeHeadId;

        $existing = Ledger::withTrashed()->where('school_id', $schoolId)->where('system_key', $key)->first();

        if ($existing) {
            return $existing;
        }

        // A system head another module made (FEE_HEAD_LEDGERS) posts to that
        // module's own income ledger - remembered, so a receipt costs one read.
        $memo = $this->companies->companyIdOrNull().':'.$feeHeadId;

        $remembered = isset($this->mappedHeads[$memo]) ? Ledger::query()->find($this->mappedHeads[$memo]) : null;
        if ($remembered !== null) {
            return $remembered;
        }

        // scope-exempt: a removed head still has receipts that must post.
        $headKey = FeeHead::withTrashed()->withoutGlobalScopes()->where('school_id', $schoolId)->whereKey($feeHeadId)->value('system_key');
        if ($headKey !== null && isset(self::FEE_HEAD_LEDGERS[$headKey])) {
            $mapped = $this->systemLedger(self::FEE_HEAD_LEDGERS[$headKey], $schoolId);
            $this->mappedHeads[$memo] = $mapped->id;

            return $mapped;
        }

        // scope-exempt: a removed head still has receipts that must post.
        $name ??= FeeHead::withTrashed()->withoutGlobalScopes()->where('school_id', $schoolId)->whereKey($feeHeadId)->value('name');

        $group = $this->group('fee_income', $schoolId);

        return Ledger::query()->firstOrCreate(
            ['school_id' => $schoolId, 'system_key' => $key],
            [
                'account_group_id' => $group->id,
                'name' => $this->freeName($schoolId, (string) ($name ?? 'Fee head '.$feeHeadId)),
                'kind' => Ledger::GENERAL,
                'is_active' => true,
            ],
        );
    }

    /**
     * The ledger a payment mode lands in: the school's mapping if it made
     * one, otherwise Cash for cash (maps_to CASH) and the first bank account
     * for everything else.
     */
    public function ledgerForPaymentMode(Lookup|string $mode, ?int $schoolId = null): Ledger
    {
        $schoolId ??= $this->context->schoolId();
        $this->ensureInstalled($schoolId);

        $lookup = $mode instanceof Lookup ? $mode : $this->paymentModeLookup($mode, $schoolId);

        if ($lookup !== null) {
            $mapped = PaymentModeLedger::query()
                ->where('school_id', $schoolId)
                ->where('lookup_id', $lookup->id)
                ->with('ledger')
                ->first()?->ledger;

            if ($mapped !== null && $mapped->is_active) {
                return $mapped;
            }
        }

        $behaviour = strtoupper((string) ($lookup->maps_to ?? $lookup->code ?? $mode));

        if ($behaviour === 'CASH') {
            return $this->ledger('cash', $schoolId);
        }

        return $this->defaultBankLedger($schoolId);
    }

    /** Point a payment mode at a ledger (Accounts settings). */
    public function mapPaymentMode(Lookup|string $mode, int $ledgerId, ?int $schoolId = null): PaymentModeLedger
    {
        $schoolId ??= $this->context->schoolId();
        $lookup = $mode instanceof Lookup ? $mode : $this->paymentModeLookup($mode, $schoolId);

        if ($lookup === null) {
            throw new DomainRefusal(__('There is no such payment mode.'));
        }

        $ledger = Ledger::query()->where('school_id', $schoolId)->findOrFail($ledgerId);

        if (! $ledger->isMoney()) {
            throw DomainRefusal::forField('ledger_id', __('A payment mode can only land in a cash or bank ledger.'));
        }

        return PaymentModeLedger::query()->updateOrCreate(
            ['school_id' => $schoolId, 'lookup_id' => $lookup->id],
            ['ledger_id' => $ledger->id],
        );
    }

    /** The first active bank ledger - 'bank' from the chart unless the school added others first. */
    public function defaultBankLedger(?int $schoolId = null): Ledger
    {
        $schoolId ??= $this->context->schoolId();
        $this->ensureInstalled($schoolId);

        return Ledger::query()
            ->where('school_id', $schoolId)
            ->where('kind', Ledger::BANK)
            ->where('is_active', true)
            ->orderByRaw("system_key = 'bank' DESC")
            ->orderBy('id')
            ->first()
            ?? throw new DomainRefusal(__('Add a bank account under Ledgers first: this payment has nowhere to land.'));
    }

    private function paymentModeLookup(string $code, int $schoolId): ?Lookup
    {
        return Lookup::query()
            ->where('type', 'payment_mode')
            ->whereIn('school_id', [0, $schoolId])
            ->where('code', strtoupper($code))
            ->orderByDesc('school_id')
            ->first();
    }

    /**
     * The name itself, or "Name (2)" when a live group has it - only for a
     * school that made its own "Sundry Debtors" before this group was laid
     * down; a fresh chart has no clashes.
     */
    private function freeGroupName(int $schoolId, string $name): string
    {
        $candidate = $name;
        $n = 1;

        while (AccountGroup::query()->where('school_id', $schoolId)->where('name', $candidate)->exists()) {
            $candidate = $name.' ('.++$n.')';
        }

        return $candidate;
    }

    /** The name itself, or "Name (2)" when a live ledger already has it. */
    private function freeName(int $schoolId, string $name): string
    {
        $candidate = $name;
        $n = 1;

        while (Ledger::query()->where('school_id', $schoolId)->where('name', $candidate)->exists()) {
            $candidate = $name.' ('.++$n.')';
        }

        return $candidate;
    }
}
