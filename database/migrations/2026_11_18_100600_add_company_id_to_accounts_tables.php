<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * company_id on every accounts table (plan §3.2, contract §1): added
 * nullable, every existing row given its school's default company, then made
 * NOT NULL with a foreign key. No amount is touched.
 *
 * Resumable table by table (MySQL cannot roll DDL back): each step checks
 * whether it is already done.
 */
return new class extends Migration
{
    /** Every table behind ACCOUNTS_MODELS (tests/Feature/Accounts/AccountsScopingTest.php). */
    public const TABLES = [
        'financial_years', 'account_periods', 'account_settings', 'account_groups', 'ledgers',
        'payment_mode_ledgers', 'vouchers', 'voucher_lines', 'voucher_edit_logs', 'vendor_profiles',
        'open_items', 'open_item_settlements', 'budgets', 'fixed_assets', 'fixed_asset_depreciations',
        'donations', 'recurring_expenses', 'cash_closings', 'cheques', 'bank_statement_lines',
        'bank_clearances', 'analysis_views',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $this->addTo($table);
        }
    }

    private function addTo(string $table): void
    {
        if (! Schema::hasColumn($table, 'company_id')) {
            Schema::table($table, function (Blueprint $t) {
                $t->unsignedBigInteger('company_id')->nullable()->after('school_id');
            });
        }

        // Every row so far is its school's default company's.
        DB::statement("UPDATE `{$table}` t
            JOIN account_companies c ON c.school_id = t.school_id AND c.is_default = 1 AND c.deleted_at IS NULL
            SET t.company_id = c.id
            WHERE t.company_id IS NULL");

        $nullable = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('COLUMN_NAME', 'company_id')
            ->value('IS_NULLABLE') === 'YES';

        if ($nullable) {
            $left = DB::table($table)->whereNull('company_id')->count();
            if ($left > 0) {
                throw new RuntimeException("{$table}: {$left} rows have no default company to go to. Every school needs its default company first (2026_11_18_100500).");
            }

            DB::statement("ALTER TABLE `{$table}` MODIFY `company_id` BIGINT UNSIGNED NOT NULL");
        }

        $fk = "fk_{$table}_company";
        $hasFk = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $fk)
            ->exists();

        if (! $hasFk) {
            Schema::table($table, function (Blueprint $t) use ($fk) {
                $t->foreign('company_id', $fk)->references('id')->on('account_companies');
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            if (! Schema::hasColumn($table, 'company_id')) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropForeign("fk_{$table}_company");
                $t->dropColumn('company_id');
            });
        }
    }
};
