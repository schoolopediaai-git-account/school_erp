<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings -> Attendance by location: one row per school - the school switch,
 * the allowed distance, the out rules, the working window and the school
 * timings the day's status comes from (staff-location-attendance-plan.md §7.1).
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_location_settings')) {
            return;
        }

        Schema::create('staff_location_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('is_enabled')->default(false);
            $table->unsignedInteger('allowed_distance_m')->default(50);
            $table->unsignedInteger('exit_buffer_m')->default(30);
            $table->unsignedInteger('out_after_minutes')->default(5);
            $table->unsignedInteger('window_before_minutes')->default(120);
            $table->unsignedInteger('window_after_minutes')->default(180);
            $table->time('school_start_time')->default('08:00:00');
            $table->time('school_end_time')->default('14:30:00');
            $table->unsignedInteger('grace_minutes')->default(10);
            $table->boolean('mark_late')->default(true);
            $table->time('half_day_after')->default('10:00:00');
            $table->time('half_day_if_checkout_before')->nullable();
            $table->unsignedInteger('keep_location_days')->default(90);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_location_settings');
    }
};
