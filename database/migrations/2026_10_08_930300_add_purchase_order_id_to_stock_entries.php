<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Stock in made against an order to a shop names the order (M19-09):
 * stock_entries.purchase_order_id. Set once when the entry is posted, never
 * changed. What came against an order is the posted Stock in entries that
 * name it.
 *
 * Resumable: the column only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stock_entries', 'purchase_order_id')) {
            Schema::table('stock_entries', function (Blueprint $table) {
                $table->foreignId('purchase_order_id')->nullable()->after('vendor_ledger_id')->constrained('purchase_orders')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('stock_entries', fn (Blueprint $table) => $table->dropConstrainedForeignId('purchase_order_id'));
    }
};
