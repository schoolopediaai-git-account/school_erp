<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Grade scales (M11-05), versioned by date (ADR-011).
 *
 *   - `grade_scales`         a scale the school uses: "Scholastic 8-point".
 *                            Either it turns a percentage into a grade
 *                            (MARKS), or grades are given directly (DIRECT).
 *   - `grade_scale_versions` the scale as it stood from a date. A version is
 *                            locked once a grade has been given on it; after
 *                            that a change is a new version, so a marksheet
 *                            made on the old one never changes.
 *   - `grade_bands`          one grade of a version: A1 from 91%, grade point
 *                            10. A DIRECT scale's bands have no percentage.
 *   - `grade_scale_uses`     where a scale applies: a report card part, a
 *                            class, both, or everything.
 *   - `exam_grades`          a graded subject's grade for one student in one
 *                            exam - the band itself, so the version it came
 *                            from is never in doubt.
 *
 * The school's scales start from templates (database/data/grade-scales.php);
 * none of their numbers is in the code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grade_scales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // MARKS: bands have a lowest percentage. DIRECT: a grade is chosen.
            $table->string('kind', 10)->default('MARKS');
            // The template it was started from, so it can say where it came from.
            $table->string('pattern', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('grade_scale_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grade_scale_id')->constrained()->cascadeOnDelete();
            $table->date('effective_from');
            // The circular or the decision it follows - "CBSE Acad-05/2017".
            $table->string('reference', 160)->nullable();
            // Set when the first grade is given on it; from then on it is read-only.
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['grade_scale_id', 'effective_from'], 'uq_grade_scale_version');
        });

        Schema::create('grade_bands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grade_scale_version_id')->constrained()->cascadeOnDelete();
            $table->string('grade', 10);
            // From this percentage up to the next band's. Null on a DIRECT scale.
            $table->decimal('min_percent', 5, 2)->nullable();
            $table->decimal('grade_point', 4, 2)->nullable();
            $table->string('remark', 80)->nullable();
            // "Needs improvement": a result on this band has not passed.
            $table->boolean('is_fail')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['grade_scale_version_id', 'grade'], 'uq_grade_band');
        });

        Schema::create('grade_scale_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grade_scale_id')->constrained()->cascadeOnDelete();
            // Null: any part / any class.
            $table->foreignId('report_card_part_id')->nullable()->constrained('lookups');
            $table->foreignId('school_class_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['grade_scale_id', 'report_card_part_id', 'school_class_id'], 'uq_grade_scale_use');
        });

        Schema::create('exam_grades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            // Restrict: a band somebody has been given cannot be deleted.
            $table->foreignId('grade_band_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('is_absent')->default(false);
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['exam_id', 'subject_id', 'student_id'], 'uq_exam_grade');
            $table->index(['exam_id', 'school_class_id', 'section_id', 'subject_id'], 'idx_exam_grades_sheet');
        });

        // Admin and principal set the scales up. A role the school has already
        // edited no longer follows the defaults, so they are given it once.
        foreach (DB::table('roles')->whereIn('code', ['admin', 'principal'])->whereNotNull('abilities_configured_at')->pluck('id') as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId, 'ability' => 'exams.grades', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'exams.grades')->delete();

        Schema::dropIfExists('exam_grades');
        Schema::dropIfExists('grade_scale_uses');
        Schema::dropIfExists('grade_bands');
        Schema::dropIfExists('grade_scale_versions');
        Schema::dropIfExists('grade_scales');
    }
};
