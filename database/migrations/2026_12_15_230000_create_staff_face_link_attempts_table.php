<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Refused attempts to start a face attendance kiosk
 * (staff-face-kiosk-contract.md 2.4): who tried, why it was refused, and
 * from which phone. Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_face_link_attempts')) {
            return;
        }

        Schema::create('staff_face_link_attempts', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 200);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->dateTime('created_at');

            $table->index(['school_id', 'created_at'], 'idx_staff_face_link_attempts_school_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_face_link_attempts');
    }
};
