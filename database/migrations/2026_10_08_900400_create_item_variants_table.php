<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sizes of an item - School shirt 28, 30, 32 (inventory-module.md §11.2,
 * M19-18). **Stock is counted per variant.** An item without sizes has one
 * row with an empty `size`, its "default" variant, so every stock line points
 * at a variant and nothing has two ways to say "how many".
 *
 * `sale_rate` overrides the item's for one size (a size 36 blazer costs
 * more); empty means the item's.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('item_variants')) {
            return;
        }

        Schema::create('item_variants', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            // '' for the default (no size) variant.
            $table->string('size', 40)->default('');
            $table->boolean('is_default')->default(false);
            $table->decimal('sale_rate', 12, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedTinyInteger('alive')->nullable()->default(1);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['item_id', 'size', 'alive'], 'uq_item_variants_size_alive');
            $table->index(['school_id', 'item_id'], 'idx_item_variants_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_variants');
    }
};
