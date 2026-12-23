<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which cash or bank ledger each accounts company paid its part from, when
 * one payroll payment is split between companies (multi-company plan §5.5):
 *
 *   payroll_run      the sheet itself           (source_id = payroll_runs.id)
 *   payroll_release  a held salary paid later   (source_id = payroll_lines.id)
 *   statutory        a PF/ESI/PT/TDS deposit    (source_id = statutory_payments.id)
 *
 * One row per company involved, with that company's amount and, once
 * posted, its voucher. A payment in one company writes no rows - the single
 * ledger column on the source row (paid_through_ledger_id,
 * release_through_ledger_id, through_ledger_id) says it all, as before.
 * Append-only in use: a reversal cancels the vouchers, the rows stay.
 */
return new class extends Migration
{
    private const CHECKS = [
        'chk_payroll_company_payments_source' => "source_type IN ('payroll_run','payroll_release','statutory')",
        'chk_payroll_company_payments_amount' => 'amount >= 0',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('payroll_company_payments')) {
            Schema::create('payroll_company_payments', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('source_type', 20);
                $table->unsignedBigInteger('source_id');
                $table->foreignId('company_id')->constrained('account_companies')->restrictOnDelete();
                $table->foreignId('through_ledger_id')->constrained('ledgers')->restrictOnDelete();
                $table->decimal('amount', 12, 2);
                $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
                $table->dateTime('created_at', 3)->nullable();
                $table->dateTime('updated_at', 3)->nullable();

                $table->unique(['source_type', 'source_id', 'company_id'], 'uq_payroll_company_payments');
                $table->index('school_id', 'idx_payroll_company_payments_school');
            });
        }

        foreach (self::CHECKS as $name => $rule) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'payroll_company_payments')
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if (! $exists) {
                DB::statement("ALTER TABLE payroll_company_payments ADD CONSTRAINT {$name} CHECK ({$rule})");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_company_payments');
    }
};
