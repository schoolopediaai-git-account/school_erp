<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class -> E-library flip books (docs/design/elibrary-flipbook-plan.md
 * 3.1): an E-library item is a PDF (as before) or a book made from a book zip
 * - WebP pages in sc_document_pages, contents in sc_document_contents.
 *
 *  - format: 'pdf' | 'book' (Document::FORMAT_*), set by the program.
 *  - book_status: 'uploading' -> 'review' -> 'ready' for a book, NULL for a PDF.
 *  - file_path, file_size, sha256, original_name: a book has no PDF, so they
 *    may be empty now.
 *
 * Resumable: each column is added only when missing; making the file columns
 * nullable is harmless when they already are.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if (! $schema->hasColumn('sc_documents', 'format')) {
            $schema->table('sc_documents', function (Blueprint $table) {
                $table->string('format', 10)->default('pdf')->after('topic_id');
            });
        }

        if (! $schema->hasColumn('sc_documents', 'book_status')) {
            $schema->table('sc_documents', function (Blueprint $table) {
                $table->string('book_status', 15)->nullable()->after('format');
            });
        }

        $schema->table('sc_documents', function (Blueprint $table) {
            $table->string('file_path', 255)->nullable()->change();
            $table->unsignedBigInteger('file_size')->nullable()->change();
            $table->char('sha256', 64)->nullable()->change();
            $table->string('original_name', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('smartclass');

        foreach (['book_status', 'format'] as $column) {
            if ($schema->hasColumn('sc_documents', $column)) {
                $schema->table('sc_documents', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
