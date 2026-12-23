<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The edit log of altered vouchers (M10-69, Tally plan §4.3 - the audit trail
 * TallyPrime's Edit Log keeps).
 *
 * One row per Alter: who, when, why, and the voucher before and after as
 * JSON (date, narration, party, every line with its ledger name and amount).
 * Names are copied, not joined, so the log reads the same after a ledger is
 * renamed. Append-only: the model refuses update and delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('voucher_edit_logs')) {
            return;
        }

        Schema::create('voucher_edit_logs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            // The voucher as altered (the new revision) ...
            $table->foreignId('voucher_id')->constrained('vouchers');
            // ... and the one it replaced, now cancelled.
            $table->foreignId('original_voucher_id')->constrained('vouchers');
            $table->string('number', 30);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 200)->nullable();
            $table->json('old_values');
            $table->json('new_values');
            $table->dateTime('created_at', 3)->nullable();

            $table->index(['school_id', 'number'], 'idx_voucher_edit_logs_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_edit_logs');
    }
};
