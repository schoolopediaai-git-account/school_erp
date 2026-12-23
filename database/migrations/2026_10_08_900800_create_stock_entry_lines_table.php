<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The lines of a stock entry (inventory-module.md §11.3): which item size,
 * how many, at what rate. `qty` and `rate` are as typed, in the unit typed
 * (`unit_id`, e.g. Box); `factor` is that unit's size at the time, and
 * `base_qty` = qty x factor is what moved stock, in the item's own unit.
 *
 * Written once with its entry; never changed.
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_entry_lines')) {
            Schema::create('stock_entry_lines', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('stock_entry_id')->constrained('stock_entries')->restrictOnDelete();
                $table->foreignId('item_variant_id')->constrained('item_variants')->restrictOnDelete();
                $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
                $table->decimal('qty', 12, 3);
                $table->decimal('factor', 12, 3)->default(1);
                $table->decimal('base_qty', 12, 3);
                // Per unit typed. On an issue, the average cost at the time.
                $table->decimal('rate', 12, 2)->default(0);
                $table->decimal('amount', 12, 2)->default(0);
                // Returnable things given out: when they are due back.
                $table->date('due_back_date')->nullable();
                // Write-offs: the inventory_writeoff_reason list.
                $table->foreignId('reason_id')->nullable()->constrained('lookups')->restrictOnDelete();
                $table->string('notes', 200)->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['school_id', 'item_variant_id'], 'idx_stock_entry_lines_variant');
            });
        }

        $this->check('chk_stock_entry_lines_qty', 'qty > 0 AND base_qty > 0 AND factor > 0 AND rate >= 0 AND amount >= 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_entry_lines');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'stock_entry_lines')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE stock_entry_lines ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};
