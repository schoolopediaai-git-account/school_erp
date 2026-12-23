<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class -> E-library flip books (docs/design/elibrary-flipbook-plan.md
 * 3.2): one row per page of a book made from a book zip. page_no is the
 * image number (1, 2, 3 ...), the position in the book. The WebP sits on the
 * private disk at smartclass/elibrary/books/<document id>/<0001>.webp.
 *
 * Every page's row is made when the upload starts, with path (and width,
 * height, bytes) empty: an empty path is a page not received yet, so a
 * broken upload resumes with just those. is_contents_page comes from the
 * zip's book.json at that moment - one of the book's own contents pages; the
 * app draws its own tappable Contents page in its place.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_document_pages')) {
            return;
        }

        $schema->create('sc_document_pages', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('document_id')->constrained('sc_documents', 'id', 'fk_sc_document_pages_document');
            $table->unsignedInteger('page_no');
            $table->string('path', 255)->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('bytes')->nullable();
            $table->boolean('is_contents_page')->default(false);
            $table->datetimes();

            $table->unique(['document_id', 'page_no'], 'uq_sc_document_pages_page');
        });
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_document_pages');
    }
};
