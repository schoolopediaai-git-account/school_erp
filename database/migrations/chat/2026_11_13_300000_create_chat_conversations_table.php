<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff chat (docs/design/staff-chat-plan.md 5.1): one row per chat - a
 * direct chat between two people, or a group.
 *
 * On the `chat` connection, its own database (plan 4). Nothing here points
 * at the main database: created_by is the main database's users.id as a
 * plain number, never a foreign key across the two.
 *
 * direct_key is "smallerUserId-biggerUserId" for a direct chat and NULL for
 * a group; unique, so two people can never have two direct chats (NULLs do
 * not collide in a unique key). only_admins_send is the per-group "only
 * admins can send" switch (owner, Q6).
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'chat';

    public function up(): void
    {
        $schema = Schema::connection('chat');

        if ($schema->hasTable('chat_conversations')) {
            return;
        }

        $schema->create('chat_conversations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('type', 10);
            $table->string('title', 100)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->string('direct_key', 41)->nullable()->unique('uq_chat_conversations_direct_key');
            $table->boolean('only_admins_send')->default(false);
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->dateTime('last_message_at')->nullable()->index('ix_chat_conversations_last_message_at');
            $table->datetimes();
        });

        DB::connection('chat')->statement("ALTER TABLE chat_conversations ADD CONSTRAINT chk_chat_conversations_type CHECK (type IN ('direct', 'group'))");
    }

    public function down(): void
    {
        Schema::connection('chat')->dropIfExists('chat_conversations');
    }
};
