<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks entry (M11-06, M11-07): what each student got.
 *
 *   - `exam_marks`       one box: a student's marks in one part of one
 *                        subject's paper - "Notebook 4.5", or absent. Only the
 *                        parts typed in are stored; a part brought in from
 *                        earlier tests is worked out when it is read, so it can
 *                        never disagree with the tests it comes from.
 *   - `exam_mark_sheets` one subject list: a section's students in one subject
 *                        of one exam, and whether its teacher has submitted it.
 *                        Submitted is locked until somebody allowed reopens it.
 *
 * Marks are stored to two decimals because schools give half marks; absent is
 * its own flag, never a 0, because "absent" and "scored nothing" print
 * differently and count differently once a result is made (ADR-019).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_component_id')->constrained()->cascadeOnDelete();
            $table->decimal('marks', 5, 2)->nullable();
            $table->boolean('is_absent')->default(false);
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['exam_component_id', 'subject_id', 'student_id'], 'uq_exam_mark');
            $table->index(['exam_id', 'subject_id', 'student_id'], 'idx_exam_marks_student');
            $table->index(['exam_id', 'school_class_id', 'section_id', 'subject_id'], 'idx_exam_marks_sheet');
        });

        Schema::create('exam_mark_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            // DRAFT while marks go in; SUBMITTED once the teacher hands it in.
            $table->string('status', 12)->default('DRAFT');
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['exam_id', 'school_class_id', 'section_id', 'subject_id'], 'uq_exam_mark_sheet');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_mark_sheets');
        Schema::dropIfExists('exam_marks');
    }
};
