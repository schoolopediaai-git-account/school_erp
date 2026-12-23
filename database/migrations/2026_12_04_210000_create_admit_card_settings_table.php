<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an exam's admit cards say besides the schedule (owner, 2026-12-04,
 * as in the old ERP): the exam name printed on the card and the numbered
 * instructions. One row an exam, for every class that sits it.
 *
 * No row: the exam's own name and the default instructions
 * (AdmitCardService::DEFAULT_INSTRUCTIONS). title null = the exam's own
 * name; '' = print no name. Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admit_card_settings')) {
            return;
        }

        Schema::create('admit_card_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained('academic_sessions')->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained('exams')->cascadeOnDelete();
            $table->string('title', 100)->nullable();
            $table->json('instructions');
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('exam_id', 'uq_admit_card_settings_exam');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admit_card_settings');
    }
};
