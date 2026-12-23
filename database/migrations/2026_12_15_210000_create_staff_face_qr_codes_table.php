<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The day's QR on the office screen (staff-face-kiosk-contract.md 2.2): a
 * random code saved only as its hash, good for 75 seconds and only today.
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_face_qr_codes')) {
            return;
        }

        Schema::create('staff_face_qr_codes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash', 64)->unique();
            $table->date('valid_on');
            $table->dateTime('expires_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['school_id', 'valid_on'], 'idx_staff_face_qr_codes_school_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_face_qr_codes');
    }
};
