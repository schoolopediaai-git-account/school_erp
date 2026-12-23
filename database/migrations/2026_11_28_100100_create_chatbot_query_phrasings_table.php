<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Other ways of asking a saved query (docs/design/chatbot-rag-plan.md §7,
 * §8.4), each in its own language (`en`, `hi-Latn`, `hi`, ...). A question is
 * matched only against phrasings of its own language.
 *
 * `phrasing` is the text with placeholders ({class} {section} {date} ...);
 * `normalized` is it through the Normalizer, the form questions are compared
 * in. `source`: claude (written with the query), asked (a real question, or a
 * "Did you mean" pick answered 👍), admin. `status` off: removed on Bot
 * training, or a clash with another saved query - the row stays, so it is
 * not learned again and the clash shows on Bot training. `chat_log_id`: the
 * question that added an asked phrasing, so its 👍 approves the query.
 *
 * Resumable: made only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('chatbot_query_phrasings')) {
            Schema::create('chatbot_query_phrasings', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('saved_query_id')->constrained('chatbot_saved_queries')->cascadeOnDelete();
                $table->string('phrasing', 400);
                $table->string('normalized', 400);
                $table->string('language', 12);
                $table->string('source', 20)->default('claude');
                $table->string('status', 20)->default('on');
                $table->unsignedInteger('uses_count')->default(0);
                $table->foreignId('chat_log_id')->nullable()->constrained('chat_logs')->nullOnDelete();
                $table->timestamps();

                $table->index(['school_id', 'language', 'normalized'], 'idx_chatbot_query_phrasings_match');
            });
        }

        $checks = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'chatbot_query_phrasings')
            ->pluck('CONSTRAINT_NAME')
            ->all();

        if (! in_array('chk_chatbot_query_phrasings_source', $checks, true)) {
            DB::statement("ALTER TABLE chatbot_query_phrasings ADD CONSTRAINT chk_chatbot_query_phrasings_source CHECK (source IN ('claude', 'asked', 'admin'))");
        }

        if (! in_array('chk_chatbot_query_phrasings_status', $checks, true)) {
            DB::statement("ALTER TABLE chatbot_query_phrasings ADD CONSTRAINT chk_chatbot_query_phrasings_status CHECK (status IN ('on', 'off'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_query_phrasings');
    }
};
