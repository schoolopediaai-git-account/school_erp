<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Donations received (M10-27): what a receipt voucher has no column for -
 * the donor's PAN and address, the purpose, whether an 80G receipt was
 * given, and the donation receipt's own number (DON/2026-27/0001). The money
 * is the voucher's; this row never holds an amount of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('donations')) {
            return;
        }

        Schema::create('donations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('voucher_id')->constrained('vouchers');
            $table->string('receipt_no', 30);
            $table->string('donor_name', 150);
            $table->string('donor_pan', 10)->nullable();
            $table->string('donor_address', 300)->nullable();
            $table->string('purpose', 200)->nullable();
            $table->boolean('is_80g')->default(false);
            // Copied onto the row so a reprint reads as the first print did.
            $table->string('registration_80g', 60)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'receipt_no'], 'uq_donations_receipt_no');
            $table->unique(['voucher_id'], 'uq_donations_voucher');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donations');
    }
};
