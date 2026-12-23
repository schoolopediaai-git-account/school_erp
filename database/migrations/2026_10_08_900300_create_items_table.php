<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An inventory item - "Copy 100 page", "School shirt" (inventory-module.md
 * §4, §11.2). Only the name and unit are required. `unit_id` is the unit its
 * stock is kept in (a base unit). Stock itself is counted per size, on
 * item_variants, never here.
 *
 * `reorder_level` is in the item's unit: "tell me when chalk is under 10".
 * `is_returnable`: lab and sports things come back; chalk does not.
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('items')) {
            Schema::create('items', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('name', 150);
                // The school's own short code, searched like the name.
                $table->string('code', 30)->nullable();
                $table->foreignId('category_id')->nullable()->constrained('item_categories')->nullOnDelete();
                $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
                $table->decimal('purchase_rate', 12, 2)->nullable();
                $table->decimal('sale_rate', 12, 2)->nullable();
                $table->decimal('reorder_level', 12, 3)->nullable();
                $table->boolean('is_returnable')->default(false);
                $table->boolean('is_active')->default(true);
                $table->string('notes', 300)->nullable();
                $table->unsignedTinyInteger('alive')->nullable()->default(1);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['school_id', 'name', 'alive'], 'uq_items_name_alive');
                // A NULL code never collides in a unique key.
                $table->unique(['school_id', 'code', 'alive'], 'uq_items_code_alive');
                $table->index(['school_id', 'category_id'], 'idx_items_category');
            });
        }

        $this->check('chk_items_money', '(purchase_rate IS NULL OR purchase_rate >= 0) AND (sale_rate IS NULL OR sale_rate >= 0) AND (reorder_level IS NULL OR reorder_level >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('items');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'items')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE items ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};
