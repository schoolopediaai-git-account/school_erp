<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Learnt follow-up questions (docs/design/chatbot-rag-plan.md §9.4): after a
 * saved query answered ("how many students"), a short follow-up ("{gender}
 * kitni hain") that Claude turned into another saved query ("how many
 * {gender} students") and the asker marked 👍. The next person who asks the
 * same two steps gets the second one without Claude.
 *
 * `pattern` is the follow-up with placeholders as asked; `normalized` is it
 * through the Normalizer, the form a follow-up is compared in, per
 * `language` (`en`, `hi-Latn`, `hi`, ...). `status` off: removed on Bot
 * training, or a clash (the same two steps learnt towards two different
 * queries) - the row stays so the clash is not learnt again.
 *
 * Resumable: made only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('chatbot_query_followups')) {
            Schema::create('chatbot_query_followups', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('from_saved_query_id')->constrained('chatbot_saved_queries')->cascadeOnDelete();
                $table->foreignId('to_saved_query_id')->constrained('chatbot_saved_queries')->cascadeOnDelete();
                $table->string('pattern', 400);
                $table->string('normalized', 400);
                $table->string('language', 12);
                $table->string('status', 20)->default('on');
                $table->unsignedInteger('uses_count')->default(0);
                $table->timestamps();

                $table->unique(['school_id', 'from_saved_query_id', 'language', 'normalized'], 'uq_chatbot_query_followups_step');
            });
        }

        $checks = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'chatbot_query_followups')
            ->pluck('CONSTRAINT_NAME')
            ->all();

        if (! in_array('chk_chatbot_query_followups_status', $checks, true)) {
            DB::statement("ALTER TABLE chatbot_query_followups ADD CONSTRAINT chk_chatbot_query_followups_status CHECK (status IN ('on', 'off'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_query_followups');
    }
};
