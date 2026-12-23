<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which documents the admission application asks for, per school (Admission
 * settings -> Documents). One row per document type the school has set up:
 *
 *   - `document_type_id` a row of the school's document type list
 *     (student_document_type);
 *   - `is_asked` whether the application asks for it at all;
 *   - `requirement` when it is required - a fixed, code-defined set, because
 *     it is behaviour (AdmissionDocumentRules::REQUIREMENTS);
 *   - `images_only` a photograph, never a PDF;
 *   - `note` what the applicant reads under it;
 *   - `sort_order` the order it is asked in.
 *
 * Every existing school is seeded with exactly the rules the code held until
 * now (TC and report card optional), so nothing changes until an admin edits.
 * The values are written out here, not read from today's class: a migration
 * must not change meaning when the code does.
 *
 * Guarded, and the seed inserts or ignores, so a run that stopped half way
 * can be run again without touching what an admin has saved.
 */
return new class extends Migration
{
    /** code => [requirement, images_only, note] - the rules as of 2026-09-25. */
    private const DEFAULTS = [
        'STUDENT_PHOTO' => ['always', true, 'A recent passport-size photograph of the child.'],
        'FATHER_PHOTO' => ['father', true, null],
        'MOTHER_PHOTO' => ['mother', true, null],
        'FAMILY_PHOTO' => ['always', true, 'The child with the parents or guardians they live with.'],
        'BIRTH_CERTIFICATE' => ['always', false, 'Proves the name and the date of birth.'],
        'AADHAAR' => ['always', false, 'The child’s Aadhaar card.'],
        'ADDRESS_PROOF' => ['always', false, 'A utility bill, rent agreement or a parent’s Aadhaar showing this address.'],
        'TC' => ['optional', false, 'If the child comes from another school.'],
        'LAST_MARKSHEET' => ['optional', false, 'If the child comes from another school.'],
        'CASTE_CERTIFICATE' => ['category', false, null],
        'INCOME_CERTIFICATE' => ['income', false, 'An income or EWS certificate.'],
        'DISABILITY_CERT' => ['cwsn', false, 'The disability or UDID certificate.'],
        'FATHER_AADHAAR' => ['optional', false, null],
        'MOTHER_AADHAAR' => ['optional', false, null],
        'MEDICAL' => ['optional', false, 'Immunisation record or a medical note.'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('admission_document_rules')) {
            Schema::create('admission_document_rules', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('document_type_id')->constrained('lookups')->cascadeOnDelete();
                $table->boolean('is_asked')->default(false);
                $table->string('requirement', 15)->default('optional');
                $table->boolean('images_only')->default(false);
                $table->string('note', 300)->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['school_id', 'document_type_id'], 'uq_admission_document_rule');
            });
        }

        // The conditions are code, not a school list (PROJECT_PLAN 6).
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'admission_document_rules')
            ->where('CONSTRAINT_NAME', 'chk_admission_document_requirement')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE admission_document_rules ADD CONSTRAINT chk_admission_document_requirement CHECK (requirement IN ('always', 'optional', 'father', 'mother', 'category', 'income', 'cwsn'))");
        }

        $this->seed();
    }

    /** Today's rules for every school, where the school has the document type. */
    private function seed(): void
    {
        $now = now();

        foreach (DB::table('schools')->pluck('id') as $schoolId) {
            // The school's own row of a code first, then the built-in one.
            $types = DB::table('lookups')
                ->where('type', 'student_document_type')
                ->whereIn('school_id', [0, $schoolId])
                ->whereIn('code', array_keys(self::DEFAULTS))
                ->whereNull('deleted_at')
                ->orderByDesc('school_id')
                ->get(['id', 'code'])
                ->unique('code')
                ->pluck('id', 'code');

            $rows = [];
            $position = 0;

            foreach (self::DEFAULTS as $code => [$requirement, $imagesOnly, $note]) {
                $position++;

                if (! isset($types[$code])) {
                    continue;
                }

                $rows[] = [
                    'school_id' => $schoolId,
                    'document_type_id' => $types[$code],
                    'is_asked' => true,
                    'requirement' => $requirement,
                    'images_only' => $imagesOnly,
                    'note' => $note,
                    'sort_order' => $position * 10,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('admission_document_rules')->insertOrIgnore($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_document_rules');
    }
};
