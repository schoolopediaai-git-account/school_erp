<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reports -> Chatbot usage reads chat_logs a school and a date range at a
 * time. The table had (user_id, created_at) for one person's questions, but
 * nothing that starts with the school and the day - so the whole-school
 * totals for a month were a scan of every question ever asked.
 *
 * Resumable: DDL is not transactional, so a rerun skips an index that is
 * already there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('chat_logs', 'idx_chat_logs_day')) {
            return;
        }

        Schema::table('chat_logs', function (Blueprint $table) {
            $table->index(['school_id', 'created_at'], 'idx_chat_logs_day');
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('chat_logs', 'idx_chat_logs_day')) {
            return;
        }

        Schema::table('chat_logs', function (Blueprint $table) {
            $table->dropIndex('idx_chat_logs_day');
        });
    }
};
