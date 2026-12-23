<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Conduct, as a character certificate states it (M14-04): a list the school
 * manages on Settings -> Lists -> Conduct, picked when a certificate is
 * issued. The wording prints as it is written here, so a school that says
 * "Very Good" renames the value rather than retyping it on every certificate.
 *
 * insertOrIgnore on the list's unique key, so running it again adds nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        LookupBackfill::seed('conduct', [
            ['EXCELLENT', 'Excellent'],
            ['VERY_GOOD', 'Very good'],
            ['GOOD', 'Good'],
            ['SATISFACTORY', 'Satisfactory'],
        ]);
    }

    public function down(): void
    {
        DB::table('lookups')->where('school_id', 0)->where('type', 'conduct')->delete();
    }
};
