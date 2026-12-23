<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A title in a library (LIBRARY_PLAN.md §4.1). The physical books on the
 * shelf are its copies (library_copies), each with its own book number.
 *
 * Category and language are school lists (lookups `library_category` and
 * `library_language`, ADR-017). Title and author carry an InnoDB FULLTEXT
 * index for the search box.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_books')) {
            Schema::create('library_books', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('library_id')->constrained('libraries')->restrictOnDelete();
                $table->string('title', 255);
                $table->string('author', 191)->nullable();
                $table->string('publisher', 191)->nullable();
                $table->string('edition', 60)->nullable();
                $table->unsignedSmallInteger('published_year')->nullable();
                $table->string('isbn', 20)->nullable();
                $table->foreignId('category_id')->nullable()->constrained('lookups')->nullOnDelete();
                $table->foreignId('language_id')->nullable()->constrained('lookups')->nullOnDelete();
                // "R-3, Shelf 2".
                $table->string('rack', 60)->nullable();
                // What a lost copy costs - wave 3 fines read it.
                $table->decimal('price', 12, 2)->nullable();
                $table->string('notes', 500)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['school_id', 'library_id', 'title'], 'idx_library_books_title');
                $table->index(['school_id', 'isbn'], 'idx_library_books_isbn');
            });
        }

        $hasFulltext = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'library_books')
            ->where('INDEX_NAME', 'ft_library_books_title_author')
            ->exists();

        if (! $hasFulltext) {
            Schema::table('library_books', fn (Blueprint $table) => $table->fullText(['title', 'author'], 'ft_library_books_title_author'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('library_books');
    }
};
