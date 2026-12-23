<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Claude answers questions itself (owner, 2026-10-23): every new question
 * goes to Claude first, with tools that read the school's data under the
 * asking person's own role; a reply the person marks 👍 is kept here, so
 * the next time the same question is asked by the same role it is answered
 * without Claude - and offered as a search-as-you-type suggestion.
 *
 * What is kept is never the data itself. A reply built from the school's
 * data keeps only the tools Claude called and their inputs (`tool_calls`),
 * and the tools are run again, fresh, for whoever asks next; only a reply
 * that read no data (a help answer) keeps its text (`answer_text`).
 *
 * chatbot_settings gains the switch (`ai_answers`) and the optional
 * workspace id an Anthropic key that is not scoped to a workspace needs.
 *
 * Resumable: the table is made only if missing, each column only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('chatbot_settings', 'ai_answers')) {
            Schema::table('chatbot_settings', function (Blueprint $table) {
                $table->boolean('ai_answers')->default(false)->after('ai_enabled');
            });
        }

        if (! Schema::hasColumn('chatbot_settings', 'workspace_id')) {
            Schema::table('chatbot_settings', function (Blueprint $table) {
                $table->string('workspace_id', 120)->nullable()->after('model');
            });
        }

        if (Schema::hasTable('chatbot_ai_answers')) {
            return;
        }

        Schema::create('chatbot_ai_answers', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_log_id')->nullable()->constrained('chat_logs')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('question', 300);
            $table->string('normalized', 300);
            $table->text('answer_text')->nullable();
            $table->json('tool_calls')->nullable();
            $table->json('links')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('uses_count')->default(0);
            $table->datetime('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'role_id', 'status', 'normalized'], 'idx_chatbot_ai_answers_lookup');
            $table->index(['chat_log_id'], 'idx_chatbot_ai_answers_log');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_ai_answers');

        foreach (['ai_answers', 'workspace_id'] as $column) {
            if (Schema::hasColumn('chatbot_settings', $column)) {
                Schema::table('chatbot_settings', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
