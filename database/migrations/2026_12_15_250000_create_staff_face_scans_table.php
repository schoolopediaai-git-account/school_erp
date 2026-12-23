<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every face scan on a kiosk, accepted or not (staff-face-kiosk-contract.md
 * 2.6): the taker, the phone, the match scores, the small photo and where
 * the phone was. The day's row in staff_attendances is rebuilt from the
 * accepted ones. Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_face_scans')) {
            return;
        }

        Schema::create('staff_face_scans', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('staff_face_devices')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('staff_id')->nullable()->constrained('staff')->cascadeOnDelete();
            $table->foreignId('staff_attendance_id')->nullable()->constrained('staff_attendances')->nullOnDelete();
            $table->string('kind', 3)->nullable();
            $table->string('result', 10);
            $table->string('reason', 200)->nullable();
            $table->decimal('score', 5, 4)->nullable();
            $table->decimal('second_score', 5, 4)->nullable();
            $table->boolean('live_check')->default(false);
            $table->string('photo_path', 255)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_m', 7, 1)->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('nonce', 64)->unique();
            $table->dateTime('scanned_at');
            $table->timestamps();

            $table->index(['school_id', 'scanned_at'], 'idx_staff_face_scans_school_time');
            $table->index(['staff_id', 'scanned_at'], 'idx_staff_face_scans_staff_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_face_scans');
    }
};
