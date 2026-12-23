<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The company split of each line of a paid salary sheet, as it stood the
 * day the sheet was paid (multi-company plan §5.5). Written once by
 * PayrollRunService::pay(); everything after - the vouchers, a held salary
 * paid later, PF/ESI/PT/TDS deposits, a reversal - reads this snapshot, so
 * changing a person's split later never moves a month already paid.
 *
 * A sheet paid before multi-company has no rows: it is wholly in the
 * default company, as it was posted.
 */
return new class extends Migration
{
    private const CHECK = 'chk_payroll_line_company_shares_percent';

    public function up(): void
    {
        if (! Schema::hasTable('payroll_line_company_shares')) {
            Schema::create('payroll_line_company_shares', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('run_id')->constrained('payroll_runs')->cascadeOnDelete();
                $table->foreignId('line_id')->constrained('payroll_lines')->cascadeOnDelete();
                $table->foreignId('company_id')->constrained('account_companies')->restrictOnDelete();
                $table->decimal('percent', 5, 2);
                $table->dateTime('created_at', 3)->nullable();
                $table->dateTime('updated_at', 3)->nullable();

                $table->unique(['line_id', 'company_id'], 'uq_payroll_line_company_shares');
                $table->index(['school_id', 'run_id'], 'idx_payroll_line_company_shares_run');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'payroll_line_company_shares')
            ->where('CONSTRAINT_NAME', self::CHECK)
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE payroll_line_company_shares ADD CONSTRAINT '.self::CHECK.' CHECK (percent > 0 AND percent <= 100)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_line_company_shares');
    }
};
