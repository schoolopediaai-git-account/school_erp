<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An order to a shop (inventory-module.md §6, §11.4; M19-09) - on screen
 * "Order to a shop", never "PO" or "purchase order" (§2.1).
 *
 * status, in the order an order lives:
 *   draft          being written; may still change
 *   waiting        sent to be passed - its total is above the order limit
 *                  in inventory settings and the writer may not pass it
 *   refused        not passed (refused_*); may be changed and sent again
 *   passed         may go to the shop
 *   sent           handed / sent to the shop (sent_*)
 *   part_received  some of it came (Stock in against the order)
 *   received       all of it came
 *   cancelled      will not be bought, or no more is coming (cancelled_*)
 *
 * The number (ORD/2026-27/0001) is given when the order is first saved,
 * from DocumentNumberService, and never changes. Orders are never deleted.
 * Money decimal(12,2).
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('purchase_orders')) {
            Schema::create('purchase_orders', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('number', 30);
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->foreignId('vendor_ledger_id')->constrained('ledgers')->restrictOnDelete();
                $table->date('order_date');
                $table->date('expected_on')->nullable();
                $table->string('status', 14)->default('draft');
                $table->decimal('total_amount', 12, 2)->default(0);
                $table->string('notes', 500)->nullable();
                $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('refused_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('refused_at')->nullable();
                $table->string('refused_reason', 300)->nullable();
                $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('received_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason', 300)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['school_id', 'number'], 'uq_purchase_orders_number');
                $table->index(['school_id', 'status', 'order_date'], 'idx_purchase_orders_status');
                $table->index(['school_id', 'vendor_ledger_id'], 'idx_purchase_orders_vendor');
            });
        }

        $this->check('chk_purchase_orders_status', "status IN ('draft','waiting','refused','passed','sent','part_received','received','cancelled')");
        $this->check('chk_purchase_orders_total', 'total_amount >= 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'purchase_orders')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};
