<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One line of an order to a shop (M19-09): which size, how many in the unit
 * ordered (`factor` to the item's own unit, kept as it was that day, and
 * `base_qty` = qty x factor), at what rate per that unit, and how many of
 * it came so far (`qty_received`, in the same unit as qty).
 *
 * qty_received is worked out again from the posted Stock in entries made
 * against the order (PurchaseOrderService::syncReceived), so a Stock in
 * that is corrected later takes its pieces off again.
 *
 * Lines are replaced while the order is a draft (or refused); after that
 * they never change, except qty_received.
 *
 * Resumable: the table is created only if missing, the CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('purchase_order_lines')) {
            Schema::create('purchase_order_lines', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
                $table->foreignId('item_variant_id')->constrained('item_variants')->restrictOnDelete();
                $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
                $table->decimal('qty', 12, 3);
                $table->decimal('factor', 12, 3)->default(1);
                $table->decimal('base_qty', 12, 3);
                $table->decimal('rate', 12, 2)->default(0);
                $table->decimal('amount', 12, 2)->default(0);
                $table->decimal('qty_received', 12, 3)->default(0);
                $table->string('notes', 200)->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['school_id', 'item_variant_id'], 'idx_purchase_order_lines_variant');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'purchase_order_lines')
            ->where('CONSTRAINT_NAME', 'chk_purchase_order_lines_qty')
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE purchase_order_lines ADD CONSTRAINT chk_purchase_order_lines_qty CHECK (qty > 0 AND base_qty > 0 AND factor > 0 AND rate >= 0 AND amount >= 0 AND qty_received >= 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_lines');
    }
};
