<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a timetable is built from (M04-03 to M04-07): the school's bell, its
 * rooms, how many periods each subject gets in each class, who teaches it,
 * and what each teacher can take. The routine itself - which period goes
 * where - comes with the builder and the generator; nothing here is a
 * timetable yet.
 *
 * Two kinds of row on purpose:
 *
 *   - school-wide and lasting: the bell, rooms, a subject's weekly load in a
 *     class, a teacher's limits and what they can teach. These change rarely
 *     and carry over from one session to the next;
 *   - per session: the class teacher and the subject teacher of a section.
 *     Next year's VI-A is a different set of children with a different
 *     teacher, and last year's answer must stay readable.
 *
 * Kinds and preferences are code columns: the generator branches on them
 * (ADR-017).
 */
return new class extends Migration
{
    public function up(): void
    {
        // A timing set: the main school's, and usually a shorter one for the
        // pre-primary wing. `days` is ISO weekday => teaching periods that day,
        // so a Saturday can run five periods on the same bell; 0 is shut.
        Schema::create('bell_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('is_default')->default(false);
            $table->json('days');
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'uq_bell_schedules_school_name');
        });

        // The day, top to bottom: assembly, periods and breaks with their
        // times. A period's number is stored, not worked out on every read,
        // because the routine will point at "Tuesday, period 3".
        Schema::create('bell_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bell_schedule_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->string('kind', 10);
            $table->unsignedTinyInteger('period_no')->nullable();
            $table->string('label', 40)->nullable();
            $table->time('starts_at');
            $table->time('ends_at');
            $table->timestamps();

            $table->index(['bell_schedule_id', 'sequence'], 'idx_bell_slots_order');
        });

        // Classes without a timing of their own follow the school default.
        Schema::table('school_classes', function (Blueprint $table) {
            $table->foreignId('bell_schedule_id')->nullable()->after('stream_code')
                ->constrained()->nullOnDelete();
        });

        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('kind', 16)->default('CLASSROOM');
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'uq_rooms_school_name');
        });

        // A section's own room, where its periods happen unless the subject
        // needs a lab or the ground.
        Schema::table('school_class_section', function (Blueprint $table) {
            $table->foreignId('room_id')->nullable()->after('capacity')->constrained()->nullOnDelete();
        });

        // A subject's weekly load in a class, and the rules for placing it.
        // Null periods: the subject is on the class but not in its timetable.
        Schema::table('class_subject', function (Blueprint $table) {
            $table->unsignedTinyInteger('periods_per_week')->nullable()->after('internal_pass');
            // How many of those periods come as a back-to-back pair (a practical).
            $table->unsignedTinyInteger('double_periods')->default(0)->after('periods_per_week');
            $table->unsignedTinyInteger('max_per_day')->default(1)->after('double_periods');
            // Null: the section's own room. Otherwise the kind of room it needs.
            $table->string('room_kind', 16)->nullable()->after('max_per_day');
            $table->string('prefer', 10)->default('ANY')->after('room_kind');
        });

        Schema::create('class_teachers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['academic_session_id', 'school_class_id', 'section_id'], 'uq_class_teachers_section');
            $table->index(['academic_session_id', 'staff_id'], 'idx_class_teachers_staff');
        });

        Schema::create('subject_teachers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['academic_session_id', 'school_class_id', 'section_id', 'subject_id'], 'uq_subject_teachers_section_subject');
            $table->index(['academic_session_id', 'staff_id'], 'idx_subject_teachers_staff');
        });

        // What a teacher can take. No row means the school defaults.
        // `unavailable` lists "weekday-period" pairs ("1-2" is Monday, period
        // 2) the generator must leave free - the vice principal's office hour.
        Schema::create('teacher_limits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->unique()->constrained('staff')->cascadeOnDelete();
            $table->unsignedTinyInteger('max_per_day')->default(7);
            $table->unsignedTinyInteger('max_per_week')->default(32);
            $table->unsignedTinyInteger('max_in_a_row')->default(4);
            $table->json('unavailable')->nullable();
            $table->timestamps();
        });

        // The subjects a teacher can teach - what the subject-teacher picker
        // offers first. Not a promise they teach it this year.
        Schema::create('staff_subject', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['staff_id', 'subject_id'], 'uq_staff_subject');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_subject');
        Schema::dropIfExists('teacher_limits');
        Schema::dropIfExists('subject_teachers');
        Schema::dropIfExists('class_teachers');

        Schema::table('class_subject', function (Blueprint $table) {
            $table->dropColumn(['periods_per_week', 'double_periods', 'max_per_day', 'room_kind', 'prefer']);
        });

        Schema::table('school_class_section', function (Blueprint $table) {
            $table->dropConstrainedForeignId('room_id');
        });

        Schema::dropIfExists('rooms');

        Schema::table('school_classes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bell_schedule_id');
        });

        Schema::dropIfExists('bell_slots');
        Schema::dropIfExists('bell_schedules');
    }
};
