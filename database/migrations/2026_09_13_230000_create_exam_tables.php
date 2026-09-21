<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exam setup (M11-02): the exams a session holds, the classes that sit each
 * one, and every paper - which subject, what it is marked out of, and when.
 *
 * Three tables:
 *
 *   - `exams`          Half Yearly, Periodic Test 1 - one row a sitting
 *   - `exam_classes`   the classes that sit it
 *   - `exam_subjects`  one paper: exam x class x subject, its maximum marks
 *                      and its date. Per class, not per section - every
 *                      section of Class VIII sits the same Science paper.
 *
 * **Maximum marks live here and nowhere else.** They came off the subject
 * master on 2026-09-13 because they belong to the exam: a unit test and the
 * annual exam mark the same Science differently. The pass mark does not - it
 * is the subject's percentage (`subjects.pass_percent`), applied to whatever
 * this paper totals. Whether marks are entered at all is the subject's
 * `result_as`; a graded subject has a paper with no maximum marks.
 *
 * **No board rules here.** Grade bands, weightage between exams and
 * assessment components come from the board profile (ADR-019, M11-05), each
 * with its circular reference. Everything in these tables is what the school
 * itself types in.
 *
 * A null maximum is "this paper has no such part", not 0 - a Class VIII
 * English paper has no practical, and nobody decided it was worth zero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('code', 20);
            // UNIT_TEST, PERIODIC_TEST, TERM, PRE_BOARD, PRACTICAL, OTHER.
            $table->string('kind', 20)->default('TERM');
            // Term 1, Term 2 - or null for an exam that belongs to no term.
            $table->unsignedTinyInteger('term')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            // DRAFT while it is being set up; PUBLISHED once the date sheet is
            // out and teachers (and the app) can see it.
            $table->string('status', 12)->default('DRAFT');
            $table->string('note', 200)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['academic_session_id', 'code'], 'uq_exams_session_code');
            $table->index(['school_id', 'academic_session_id', 'starts_on'], 'idx_exams_session_dates');
        });

        Schema::create('exam_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['exam_id', 'school_class_id'], 'uq_exam_class');
        });

        Schema::create('exam_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('theory_max')->nullable();
            $table->unsignedSmallInteger('practical_max')->nullable();
            $table->unsignedSmallInteger('internal_max')->nullable();
            $table->date('exam_on')->nullable();
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->timestamps();

            $table->unique(['exam_id', 'school_class_id', 'subject_id'], 'uq_exam_paper');
            // The clash check: one class, one day.
            $table->index(['school_class_id', 'exam_on'], 'idx_exam_papers_class_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_subjects');
        Schema::dropIfExists('exam_classes');
        Schema::dropIfExists('exams');
    }
};
