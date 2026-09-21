<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a subject's result is recorded and shown (owner's call, 2026-09-13):
 *
 *   MARKS           teachers enter marks, and marks are what is reported
 *   GRADE           teachers give a grade directly - no marks at all
 *   MARKS_TO_GRADE  teachers enter marks, and the report card shows the grade
 *                   those marks fall in (the scale is exam setup's, M11-05)
 *
 * Until now "graded" was read off `category`: co-scholastic meant graded,
 * scholastic meant marks. That could not say "Class IX Science is marked, but
 * the report card prints A1", and it tied a report-card section to an
 * assessment method a school decides separately. `category` stays, and now
 * means only which part of the report card a subject prints in.
 *
 * Every existing subject keeps the behaviour it had: co-scholastic ones become
 * GRADE, the rest MARKS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->string('result_as', 16)->default('MARKS')->after('category');
        });

        DB::table('subjects')->where('category', 'CO_SCHOLASTIC')->update(['result_as' => 'GRADE']);
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->dropColumn('result_as');
        });
    }
};
