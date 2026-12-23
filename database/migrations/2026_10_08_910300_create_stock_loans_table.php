<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Returnable things given out - who has what (inventory-module.md §5.4,
 * §11.3, M19-27). One row per Stock out line of a returnable item, opened
 * by StockService::issue(); "still to come back" is the open rows.
 *
 * `qty_out` and `qty_returned` are in the item's own unit. `unit_cost` is the
 * average cost the line went out at - what it comes back in at.
 *
 * status: open (some still out), closed (all back), lost (closed with the
 * rest never coming back - no stock moves, it already left the store),
 * cancelled (the Stock out was corrected away).
 *
 * The record of what moved stays in stock_entry_lines (each return line
 * names its loan); this row is the running position, kept in step inside
 * the same transactions.
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_loans')) {
            Schema::create('stock_loans', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('stock_entry_id')->constrained('stock_entries')->restrictOnDelete();
                $table->foreignId('stock_entry_line_id')->unique('uq_stock_loans_line')->constrained('stock_entry_lines')->restrictOnDelete();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->foreignId('item_variant_id')->constrained('item_variants')->restrictOnDelete();
                $table->foreignId('staff_id')->nullable()->constrained('staff')->restrictOnDelete();
                $table->foreignId('department_id')->nullable()->constrained('lookups')->restrictOnDelete();
                $table->date('issued_on');
                $table->date('due_back_date')->nullable();
                $table->decimal('qty_out', 12, 3);
                $table->decimal('qty_returned', 12, 3)->default(0);
                $table->decimal('unit_cost', 12, 4)->default(0);
                $table->string('status', 10)->default('open');
                $table->timestamp('closed_at')->nullable();
                $table->string('closed_note', 300)->nullable();
                $table->timestamps();

                $table->index(['school_id', 'status', 'due_back_date'], 'idx_stock_loans_open');
                $table->index(['school_id', 'staff_id'], 'idx_stock_loans_staff');
            });
        }

        $this->check('chk_stock_loans_qty', 'qty_out > 0 AND qty_returned >= 0 AND qty_returned <= qty_out');
        $this->check('chk_stock_loans_status', "status IN ('open','closed','lost','cancelled')");
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_loans');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'stock_loans')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE stock_loans ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};
