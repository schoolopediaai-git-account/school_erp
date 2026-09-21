<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seat plan (M11-03, M11-08): where each student sits on an exam day.
 *
 *   - `exam_seat_plans`      one exam, one day. How the students were spread:
 *                            MIX (no two of a class side by side) or CLASS
 *                            (a class, then the next).
 *   - `exam_seat_plan_rooms` the rooms used that day, each laid out as rows
 *                            and columns of seats, with its invigilator.
 *   - `exam_seats`           a student in a seat, and the paper they sit.
 *
 * A room is one of the school's rooms (Timetable → Rooms), so a hall is
 * named once and used by both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_seat_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->date('exam_on');
            $table->string('mode', 10)->default('MIX');
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['exam_id', 'exam_on'], 'uq_exam_seat_plan');
        });

        Schema::create('exam_seat_plan_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_seat_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('room_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('rows');
            $table->unsignedTinyInteger('columns');
            $table->foreignId('invigilator_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['exam_seat_plan_id', 'room_id'], 'uq_exam_seat_plan_room');
        });

        Schema::create('exam_seats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_seat_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_seat_plan_room_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('row');
            $table->unsignedTinyInteger('col');
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['exam_seat_plan_id', 'student_id'], 'uq_exam_seat_student');
            $table->unique(['exam_seat_plan_room_id', 'row', 'col'], 'uq_exam_seat_place');
        });

        foreach (DB::table('roles')->whereIn('code', ['admin', 'principal'])->whereNotNull('abilities_configured_at')->pluck('id') as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId, 'ability' => 'exams.seating', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'exams.seating')->delete();
        Schema::dropIfExists('exam_seats');
        Schema::dropIfExists('exam_seat_plan_rooms');
        Schema::dropIfExists('exam_seat_plans');
    }
};
