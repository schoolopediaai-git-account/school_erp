<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One upload of opening stock from Excel (Inventory -> Opening stock,
 * M19-21) - the shape of library_book_imports, with the store it goes into.
 *
 * Status: CHECKING, PREVIEW, then QUEUED, RUNNING, DONE or FAILED. The good
 * lines are posted as one `opening` stock entry (`stock_entry_id`).
 * `next_row` moves inside each chunk's own transaction, so a run cut short
 * picks up where it stopped.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_imports')) {
            return;
        }

        Schema::create('stock_imports', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('original_name', 200);
            $table->string('disk', 20);
            $table->string('path');
            $table->string('status', 10)->default('CHECKING');
            $table->json('preview')->nullable();
            $table->date('opening_date')->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            // Items made by the sheet, and lines that only added stock to an item already there.
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('rejected_count')->default(0);
            $table->unsignedInteger('next_row')->default(1);
            $table->foreignId('stock_entry_id')->nullable()->constrained('stock_entries')->nullOnDelete();
            $table->string('rejects_path')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'store_id', 'created_at'], 'idx_stock_imports_recent');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_imports');
    }
};
