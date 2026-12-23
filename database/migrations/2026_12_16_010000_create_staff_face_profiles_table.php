<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One Face ID per staff member with a registered face (staff-face-desktop-plan.md
 * 4a, staff-face-desk-contract.md 1): FID-0001 and so on, never reused in a
 * school. Registering again keeps the row and the Face ID (version + 1);
 * removing the face, or the staff member leaving, retires it (retired_at).
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_face_profiles')) {
            return;
        }

        Schema::create('staff_face_profiles', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->string('face_id', 20);
            $table->unsignedInteger('version')->default(1);
            $table->string('model_version', 40);
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('registered_at');
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'staff_id'], 'uq_staff_face_profiles_school_staff');
            $table->unique(['school_id', 'face_id'], 'uq_staff_face_profiles_school_face');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_face_profiles');
    }
};
