<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A question removed on Reports -> Chatbot usage is soft-deleted and kept,
 * like every other record a page can remove (commit 804b181): it leaves the
 * report and the Bot training queue, but the row stays.
 *
 * Resumable: the column is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('chat_logs', 'deleted_at')) {
            return;
        }

        Schema::table('chat_logs', function (Blueprint $table) {
            $table->datetime('deleted_at', 3)->nullable()->after('updated_at');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('chat_logs', 'deleted_at')) {
            return;
        }

        Schema::table('chat_logs', function (Blueprint $table) {
            $table->dropColumn('deleted_at');
        });
    }
};
