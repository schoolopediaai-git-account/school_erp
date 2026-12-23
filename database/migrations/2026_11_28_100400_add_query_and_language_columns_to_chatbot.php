<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safe queries and many languages (docs/design/chatbot-rag-plan.md §8, §9):
 *
 *   - chatbot_settings: `answers_with_queries` (the switch, off by default)
 *     and `phrasing_languages` (the languages that get stored phrasings;
 *     null reads as the default en, hi-Latn, hi - ChatbotSetting - since a
 *     JSON column default is not portable between MariaDB and MySQL);
 *   - chatbot_ai_calls: `kind` (answer | query | phrases) and `language`;
 *   - kb_synonyms: `language` (default en);
 *   - chat_logs.language and kb_questions.language widened from 2 to 12
 *     characters, for codes such as hi-Latn.
 *
 * Resumable: each column only if missing; the widening is idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('chatbot_settings', 'answers_with_queries')) {
            Schema::table('chatbot_settings', function (Blueprint $table) {
                $table->boolean('answers_with_queries')->default(false)->after('ai_answers');
            });
        }

        if (! Schema::hasColumn('chatbot_settings', 'phrasing_languages')) {
            Schema::table('chatbot_settings', function (Blueprint $table) {
                $table->json('phrasing_languages')->nullable()->after('answers_with_queries');
            });
        }

        if (! Schema::hasColumn('chatbot_ai_calls', 'kind')) {
            Schema::table('chatbot_ai_calls', function (Blueprint $table) {
                $table->string('kind', 20)->default('answer')->after('shape');
            });
        }

        if (! Schema::hasColumn('chatbot_ai_calls', 'language')) {
            Schema::table('chatbot_ai_calls', function (Blueprint $table) {
                $table->string('language', 12)->default('en')->after('kind');
            });
        }

        if (! Schema::hasColumn('kb_synonyms', 'language')) {
            Schema::table('kb_synonyms', function (Blueprint $table) {
                $table->string('language', 12)->default('en')->after('canonical');
            });
        }

        Schema::table('chat_logs', fn (Blueprint $table) => $table->string('language', 12)->change());
        Schema::table('kb_questions', fn (Blueprint $table) => $table->string('language', 12)->change());
    }

    public function down(): void
    {
        foreach ([
            'chatbot_settings' => ['answers_with_queries', 'phrasing_languages'],
            'chatbot_ai_calls' => ['kind', 'language'],
            'kb_synonyms' => ['language'],
        ] as $tableName => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($tableName, $column)) {
                    Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }

        // chat_logs and kb_questions stay at 12: narrowing would cut hi-Latn rows.
    }
};
