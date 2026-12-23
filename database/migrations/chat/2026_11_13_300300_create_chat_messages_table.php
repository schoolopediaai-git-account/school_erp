<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff chat (docs/design/staff-chat-plan.md 5.3): every message.
 *
 * The id only ever grows - ticks and unread counts compare it with the
 * members' pointers (plan 6). Every screen reads a chat by
 * (conversation_id, id), so that is the index that matters.
 *
 * client_uuid is made by the web page or the app for each send: unique per
 * sender, so a send the network repeats is saved once - and nobody can
 * collide with (or read back) another person's message by reusing their
 * uuid.
 *
 * "Delete for everyone" fills deleted_at / deleted_by and keeps the row and
 * its text for the log; the screen shows "This message was deleted".
 * sender_id is NULL only for a system line nobody did. No updated_at: a
 * message changes only through edited_at and deleted_at.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'chat';

    public function up(): void
    {
        $schema = Schema::connection('chat');

        if ($schema->hasTable('chat_messages')) {
            return;
        }

        $schema->create('chat_messages', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations');
            $table->unsignedBigInteger('sender_id')->nullable();
            $table->string('type', 10)->default('text');
            $table->text('body')->nullable();
            $table->foreignId('file_id')->nullable()->constrained('chat_files');
            $table->foreignId('reply_to_id')->nullable()->constrained('chat_messages');
            $table->char('client_uuid', 36)->nullable();
            $table->dateTime('edited_at')->nullable();
            $table->dateTime('deleted_at')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['conversation_id', 'id'], 'ix_chat_messages_conversation_id');
            $table->unique(['sender_id', 'client_uuid'], 'uq_chat_messages_sender_uuid');
        });

        DB::connection('chat')->statement("ALTER TABLE chat_messages ADD CONSTRAINT chk_chat_messages_type CHECK (type IN ('text', 'file', 'image', 'system'))");
    }

    public function down(): void
    {
        Schema::connection('chat')->dropIfExists('chat_messages');
    }
};
