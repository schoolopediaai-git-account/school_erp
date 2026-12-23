<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff chat (docs/design/staff-chat-plan.md 5.5): one row each time a
 * person opens a chat and reads new messages - "read up to message X at
 * 10:42". Message info's "Read at" comes from here, without a row per
 * message per person (which a big group would make heavy).
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'chat';

    public function up(): void
    {
        $schema = Schema::connection('chat');

        if ($schema->hasTable('chat_read_marks')) {
            return;
        }

        $schema->create('chat_read_marks', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('up_to_message_id');
            $table->dateTime('read_at');

            // "When did each member first read up to message X".
            $table->index(['conversation_id', 'user_id', 'up_to_message_id'], 'ix_chat_read_marks_lookup');
        });
    }

    public function down(): void
    {
        Schema::connection('chat')->dropIfExists('chat_read_marks');
    }
};
