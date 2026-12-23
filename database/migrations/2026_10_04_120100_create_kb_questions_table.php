<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paraphrases the chatbot has learned: "this way of asking means that answer"
 * (docs/design/chatbot-no-ai.md §5).
 *
 * Only the shape of a question is kept - its normalized words and the key of
 * the answer - never a value from an answer. A candidate starts `pending`;
 * three different people picking the same answer for it, or an admin
 * teaching it, makes it `approved`. `confirmed_by` holds the user ids so one
 * person picking three times counts once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('kb_questions')) {
            Schema::create('kb_questions', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('answer_key', 160);
                $table->string('text', 500);
                $table->string('normalized', 400);
                $table->string('language', 2);
                $table->string('status', 10)->default('pending');
                $table->unsignedInteger('confirm_count')->default(0);
                $table->json('confirmed_by')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->datetime('created_at', 3)->nullable();
                $table->datetime('updated_at', 3)->nullable();

                $table->unique(['school_id', 'normalized', 'answer_key'], 'uq_kb_questions_pair');
                $table->index(['school_id', 'status'], 'idx_kb_questions_status');
            });
        }

        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'kb_questions')
            ->where('CONSTRAINT_NAME', 'chk_kb_questions_status')
            ->exists();

        if (! $hasCheck) {
            DB::statement("ALTER TABLE kb_questions ADD CONSTRAINT chk_kb_questions_status CHECK (status IN ('pending', 'approved', 'rejected'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kb_questions');
    }
};
