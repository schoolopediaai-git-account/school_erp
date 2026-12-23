<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Safe queries Claude wrote, kept so the same question is answered again
 * without Claude (docs/design/chatbot-rag-plan.md §6).
 *
 * Kept per role (`role_key`, the role id - the key AiAnswers keeps its
 * replies by), and only once per SQL: the same normalised SQL (`sql_hash`)
 * asked another way adds a phrasing to the row instead of a second row.
 * Never the data - only the SQL over the ds_ datasets, its named params
 * (param => slot), the datasets it reads and the summary template per
 * language.
 *
 * `status`: pending until the asker marks the reply 👍 (approved); an admin
 * may switch one off on Bot training. A string with a CHECK constraint, not
 * an ENUM column.
 *
 * Resumable: made only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('chatbot_saved_queries')) {
            Schema::create('chatbot_saved_queries', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('role_key', 120);
                $table->string('pattern', 400);
                $table->string('english_question', 400);
                $table->text('sql');
                $table->char('sql_hash', 40);
                $table->json('params')->nullable();
                $table->json('datasets')->nullable();
                $table->json('summary_templates')->nullable();
                $table->string('status', 20)->default('pending');
                $table->unsignedInteger('uses_count')->default(0);
                $table->datetime('last_used_at')->nullable();
                $table->foreignId('created_by_log_id')->nullable()->constrained('chat_logs')->nullOnDelete();
                $table->timestamps();

                $table->unique(['school_id', 'role_key', 'sql_hash'], 'uq_chatbot_saved_queries_sql');
                $table->index(['school_id', 'role_key', 'status'], 'idx_chatbot_saved_queries_role');
            });
        }

        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'chatbot_saved_queries')
            ->where('CONSTRAINT_NAME', 'chk_chatbot_saved_queries_status')
            ->exists();

        if (! $hasCheck) {
            DB::statement("ALTER TABLE chatbot_saved_queries ADD CONSTRAINT chk_chatbot_saved_queries_status CHECK (status IN ('pending', 'approved', 'off'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_saved_queries');
    }
};
