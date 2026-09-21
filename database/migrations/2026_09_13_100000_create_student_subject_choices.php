<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional subjects: which of a class's subjects a student chooses rather
 * than simply takes (M04-02, ADR-019).
 *
 * Two halves:
 *
 *   - the class says which of its subjects are optional, and which of them
 *     belong to one choice - "Third language: Sanskrit or French" is a group
 *     a student picks exactly one of, while an ungrouped optional subject is
 *     a plain yes or no;
 *   - the student says what they chose, for one session. Next year is a new
 *     row, and last year's marksheet still resolves against the old one.
 *
 * A core subject is never stored here: everybody takes it, and writing 310
 * rows a class to say so is a table that can only drift from the truth. A
 * student's subjects are the class's core plus these rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_subject', function (Blueprint $table) {
            // Optional in this class: chosen by the student, not taken by all.
            $table->boolean('is_optional')->default(false)->after('is_active');
            // Subjects sharing a group are one choice: pick one of them.
            $table->string('option_group', 40)->nullable()->after('is_optional');
        });

        Schema::create('student_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            // The class and section they were in when they chose, so a move
            // mid-year does not rewrite what they studied.
            $table->foreignId('school_class_id')->constrained('school_classes')->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->string('option_group', 40)->nullable();
            $table->foreignId('chosen_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['academic_session_id', 'student_id', 'subject_id'], 'uq_student_subject');
            // One pick per group: the rule is a key, not screen logic.
            $table->unique(['academic_session_id', 'student_id', 'option_group'], 'uq_student_option_group');
            $table->index(['academic_session_id', 'school_class_id', 'section_id'], 'idx_student_subjects_section');
            $table->index(['academic_session_id', 'subject_id'], 'idx_student_subjects_subject');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_subjects');

        Schema::table('class_subject', function (Blueprint $table) {
            $table->dropColumn(['is_optional', 'option_group']);
        });
    }
};
