<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Normal subjects one student does not take (owner, 2026-12-31).
 *
 * Everybody takes the normal subjects of their class and section, so those are
 * still not stored per student. Only the exception is: a row here says this
 * student does not take this normal subject, for one session.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_dropped_subjects')) {
            return;
        }

        Schema::create('student_dropped_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            // The class it was said in: it means nothing once the student is
            // moved to another class.
            $table->foreignId('school_class_id')->constrained('school_classes')->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dropped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['academic_session_id', 'student_id', 'subject_id'], 'uq_student_dropped_subject');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_dropped_subjects');
    }
};
