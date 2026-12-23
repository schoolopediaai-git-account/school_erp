<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class -> Games (docs/design/smart-class-games-plan.md 9.1): one row
 * per uploaded game zip.
 *
 * The place rules are the same as sc_documents and are checked by the
 * program on save: a class book's game has a chapter and maybe a topic (none
 * is "Whole chapter"); a general book's game sits on the book, a chapter or
 * a topic.
 *
 * file_path is the zip as uploaded (smartclass/games/<id>/game.zip), what
 * the app downloads; entry_path is the one HTML file inside it (the start
 * page), file_count how many files the zip holds. for_staff / for_parents /
 * for_students say who may play it. notified_at is set once the "new game"
 * notification has gone. uploaded_by is the main database's users.id as a
 * plain number.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_games')) {
            return;
        }

        $schema->create('sc_games', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('subject_id')->constrained('sc_subjects', 'id', 'fk_sc_games_subject');
            $table->foreignId('chapter_id')->nullable()->constrained('sc_chapters', 'id', 'fk_sc_games_chapter');
            $table->foreignId('topic_id')->nullable()->constrained('sc_topics', 'id', 'fk_sc_games_topic');
            $table->string('title', 200);
            $table->string('cover_path', 255)->nullable();
            $table->string('file_path', 255);
            $table->unsignedBigInteger('file_size');
            $table->char('sha256', 64);
            $table->string('original_name', 255);
            $table->string('entry_path', 255);
            $table->unsignedInteger('file_count')->default(1);
            $table->boolean('for_staff')->default(true);
            $table->boolean('for_parents')->default(true);
            $table->boolean('for_students')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->dateTime('notified_at')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->datetimes();
            $table->softDeletesDatetime();

            $table->index(['subject_id', 'is_active', 'sort_order'], 'ix_sc_games_subject');
            $table->index(['chapter_id', 'topic_id', 'sort_order'], 'ix_sc_games_chapter_topic');
        });
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_games');
    }
};
