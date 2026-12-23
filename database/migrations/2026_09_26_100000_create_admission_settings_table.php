<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admission control (Online Admission, M27-05): one row per school.
 *
 *   - `academic_session_id` the session applicants are admitted into - often
 *     the one after the current year, so it is chosen, not assumed;
 *   - `is_open` and `last_date` decide whether a new application is taken;
 *   - `instructions` is the school's own text on the public page;
 *   - admission_setting_classes lists the classes open for applications.
 *
 * Guarded so a run that stopped half way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admission_settings')) {
            Schema::create('admission_settings', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->nullable()->constrained()->nullOnDelete();
                $table->boolean('is_open')->default(false);
                $table->date('last_date')->nullable();
                $table->text('instructions')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique('school_id', 'uq_admission_settings_school');
            });
        }

        if (! Schema::hasTable('admission_setting_classes')) {
            Schema::create('admission_setting_classes', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('admission_setting_id')->constrained()->cascadeOnDelete();
                $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['admission_setting_id', 'school_class_id'], 'uq_admission_setting_class');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_setting_classes');
        Schema::dropIfExists('admission_settings');
    }
};
