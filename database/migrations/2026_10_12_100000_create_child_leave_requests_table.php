<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Leave for a child: a parent sends a leave note for one of their own
 * children from the app, and the class teacher of the child's section (or
 * somebody who sees every class) approves or refuses it. Written only by
 * ChildLeaveService.
 *
 * The class and section are copied from the child's enrolment when the note
 * is sent, so "the notes of my section" is one indexed condition and a note
 * still reads correctly after the child changes section.
 *
 * status is a state machine, not a vocabulary: PENDING, APPROVED, REJECTED
 * (decision_note holds the reason), CANCELLED (taken back by the parent
 * while it was still waiting). `days` is the number of school days the note
 * covers - Sundays and student holidays inside it do not count.
 *
 * The attachment is the five attachment_* columns every record with one file
 * carries (Support\Files\Attachment): a photo of a doctor's note, or a PDF.
 *
 * Resumable: the table is created only if missing, the CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('child_leave_requests')) {
            Schema::create('child_leave_requests', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained('academic_sessions');
                $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
                $table->foreignId('enrollment_id')->nullable()->constrained('enrollments')->nullOnDelete();
                $table->foreignId('school_class_id')->constrained('school_classes');
                $table->foreignId('section_id')->nullable()->constrained('sections');

                $table->date('from_date');
                $table->date('to_date');
                $table->unsignedSmallInteger('days');
                $table->string('reason', 500);

                $table->string('attachment_disk', 30)->nullable();
                $table->string('attachment_path', 255)->nullable();
                $table->string('attachment_name', 255)->nullable();
                $table->string('attachment_mime', 120)->nullable();
                $table->unsignedInteger('attachment_bytes')->nullable();

                $table->string('status', 10)->default('PENDING');
                $table->foreignId('asked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('decided_at')->nullable();
                $table->string('decision_note', 500)->nullable();
                $table->timestamps();

                // The class teacher's queue: their section, this status.
                $table->index(['school_id', 'academic_session_id', 'school_class_id', 'section_id', 'status'], 'idx_child_leave_section');
                // One child's notes, and "is this child on approved leave that day".
                $table->index(['student_id', 'status', 'from_date', 'to_date'], 'idx_child_leave_student');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'child_leave_requests')
            ->where('CONSTRAINT_NAME', 'chk_child_leave_status')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE child_leave_requests ADD CONSTRAINT chk_child_leave_status CHECK (status IN ('PENDING','APPROVED','REJECTED','CANCELLED'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('child_leave_requests');
    }
};
