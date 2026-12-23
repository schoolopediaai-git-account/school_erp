<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Dena baaki" - what a student has paid for through fees and not yet been
 * given (inventory-module.md §5.9, §11.3, M19-34). One row per item of the
 * kit, made by the FeePaymentRecorded listener when a fee head linked to a
 * kit is paid; StockService::handOver() gives against it.
 *
 * `item_id` is the kit line's item - the size is picked at handover.
 * `item_variant_id` is the size noted for the child beforehand, when the
 * school notes one (it feeds "how much to order", M19-36); handover may
 * still give another size of the same item.
 *
 * `fee_head_id`, `fee_receipt_id` and `fee_receipt_no` are plain data copied
 * from the fee event - Fees owns those rows, inventory never reads them.
 *
 * status: open (some still to give), closed (all given), cancelled (the
 * receipt was cancelled, or the school cancelled it). `flag` marks a row
 * that needs a look - receipt_cancelled with things already given,
 * refunded after a refund to the student.
 *
 * `live` takes a cancelled row out of the unique key, so one kit is owed to
 * a child once per session per item, and a retried event adds nothing.
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_handover_dues')) {
            Schema::create('stock_handover_dues', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained()->restrictOnDelete();
                $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
                $table->foreignId('item_kit_id')->constrained('item_kits')->restrictOnDelete();
                $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
                $table->foreignId('item_variant_id')->nullable()->constrained('item_variants')->nullOnDelete();
                $table->decimal('qty_due', 12, 3);
                $table->decimal('qty_given', 12, 3)->default(0);
                // Plain data from the fee event (ADR-008).
                $table->unsignedBigInteger('fee_head_id')->nullable();
                $table->unsignedBigInteger('fee_receipt_id')->nullable();
                $table->string('fee_receipt_no', 40)->nullable();
                $table->string('status', 10)->default('open');
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancelled_reason', 300)->nullable();
                $table->string('flag', 20)->nullable();
                $table->timestamp('flagged_at')->nullable();
                $table->string('flag_note', 300)->nullable();
                $table->unsignedTinyInteger('live')->nullable()->storedAs("CASE WHEN status = 'cancelled' THEN NULL ELSE 1 END");
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['school_id', 'academic_session_id', 'student_id', 'item_kit_id', 'item_id', 'live'], 'uq_stock_handover_dues_live');
                $table->index(['school_id', 'status', 'item_id'], 'idx_stock_handover_dues_open');
                $table->index(['school_id', 'fee_receipt_id'], 'idx_stock_handover_dues_receipt');
            });
        }

        $this->check('chk_stock_handover_dues_qty', 'qty_due > 0 AND qty_given >= 0 AND qty_given <= qty_due');
        $this->check('chk_stock_handover_dues_status', "status IN ('open','closed','cancelled')");
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_handover_dues');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'stock_handover_dues')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE stock_handover_dues ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};
