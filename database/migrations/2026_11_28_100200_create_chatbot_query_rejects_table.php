<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A safe query that was refused or failed - the reason only, never the SQL
 * text or any data (docs/design/chatbot-rag-plan.md §9). Read by the usage
 * report (rejects by reason). Append-only.
 *
 * Resumable: made only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('chatbot_query_rejects')) {
            return;
        }

        Schema::create('chatbot_query_rejects', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_log_id')->nullable()->constrained('chat_logs')->nullOnDelete();
            $table->string('reason', 255);
            $table->datetime('created_at')->nullable();

            $table->index(['school_id', 'created_at'], 'idx_chatbot_query_rejects_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_query_rejects');
    }
};
