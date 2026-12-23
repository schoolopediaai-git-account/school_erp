<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How much of each item size each store holds now, and what it is worth
 * (inventory-module.md §11.3). A cache of stock_movements, kept in step
 * inside the same transaction as every movement and rebuildable from them at
 * any time (`php artisan inventory:rebuild-balances`).
 *
 * The row is also the lock: StockService takes it FOR UPDATE before moving
 * stock, so two people issuing the last ten copies at once cannot both
 * succeed. `qty >= 0` is the database's own refusal of negative stock.
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_balances')) {
            Schema::create('stock_balances', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->foreignId('item_variant_id')->constrained('item_variants')->restrictOnDelete();
                $table->decimal('qty', 12, 3)->default(0);
                $table->decimal('avg_cost', 12, 4)->default(0);
                $table->decimal('value', 12, 2)->default(0);
                $table->date('last_moved_on')->nullable();
                $table->timestamps();

                $table->unique(['store_id', 'item_variant_id'], 'uq_stock_balances_store_variant');
                $table->index(['school_id', 'item_variant_id'], 'idx_stock_balances_variant');
            });
        }

        $this->check('chk_stock_balances_qty', 'qty >= 0 AND avg_cost >= 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_balances');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'stock_balances')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE stock_balances ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};
