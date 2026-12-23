<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Words in a ledger's name that say which group it belongs in
 * (docs/design/accounts-tally-plan.md §3.1 use 4, M10-61): type "Office
 * rent" on Add ledger and Running expenses (under Indirect Expenses) is
 * suggested. From Tally's common ledger heads, the ones a school has.
 *
 * Not per school - the same words mean the same thing everywhere. A row
 * names the group by its system_key, so a school that renamed "Running
 * expenses" still gets it suggested. The longest matching phrase wins:
 * "rent received" is income though "rent" is an expense.
 *
 * Idempotent (insertOrIgnore on the phrase). The live server gets the same
 * rows from docs/design/accounts-tally-update.sql.
 */
return new class extends Migration
{
    /** @var array<string, string> phrase => account_groups.system_key */
    public const HINTS = [
        // Indirect Expenses, by the school's sub-group
        'salary' => 'staff_expenses',
        'salaries' => 'staff_expenses',
        'wages' => 'staff_expenses',
        'bonus' => 'staff_expenses',
        'staff welfare' => 'staff_expenses',
        'pf contribution' => 'staff_expenses',
        'esi contribution' => 'staff_expenses',
        'gratuity' => 'staff_expenses',
        'rent' => 'running_expenses',
        'electricity' => 'running_expenses',
        'water' => 'running_expenses',
        'telephone' => 'running_expenses',
        'phone' => 'running_expenses',
        'mobile' => 'running_expenses',
        'internet' => 'running_expenses',
        'repairs' => 'running_expenses',
        'repair' => 'running_expenses',
        'maintenance' => 'running_expenses',
        'housekeeping' => 'running_expenses',
        'cleaning' => 'running_expenses',
        'security' => 'running_expenses',
        'printing' => 'running_expenses',
        'stationery' => 'running_expenses',
        'generator' => 'running_expenses',
        'examination' => 'academic_expenses',
        'exam' => 'academic_expenses',
        'sports' => 'academic_expenses',
        'annual function' => 'academic_expenses',
        'function' => 'academic_expenses',
        'lab consumables' => 'academic_expenses',
        'library' => 'academic_expenses',
        'teaching aids' => 'academic_expenses',
        'diesel' => 'transport_expenses',
        'petrol' => 'transport_expenses',
        'fuel' => 'transport_expenses',
        'vehicle repairs' => 'transport_expenses',
        'vehicle repair' => 'transport_expenses',
        'vehicle insurance' => 'transport_expenses',
        'vehicle maintenance' => 'transport_expenses',
        'bus repair' => 'transport_expenses',
        'toll' => 'transport_expenses',
        'audit fee' => 'admin_expenses',
        'audit fees' => 'admin_expenses',
        'legal' => 'admin_expenses',
        'professional fees' => 'admin_expenses',
        'consultancy' => 'admin_expenses',
        'bank charges' => 'admin_expenses',
        'advertisement' => 'admin_expenses',
        'advertising' => 'admin_expenses',
        'depreciation' => 'admin_expenses',
        'insurance' => 'admin_expenses',
        'postage' => 'admin_expenses',
        'courier' => 'admin_expenses',
        'travelling' => 'admin_expenses',
        'conveyance' => 'admin_expenses',
        'software' => 'admin_expenses',
        'amc' => 'admin_expenses',
        'concession' => 'admin_expenses',
        'waived' => 'admin_expenses',
        'waiver' => 'admin_expenses',
        'office expenses' => 'admin_expenses',
        'stores consumed' => 'store_expenses',
        'stock written off' => 'store_expenses',
        'interest paid' => 'tally_indirect_expenses',
        'interest on loan' => 'tally_indirect_expenses',

        // Direct Expenses, Purchase Accounts
        'cost of goods sold' => 'tally_direct_expenses',
        'cost of store goods' => 'tally_direct_expenses',
        'purchase' => 'tally_purchase_accounts',
        'purchases' => 'tally_purchase_accounts',

        // Incomes
        'fee' => 'fee_income',
        'fees' => 'fee_income',
        'tuition' => 'fee_income',
        'admission fee' => 'fee_income',
        'late fee' => 'other_income',
        'late fine' => 'other_income',
        'fine' => 'other_income',
        'form sale' => 'other_income',
        'interest received' => 'other_income',
        'bank interest' => 'other_income',
        'interest on fd' => 'other_income',
        'donation' => 'other_income',
        'donations' => 'other_income',
        'rent received' => 'other_income',
        'scrap' => 'other_income',
        'commission received' => 'other_income',
        'discount received' => 'other_income',
        'misc income' => 'other_income',
        'miscellaneous income' => 'other_income',
        'sale' => 'store_sales',
        'sales' => 'store_sales',
        'uniform' => 'store_sales',
        'book sale' => 'store_sales',

        // Fixed Assets, Investments
        'building' => 'fixed_assets',
        'land' => 'fixed_assets',
        'furniture' => 'fixed_assets',
        'fixtures' => 'fixed_assets',
        'computer' => 'fixed_assets',
        'computers' => 'fixed_assets',
        'laptop' => 'fixed_assets',
        'printer' => 'fixed_assets',
        'projector' => 'fixed_assets',
        'smart class' => 'fixed_assets',
        'lab equipment' => 'fixed_assets',
        'equipment' => 'fixed_assets',
        'machinery' => 'fixed_assets',
        'vehicle' => 'fixed_assets',
        'vehicles' => 'fixed_assets',
        'fixed deposit' => 'tally_investments',
        'fd' => 'tally_investments',
        'investment' => 'tally_investments',

        // Current Assets
        'cash' => 'cash_in_hand',
        'petty cash' => 'cash_in_hand',
        'bank' => 'bank_accounts',
        'current account' => 'bank_accounts',
        'savings account' => 'bank_accounts',
        'deposit' => 'tally_deposits_asset',
        'security deposit' => 'tally_deposits_asset',
        'advance' => 'tally_loans_advances',
        'advances' => 'tally_loans_advances',
        'staff advance' => 'tally_loans_advances',
        'loan to' => 'tally_loans_advances',
        'prepaid' => 'tally_loans_advances',
        'tds receivable' => 'tally_loans_advances',
        'stock' => 'tally_stock_in_hand',
        'inventory' => 'tally_stock_in_hand',
        'closing stock' => 'tally_stock_in_hand',
        'receivable' => 'tally_sundry_debtors',
        'debtor' => 'tally_sundry_debtors',
        'debtors' => 'tally_sundry_debtors',

        // Liabilities
        'fees received in advance' => 'current_liabilities',
        'advance fee' => 'current_liabilities',
        'caution money' => 'current_liabilities',
        'payable' => 'current_liabilities',
        'outstanding' => 'tally_provisions',
        'provision' => 'tally_provisions',
        'salary payable' => 'tally_provisions',
        'audit fees payable' => 'tally_provisions',
        'tds' => 'tally_duties_taxes',
        'tds payable' => 'tally_duties_taxes',
        'pf payable' => 'tally_duties_taxes',
        'esi payable' => 'tally_duties_taxes',
        'professional tax' => 'tally_duties_taxes',
        'gst' => 'tally_duties_taxes',
        'cgst' => 'tally_duties_taxes',
        'sgst' => 'tally_duties_taxes',
        'igst' => 'tally_duties_taxes',
        'creditor' => 'vendors',
        'creditors' => 'vendors',
        'supplier' => 'vendors',
        'vendor' => 'vendors',
        'advance to vendor' => 'tally_loans_advances',
        'loan' => 'tally_secured_loans',
        'bank loan' => 'tally_secured_loans',
        'term loan' => 'tally_secured_loans',
        'vehicle loan' => 'tally_secured_loans',
        'building loan' => 'tally_secured_loans',
        'unsecured loan' => 'tally_unsecured_loans',
        'loan from' => 'tally_unsecured_loans',
        'overdraft' => 'tally_bank_od',
        'bank od' => 'tally_bank_od',
        'cash credit' => 'tally_bank_od',
        'suspense' => 'tally_suspense',

        // Capital Account
        'capital' => 'funds',
        'fund' => 'funds',
        'corpus' => 'funds',
        'reserve' => 'tally_reserves_surplus',
        'surplus' => 'tally_reserves_surplus',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('ledger_group_hints')) {
            Schema::create('ledger_group_hints', function (Blueprint $table) {
                $table->id();
                // Lower case, single spaces: "rent received".
                $table->string('phrase', 60)->unique();
                $table->string('group_key', 60);
                $table->timestamps();
            });
        }

        $now = Carbon::now();
        DB::table('ledger_group_hints')->insertOrIgnore(array_map(
            fn (string $phrase, string $key) => ['phrase' => $phrase, 'group_key' => $key, 'created_at' => $now, 'updated_at' => $now],
            array_keys(self::HINTS),
            self::HINTS,
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_group_hints');
    }
};
