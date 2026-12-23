<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * E-library flip books (docs/design/elibrary-flipbook-plan.md 4): two more
 * settings for a book zip - the biggest page (KB, default 1024 = 1 MB) and
 * the most pages in one book (default 500, owner Q3).
 *
 * Resumable: each column is added only when missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('elibrary_settings', 'max_book_page_kb')) {
            Schema::table('elibrary_settings', function (Blueprint $table) {
                $table->unsignedSmallInteger('max_book_page_kb')->default(1024)->after('allow_download');
            });
        }

        if (! Schema::hasColumn('elibrary_settings', 'max_book_pages')) {
            Schema::table('elibrary_settings', function (Blueprint $table) {
                $table->unsignedSmallInteger('max_book_pages')->default(500)->after('max_book_page_kb');
            });
        }
    }

    public function down(): void
    {
        foreach (['max_book_pages', 'max_book_page_kb'] as $column) {
            if (Schema::hasColumn('elibrary_settings', $column)) {
                Schema::table('elibrary_settings', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
