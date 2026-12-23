<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The head of every stock entry (inventory-module.md §11.3): what kind it is,
 * its number (IN/2026-27/0012), date, store, and who it came from or went to.
 *
 * **Never edited after posting** (§9). A mistake is put right by a reversal
 * entry (`type` = reversal, `reversal_of_id` -> the original) and the
 * original is marked `reversed` with `reversed_by_id` set - both stay on the
 * record. Only those status columns and the approval columns ever change;
 * the model refuses anything else (App\Models\Inventory\StockEntry).
 *
 * `type` lists the kinds of later phases too (sale, return, writeoff,
 * adjustment), so they need no change to this table when they land.
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_entries')) {
            Schema::create('stock_entries', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('type', 12);
                $table->string('status', 10)->default('posted');
                // IN/2026-27/0012
                $table->string('number', 40);
                $table->date('entry_date');
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                // Transfers only: where the stock went.
                $table->foreignId('to_store_id')->nullable()->constrained('stores')->restrictOnDelete();
                // Received from: an Accounts vendor ledger (no vendor table of our own).
                $table->foreignId('vendor_ledger_id')->nullable()->constrained('ledgers')->restrictOnDelete();
                $table->string('bill_no', 40)->nullable();
                $table->date('bill_date')->nullable();
                // Issued to: a department (the staff `department` list), a member of staff, a student.
                $table->foreignId('department_id')->nullable()->constrained('lookups')->restrictOnDelete();
                $table->foreignId('staff_id')->nullable()->constrained('staff')->restrictOnDelete();
                $table->foreignId('student_id')->nullable()->constrained('students')->restrictOnDelete();
                // The bill's photo or PDF, on the private disk (Support\Files\Attachment).
                $table->string('attachment_disk', 20)->nullable();
                $table->string('attachment_path')->nullable();
                $table->string('attachment_name', 250)->nullable();
                $table->string('attachment_mime', 100)->nullable();
                $table->unsignedInteger('attachment_bytes')->nullable();
                $table->decimal('total_amount', 12, 2)->default(0);
                $table->string('notes', 500)->nullable();
                // The entry this one reverses, and on the original the reversal that undid it.
                $table->foreignId('reversal_of_id')->nullable()->unique('uq_stock_entries_reversal_of')->constrained('stock_entries')->restrictOnDelete();
                $table->foreignId('reversed_by_id')->nullable()->constrained('stock_entries')->restrictOnDelete();
                $table->string('reversal_reason', 300)->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['school_id', 'number'], 'uq_stock_entries_number');
                $table->index(['school_id', 'entry_date', 'type'], 'idx_stock_entries_date');
                $table->index(['school_id', 'store_id', 'entry_date'], 'idx_stock_entries_store');
            });
        }

        $this->check('chk_stock_entries_type', "type IN ('opening','receive','issue','transfer','sale','return','writeoff','adjustment','reversal')");
        $this->check('chk_stock_entries_status', "status IN ('pending','posted','reversed','rejected')");
        $this->check('chk_stock_entries_transfer', "(type = 'transfer') = (to_store_id IS NOT NULL) OR type = 'reversal'");
        $this->check('chk_stock_entries_total', 'total_amount >= 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_entries');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'stock_entries')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE stock_entries ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};
