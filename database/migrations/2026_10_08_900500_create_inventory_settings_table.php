<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per school: how its inventory behaves (inventory-module.md §11.2,
 * M19-20). The defaults are the answers assumed for plan §13 until the
 * school says otherwise - it sells to students, may add a sale to fee dues,
 * keeps several stores, a write-off over ₹500 waits for the principal,
 * teachers do not raise requests yet, and the school sells uniforms itself.
 *
 * The prefixes make the entry numbers: IN/2026-27/0012. A change applies to
 * the next entry; numbers already given never change.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_settings')) {
            return;
        }

        Schema::create('inventory_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->unique('uq_inventory_settings_school')->constrained()->cascadeOnDelete();
            // A write-off (or a count difference) worth more than this waits for approval.
            $table->decimal('writeoff_approval_limit', 12, 2)->default(500);
            $table->boolean('sells_to_students')->default(true);
            $table->boolean('allow_sale_to_fee_dues')->default(true);
            $table->boolean('sells_uniforms')->default(true);
            $table->boolean('multiple_stores')->default(true);
            $table->boolean('staff_requests')->default(false);
            // A kit paid through fees is handed over only once paid in full.
            $table->boolean('handover_needs_full_payment')->default(true);
            $table->foreignId('default_store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->string('receive_prefix', 10)->default('IN');
            $table->string('issue_prefix', 10)->default('OUT');
            $table->string('transfer_prefix', 10)->default('TRF');
            $table->string('opening_prefix', 10)->default('OPN');
            $table->string('reversal_prefix', 10)->default('REV');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_settings');
    }
};
