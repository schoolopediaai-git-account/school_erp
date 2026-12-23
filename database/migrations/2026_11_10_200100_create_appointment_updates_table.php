<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The history of an appointment (appointments-plan.md §9): asked, confirmed,
 * moved, declined, cancelled, met or did not come - who did it and when.
 * Insert only: AppointmentUpdate refuses a change or a delete.
 *
 * status_from is null on the first row. user_name is copied in so the line
 * still reads after the login is gone.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('appointment_updates')) {
            return;
        }

        Schema::create('appointment_updates', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('appointment_id')->constrained('appointments')->cascadeOnDelete();
            $table->string('status_from', 10)->nullable();
            $table->string('status_to', 10);
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 120)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['appointment_id', 'id'], 'idx_appointment_updates_appointment');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_updates');
    }
};
