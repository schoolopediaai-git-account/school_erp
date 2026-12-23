<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff chat: "delivered up to message X at 10:41" - one row each time a
 * person's web page or app receives new messages of a chat. The twin of
 * chat_read_marks: Message info's "Delivered to ... at" time comes from
 * here (docs/design/staff-chat-plan.md 6.2). The member's
 * last_delivered_message_id says whether; this says when.
 *
 * Not in plan section 5, which had a time only for "read".
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'chat';

    public function up(): void
    {
        $schema = Schema::connection('chat');

        if ($schema->hasTable('chat_delivery_marks')) {
            return;
        }

        $schema->create('chat_delivery_marks', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('up_to_message_id');
            $table->dateTime('delivered_at');

            $table->index(['conversation_id', 'user_id', 'up_to_message_id'], 'ix_chat_delivery_marks_lookup');
        });
    }

    public function down(): void
    {
        Schema::connection('chat')->dropIfExists('chat_delivery_marks');
    }
};
