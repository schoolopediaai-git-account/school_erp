<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The bot's fixed sentences (App\Services\Chatbot\Phrases) in another
 * language, per school - written once by Claude on Bot training ("Make
 * phrases") and editable there (docs/design/chatbot-rag-plan.md §8.6).
 * Phrases::get() reads a row here first and falls back to English.
 *
 * Resumable: made only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('chatbot_phrases_i18n')) {
            return;
        }

        Schema::create('chatbot_phrases_i18n', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('phrase_key', 80);
            $table->string('language', 12);
            $table->text('text');
            $table->timestamps();

            $table->unique(['school_id', 'phrase_key', 'language'], 'uq_chatbot_phrases_i18n_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_phrases_i18n');
    }
};
