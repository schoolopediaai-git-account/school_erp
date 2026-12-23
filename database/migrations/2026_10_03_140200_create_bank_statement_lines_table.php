<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bank statement lines (M10-23, plan §5.3), as uploaded from the bank's
 * CSV or Excel statement for one bank ledger.
 *
 * Amounts are the bank's side: `debit_amount` is a withdrawal (a credit to
 * the bank ledger in the books), `credit_amount` a deposit. `balance_amount`
 * is the statement's own running balance when the file has one - the BRS
 * reads the closing balance from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bank_statement_lines')) {
            Schema::create('bank_statement_lines', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('ledger_id')->constrained('ledgers');
                $table->date('txn_date');
                $table->string('description', 300)->nullable();
                $table->string('reference', 120)->nullable();
                $table->decimal('debit_amount', 12, 2)->default(0);
                $table->decimal('credit_amount', 12, 2)->default(0);
                $table->decimal('balance_amount', 14, 2)->nullable();
                $table->foreignId('matched_voucher_line_id')->nullable()->constrained('voucher_lines');
                $table->foreignId('imported_by')->nullable()->constrained('users');
                // One upload: a ULID shared by its lines.
                $table->string('batch', 30);
                $table->dateTime('created_at', 3)->nullable();
                $table->dateTime('updated_at', 3)->nullable();

                $table->index(['school_id', 'ledger_id', 'txn_date'], 'idx_statement_lines_date');
                $table->index(['school_id', 'batch'], 'idx_statement_lines_batch');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'bank_statement_lines')
            ->where('CONSTRAINT_NAME', 'chk_statement_line_side')
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE bank_statement_lines ADD CONSTRAINT chk_statement_line_side CHECK (debit_amount >= 0 AND credit_amount >= 0 AND ((debit_amount > 0 AND credit_amount = 0) OR (credit_amount > 0 AND debit_amount = 0)))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
    }
};
