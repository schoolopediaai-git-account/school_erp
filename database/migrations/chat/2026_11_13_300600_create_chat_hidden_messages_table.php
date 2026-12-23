<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff chat: "Delete for me" (docs/design/staff-chat-plan.md 10.1). One row
 * per person per message they took off their own screen. The message itself
 * is not touched - everybody else still sees it, and the log keeps it.
 *
 * Not in plan section 5: the plan's tables had no place for a per-person
 * hide, and a column on chat_messages cannot hold "hidden for these people".
 *
 * user_id is the main database's users.id as a plain number (plan 4.2).
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'chat';

    public function up(): void
    {
        $schema = Schema::connection('chat');

        if ($schema->hasTable('chat_hidden_messages')) {
            return;
        }

        $schema->create('chat_hidden_messages', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations');
            $table->unsignedBigInteger('user_id');
            $table->foreignId('message_id')->constrained('chat_messages');
            $table->dateTime('created_at')->nullable();

            // Hiding twice is one row.
            $table->unique(['user_id', 'message_id'], 'uq_chat_hidden_messages_user_message');
            // "What has this person hidden in this chat".
            $table->index(['conversation_id', 'user_id'], 'ix_chat_hidden_messages_conversation_user');
        });
    }

    public function down(): void
    {
        Schema::connection('chat')->dropIfExists('chat_hidden_messages');
    }
};
