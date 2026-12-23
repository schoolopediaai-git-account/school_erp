<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Marks or grade" (docs/design/marks-or-grade-plan.md 2b): a subject result
 * value where each student gets either marks or a grade picked directly, and
 * the report card shows what was entered.
 *
 * Idempotent (insertOrIgnore). The live server gets the same in
 * database/updates/marks-or-grade-2026-12-05.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        LookupBackfill::seed('subject_result', [['MARKS_OR_GRADE', 'Marks or grade', 'MARKS_OR_GRADE']]);
    }

    public function down(): void
    {
        DB::table('lookups')->where('school_id', 0)->where('type', 'subject_result')->where('code', 'MARKS_OR_GRADE')->delete();
    }
};
