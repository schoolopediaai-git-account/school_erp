<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last attendance status a child's parents were sent a push about, per
 * day (AttendancePushService). It is what keeps the daily attendance push to
 * one per child per day: saving the register again with the same status
 * sends nothing, and a changed status sends one correction.
 *
 * Only push bookkeeping - the register itself is student_attendance.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attendance_pushes')) {
            return;
        }

        Schema::create('attendance_pushes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->date('date');
            $table->string('status', 3);
            $table->timestamps();

            $table->unique(['student_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_pushes');
    }
};
