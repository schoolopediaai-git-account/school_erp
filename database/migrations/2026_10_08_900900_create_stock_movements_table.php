<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **The real stock record** (inventory-module.md §11.3, ADR-009's rule for
 * stock). One row per store a line touched: +10 into a store, -3 out of one,
 * in the item's own unit, with the cost per unit at that moment and the
 * value moved.
 *
 * Append-only: never updated, never deleted - a mistake gets an opposite row
 * through a reversal entry. Stock in a store = SUM(qty) of its rows; its
 * value = SUM(value). stock_balances is only a fast copy of those sums.
 *
 * `unit_cost` keeps four decimals: an average of ₹20 and ₹22 over 3 pieces
 * is ₹20.6667, and rounding it to paise on every row would drift. `value`
 * is money and is decimal(12,2) like all money.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_movements')) {
            return;
        }

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained('item_variants')->restrictOnDelete();
            $table->foreignId('stock_entry_id')->constrained('stock_entries')->restrictOnDelete();
            $table->foreignId('stock_entry_line_id')->constrained('stock_entry_lines')->restrictOnDelete();
            $table->date('moved_on');
            // Signed, in the item's own unit: + in, - out.
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_cost', 12, 4)->default(0);
            // Signed like qty.
            $table->decimal('value', 12, 2)->default(0);
            $table->timestamp('created_at')->nullable();

            $table->index(['school_id', 'item_variant_id', 'store_id', 'moved_on'], 'idx_stock_movements_variant');
            $table->index(['stock_entry_id'], 'idx_stock_movements_entry');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
