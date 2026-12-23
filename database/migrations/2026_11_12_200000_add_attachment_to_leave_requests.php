<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One optional photo or PDF with a staff leave application - a doctor's note
 * (owner, 2026-11-12). The same five attachment_* columns every record with
 * one file carries (Support\Files\Attachment).
 *
 * Resumable: each column is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $columns = [
            'attachment_disk' => fn (Blueprint $t) => $t->string('attachment_disk', 30)->nullable()->after('reason'),
            'attachment_path' => fn (Blueprint $t) => $t->string('attachment_path', 255)->nullable()->after('attachment_disk'),
            'attachment_name' => fn (Blueprint $t) => $t->string('attachment_name', 255)->nullable()->after('attachment_path'),
            'attachment_mime' => fn (Blueprint $t) => $t->string('attachment_mime', 120)->nullable()->after('attachment_name'),
            'attachment_bytes' => fn (Blueprint $t) => $t->unsignedInteger('attachment_bytes')->nullable()->after('attachment_mime'),
        ];

        foreach ($columns as $name => $add) {
            if (! Schema::hasColumn('leave_requests', $name)) {
                Schema::table('leave_requests', $add);
            }
        }
    }

    public function down(): void
    {
        foreach (['attachment_bytes', 'attachment_mime', 'attachment_name', 'attachment_path', 'attachment_disk'] as $name) {
            if (Schema::hasColumn('leave_requests', $name)) {
                Schema::table('leave_requests', fn (Blueprint $t) => $t->dropColumn($name));
            }
        }
    }
};
