<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved exam schedules (owner, 2026-12-02): which subjects an exam's admit
 * cards print, for a section - of all, theory or practical subjects, and for
 * everybody or only the students who take one optional subject.
 *
 * Nothing saved = every subject prints. Dates, times and rooms stay where
 * they were. Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admit_card_schedules')) {
            return;
        }

        Schema::create('admit_card_schedules', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained('academic_sessions')->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained('exams')->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained('school_classes')->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->cascadeOnDelete();
            // all | theory | practical
            $table->string('subject_type', 10)->default('all');
            // Only the students who take this optional subject.
            $table->foreignId('optional_subject_id')->nullable()->constrained('subjects')->cascadeOnDelete();
            $table->json('subject_ids');
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['exam_id', 'school_class_id', 'section_id'], 'idx_admit_card_schedules_exam_class');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admit_card_schedules');
    }
};
