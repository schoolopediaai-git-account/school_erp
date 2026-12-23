<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exam attendance (owner, 2026-10-26): the days a student attended out of
 * the days counted, as a report card prints it ("120/134").
 *
 * It is worked out from Student attendance between an exam's
 * attendance_from and attendance_to (blank: the session's start, and today
 * or the session's end). A row here is a correction typed on Examination ->
 * Exam attendance; a student with no row reads the daily register.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('exams', 'attendance_from')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->date('attendance_from')->nullable()->after('ends_on');
                $table->date('attendance_to')->nullable()->after('attendance_from');
            });
        }

        if (Schema::hasTable('exam_attendance_days')) {
            return;
        }

        Schema::create('exam_attendance_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            // Half days count as half.
            $table->decimal('attended', 5, 1);
            $table->unsignedSmallInteger('out_of');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['exam_id', 'student_id']);
            $table->index(['exam_id', 'school_class_id', 'section_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_attendance_days');

        if (Schema::hasColumn('exams', 'attendance_from')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->dropColumn(['attendance_from', 'attendance_to']);
            });
        }
    }
};
