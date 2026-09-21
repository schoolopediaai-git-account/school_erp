<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daily attendance for students and staff, and the days nobody is marked.
 *
 * One row per person per day. Re-marking a day updates that row rather than
 * adding another, so "save twice" can never double-count an absence - the
 * unique key is the guarantee, not the screen.
 *
 * A student row carries the class and section they were in *that day*. A
 * section change in November must not rewrite September's register, and a
 * register built by joining through today's enrolment would.
 *
 * Status is a code column, not a lookup: percentages, eligibility and the
 * absent alert all branch on it (ADR-017). The codes and what each counts for
 * are in App\Support\Attendance\AttendanceStatus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('enrollment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('school_class_id')->constrained('school_classes')->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->string('status', 4);
            $table->string('remark', 120)->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['student_id', 'date'], 'uq_student_attendance_day');
            // The day sheet and the register: one section, one day or one month.
            $table->index(['school_id', 'school_class_id', 'section_id', 'date'], 'idx_student_attendance_section_date');
            $table->index(['school_id', 'date', 'status'], 'idx_student_attendance_date_status');
        });

        Schema::create('staff_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->date('date');
            $table->string('status', 4);
            // Optional: most schools mark present/absent; some also want the
            // gate time, and a biometric sync (M05-07) will fill these.
            $table->time('check_in')->nullable();
            $table->time('check_out')->nullable();
            $table->string('remark', 120)->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['staff_id', 'date'], 'uq_staff_attendance_day');
            $table->index(['school_id', 'date', 'status'], 'idx_staff_attendance_date_status');
        });

        // Days the school is shut on top of Sundays: festivals, a declared
        // closure, the winter break. Nobody is marked on them and they do not
        // count as working days in a percentage.
        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->string('name', 80);
            $table->timestamps();

            $table->unique(['school_id', 'date'], 'uq_holidays_school_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
        Schema::dropIfExists('staff_attendances');
        Schema::dropIfExists('student_attendances');
    }
};
