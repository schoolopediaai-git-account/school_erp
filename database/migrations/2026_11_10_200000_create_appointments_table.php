<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Parent appointments (docs/design/appointments-plan.md §9). Written only by
 * AppointmentService.
 *
 * A parent asks from the app (source "app", status "waiting") to meet
 * somebody (meet_with_id, the appointment_with list) on a day (asked_on) in a
 * time slot (slot_id, the appointment_slot list). The desk confirms a date and
 * time (confirmed_on / confirmed_time) - again, when it reschedules - or
 * declines (decline_reason_id + decline_note). Afterwards it is "done" or
 * "no_show". A parent who phones is written in at the desk (source "desk"),
 * confirmed straight away.
 *
 * status is a state machine, not a vocabulary: a CHECK, no lookup.
 * reminded_at is set once the morning reminder push went out (or when the
 * appointment was confirmed on its own day, whose push is reminder enough).
 *
 * Resumable: the table is created only if missing, the CHECKs only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('appointments')) {
            Schema::create('appointments', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->nullable()->constrained('academic_sessions')->nullOnDelete();
                $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
                $table->foreignId('guardian_id')->nullable()->constrained('guardians')->nullOnDelete();
                $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();

                $table->foreignId('meet_with_id')->constrained('lookups')->restrictOnDelete();
                $table->foreignId('slot_id')->nullable()->constrained('lookups')->restrictOnDelete();
                $table->date('asked_on');
                $table->text('reason');

                $table->string('status', 10)->default('waiting');
                $table->date('confirmed_on')->nullable();
                $table->time('confirmed_time')->nullable();
                $table->foreignId('meet_staff_id')->nullable()->constrained('staff')->nullOnDelete();
                $table->string('note_to_parent', 500)->nullable();
                $table->foreignId('decline_reason_id')->nullable()->constrained('lookups')->restrictOnDelete();
                $table->string('decline_note', 500)->nullable();
                $table->string('source', 4)->default('app');
                $table->foreignId('visitor_id')->nullable()->constrained('visitors')->nullOnDelete();

                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('decided_at')->nullable();
                $table->dateTime('reminded_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                // The list: a status, by the day asked for.
                $table->index(['school_id', 'status', 'asked_on'], 'idx_appointments_status');
                // Today's and the coming confirmed ones, and the reminder.
                $table->index(['school_id', 'confirmed_on'], 'idx_appointments_confirmed');
                // "One open request a day" and a parent's own list.
                $table->index(['student_id', 'asked_on'], 'idx_appointments_student');
            });
        }

        $this->check('chk_appointments_status', "status IN ('waiting','confirmed','declined','cancelled','done','no_show')");
        $this->check('chk_appointments_source', "source IN ('app','desk')");
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'appointments')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE appointments ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};
