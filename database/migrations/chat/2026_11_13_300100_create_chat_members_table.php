<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff chat (docs/design/staff-chat-plan.md 5.2): who is in which chat.
 *
 * user_id is the main database's users.id as a plain number (plan 4.2). A
 * member who leaves or is removed keeps the row with left_at set - it is
 * the log of who was there, and it says how far they may still read.
 *
 * The three message pointers start at 0 ("nothing yet") rather than NULL, so
 * "delivered to" and "read by" are a plain >= comparison (plan 6.2).
 * marked_unread is "Mark as unread" on a chat (owner, Q7).
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'chat';

    public function up(): void
    {
        $schema = Schema::connection('chat');

        if ($schema->hasTable('chat_members')) {
            return;
        }

        $schema->create('chat_members', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations');
            $table->unsignedBigInteger('user_id');
            $table->string('role', 10)->default('member');
            $table->dateTime('joined_at');
            $table->dateTime('left_at')->nullable();
            $table->unsignedBigInteger('last_delivered_message_id')->default(0);
            $table->unsignedBigInteger('last_read_message_id')->default(0);
            $table->unsignedBigInteger('cleared_up_to_message_id')->default(0);
            $table->dateTime('muted_until')->nullable();
            $table->boolean('marked_unread')->default(false);
            $table->dateTime('pinned_at')->nullable();
            $table->dateTime('archived_at')->nullable();
            $table->datetimes();

            $table->unique(['conversation_id', 'user_id'], 'uq_chat_members_conversation_user');
            // "My chats": every screen starts from the person.
            $table->index(['user_id', 'left_at'], 'ix_chat_members_user_left');
        });

        DB::connection('chat')->statement("ALTER TABLE chat_members ADD CONSTRAINT chk_chat_members_role CHECK (role IN ('admin', 'member'))");
    }

    public function down(): void
    {
        Schema::connection('chat')->dropIfExists('chat_members');
    }
};
