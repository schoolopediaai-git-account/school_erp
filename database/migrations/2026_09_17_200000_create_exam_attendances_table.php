<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exam attendance (M11-04): who sat each paper.
 *
 * One row a student a paper, taken section by section in the exam hall on the
 * paper's day. Marks entry reads it - a student absent from the paper is
 * flagged, and their written parts can be filled with AB in one go - but the
 * mark itself is still what the teacher types (ADR-019: absent is its own
 * flag, never a 0).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_present')->default(true);
            $table->string('remark', 120)->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['exam_subject_id', 'student_id'], 'uq_exam_attendance');
            $table->index(['exam_id', 'school_class_id', 'section_id', 'subject_id'], 'idx_exam_attendance_sheet');
        });

        // Everybody who invigilates takes it: every role that starts with
        // marks entry. A role the school has edited is given it once.
        foreach (DB::table('roles')->whereNotNull('abilities_configured_at')
            ->whereIn('id', DB::table('role_abilities')->where('ability', 'exam.marks.enter')->select('role_id'))
            ->pluck('id') as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId, 'ability' => 'exams.attendance', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'exams.attendance')->delete();
        Schema::dropIfExists('exam_attendances');
    }
};
