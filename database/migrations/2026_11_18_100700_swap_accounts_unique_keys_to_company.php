<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every unique key of the accounts tables that started with school_id now
 * starts with company_id (contract §1): two companies of one school each
 * have their own "Cash", their own RV/2026-27/0001, their own 2026-27.
 *
 * Resumable: the new key is made first, then the old one dropped - each
 * only if not already done. Dropping the old key never leaves school_id's
 * foreign key without an index (a plain one is made first when needed).
 */
return new class extends Migration
{
    /** table => [old key, new key, columns after company_id] */
    private const KEYS = [
        ['account_groups', 'uq_account_group_key', 'uq_account_group_key_co', ['system_key']],
        ['account_groups', 'uq_account_group_name_alive', 'uq_account_group_name_alive_co', ['name', 'alive']],
        ['account_periods', 'uq_account_period', 'uq_account_period_co', ['month_start']],
        ['account_settings', 'account_settings_school_id_unique', 'uq_account_settings_co', []],
        ['analysis_views', 'uq_analysis_views_name', 'uq_analysis_views_name_co', ['user_id', 'name']],
        ['budgets', 'uq_budgets_year_ledger', 'uq_budgets_year_ledger_co', ['financial_year_id', 'ledger_id']],
        ['cash_closings', 'uq_cash_closings_day', 'uq_cash_closings_day_co', ['ledger_id', 'closing_date']],
        ['cheques', 'uq_cheques_fee_receipt', 'uq_cheques_fee_receipt_co', ['fee_receipt_id']],
        ['donations', 'uq_donations_receipt_no', 'uq_donations_receipt_no_co', ['receipt_no']],
        ['financial_years', 'uq_financial_year', 'uq_financial_year_co', ['starts_on']],
        ['fixed_assets', 'uq_fixed_assets_tag', 'uq_fixed_assets_tag_co', ['asset_tag']],
        ['ledgers', 'uq_ledger_key', 'uq_ledger_key_co', ['system_key']],
        ['ledgers', 'uq_ledger_name_alive', 'uq_ledger_name_alive_co', ['name', 'alive']],
        ['payment_mode_ledgers', 'uq_payment_mode_ledger', 'uq_payment_mode_ledger_co', ['lookup_id']],
        ['vouchers', 'uq_voucher_number_rev', 'uq_voucher_number_rev_co', ['number', 'revision']],
        ['vouchers', 'uq_voucher_source', 'uq_voucher_source_co', ['source_key']],
    ];

    public function up(): void
    {
        foreach (self::KEYS as [$table, $old, $new, $columns]) {
            if (! $this->hasIndex($table, $new)) {
                $cols = implode(', ', array_map(fn ($c) => "`{$c}`", ['company_id', ...$columns]));
                DB::statement("ALTER TABLE `{$table}` ADD UNIQUE KEY `{$new}` ({$cols})");
            }

            if ($this->hasIndex($table, $old)) {
                $this->keepSchoolIndex($table, $old);
                DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$old}`");
            }
        }

        // The ledger statement and every balance read: one company's lines of one ledger by date.
        if (! $this->hasIndex('voucher_lines', 'idx_voucher_lines_company_ledger')) {
            DB::statement('ALTER TABLE `voucher_lines` ADD INDEX `idx_voucher_lines_company_ledger` (`company_id`, `ledger_id`, `voucher_date`)');
        }
    }

    public function down(): void
    {
        // The company foreign keys (2026_11_18_100600) lean on the company
        // indexes below: MariaDB silently drops a foreign key's own index once a
        // usable one exists. Give each table a plain company_id index first, or
        // dropping the company keys fails with error 1553. Rolling back
        // 2026_11_18_100600 drops the column, and with it this index.
        foreach (array_unique(['voucher_lines', ...array_column(self::KEYS, 0)]) as $table) {
            if (Schema::hasColumn($table, 'company_id') && ! $this->hasIndex($table, "idx_{$table}_company")) {
                DB::statement("ALTER TABLE `{$table}` ADD INDEX `idx_{$table}_company` (`company_id`)");
            }
        }

        if ($this->hasIndex('voucher_lines', 'idx_voucher_lines_company_ledger')) {
            DB::statement('ALTER TABLE `voucher_lines` DROP INDEX `idx_voucher_lines_company_ledger`');
        }

        foreach (array_reverse(self::KEYS) as [$table, $old, $new, $columns]) {
            if (! $this->hasIndex($table, $old)) {
                $cols = implode(', ', array_map(fn ($c) => "`{$c}`", ['school_id', ...$columns]));
                DB::statement("ALTER TABLE `{$table}` ADD UNIQUE KEY `{$old}` ({$cols})");
            }

            if ($this->hasIndex($table, $new)) {
                DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$new}`");
            }
        }
    }

    private function hasIndex(string $table, string $index): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $index)
            ->exists();
    }

    /**
     * school_id keeps a foreign key, which needs an index starting with it:
     * when the key about to be dropped is the only one, add a plain one.
     */
    private function keepSchoolIndex(string $table, string $dropping): void
    {
        $other = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('SEQ_IN_INDEX', 1)
            ->where('COLUMN_NAME', 'school_id')
            ->where('INDEX_NAME', '!=', $dropping)
            ->exists();

        if (! $other) {
            DB::statement("ALTER TABLE `{$table}` ADD INDEX `idx_{$table}_school` (`school_id`)");
        }
    }
};
