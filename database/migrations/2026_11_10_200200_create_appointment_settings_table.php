<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per school: how parent appointments behave (appointments-plan.md
 * §9). book_days_ahead - how many days ahead a parent may ask for - starts at
 * 14. Read with AppointmentSetting::current(), which makes the row with the
 * defaults the first time, as every module's settings row does.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('appointment_settings')) {
            return;
        }

        Schema::create('appointment_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->unique('uq_appointment_settings_school')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('book_days_ahead')->default(14);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_settings');
    }
};
