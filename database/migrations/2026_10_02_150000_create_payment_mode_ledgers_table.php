<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which ledger a payment mode lands in (M10-15): Cash -> Cash, UPI -> the
 * school's UPI bank account. A mode with no row falls back to a default
 * (ChartOfAccountsService::ledgerForPaymentMode).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_mode_ledgers')) {
            return;
        }

        Schema::create('payment_mode_ledgers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            // A payment_mode row of lookups.
            $table->foreignId('lookup_id')->constrained('lookups')->cascadeOnDelete();
            $table->foreignId('ledger_id')->constrained();
            $table->timestamps();

            $table->unique(['school_id', 'lookup_id'], 'uq_payment_mode_ledger');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_mode_ledgers');
    }
};
