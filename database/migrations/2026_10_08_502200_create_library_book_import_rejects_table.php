<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The lines of a book import that cannot go in, each with its reason and the
 * cells as they were on the sheet. While the import is a preview these are
 * the red lines the librarian sees; once the good lines are being saved they
 * are rebuilt from that run, and become the "Not imported" workbook.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('library_book_import_rejects')) {
            return;
        }

        Schema::create('library_book_import_rejects', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('library_book_import_id')->constrained()->cascadeOnDelete();
            // The row's number among the data rows (heading not counted); line on the sheet = this + 1.
            $table->unsignedInteger('row_number');
            $table->string('reason', 500);
            $table->json('cells');
            $table->timestamps();

            $table->index(['library_book_import_id', 'row_number'], 'idx_library_book_import_rejects_row');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_book_import_rejects');
    }
};
