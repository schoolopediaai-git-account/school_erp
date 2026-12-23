<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Homework (M06-01): what a teacher sets one class-section, and what that
 * section's parents read on the app.
 *
 * **One row per class-section**, not one per student. Homework is set to a
 * section as a whole, and a parent sees it through their child's enrolment -
 * so a child who changes section sees the new section's homework from that
 * day, without anybody copying rows.
 *
 * **One attachment at most** - a PDF or a Word file - and **one link**. The
 * file sits on the private disk and is only ever reached through a
 * short-lived signed address (HomeworkService::attachmentUrl), because a
 * worksheet with a child's name on it is not something to leave at a public
 * URL. The link is whatever the teacher pasted: a video, a Drive folder.
 *
 * Submitting and marking homework are not here yet: the owner's first cut is
 * "the teacher sets it, the parent sees it".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('homeworks')) {
            return;
        }

        Schema::create('homeworks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();

            $table->foreignId('school_class_id')->constrained('school_classes')->cascadeOnDelete();
            $table->foreignId('section_id')->constrained()->cascadeOnDelete();
            // Optional: "read chapter 4" set by the class teacher belongs to no one subject.
            $table->foreignId('subject_id')->nullable()->constrained()->nullOnDelete();

            $table->string('title', 160);
            $table->text('description')->nullable();

            // The day it was set, and the day it is due. Due may be left open.
            $table->date('assigned_on');
            $table->date('due_on')->nullable();

            $table->string('link_url', 500)->nullable();

            $table->string('attachment_disk', 20)->nullable();
            $table->string('attachment_path')->nullable();
            // What the teacher called it - shown and used as the download name.
            $table->string('attachment_name')->nullable();
            $table->string('attachment_mime', 120)->nullable();
            $table->unsignedInteger('attachment_bytes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // What every list asks: this section's homework, newest first.
            $table->index(['school_id', 'academic_session_id', 'school_class_id', 'section_id', 'assigned_on'], 'idx_homeworks_section');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('homeworks');
    }
};
