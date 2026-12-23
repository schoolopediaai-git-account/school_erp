<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves every school's chart of accounts onto Tally's 28 groups
 * (docs/design/accounts-tally-plan.md §3.2-3.5, M10-60). A school that has
 * no chart yet is left alone: it gets the new tree from
 * ChartOfAccountsService::install() the first time it is needed.
 *
 * Per school, in one transaction:
 *   1. a group of the school that already has a Tally group's name
 *      ("Sundry Debtors") is renamed "Sundry Debtors (old)", so the Tally
 *      group can take the name - nothing in it moves;
 *   2. the Tally groups and "Store sales" that are missing are added;
 *   3. every installer group is set to its place in the tree, by system_key.
 *      Tally's groups take Tally's name; the school's sub-groups (Fee income,
 *      Running expenses...) keep whatever name the school gave them;
 *   4. groups and ledgers the school made directly under the old Income /
 *      Expenses / Assets / Liabilities move to the matching Tally group;
 *   5. the system ledgers in §3.3 move - each only while it is still in the
 *      group the installer put it in, so a ledger the accountant moved stays
 *      where he put it;
 *   6. the new ledgers (§3.3 "Naye ledgers") are added;
 *   7. the four old top-level groups are removed (soft) once nothing points
 *      at them.
 *
 * Every link is by id and system_key, never by name (plan §3.4a): names are
 * compared only in step 1, to find a clash. No voucher and no voucher line is
 * touched, so every balance, the trial balance and the Balance Sheet totals
 * stay exactly as they were - only where a ledger is listed changes.
 *
 * Resumable and idempotent: each step checks what is already there, so a run
 * that stopped half way, or a second run, does only what is left (nothing).
 * docs/design/accounts-tally-update.sql is the same conversion for a live
 * server.
 */
