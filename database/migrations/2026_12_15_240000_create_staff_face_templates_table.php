<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registered faces (staff-face-kiosk-contract.md 2.5): 3 to 5 face prints a
 * staff member, each a packed float32 list, with the model that made it.
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_face_templates')) {
            return;
        }

        Schema::create('staff_face_templates', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->binary('embedding');
            $table->unsignedSmallInteger('dims');
            $table->string('model_version', 40);
            $table->string('photo_path', 255)->nullable();
            $table->foreignId('enrolled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('enrolled_at');
            $table->timestamps();

            $table->index(['school_id', 'model_version'], 'idx_staff_face_templates_school_model');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_face_templates');
    }
};
