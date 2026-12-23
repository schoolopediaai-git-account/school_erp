<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Activity areas: the columns of the monthly co-scholastic activities sheet
 * (Exam reports -> Activity sheet), a list the school keeps on Master lists ->
 * Exams instead of names fixed in the page (owner, 2026-12-09). The sheet
 * prints the active ones, or those ticked when it is opened.
 *
 * Seeded with the areas the school's sheets have used - the junior and IX-X
 * ones and the XI-XII ones together; a school switches off what it does not
 * use. Safe to run again: insertOrIgnore on (school 0, type, code).
 */
return new class extends Migration
{
    public function up(): void
    {
        LookupBackfill::seed('activity_area', [
            ['COMPETITION', 'Competition'],
            ['ASSEMBLY', 'Assembly'],
            ['VALUE_EDU', 'Value education'],
            ['WORK_EXPERIENCE', 'Work experience'],
            ['ART_CRAFT', 'Art & craft'],
            ['GENERAL_STUDIES', 'General studies'],
            ['SPORTS', 'Sports (physical education)'],
            ['CELEBRATIONS', 'Celebrations (performing arts)'],
            ['GK', 'General knowledge'],
            ['CURRENT_AFFAIRS', 'Current affairs'],
            ['SEMINARS', 'Seminars, workshops & rallies'],
            ['VOCATIONAL', 'Vocational courses'],
        ]);
    }

    public function down(): void
    {
        DB::table('lookups')->where(['school_id' => 0, 'type' => 'activity_area'])->delete();
    }
};
