<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff chat's settings, one row per school (docs/design/staff-chat-plan.md
 * 2 item 13, 4.3, 9). In the **main** database - only the messages, files,
 * read marks and log live in the chat database. Read with
 * ChatSetting::current(), which makes the row with the defaults the first
 * time, as every module's settings row does.
 *
 * Defaults (owner, 2026-11-13): 5 MB a file, a group of up to 100, edit
 * within 15 minutes, delete for everyone within 60.
 *
 * The file types a school may allow are a list (lookups, type
 * `chat_file_type`), not options typed into a screen; each value's code is
 * the file extension. allowed_file_types holds the codes the school ticked;
 * NULL means every value of the list. Program files (.exe, .php, .js ...)
 * are never on it and are refused whatever is ticked (ChatSettingsService).
 *
 * Resumable: the table is created only if missing, and the list rows are
 * insert-or-ignore.
 */
return new class extends Migration
{
    public function up(): void
    {
        LookupBackfill::seed('chat_file_type', [
            ['jpg', 'Photo (JPG)'],
            ['png', 'Photo (PNG)'],
            ['webp', 'Photo (WEBP)'],
            ['pdf', 'PDF'],
            ['doc', 'Word (DOC)'],
            ['docx', 'Word (DOCX)'],
            ['xls', 'Excel (XLS)'],
            ['xlsx', 'Excel (XLSX)'],
            ['ppt', 'PowerPoint (PPT)'],
            ['pptx', 'PowerPoint (PPTX)'],
            ['txt', 'Text (TXT)'],
            ['zip', 'ZIP'],
        ]);

        if (Schema::hasTable('chat_settings')) {
            return;
        }

        Schema::create('chat_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->unique('uq_chat_settings_school')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('max_file_mb')->default(5);
            $table->json('allowed_file_types')->nullable();
            $table->unsignedSmallInteger('max_group_members')->default(100);
            $table->unsignedSmallInteger('edit_minutes')->default(15);
            $table->unsignedSmallInteger('delete_minutes')->default(60);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_settings');
    }
};
