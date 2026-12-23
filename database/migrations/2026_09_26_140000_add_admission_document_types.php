<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Document types the admission application asks for that the student
 * document list did not have yet: the family photograph and each parent's
 * Aadhaar card. Built-in rows (school 0), so a school renames them on
 * Settings -> Lists and the code keeps its codes.
 *
 * LookupBackfill::seed() inserts or ignores, so running it again adds nothing.
 */
return new class extends Migration
{
    private const CODES = ['FAMILY_PHOTO', 'FATHER_AADHAAR', 'MOTHER_AADHAAR'];

    public function up(): void
    {
        LookupBackfill::seed('student_document_type', [
            ['FAMILY_PHOTO', 'Family photograph', 'DOCUMENT'],
            ['FATHER_AADHAAR', 'Father Aadhaar card', 'DOCUMENT'],
            ['MOTHER_AADHAAR', 'Mother Aadhaar card', 'DOCUMENT'],
        ]);
    }

    public function down(): void
    {
        $ids = DB::table('lookups')
            ->where(['school_id' => 0, 'type' => 'student_document_type'])
            ->whereIn('code', self::CODES)
            ->pluck('id');

        // Only while nothing holds them.
        $held = DB::table('student_documents')->whereIn('type_id', $ids)->exists()
            || (Schema::hasTable('admission_documents') && DB::table('admission_documents')->whereIn('type_id', $ids)->exists());

        if (! $held) {
            DB::table('lookups')->whereIn('id', $ids)->delete();
        }
    }
};
