<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class -> E-library flip books (docs/design/elibrary-flipbook-plan.md
 * 3.3): the contents of a book, one row per line - read by Claude into the
 * zip's book.json, checked by the teacher on the Check contents screen.
 *
 *  - page_no: the image number the line opens (never the printed number);
 *    printed_page: what the book prints, shown on the app's Contents page.
 *  - level: 1 = chapter, 2 = a part under it.
 *  - chapter_id / topic_id: the E-library chapter / topic the line is linked
 *    to, so the app can offer "Open in book" there. Both may be empty.
 *  - is_checked: true = proved or ticked by the teacher; false = needs a look.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_document_contents')) {
            return;
        }

        $schema->create('sc_document_contents', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('document_id')->constrained('sc_documents', 'id', 'fk_sc_document_contents_document');
            $table->string('title', 200);
            $table->string('printed_page', 10)->nullable();
            $table->unsignedInteger('page_no');
            $table->unsignedTinyInteger('level')->default(1);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('chapter_id')->nullable()->constrained('sc_chapters', 'id', 'fk_sc_document_contents_chapter');
            $table->foreignId('topic_id')->nullable()->constrained('sc_topics', 'id', 'fk_sc_document_contents_topic');
            $table->boolean('is_checked')->default(false);
            $table->datetimes();

            $table->index(['document_id', 'sort_order'], 'ix_sc_document_contents_document');
            // "Open in book" on a chapter / topic.
            $table->index('chapter_id', 'ix_sc_document_contents_chapter');
            $table->index('topic_id', 'ix_sc_document_contents_topic');
        });
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_document_contents');
    }
};
