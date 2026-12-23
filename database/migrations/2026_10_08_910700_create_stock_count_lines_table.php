<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One item size in a stock count (inventory-module.md §5.6, §11.4):
 * `system_qty` is what the computer held when the count started (a
 * snapshot), `counted_qty` what was found on the shelf (NULL = not counted,
 * left as it is), `difference` = counted - system, in the item's own unit.
 * `reason` is why they differ, as typed.
 *
 * Resumable: the table is created only if missing, the CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_count_lines')) {
            Schema::create('stock_count_lines', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('stock_count_id')->constrained('stock_counts')->cascadeOnDelete();
                $table->foreignId('item_variant_id')->constrained('item_variants')->restrictOnDelete();
                $table->decimal('system_qty', 12, 3)->default(0);
                $table->decimal('counted_qty', 12, 3)->nullable();
                $table->decimal('difference', 12, 3)->nullable();
                $table->string('reason', 200)->nullable();
                $table->timestamps();

                $table->unique(['stock_count_id', 'item_variant_id'], 'uq_stock_count_lines_variant');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'stock_count_lines')
            ->where('CONSTRAINT_NAME', 'chk_stock_count_lines_qty')
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE stock_count_lines ADD CONSTRAINT chk_stock_count_lines_qty CHECK (counted_qty IS NULL OR counted_qty >= 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
    }
};
