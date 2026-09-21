<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Students, their enrolments, guardians and documents, classes and the school
 * itself stop holding choices as text and hold the list row's id instead.
 *
 * Plain vocabularies (stream, house, state, board of the last school,
 * concession, relationship, document type) lose their text column. Where code
 * branches on the value - admission type, student status, the school's board -
 * the text column stays as the built-in behaviour, copied from the value's
 * `maps_to`, next to the id.
 *
 * `students.prev_class_code` held the id of one of this school's classes
 * (the form offered them keyed by id); it becomes a real foreign key.
 *
 * Each step checks before it acts: MySQL cannot roll a half-run migration
 * back, so running it again finishes what an interrupted run began.
 */
return new class extends Migration
{
    /** Old lowercase document keys => list codes. */
    private const DOCUMENTS = [
        'student_photo' => 'STUDENT_PHOTO', 'father_photo' => 'FATHER_PHOTO', 'mother_photo' => 'MOTHER_PHOTO',
        'guardian_photo' => 'GUARDIAN_PHOTO', 'birth_certificate' => 'BIRTH_CERTIFICATE', 'address_proof' => 'ADDRESS_PROOF',
        'transfer_certificate' => 'TC', 'last_marksheet' => 'LAST_MARKSHEET', 'aadhaar' => 'AADHAAR',
        'caste_certificate' => 'CASTE_CERTIFICATE', 'income_certificate' => 'INCOME_CERTIFICATE',
        'disability_certificate' => 'DISABILITY_CERT', 'medical' => 'MEDICAL', 'other' => 'OTHER',
    ];

    public function up(): void
    {
        $this->schools();
        $this->classes();
        $this->students();
        $this->enrolments();
        $this->guardians();
        $this->documents();
    }

    private function schools(): void
    {
        if (Schema::hasColumn('schools', 'board_id')) {
            return;
        }

        Schema::table('schools', function (Blueprint $table) {
            $table->foreignId('board_id')->nullable()->after('board_code')->constrained('lookups');
            $table->foreignId('state_id')->nullable()->after('state')->constrained('lookups');
        });
        LookupBackfill::column('schools', 'board_code', 'board', 'board_id', schoolColumn: 'id');
        LookupBackfill::column('schools', 'state', 'state', 'state_id', schoolColumn: 'id');
        Schema::table('schools', fn (Blueprint $table) => $table->dropColumn('state'));
    }

    private function classes(): void
    {
        if (Schema::hasColumn('school_classes', 'stream_id')) {
            return;
        }

        Schema::table('school_classes', function (Blueprint $table) {
            $table->foreignId('stream_id')->nullable()->after('stream_code')->constrained('lookups');
        });
        LookupBackfill::column('school_classes', 'stream_code', 'stream', 'stream_id');
        Schema::table('school_classes', fn (Blueprint $table) => $table->dropColumn('stream_code'));
    }

    private function students(): void
    {
        if (Schema::hasColumn('students', 'status_id')) {
            return;
        }

        Schema::table('students', function (Blueprint $table) {
            $table->foreignId('admission_type_id')->nullable()->after('admission_type')->constrained('lookups');
            $table->foreignId('permanent_state_id')->nullable()->after('permanent_state')->constrained('lookups');
            $table->foreignId('prev_board_id')->nullable()->after('prev_board_code')->constrained('lookups');
            $table->foreignId('prev_class_id')->nullable()->after('prev_class_code')->constrained('school_classes')->nullOnDelete();
            $table->foreignId('concession_type_id')->nullable()->after('concession_type')->constrained('lookups');
            $table->foreignId('status_id')->nullable()->after('status')->constrained('lookups');
        });

        LookupBackfill::column('students', 'admission_type', 'admission_type', 'admission_type_id');
        LookupBackfill::column('students', 'permanent_state', 'state', 'permanent_state_id');
        LookupBackfill::column('students', 'prev_board_code', 'board', 'prev_board_id');
        LookupBackfill::column('students', 'concession_type', 'concession_type', 'concession_type_id');
        LookupBackfill::column('students', 'status', 'student_status', 'status_id');

        // It held a class id; keep it only where that class still exists.
        DB::table('students')
            ->whereNotNull('prev_class_code')
            ->whereIn('prev_class_code', DB::table('school_classes')->select(DB::raw('CAST(id AS CHAR)')))
            ->update(['prev_class_id' => DB::raw('CAST(prev_class_code AS UNSIGNED)')]);

        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['permanent_state', 'prev_board_code', 'prev_class_code', 'concession_type']);
        });
    }

    private function enrolments(): void
    {
        if (Schema::hasColumn('enrollments', 'stream_id')) {
            return;
        }

        Schema::table('enrollments', function (Blueprint $table) {
            $table->foreignId('stream_id')->nullable()->after('stream_code')->constrained('lookups');
            $table->foreignId('house_id')->nullable()->after('house')->constrained('lookups');
        });
        LookupBackfill::column('enrollments', 'stream_code', 'stream', 'stream_id');
        LookupBackfill::column('enrollments', 'house', 'house', 'house_id');
        Schema::table('enrollments', fn (Blueprint $table) => $table->dropColumn(['stream_code', 'house']));
    }

    private function guardians(): void
    {
        if (! Schema::hasColumn('guardians', 'relationship_id')) {
            Schema::table('guardians', function (Blueprint $table) {
                $table->foreignId('relationship_id')->nullable()->after('relationship')->constrained('lookups');
                $table->foreignId('qualification_id')->nullable()->after('qualification')->constrained('lookups');
            });
            LookupBackfill::column('guardians', 'relationship', 'relationship', 'relationship_id');
            LookupBackfill::column('guardians', 'qualification', 'qualification', 'qualification_id');
        }

        if (! Schema::hasColumn('guardians', 'relationship')) {
            return;
        }

        // The new index first: the old one also serves the student_id foreign
        // key, and MySQL will not drop an index a foreign key still needs.
        Schema::table('guardians', fn (Blueprint $table) => $table->index(['student_id', 'relationship_id'], 'idx_guardians_student_relationship_id'));
        Schema::table('guardians', function (Blueprint $table) {
            $table->dropIndex('idx_guardians_student_relationship');
            $table->dropColumn(['relationship', 'qualification']);
        });
    }

    private function documents(): void
    {
        if (! Schema::hasColumn('student_documents', 'type')) {
            return;
        }

        if (! Schema::hasColumn('student_documents', 'type_id')) {
            Schema::table('student_documents', function (Blueprint $table) {
                $table->foreignId('type_id')->nullable()->after('type')->constrained('lookups');
            });
        }

        LookupBackfill::column('student_documents', 'type', 'student_document_type', 'type_id', self::DOCUMENTS);
        Schema::table('student_documents', fn (Blueprint $table) => $table->index(['student_id', 'type_id'], 'idx_student_documents_student_type_id'));
        Schema::table('student_documents', function (Blueprint $table) {
            $table->dropIndex('idx_student_documents_student_type');
            $table->dropColumn('type');
        });
    }

    public function down(): void
    {
        $code = fn (string $table, string $idColumn, string $textColumn) => DB::table($table)
            ->join('lookups', 'lookups.id', '=', $table.'.'.$idColumn)
            ->update([$table.'.'.$textColumn => DB::raw('lookups.code')]);
        $name = fn (string $table, string $idColumn, string $textColumn) => DB::table($table)
            ->join('lookups', 'lookups.id', '=', $table.'.'.$idColumn)
            ->update([$table.'.'.$textColumn => DB::raw('lookups.name')]);

        // documents
        Schema::table('student_documents', function (Blueprint $table) {
            $table->string('type', 40)->nullable()->after('type_id');
        });
        foreach (self::DOCUMENTS as $old => $new) {
            DB::table('student_documents')
                ->whereIn('type_id', DB::table('lookups')->where(['type' => 'student_document_type', 'code' => $new])->select('id'))
                ->update(['type' => $old]);
        }
        DB::table('student_documents')->whereNull('type')->update(['type' => 'other']);
        Schema::table('student_documents', fn (Blueprint $table) => $table->index(['student_id', 'type'], 'idx_student_documents_student_type'));
        Schema::table('student_documents', function (Blueprint $table) {
            $table->dropIndex('idx_student_documents_student_type_id');
            $table->dropConstrainedForeignId('type_id');
        });

        // guardians
        Schema::table('guardians', function (Blueprint $table) {
            $table->string('relationship', 20)->nullable()->after('relationship_id');
            $table->string('qualification', 80)->nullable()->after('qualification_id');
        });
        $code('guardians', 'relationship_id', 'relationship');
        $name('guardians', 'qualification_id', 'qualification');
        Schema::table('guardians', fn (Blueprint $table) => $table->index(['student_id', 'relationship'], 'idx_guardians_student_relationship'));
        Schema::table('guardians', function (Blueprint $table) {
            $table->dropIndex('idx_guardians_student_relationship_id');
            $table->dropConstrainedForeignId('relationship_id');
            $table->dropConstrainedForeignId('qualification_id');
        });

        // enrolments
        Schema::table('enrollments', function (Blueprint $table) {
            $table->string('stream_code', 10)->nullable()->after('stream_id');
            $table->string('house', 40)->nullable()->after('house_id');
        });
        $code('enrollments', 'stream_id', 'stream_code');
        $name('enrollments', 'house_id', 'house');
        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stream_id');
            $table->dropConstrainedForeignId('house_id');
        });

        // students
        Schema::table('students', function (Blueprint $table) {
            $table->string('permanent_state', 80)->nullable()->after('permanent_state_id');
            $table->string('prev_board_code', 20)->nullable()->after('prev_board_id');
            $table->string('prev_class_code', 10)->nullable()->after('prev_class_id');
            $table->string('concession_type', 60)->nullable()->after('concession_type_id');
        });
        $name('students', 'permanent_state_id', 'permanent_state');
        $code('students', 'prev_board_id', 'prev_board_code');
        DB::table('students')->whereNotNull('prev_class_id')->update(['prev_class_code' => DB::raw('prev_class_id')]);
        $name('students', 'concession_type_id', 'concession_type');
        Schema::table('students', function (Blueprint $table) {
            foreach (['admission_type_id', 'permanent_state_id', 'prev_board_id', 'prev_class_id', 'concession_type_id', 'status_id'] as $column) {
                $table->dropConstrainedForeignId($column);
            }
        });

        // classes
        Schema::table('school_classes', function (Blueprint $table) {
            $table->string('stream_code', 10)->nullable()->after('stream_id');
        });
        $code('school_classes', 'stream_id', 'stream_code');
        Schema::table('school_classes', fn (Blueprint $table) => $table->dropConstrainedForeignId('stream_id'));

        // schools
        Schema::table('schools', function (Blueprint $table) {
            $table->string('state', 80)->nullable()->after('state_id');
        });
        $name('schools', 'state_id', 'state');
        Schema::table('schools', function (Blueprint $table) {
            $table->dropConstrainedForeignId('state_id');
            $table->dropConstrainedForeignId('board_id');
        });
    }
};
