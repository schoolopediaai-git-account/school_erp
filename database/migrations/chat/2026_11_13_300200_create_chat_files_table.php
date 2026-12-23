<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff chat (docs/design/staff-chat-plan.md 5.4, 9): every file sent. The
 * file itself is on the private disk (storage/app/private/chat/...), never
 * in the database and never in public/. width, height and thumb_path are
 * for images only; sha256 spots the same file sent again.
 *
 * Made before chat_messages, which points at it.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'chat';

    public function up(): void
    {
        $schema = Schema::connection('chat');

        if ($schema->hasTable('chat_files')) {
            return;
        }

        $schema->create('chat_files', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('uploaded_by')->index('ix_chat_files_uploaded_by');
            $table->string('disk_path', 255);
            $table->string('original_name', 255);
            $table->string('mime', 150);
            $table->unsignedInteger('size_bytes');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('thumb_path', 255)->nullable();
            $table->char('sha256', 64)->index('ix_chat_files_sha256');
            $table->dateTime('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('chat')->dropIfExists('chat_files');
    }
};
