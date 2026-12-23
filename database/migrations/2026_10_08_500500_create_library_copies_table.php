<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One physical book on the shelf (LIBRARY_PLAN.md §4.2): its book number
 * (accession number) and where it is - available, issued, lost, damaged or
 * withdrawn.
 *
 * The book number is unique across the school, not only the library, so a
 * scan at either counter finds exactly one copy. A removed copy frees its
 * number through `alive`, though the automatic series never hands it out
 * again (LibraryBookService).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_copies')) {
            Schema::create('library_copies', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('library_id')->constrained('libraries')->restrictOnDelete();
                $table->foreignId('library_book_id')->constrained('library_books')->restrictOnDelete();
                $table->string('accession_no', 30);
                // available, issued, lost, damaged, withdrawn - LibraryCopy::STATUS_*.
                $table->string('status', 12)->default('available');
                $table->date('acquired_on')->nullable();
                $table->unsignedTinyInteger('alive')->nullable()->default(1);
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['school_id', 'accession_no', 'alive'], 'uq_library_copies_accession_alive');
                $table->index(['library_book_id', 'status'], 'idx_library_copies_book');
                $table->index(['school_id', 'library_id', 'status'], 'idx_library_copies_library');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'library_copies')
            ->where('CONSTRAINT_NAME', 'chk_library_copies_status')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE library_copies ADD CONSTRAINT chk_library_copies_status CHECK (status IN ('available','issued','lost','damaged','withdrawn'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('library_copies');
    }
};
