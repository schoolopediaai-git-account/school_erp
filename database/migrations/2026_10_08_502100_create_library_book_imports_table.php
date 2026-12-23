<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One upload of books from Excel (Library -> Books -> Import, L-10) - the
 * shape of staff_imports, with the library it goes into and the preview.
 *
 * Status: CHECKING (the sheet is being read for the preview), PREVIEW (the
 * librarian is looking at good and bad lines), then QUEUED, RUNNING, DONE or
 * FAILED as the good lines are saved a chunk at a time. `preview` holds the
 * counts, the values not on a list, and the books that only gain copies.
 *
 * `next_row` moves inside each row's own transaction, so a run cut short by
 * the host's time limit picks up at the first row it had not saved.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('library_book_imports')) {
            return;
        }

        Schema::create('library_book_imports', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_id')->constrained('libraries')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('original_name', 200);
            // The uploaded file, on the private disk.
            $table->string('disk', 20);
            $table->string('path');
            $table->string('status', 10)->default('CHECKING');
            $table->json('preview')->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            // New books, and lines that only added copies to a book already there.
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('copies_count')->default(0);
            $table->unsignedInteger('rejected_count')->default(0);
            // 1-based data row (the heading row is not counted) to read next.
            $table->unsignedInteger('next_row')->default(1);
            // The "Not imported" workbook, once built; null when nothing was.
            $table->string('rejects_path')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'library_id', 'created_at'], 'idx_library_book_imports_recent');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_book_imports');
    }
};
