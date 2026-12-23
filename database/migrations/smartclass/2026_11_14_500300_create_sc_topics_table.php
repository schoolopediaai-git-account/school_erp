<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 6.1): the topics
 * under a chapter. E-library PDFs hang on them now; games and quizzes will
 * hang on the same topic_id later.
 *
 * created_by is the main database's users.id as a plain number (plan 5).
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_topics')) {
            return;
        }

        $schema->create('sc_topics', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('chapter_id')->constrained('sc_chapters', 'id', 'fk_sc_topics_chapter');
            $table->string('name', 150);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->datetimes();
            $table->softDeletesDatetime();

            $table->index(['chapter_id', 'sort_order'], 'ix_sc_topics_chapter_order');
        });
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_topics');
    }
};
