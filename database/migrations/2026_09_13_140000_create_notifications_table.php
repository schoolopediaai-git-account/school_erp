<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the bell in the top bar reads.
 *
 * Laravel's own shape, because User already carries Notifiable and every
 * module after this one (fees due, a result published, a book overdue) will
 * want the same table rather than one of its own.
 *
 * A notification is addressed to a **user**, not a role: who may approve a
 * leave can change on a Tuesday, and a notice that had been sent to "whoever
 * was principal" would then be unreadable. Each recipient gets their own row,
 * so one person reading it does not mark it read for everybody.
 *
 * `data` holds what the bell needs to draw a line without loading the record
 * behind it - title, body, where it goes - so a deleted leave application
 * leaves a readable notice rather than a blank one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            // The bell's own query: this person's unread, newest first.
            $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'idx_notifications_unread');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
