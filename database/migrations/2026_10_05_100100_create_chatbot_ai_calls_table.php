<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every call the chatbot makes to Claude, ok or not.
 *
 * Read for three things: the daily call limit, the negative cache (a
 * question shape already sent in the last 30 days is not sent again) and the
 * usage numbers on the super admin's screen. Only the question's shape is
 * kept - names already replaced by {student} - never the typed text.
 * Append-only: a row is never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('chatbot_ai_calls')) {
            return;
        }

        Schema::create('chatbot_ai_calls', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('shape', 400);
            $table->string('answer_key', 160)->nullable();
            $table->decimal('confidence', 4, 3)->nullable();
            $table->string('model', 80);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->boolean('ok')->default(false);
            $table->string('error', 255)->nullable();
            $table->datetime('created_at', 3)->nullable();

            $table->index(['school_id', 'created_at'], 'idx_chatbot_ai_calls_day');
            $table->index(['school_id', 'shape', 'created_at'], 'idx_chatbot_ai_calls_shape');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_ai_calls');
    }
};
