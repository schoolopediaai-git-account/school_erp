<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change a receipt's payment mode (owner, 2026-11-20): "Change mode" on the
 * Receipts list of Collect fees - Online to Cash, or one bank account to
 * another. The receipt takes the new mode and its Accounts voucher is
 * altered (same number) so the money sits in the right cash / bank ledger.
 *
 * One row per change, never edited: what it was (from_*), what it became
 * (to_*), why, who and when. Fees -> Receipt mode changes lists them.
 * voucher_id is the altered voucher; null when the receipt had none.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fee_receipt_mode_changes')) {
            return;
        }

        Schema::create('fee_receipt_mode_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_receipt_id')->constrained()->cascadeOnDelete();

            $table->foreignId('from_mode_id')->nullable()->constrained('lookups')->nullOnDelete();
            $table->foreignId('from_deposit_ledger_id')->nullable()->constrained('ledgers')->nullOnDelete();
            $table->string('from_instrument_no', 60)->nullable();
            $table->date('from_instrument_date')->nullable();
            $table->foreignId('from_bank_id')->nullable()->constrained('lookups')->nullOnDelete();

            $table->foreignId('to_mode_id')->nullable()->constrained('lookups')->nullOnDelete();
            $table->foreignId('to_deposit_ledger_id')->nullable()->constrained('ledgers')->nullOnDelete();
            $table->string('to_instrument_no', 60)->nullable();
            $table->date('to_instrument_date')->nullable();
            $table->foreignId('to_bank_id')->nullable()->constrained('lookups')->nullOnDelete();

            $table->string('reason', 300);
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['school_id', 'created_at'], 'idx_fee_mode_change_date');
            $table->index('fee_receipt_id', 'idx_fee_mode_change_receipt');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_receipt_mode_changes');
    }
};
