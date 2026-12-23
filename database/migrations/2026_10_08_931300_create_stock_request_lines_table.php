<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The items of a stock request (M19-31). `item_variant_id` is nullable: a
 * teacher may not know the size, and the store keeper chooses it when
 * giving. `qty` and `qty_given` are in the item's own unit; `qty_given` is
 * kept in step by StockRequestService::give() inside the same transaction
 * as the Stock out it makes.
 *
 * Resumable: the table is created only if missing, the CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_request_lines')) {
            Schema::create('stock_request_lines', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('stock_request_id')->constrained('stock_requests')->cascadeOnDelete();
                $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
                $table->foreignId('item_variant_id')->nullable()->constrained('item_variants')->restrictOnDelete();
                $table->decimal('qty', 12, 3);
                $table->decimal('qty_given', 12, 3)->default(0);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['school_id', 'item_id'], 'idx_stock_request_lines_item');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'stock_request_lines')
            ->where('CONSTRAINT_NAME', 'chk_stock_request_lines_qty')
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE stock_request_lines ADD CONSTRAINT chk_stock_request_lines_qty CHECK (qty > 0 AND qty_given >= 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_request_lines');
    }
};
