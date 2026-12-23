<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phones started as the face attendance kiosk, one row per phone per day
 * (staff-face-kiosk-contract.md 2.3), under the login that scanned the QR.
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_face_devices')) {
            return;
        }

        Schema::create('staff_face_devices', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('valid_on');
            $table->string('session_id', 100);
            $table->dateTime('linked_at');
            $table->dateTime('last_scan_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->dateTime('stopped_at')->nullable();
            $table->foreignId('stopped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['school_id', 'valid_on'], 'idx_staff_face_devices_school_day');
            $table->index(['user_id', 'valid_on'], 'idx_staff_face_devices_user_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_face_devices');
    }
};
