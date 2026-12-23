<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * History of every manual change to a staff day: which field, old and new
 * value, who and when (staff-location-attendance-plan.md §7.1 point 4).
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_attendance_changes')) {
            return;
        }

        Schema::create('staff_attendance_changes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_attendance_id')->constrained('staff_attendances')->cascadeOnDelete();
            $table->string('field', 20);
            $table->string('old_value', 40)->nullable();
            $table->string('new_value', 40)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 200)->nullable();
            $table->dateTime('changed_at');

            $table->index(['staff_attendance_id', 'changed_at'], 'idx_staff_attendance_changes_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_attendance_changes');
    }
};
