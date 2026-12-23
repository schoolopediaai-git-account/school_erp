<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which bank ledger lines the bank has passed, and on what date (M10-23).
 *
 * Kept beside voucher_lines, never on them (voucher lines are append-only).
 * A row here means "cleared on"; removing it un-clears the line - a
 * reconciliation mark, not money.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bank_clearances')) {
            Schema::create('bank_clearances', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('voucher_line_id')->unique('uq_bank_clearances_line')->constrained('voucher_lines');
                $table->date('cleared_on');
                $table->foreignId('statement_line_id')->nullable()->constrained('bank_statement_lines')->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users');
                $table->dateTime('created_at', 3)->nullable();
                $table->dateTime('updated_at', 3)->nullable();

                $table->index(['school_id', 'cleared_on'], 'idx_bank_clearances_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_clearances');
    }
};
