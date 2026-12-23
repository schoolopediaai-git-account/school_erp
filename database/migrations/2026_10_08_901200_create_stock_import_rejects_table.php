<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The lines of an opening stock import that cannot go in, each with its
 * reason and the cells as they were on the sheet (as library_book_import_rejects).
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_import_rejects')) {
            return;
        }

        Schema::create('stock_import_rejects', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('stock_import_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('reason', 500);
            $table->json('cells');
            $table->timestamps();

            $table->index(['stock_import_id', 'row_number'], 'idx_stock_import_rejects_row');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_import_rejects');
    }
};
