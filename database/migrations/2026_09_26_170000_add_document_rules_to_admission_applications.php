<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The document rules an application was sent under (`document_rules`,
 * document type code => requirement), so a document the school makes
 * required later never blocks approving an application already submitted.
 * Written on submit (online) and when a scanned form is uploaded (offline);
 * empty while a draft, which follows the rules of the day.
 *
 * Applications already waiting for review are given the rules they were
 * sent under - the ones the code held until now, which the school's rows
 * were seeded with. Guarded, so it can be run again.
 */
return new class extends Migration
{
    /** code => requirement, as of 2026-09-25. */
    private const AS_SENT = [
        'STUDENT_PHOTO' => 'always', 'FATHER_PHOTO' => 'father', 'MOTHER_PHOTO' => 'mother',
        'FAMILY_PHOTO' => 'always', 'BIRTH_CERTIFICATE' => 'always', 'AADHAAR' => 'always',
        'ADDRESS_PROOF' => 'always', 'TC' => 'optional', 'LAST_MARKSHEET' => 'optional',
        'CASTE_CERTIFICATE' => 'category', 'INCOME_CERTIFICATE' => 'income', 'DISABILITY_CERT' => 'cwsn',
        'FATHER_AADHAAR' => 'optional', 'MOTHER_AADHAAR' => 'optional', 'MEDICAL' => 'optional',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('admission_applications', 'document_rules')) {
            Schema::table('admission_applications', function (Blueprint $table) {
                $table->json('document_rules')->nullable()->after('data');
            });
        }

        DB::table('admission_applications')
            ->whereNull('document_rules')
            ->whereIn('status', ['SUBMITTED', 'NEEDS_REVIEW'])
            ->update(['document_rules' => json_encode(self::AS_SENT)]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('admission_applications', 'document_rules')) {
            Schema::table('admission_applications', function (Blueprint $table) {
                $table->dropColumn('document_rules');
            });
        }
    }
};
