<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class -> E-library (docs/design/smart-class-elibrary-plan.md 6.2,
 * 10A.1): one row per uploaded PDF.
 *
 * subject_id is always filled. A class subject's PDF has its chapter, and
 * either a topic or none - topic_id NULL is a "Whole chapter" PDF (Q11). A
 * general subject's PDF has neither. Those rules are checked by the program
 * on save; the class of a class subject PDF is its chapter's class.
 *
 * sha256: the same file uploaded twice shares one copy on disk. for_staff /
 * for_parents / for_students are the "who can read it" ticks (Q5), all on
 * by default. notified_at is set once the "new PDF" notification has gone,
 * so making an inactive PDF active later tells readers once only.
 *
 * uploaded_by is the main database's users.id as a plain number (plan 5).
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_documents')) {
            return;
        }

        $schema->create('sc_documents', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('subject_id')->constrained('sc_subjects', 'id', 'fk_sc_documents_subject');
            $table->foreignId('chapter_id')->nullable()->constrained('sc_chapters', 'id', 'fk_sc_documents_chapter');
            $table->foreignId('topic_id')->nullable()->constrained('sc_topics', 'id', 'fk_sc_documents_topic');
            $table->string('title', 200);
            $table->string('author', 150)->nullable();
            $table->string('language', 50)->nullable();
            $table->string('cover_path', 255)->nullable();
            $table->string('file_path', 255);
            $table->unsignedBigInteger('file_size');
            $table->unsignedInteger('page_count')->nullable();
            $table->char('sha256', 64);
            $table->string('original_name', 255);
            $table->boolean('for_staff')->default(true);
            $table->boolean('for_parents')->default(true);
            $table->boolean('for_students')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->dateTime('notified_at')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->datetimes();
            $table->softDeletesDatetime();

            // A general subject's shelf, and a class subject's chapter.
            $table->index(['subject_id', 'is_active', 'sort_order'], 'ix_sc_documents_subject');
            $table->index(['chapter_id', 'topic_id', 'sort_order'], 'ix_sc_documents_chapter_topic');
            // "Is this file still used by any row" before it leaves the disk.
            $table->index('sha256', 'ix_sc_documents_sha256');
        });
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_documents');
    }
};
