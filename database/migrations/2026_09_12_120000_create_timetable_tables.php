<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The routine itself: a timetable and the periods in it (M04-08, M04-09,
 * M04-12).
 *
 * A timetable is a version, not a live grid. The generator writes a DRAFT;
 * publishing sets the day it takes effect and archives the one it replaces,
 * so a routine changed in November never rewrites what October actually ran
 * (ADR-011). Nothing is ever edited in place.
 *
 * The clash rules are unique keys, not screen logic: one class-section in a
 * period, and one teacher and one room at a clock time - per timetable. A
 * period with no room named uses the section's own classroom, and those
 * rows carry a null room, which a unique key ignores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('timetables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('status', 12)->default('DRAFT');
            // The first day it runs. Null while it is a draft.
            $table->date('effective_from')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            // How the run went: placed, unplaced, seconds, and what could not
            // be placed with the reason - what the review screen reads.
            $table->json('stats')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'academic_session_id', 'status'], 'idx_timetables_status');
        });

        Schema::create('timetable_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('timetable_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->foreignId('room_id')->nullable()->constrained()->nullOnDelete();
            // ISO weekday (1 = Monday) and the period number on that day's bell.
            $table->unsignedTinyInteger('weekday');
            $table->unsignedTinyInteger('period_no');
            // The clock time the period runs at, copied from the bell. A period
            // number means nothing across two bells - the pre-primary wing's
            // period 3 is not the main school's - so the time is what a clash
            // is measured on, here and in the unique keys below.
            $table->time('starts_at');
            $table->time('ends_at');
            // The two halves of a practical, so a change moves both.
            $table->boolean('is_double')->default(false);
            // Set by hand: the generator leaves it where it is when it runs again.
            $table->boolean('is_locked')->default(false);
            $table->timestamps();

            $table->unique(['timetable_id', 'school_class_id', 'section_id', 'weekday', 'period_no'], 'uq_entries_section_slot');
            $table->unique(['timetable_id', 'staff_id', 'weekday', 'starts_at'], 'uq_entries_teacher_slot');
            $table->unique(['timetable_id', 'room_id', 'weekday', 'starts_at'], 'uq_entries_room_slot');
            $table->index(['timetable_id', 'weekday', 'period_no'], 'idx_entries_slot');
            $table->index(['timetable_id', 'staff_id'], 'idx_entries_teacher');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timetable_entries');
        Schema::dropIfExists('timetables');
    }
};
