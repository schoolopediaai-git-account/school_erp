<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a kit holds: Shirt x 2, Tie x 1 (inventory-module.md §11.2, M19-25).
 * An item, not a size - the size is picked when the kit is sold or handed
 * over. `qty` is in the item's own unit. One line per item per kit.
 *
 * Replaced as a whole when the kit is saved (InventoryKitService); nothing
 * posted points at a kit line, so that is safe.
 *
 * Resumable: the table is created only if missing, the CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('item_kit_lines')) {
            Schema::create('item_kit_lines', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('item_kit_id')->constrained('item_kits')->cascadeOnDelete();
                $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
                $table->decimal('qty', 12, 3);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['item_kit_id', 'item_id'], 'uq_item_kit_lines_item');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'item_kit_lines')
            ->where('CONSTRAINT_NAME', 'chk_item_kit_lines_qty')
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE item_kit_lines ADD CONSTRAINT chk_item_kit_lines_qty CHECK (qty > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('item_kit_lines');
    }
};
