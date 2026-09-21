<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Results (M12-01, M12-03).
 *
 *   - `result_setups`         a result the school makes: "Term 1", "Annual".
 *                             Its rules are data - how many subjects a
 *                             student may fail and still get a compartment,
 *                             the attendance needed to be eligible.
 *   - `result_setup_classes`  the classes it is made for.
 *   - `result_setup_exams`    the exams it is made from, each with a weight;
 *                             a row with a class overrides the weight for it.
 *   - `results`               one student's result, stored whole - every
 *                             subject's marks, grade and pass, the total, the
 *                             rank - so a marksheet printed next year says
 *                             what it said when it was made (ADR-011, R-12).
 *   - `result_remarks`        the class teacher's remark. Kept apart, so
 *                             making the result again never loses it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('result_setups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // What the report card is headed: "Annual Report Card 2026-27".
            $table->string('report_title', 120)->nullable();
            // Failing in up to this many subjects is a compartment; null: none.
            $table->unsignedTinyInteger('compartment_limit')->nullable();
            // Attendance below this percentage is not eligible; null: no rule.
            $table->unsignedTinyInteger('min_attendance')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['academic_session_id', 'name'], 'uq_result_setup_name');
        });

        Schema::create('result_setup_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('result_setup_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['result_setup_id', 'school_class_id'], 'uq_result_setup_class');
        });

        Schema::create('result_setup_exams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('result_setup_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            // Null: the weight for every class.
            $table->foreignId('school_class_id')->nullable()->constrained()->cascadeOnDelete();
            $table->decimal('weight', 5, 2);
            $table->timestamps();

            $table->unique(['result_setup_id', 'exam_id', 'school_class_id'], 'uq_result_setup_exam');
        });

        Schema::create('results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('result_setup_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('obtained', 8, 2)->default(0);
            $table->decimal('max', 8, 2)->default(0);
            $table->decimal('percent', 5, 2)->nullable();
            $table->string('grade', 10)->nullable();
            // PASS, COMPARTMENT, FAIL, INCOMPLETE, NOT_ELIGIBLE
            $table->string('status', 14);
            $table->unsignedTinyInteger('failed_subjects')->default(0);
            $table->unsignedSmallInteger('rank')->nullable();
            $table->unsignedSmallInteger('section_rank')->nullable();
            $table->decimal('attendance_percent', 5, 2)->nullable();
            // Every subject as it stood: marks per exam, weighted total, grade, pass.
            $table->json('subjects');
            $table->timestamps();

            $table->unique(['result_setup_id', 'student_id'], 'uq_result');
            $table->index(['result_setup_id', 'school_class_id', 'section_id'], 'idx_results_class');
        });

        Schema::create('result_remarks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('result_setup_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('remark', 500);
            $table->foreignId('written_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['result_setup_id', 'student_id'], 'uq_result_remark');
        });

        // Admin and principal make and publish results; heads and class
        // teachers read them and write remarks. Roles the school has edited
        // are given the pages once.
        $grants = [
            'exams.results' => ['admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department', 'class_teacher'],
            'results.manage' => ['admin', 'principal'],
            'results.remarks' => ['admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department', 'class_teacher'],
        ];

        foreach ($grants as $ability => $codes) {
            foreach (DB::table('roles')->whereIn('code', $codes)->whereNotNull('abilities_configured_at')->pluck('id') as $roleId) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', ['exams.results', 'results.manage', 'results.remarks'])->delete();

        Schema::dropIfExists('result_remarks');
        Schema::dropIfExists('results');
        Schema::dropIfExists('result_setup_exams');
        Schema::dropIfExists('result_setup_classes');
        Schema::dropIfExists('result_setups');
    }
};
