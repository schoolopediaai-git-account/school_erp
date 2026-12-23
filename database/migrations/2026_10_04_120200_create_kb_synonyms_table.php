<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The school's own words for things - "rokad" means "cash" - added on
 * Settings -> Bot training (docs/design/chatbot-no-ai.md §5).
 *
 * They sit on top of the built-in list in config/chatbot.php: a word here
 * wins over the same word there, so a school can correct the shipped list
 * without a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kb_synonyms')) {
            return;
        }

        Schema::create('kb_synonyms', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('word', 60);
            $table->string('canonical', 60);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            $table->unique(['school_id', 'word'], 'uq_kb_synonyms_word');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kb_synonyms');
    }
};
