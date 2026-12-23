<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admit cards shown to parents on the mobile app (owner, 2026-11-12). The
 * office shows an exam's admit cards to the parents of one class at a time;
 * a row here means "the parents of this class can see this exam's card".
 * Hiding them again deletes the row - there is nothing else to keep.
 *
 * One row an exam and class (uq_admit_card_releases_exam_class), so two
 * people pressing "Show to parents" together make one row and one message.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admit_card_releases')) {
            return;
        }

        Schema::create('admit_card_releases', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained('academic_sessions')->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained('exams')->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained('school_classes')->cascadeOnDelete();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('released_at');
            $table->timestamps();

            $table->unique(['exam_id', 'school_class_id'], 'uq_admit_card_releases_exam_class');
            $table->index(['academic_session_id', 'school_class_id'], 'idx_admit_card_releases_session_class');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admit_card_releases');
    }
};
