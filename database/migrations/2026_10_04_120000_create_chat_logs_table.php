<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every question asked of the chatbot (docs/design/chatbot-no-ai.md §5, §6).
 *
 * Only the question is kept - its text, the normalized form the matcher saw,
 * the language, what it matched and how sure it was. **The answer is never
 * stored**: an answer can carry an Aadhaar or a phone number, and a log that
 * the Bot training screen reads is exactly where such a value must not sit.
 *
 * Resumable: DDL is not transactional, so a rerun after a half-finished
 * migrate skips what is already there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('chat_logs')) {
            Schema::create('chat_logs', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('text', 500);
                // Canonical words with slots as placeholders ({class}, {student}),
                // so the training queue groups "6 A ki hajiri" with "7 B ki attendance".
                $table->string('normalized', 500);
                $table->string('language', 2);
                $table->string('outcome', 12);
                $table->string('matched_key', 160)->nullable();
                $table->decimal('score', 5, 3)->nullable();
                $table->string('route', 120)->nullable();
                // A "did you mean" choice the person picked afterwards.
                $table->string('picked_key', 160)->nullable();
                // Thumbs up true, thumbs down false, no vote null.
                $table->boolean('helpful')->nullable();
                $table->datetime('created_at', 3)->nullable();
                $table->datetime('updated_at', 3)->nullable();

                $table->index(['school_id', 'outcome'], 'idx_chat_logs_outcome');
                $table->index(['school_id', 'normalized'], 'idx_chat_logs_normalized');
                $table->index(['user_id', 'created_at'], 'idx_chat_logs_user');
            });
        }

        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'chat_logs')
            ->where('CONSTRAINT_NAME', 'chk_chat_logs_outcome')
            ->exists();

        if (! $hasCheck) {
            DB::statement("ALTER TABLE chat_logs ADD CONSTRAINT chk_chat_logs_outcome CHECK (outcome IN ('answered', 'suggested', 'clarify', 'denied', 'unanswered'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_logs');
    }
};
