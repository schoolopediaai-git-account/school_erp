<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per school: whether the chatbot may ask Claude to classify a
 * question it could not answer, and with which key and model.
 *
 * The key is set only by the super admin and lives here, encrypted with the
 * app key (Eloquent `encrypted` cast) - not in .env, so a school's own
 * key travels with its database and nobody edits files on the server to
 * change it. `daily_limit` caps the calls a school can make in a day.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('chatbot_settings')) {
            return;
        }

        Schema::create('chatbot_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->unique('uq_chatbot_settings_school')->constrained()->cascadeOnDelete();
            $table->boolean('ai_enabled')->default(false);
            $table->text('api_key')->nullable();
            $table->string('model', 80)->default('claude-opus-5-5');
            $table->unsignedInteger('daily_limit')->default(200);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_settings');
    }
};
