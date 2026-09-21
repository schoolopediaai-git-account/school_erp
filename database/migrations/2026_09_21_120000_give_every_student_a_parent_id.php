<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every student belongs to a family - their parents - and a family has a
 * Parent ID the office can quote: SPH-PAR-00001, the school's number prefix
 * with PAR and a running number (School::codeFor). A brother or sister admitted
 * later joins the same family, so a parent is found by one ID and not by
 * whichever child's record happens to be open.
 *
 * Before this, a family existed only once two children were linked. Every
 * student without one gets their own here, and every family gets its code.
 * Resumable: each step only touches what is still missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('families', 'code')) {
            Schema::table('families', function (Blueprint $table) {
                $table->string('code', 30)->nullable()->after('school_id');
                $table->unique(['school_id', 'code'], 'uq_families_school_code');
            });
        }

        // A family of one for every student who has none.
        DB::table('students')->whereNull('family_id')->orderBy('id')->each(function ($student) {
            $familyId = DB::table('families')->insertGetId([
                'school_id' => $student->school_id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('students')->where('id', $student->id)->update(['family_id' => $familyId]);
        });

        // Codes in the order the families were made, per school.
        foreach (DB::table('schools')->get(['id', 'admission_prefix']) as $school) {
            $last = (int) DB::table('families')->where('school_id', $school->id)->whereNotNull('code')
                ->selectRaw("MAX(CAST(SUBSTRING_INDEX(code, '-', -1) AS UNSIGNED)) AS n")->value('n');

            DB::table('families')->where('school_id', $school->id)->whereNull('code')->orderBy('id')
                ->each(function ($family) use ($school, &$last) {
                    $number = 'PAR-'.str_pad((string) ++$last, 5, '0', STR_PAD_LEFT);

                    DB::table('families')->where('id', $family->id)->update([
                        'code' => $school->admission_prefix ? "{$school->admission_prefix}-{$number}" : $number,
                    ]);
                });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('families', 'code')) {
            Schema::table('families', function (Blueprint $table) {
                $table->dropUnique('uq_families_school_code');
                $table->dropColumn('code');
            });
        }
    }
};