return new class extends Migration
{
    /**
     * The tree, frozen as of this migration: key => [name, nature, parent
     * key, affects_gross, Tally group?]. Parents come before children.
     *
     * @var array<string, array{0: string, 1: string, 2: ?string, 3: bool, 4: bool}>
     */
    private const GROUPS = [
        'funds' => ['Capital Account', 'fund', null, false, true],
        'tally_reserves_surplus' => ['Reserves & Surplus', 'fund', 'funds', false, true],
        'loans' => ['Loans (Liability)', 'liability', null, false, true],
        'tally_bank_od' => ['Bank OD A/c', 'liability', 'loans', false, true],
        'tally_secured_loans' => ['Secured Loans', 'liability', 'loans', false, true],
        'tally_unsecured_loans' => ['Unsecured Loans', 'liability', 'loans', false, true],
        'current_liabilities' => ['Current Liabilities', 'liability', null, false, true],
        'tally_duties_taxes' => ['Duties & Taxes', 'liability', 'current_liabilities', false, true],
        'tally_provisions' => ['Provisions', 'liability', 'current_liabilities', false, true],
        'vendors' => ['Sundry Creditors', 'liability', 'current_liabilities', false, true],
        'tally_suspense' => ['Suspense A/c', 'liability', null, false, true],
        'tally_branch_divisions' => ['Branch / Divisions', 'liability', null, false, true],
        'fixed_assets' => ['Fixed Assets', 'asset', null, false, true],
        'tally_investments' => ['Investments', 'asset', null, false, true],
        'current_assets' => ['Current Assets', 'asset', null, false, true],
        'bank_accounts' => ['Bank Accounts', 'asset', 'current_assets', false, true],
        'cash_in_hand' => ['Cash-in-Hand', 'asset', 'current_assets', false, true],
        'tally_deposits_asset' => ['Deposits (Asset)', 'asset', 'current_assets', false, true],
        'tally_loans_advances' => ['Loans & Advances (Asset)', 'asset', 'current_assets', false, true],
        'tally_stock_in_hand' => ['Stock-in-Hand', 'asset', 'current_assets', false, true],
        'tally_sundry_debtors' => ['Sundry Debtors', 'asset', 'current_assets', false, true],
        'tally_misc_expenses_asset' => ['Misc. Expenses (ASSET)', 'asset', null, false, true],
        'tally_sales_accounts' => ['Sales Accounts', 'income', null, true, true],
        'store_sales' => ['Store sales', 'income', 'tally_sales_accounts', true, false],
        'tally_direct_incomes' => ['Direct Incomes', 'income', null, true, true],
        'fee_income' => ['Fee income', 'income', 'tally_direct_incomes', true, false],
        'tally_indirect_incomes' => ['Indirect Incomes', 'income', null, false, true],
        'other_income' => ['Other income', 'income', 'tally_indirect_incomes', false, false],
        'tally_purchase_accounts' => ['Purchase Accounts', 'expense', null, true, true],
        'tally_direct_expenses' => ['Direct Expenses', 'expense', null, true, true],
        'tally_indirect_expenses' => ['Indirect Expenses', 'expense', null, false, true],
        'staff_expenses' => ['Staff expenses', 'expense', 'tally_indirect_expenses', false, false],
        'running_expenses' => ['Running expenses', 'expense', 'tally_indirect_expenses', false, false],
        'academic_expenses' => ['Academic expenses', 'expense', 'tally_indirect_expenses', false, false],
        'transport_expenses' => ['Transport expenses', 'expense', 'tally_indirect_expenses', false, false],
        'admin_expenses' => ['Administrative expenses', 'expense', 'tally_indirect_expenses', false, false],
        'store_expenses' => ['Store expenses', 'expense', 'tally_indirect_expenses', false, false],
    ];

    /** The old top-level groups, and where what the school put in them goes. */
    private const OLD_ROOTS = [
        'income' => 'tally_indirect_incomes',
        'expenses' => 'tally_indirect_expenses',
        'assets' => 'current_assets',
        'liabilities' => 'current_liabilities',
    ];

    /** @var array<string, array{0: string, 1: string}> ledger key => [group it was in, group it goes to] */
    private const LEDGER_MOVES = [
        'uniform_book_sale' => ['other_income', 'store_sales'],
        'cost_of_store_sales' => ['store_expenses', 'tally_direct_expenses'],
        'staff_advance' => ['current_assets', 'tally_loans_advances'],
        'stock' => ['current_assets', 'tally_stock_in_hand'],
        'rte_receivable' => ['current_assets', 'tally_sundry_debtors'],
        'pf_payable' => ['current_liabilities', 'tally_duties_taxes'],
        'esi_payable' => ['current_liabilities', 'tally_duties_taxes'],
        'tds_payable' => ['current_liabilities', 'tally_duties_taxes'],
        'pt_payable' => ['current_liabilities', 'tally_duties_taxes'],
        'salary_payable' => ['current_liabilities', 'tally_provisions'],
        'suspense' => ['current_liabilities', 'tally_suspense'],
        'vehicle_loan' => ['loans', 'tally_secured_loans'],
        'building_loan' => ['loans', 'tally_secured_loans'],
        'surplus' => ['funds', 'tally_reserves_surplus'],
        'opening_difference' => ['funds', 'tally_suspense'],
    ];

    /** @var array<string, array{0: string, 1: string}> new ledger key => [name, group key] */
    private const NEW_LEDGERS = [
        'audit_fee_payable' => ['Audit fees payable', 'tally_provisions'],
        'security_deposit' => ['Electricity / security deposit', 'tally_deposits_asset'],
        'prepaid_expenses' => ['Prepaid expenses', 'tally_loans_advances'],
        'tds_receivable' => ['TDS receivable', 'tally_loans_advances'],
        'vendor_advance' => ['Advance to vendors', 'tally_loans_advances'],
        'interest_paid' => ['Interest paid', 'tally_indirect_expenses'],
    ];

    public function up(): void
    {
        // A school has a chart once its 'funds' group exists (ensureInstalled).
        $schools = DB::table('account_groups')->where('system_key', 'funds')->distinct()->pluck('school_id');

        foreach ($schools as $schoolId) {
            DB::transaction(fn () => $this->convert((int) $schoolId));
        }
    }

    /** No way back: the old tree is gone from the code. Nothing here lost data. */
    public function down(): void {}

    private function convert(int $schoolId): void
    {
        $now = Carbon::now();
        $groups = fn () => DB::table('account_groups')->where('school_id', $schoolId);

        // Run again on a schema that already has accounts companies (2026_11_18):
        // what it adds belongs to the school's default company.
        $company = Schema::hasColumn('account_groups', 'company_id')
            ? ['company_id' => DB::table('account_companies')->where('school_id', $schoolId)->where('is_default', true)->value('id')]
            : [];
        $id = fn (string $key): ?int => ($v = $groups()->where('system_key', $key)->value('id')) === null ? null : (int) $v;

        // 1 + 2 + 3: every group of the tree, in its place.
        $order = 0;
        foreach (self::GROUPS as $key => [$name, $nature, $parentKey, $gross, $isTally]) {
            $order += 10;
            $parentId = $parentKey === null ? null : $id($parentKey);
            $row = $groups()->where('system_key', $key)->first(['id', 'name']);

            // A school group's name is the school's; a Tally group's is Tally's.
            $wanted = ($row === null || $isTally) ? $name : (string) $row->name;
            $this->freeGroupName($schoolId, $wanted, $row === null ? null : (int) $row->id, $now);

            $values = [
                'parent_id' => $parentId,
                'name' => $wanted,
                'tally_name' => $isTally ? $name : null,
                'nature' => $nature,
                'affects_gross' => $gross,
                'is_system' => true,
                'is_primary' => $isTally,
                'sort_order' => $order,
            ];

            if ($row === null) {
                DB::table('account_groups')->insert($values + $company + ['school_id' => $schoolId, 'system_key' => $key, 'alive' => 1, 'created_at' => $now, 'updated_at' => $now]);

                continue;
            }

            // Written only when something differs, so a second run changes nothing.
            $flat = fn (array $a) => array_map(fn ($v) => is_bool($v) ? (string) (int) $v : (string) $v, $a);
            $current = (array) $groups()->where('id', $row->id)->first(array_keys($values));
            if (array_diff_assoc($flat($values), $flat($current)) !== []) {
                DB::table('account_groups')->where('id', $row->id)->update($values + ['updated_at' => $now]);
            }
        }

        // 4: what the school made in the old top-level groups, removed rows too.
        foreach (self::OLD_ROOTS as $oldKey => $newKey) {
            $old = $id($oldKey);
            $new = $id($newKey);
            if ($old === null || $new === null) {
                continue;
            }

            DB::table('account_groups')->where('school_id', $schoolId)->where('parent_id', $old)->whereNull('system_key')
                ->update(['parent_id' => $new, 'updated_at' => $now]);
            DB::table('ledgers')->where('school_id', $schoolId)->where('account_group_id', $old)
                ->update(['account_group_id' => $new, 'updated_at' => $now]);
        }

        // A school's own group takes affects_gross from the group it sits in
        // (a group under Fee income is gross income). Three levels deep is
        // more than any chart has; each pass settles one more level.
        for ($pass = 0; $pass < 3; $pass++) {
            foreach ($groups()->whereNull('system_key')->whereNotNull('parent_id')->get(['id', 'parent_id', 'affects_gross']) as $own) {
                $gross = (bool) DB::table('account_groups')->where('id', $own->parent_id)->value('affects_gross');
                if ((bool) $own->affects_gross !== $gross) {
                    DB::table('account_groups')->where('id', $own->id)->update(['affects_gross' => $gross, 'updated_at' => $now]);
                }
            }
        }

        // 5: system ledgers still where the installer put them.
        foreach (self::LEDGER_MOVES as $ledgerKey => [$fromKey, $toKey]) {
            $from = $id($fromKey);
            $to = $id($toKey);
            if ($from === null || $to === null) {
                continue;
            }

            DB::table('ledgers')->where('school_id', $schoolId)->where('system_key', $ledgerKey)->where('account_group_id', $from)
                ->update(['account_group_id' => $to, 'updated_at' => $now]);
        }

        // 6: the new ledgers. One the school removed stays removed.
        foreach (self::NEW_LEDGERS as $ledgerKey => [$name, $groupKey]) {
            $groupId = $id($groupKey);
            if ($groupId === null || DB::table('ledgers')->where('school_id', $schoolId)->where('system_key', $ledgerKey)->exists()) {
                continue;
            }

            DB::table('ledgers')->insert($company + [
                'school_id' => $schoolId,
                'account_group_id' => $groupId,
                'name' => $this->freeLedgerName($schoolId, $name),
                'kind' => 'general',
                'system_key' => $ledgerKey,
                'is_active' => true,
                'alive' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 7: the old top-level groups go once nothing points at them.
        foreach (array_keys(self::OLD_ROOTS) as $oldKey) {
            $old = $id($oldKey);
            if ($old === null) {
                continue;
            }

            $used = DB::table('ledgers')->where('account_group_id', $old)->exists()
                || DB::table('account_groups')->where('parent_id', $old)->exists();

            if (! $used) {
                DB::table('account_groups')->where('id', $old)->whereNull('deleted_at')
                    ->update(['deleted_at' => $now, 'alive' => null, 'updated_at' => $now]);
            }
        }
    }

    /**
     * Make `$name` free for group `$ownId` (null: a group about to be added):
     * any other live group holding it - one the school made, or a sub-group
     * the school renamed to, say, "Sundry Debtors" - is renamed
     * "Sundry Debtors (old)". Nothing in it moves.
     */
    private function freeGroupName(int $schoolId, string $name, ?int $ownId, Carbon $now): void
    {
        $clash = DB::table('account_groups')
            ->where('school_id', $schoolId)
            ->where('name', $name)
            ->whereNotNull('alive')
            ->when($ownId !== null, fn ($q) => $q->where('id', '!=', $ownId))
            ->first(['id']);

        if ($clash === null) {
            return;
        }

        $candidate = $name.' (old)';
        $n = 1;
        while (DB::table('account_groups')->where('school_id', $schoolId)->where('name', $candidate)->whereNotNull('alive')->exists()) {
            $candidate = $name.' (old '.++$n.')';
        }

        DB::table('account_groups')->where('id', $clash->id)->update(['name' => $candidate, 'updated_at' => $now]);
    }

    /** The name itself, or "Name (2)" when a live ledger already has it. */
    private function freeLedgerName(int $schoolId, string $name): string
    {
        $candidate = $name;
        $n = 1;

        while (DB::table('ledgers')->where('school_id', $schoolId)->where('name', $candidate)->whereNotNull('alive')->exists()) {
            $candidate = $name.' ('.++$n.')';
        }

        return $candidate;
    }
};
