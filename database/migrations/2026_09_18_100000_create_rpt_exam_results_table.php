<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The exam read model (M12-08, PROJECT_PLAN 8.5).
 *
 * MySQL has no materialized views (ADR-014), so the figures a summary or a
 * dashboard shows - how many sat, how many passed, the average, the highest -
 * are worked out once and kept here, rather than added up over every stored
 * result on every page load.
 *
 * One row per result, class, section and subject:
 *
 *   - section_id null   the whole class;
 *   - subject_id null   the result overall, not one subject.
 *
 * So a class with two sections and six subjects has (1 + 2) x (1 + 6) rows.
 *
 * Written only by ExamReportService: a result's rows are replaced whole when
 * the result is made (event-driven), and every result is rebuilt nightly on
 * the reports queue (the safety net against drift, R-18). `refreshed_at` is
 * what the screen shows, so "why is this number old" answers itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rpt_exam_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('result_setup_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->cascadeOnDelete();

            // For a subject: those who have it. Overall: every result.
            $table->unsignedSmallInteger('appeared')->default(0);
            $table->unsignedSmallInteger('passed')->default(0);
            // Overall only; a subject is passed or not.
            $table->unsignedSmallInteger('compartment')->default(0);
            $table->unsignedSmallInteger('failed')->default(0);
            // Overall only: below the result's attendance rule.
            $table->unsignedSmallInteger('not_eligible')->default(0);
            // A mark still missing somewhere.
            $table->unsignedSmallInteger('incomplete')->default(0);
            // A subject only: absent on its paper.
            $table->unsignedSmallInteger('absent')->default(0);

            $table->decimal('average_percent', 5, 2)->nullable();
            $table->decimal('highest_percent', 5, 2)->nullable();
            $table->decimal('lowest_percent', 5, 2)->nullable();
            // {"A": 12, "B": 20, ...} in the order the scale gives them.
            $table->json('grades')->nullable();

            $table->timestamp('refreshed_at');

            $table->index(['result_setup_id', 'school_class_id', 'section_id'], 'idx_rpt_exam_results_class');
            $table->index(['academic_session_id', 'subject_id'], 'idx_rpt_exam_results_subject');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rpt_exam_results');
    }
};
