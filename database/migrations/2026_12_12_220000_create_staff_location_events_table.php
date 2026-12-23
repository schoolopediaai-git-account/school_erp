<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The in / out log of staff attendance by location: every event the staff
 * app sends, accepted or not, with the phone and the IP it came from
 * (staff-location-attendance-plan.md §7.1). The day's row in
 * staff_attendances is rebuilt from the accepted ones.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_location_events')) {
            return;
        }

        Schema::create('staff_location_events', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignId('staff_attendance_id')->nullable()->constrained('staff_attendances')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 3);
            $table->dateTime('event_time');
            $table->dateTime('received_at');
            $table->boolean('sent_late')->default(false);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_m', 7, 1)->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->boolean('is_mock_location')->default(false);
            $table->string('device_model', 100)->nullable();
            $table->string('os_version', 50)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->string('device_id', 100)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('source', 10);
            $table->string('result', 10);
            $table->string('reason', 200)->nullable();
            $table->string('nonce', 64)->unique();
            $table->string('note', 255)->nullable();
            $table->foreignId('noted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('noted_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'event_time'], 'idx_staff_location_events_school_time');
            $table->index(['staff_id', 'event_time'], 'idx_staff_location_events_staff_time');
            $table->index(['staff_attendance_id'], 'idx_staff_location_events_attendance');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_location_events');
    }
};
