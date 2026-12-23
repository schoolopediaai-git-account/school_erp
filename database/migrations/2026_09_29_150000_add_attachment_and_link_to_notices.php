<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A notice may carry **one document and one link** (owner, 2026-09-26: "notice
 * ke against koi document upload bhi ho sakta hai, and koi URL bhi share ho
 * sakta hai").
 *
 * The same five attachment columns homework carries, read and written by the
 * same Support\Files\Attachment: a PDF, a Word file or a photograph of the
 * printed circular, on the private disk, reached only through a short-lived
 * signed address (NoticeService::attachmentUrl). The link is whatever the
 * office pasted - a form, a video, a Drive folder.
 *
 * Resumable: each column is added only if it is not there yet, so a run that
 * stopped halfway (DDL is not transactional in MySQL) can simply run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $columns = [
            'link_url' => fn (Blueprint $t) => $t->string('link_url', 500)->nullable()->after('body'),
            'attachment_disk' => fn (Blueprint $t) => $t->string('attachment_disk', 20)->nullable()->after('link_url'),
            'attachment_path' => fn (Blueprint $t) => $t->string('attachment_path')->nullable()->after('attachment_disk'),
            // What the office called it - shown, and used as the download name.
            'attachment_name' => fn (Blueprint $t) => $t->string('attachment_name')->nullable()->after('attachment_path'),
            'attachment_mime' => fn (Blueprint $t) => $t->string('attachment_mime', 120)->nullable()->after('attachment_name'),
            'attachment_bytes' => fn (Blueprint $t) => $t->unsignedInteger('attachment_bytes')->nullable()->after('attachment_mime'),
        ];

        foreach ($columns as $name => $add) {
            if (! Schema::hasColumn('notices', $name)) {
                Schema::table('notices', fn (Blueprint $table) => $add($table));
            }
        }
    }

    public function down(): void
    {
        foreach (['attachment_bytes', 'attachment_mime', 'attachment_name', 'attachment_path', 'attachment_disk', 'link_url'] as $name) {
            if (Schema::hasColumn('notices', $name)) {
                Schema::table('notices', fn (Blueprint $table) => $table->dropColumn($name));
            }
        }
    }
};
