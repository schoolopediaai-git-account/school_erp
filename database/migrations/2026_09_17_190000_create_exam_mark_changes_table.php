<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The marks change log (M11-07).
 *
 * A mark or grade that already had a value and is changed or cleared, and a
 * subject list being submitted or reopened, each leave a row: what it was,
 * what it became, who, when, and - for a reopen - why. A first entry is not a
 * change; the mark itself says who entered it.
 *
 * Rows are only ever added. Nothing in the application updates or deletes
 * them, so "who changed Aarav's marks after they were handed in" always has an
 * answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_mark_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            // Null for a list-wide event (submitted, reopened).
            $table->foreignId('student_id')->nullable()->constrained()->cascadeOnDelete();
            // Null for a grade, which has no parts.
            $table->foreignId('exam_component_id')->nullable()->constrained()->nullOnDelete();
            // CHANGED, CLEARED, SUBMITTED, REOPENED
            $table->string('action', 12);
            $table->string('old_value', 12)->nullable();
            $table->string('new_value', 12)->nullable();
            $table->string('note', 200)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['exam_id', 'school_class_id', 'section_id', 'subject_id', 'created_at'], 'idx_exam_mark_changes_sheet');
            $table->index(['student_id', 'created_at'], 'idx_exam_mark_changes_student');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_mark_changes');
    }
};
