<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A vendor's details (M10-19): GSTIN, PAN, the TDS rate, contact.
 *
 * The vendor itself is a party ledger under the "Vendors" group - that is
 * what bills and payments post to. This row only carries what a ledger has
 * no column for, one per vendor ledger. Removed with the vendor (soft).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vendor_profiles')) {
            return;
        }

        Schema::create('vendor_profiles', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ledger_id')->unique('uq_vendor_profile_ledger')->constrained('ledgers');
            $table->string('phone', 15)->nullable();
            $table->string('email', 120)->nullable();
            $table->string('address', 300)->nullable();
            $table->string('gstin', 15)->nullable();
            $table->string('pan', 10)->nullable();
            // Deducted from a payment when the school deducts TDS; null = none.
            $table->decimal('tds_rate', 5, 2)->nullable();
            $table->string('notes', 500)->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['school_id'], 'idx_vendor_profiles_school');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_profiles');
    }
};
