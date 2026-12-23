<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The lines of a voucher (M10-03). Append-only: never updated, never deleted
 * (ADR-009) - the model refuses both.
 *
 * Each line is one-sided: a debit or a credit, the other zero. The voucher's
 * date and financial year are copied onto the line (they never change once
 * written), so a ledger's balance is one indexed SUM over this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('voucher_lines')) {
            Schema::create('voucher_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('voucher_id')->constrained();
                $table->foreignId('financial_year_id')->constrained();
                $table->date('voucher_date');
                $table->foreignId('ledger_id')->constrained();
                $table->decimal('debit_amount', 12, 2)->default(0);
                $table->decimal('credit_amount', 12, 2)->default(0);
                $table->string('narration', 200)->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                // created_at only: an append-only row is never updated.
                $table->dateTime('created_at', 3)->nullable();

                $table->index(['school_id', 'ledger_id', 'voucher_date'], 'idx_voucher_lines_ledger');
                $table->index(['school_id', 'voucher_date'], 'idx_voucher_lines_date');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'voucher_lines')
            ->where('CONSTRAINT_NAME', 'chk_voucher_line_one_side')
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE voucher_lines ADD CONSTRAINT chk_voucher_line_one_side CHECK (debit_amount >= 0 AND credit_amount >= 0 AND ((debit_amount > 0 AND credit_amount = 0) OR (credit_amount > 0 AND debit_amount = 0)))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_lines');
    }
};
