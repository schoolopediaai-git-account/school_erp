<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exam reports (docs/reference/sophia-exam-reports.md): the class sheets,
 * report cards, UDISE and toolsheets the old ERP printed, worked out from the
 * marks when printed - nothing here stores a result.
 *
 *   - exam_report_settings: one row per school, the rules the old ERP had in
 *     code - division bands, the theory pass cut-off, how many get a rank,
 *     how a periodic test worked out from earlier tests is rounded - kept as
 *     data (ADR-019), each defaulting to the old ERP's value;
 *   - exam_report_notes: per student per session, what the office types for
 *     the report card and the sheets - promoted to, the remark, height and
 *     weight (the old ERP's Student logs).
 *
 * The page ability `exams.reports` is given to the roles that read results.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('exam_report_settings')) {
            Schema::create('exam_report_settings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->json('rules');
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique('school_id', 'uq_exam_report_setting');
            });
        }

        if (! Schema::hasTable('exam_report_notes')) {
            Schema::create('exam_report_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
                $table->foreignId('student_id')->constrained()->cascadeOnDelete();
                $table->string('promoted_to', 60)->nullable();
                $table->string('remark', 500)->nullable();
                $table->decimal('height_cm', 5, 1)->nullable();
                $table->decimal('weight_kg', 5, 1)->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['academic_session_id', 'student_id'], 'uq_exam_report_note');
            });
        }

        // The page: whoever reads results reads these (Abilities::defaults
        // carries it for roles never edited on Permissions).
        $roleIds = DB::table('role_abilities')
            ->whereIn('role_id', DB::table('roles')->whereNotNull('abilities_configured_at')->select('id'))
            ->where('ability', 'exams.results')
            ->pluck('role_id');

        foreach ($roleIds as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId, 'ability' => 'exams.reports', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'like', 'exams.reports%')->delete();
        DB::table('user_abilities')->where('ability', 'like', 'exams.reports%')->delete();
        Schema::dropIfExists('exam_report_notes');
        Schema::dropIfExists('exam_report_settings');
    }
};
