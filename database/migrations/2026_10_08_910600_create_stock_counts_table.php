<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A stock count - "Ginti karo" (inventory-module.md §5.6, §11.4, M19-12):
 * one store, counted on one day.
 *
 * status: draft (being counted), submitted (waiting for approval),
 * approved (the differences posted as one `adjustment` entry,
 * `stock_entry_id`), rejected (nothing posted; `rejected_reason`).
 *
 * `open` is 1 while a count is draft or submitted, so a store has at most one
 * count going at a time.
 *
 * Resumable: the table is created only if missing, the CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_counts')) {
            Schema::create('stock_counts', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->date('counted_on');
                $table->string('status', 10)->default('draft');
                $table->string('notes', 500)->nullable();
                $table->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('snapshot_at')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('rejected_at')->nullable();
                $table->string('rejected_reason', 300)->nullable();
                $table->foreignId('stock_entry_id')->nullable()->constrained('stock_entries')->restrictOnDelete();
                $table->unsignedTinyInteger('open')->nullable()->storedAs("CASE WHEN status IN ('draft','submitted') THEN 1 END");
                $table->timestamps();

                $table->unique(['store_id', 'open'], 'uq_stock_counts_open');
                $table->index(['school_id', 'status', 'counted_on'], 'idx_stock_counts_status');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'stock_counts')
            ->where('CONSTRAINT_NAME', 'chk_stock_counts_status')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE stock_counts ADD CONSTRAINT chk_stock_counts_status CHECK (status IN ('draft','submitted','approved','rejected'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_counts');
    }
};
