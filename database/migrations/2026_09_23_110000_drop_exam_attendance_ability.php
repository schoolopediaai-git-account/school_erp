<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Exam attendance is no longer a page (owner, 2026-09-23: an absence at an
 * exam is typed as A / AB on Marks entry). The grants of it go with it, so
 * Settings -> Permissions does not carry a tick for a page that is not there.
 *
 * The exam_attendances table stays: what was taken is kept, and Seat plan
 * still reads which papers are sat on a day through ExamAttendanceService.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['role_abilities', 'user_abilities'] as $table) {
            DB::table($table)->whereIn('ability', ['exams.attendance', 'exams.attendance:edit'])->delete();
        }
    }

    public function down(): void
    {
        // Nothing to give back: the page is gone.
    }
};
