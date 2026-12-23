<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff chat (docs/design/staff-chat-plan.md 5.6): the log of changes -
 * group made, renamed, photo changed, member added / removed / left, made
 * or removed as admin, message edited (the old text in details), message
 * deleted. Written alongside the change, never edited afterwards.
 *
 * actor_id and target_user_id are the main database's users.id as plain
 * numbers (plan 4.2).
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'chat';

    public function up(): void
    {
        $schema = Schema::connection('chat');

        if ($schema->hasTable('chat_events')) {
            return;
        }

        $schema->create('chat_events', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations');
            $table->unsignedBigInteger('actor_id')->nullable()->index('ix_chat_events_actor');
            $table->string('event', 40);
            $table->unsignedBigInteger('target_user_id')->nullable();
            $table->foreignId('message_id')->nullable()->constrained('chat_messages');
            $table->json('details')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['conversation_id', 'id'], 'ix_chat_events_conversation_id');
        });
    }

    public function down(): void
    {
        Schema::connection('chat')->dropIfExists('chat_events');
    }
};
