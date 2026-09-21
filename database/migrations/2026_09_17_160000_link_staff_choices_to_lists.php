<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff status, address states and document types become list values.
 *
 * `staff.status` stays as the built-in behaviour the rest of the app filters
 * on (ACTIVE is on the roll), next to the school's own value in `status_id`.
 * The state columns and the document type lose their text.
 *
 * Each step checks before it acts, so an interrupted run can be finished.
 */
return new class extends Migration
{
    /** Old lowercase document keys => list codes. */
    private const DOCUMENTS = [
        'staff_photo' => 'STAFF_PHOTO', 'aadhaar' => 'AADHAAR', 'pan' => 'PAN',
        'qualification_10' => 'QUAL_10', 'qualification_12' => 'QUAL_12',
        'qualification_graduation' => 'QUAL_GRADUATION', 'qualification_post_graduation' => 'QUAL_POST_GRAD',
        'professional_degree' => 'PROFESSIONAL_DEGREE', 'tet_certificate' => 'TET_CERTIFICATE',
        'experience_certificate' => 'EXPERIENCE_CERT', 'relieving_letter' => 'RELIEVING_LETTER',
        'appointment_letter' => 'APPOINTMENT_LETTER', 'police_verification' => 'POLICE_VERIFICATION',
        'medical_fitness' => 'MEDICAL_FITNESS', 'bank_proof' => 'BANK_PROOF', 'caste_certificate' => 'CASTE_CERTIFICATE',
        'disability_certificate' => 'DISABILITY_CERT', 'training_certificate' => 'TRAINING_CERT', 'other' => 'OTHER',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('staff', 'status_id')) {
            Schema::table('staff', function (Blueprint $table) {
                $table->foreignId('status_id')->nullable()->after('status')->constrained('lookups');
                $table->foreignId('current_state_id')->nullable()->after('current_state')->constrained('lookups');
                $table->foreignId('permanent_state_id')->nullable()->after('permanent_state')->constrained('lookups');
            });

            LookupBackfill::column('staff', 'status', 'staff_status', 'status_id');
            LookupBackfill::column('staff', 'current_state', 'state', 'current_state_id');
            LookupBackfill::column('staff', 'permanent_state', 'state', 'permanent_state_id');

            Schema::table('staff', fn (Blueprint $table) => $table->dropColumn(['current_state', 'permanent_state']));
        }

        if (! Schema::hasColumn('staff_documents', 'type')) {
            return;
        }

        if (! Schema::hasColumn('staff_documents', 'type_id')) {
            Schema::table('staff_documents', function (Blueprint $table) {
                $table->foreignId('type_id')->nullable()->after('type')->constrained('lookups');
            });
        }

        LookupBackfill::column('staff_documents', 'type', 'staff_document_type', 'type_id', self::DOCUMENTS);

        // The new index first: the old one also serves the staff_id foreign key.
        Schema::table('staff_documents', fn (Blueprint $table) => $table->index(['staff_id', 'type_id'], 'idx_staff_documents_staff_type_id'));
        Schema::table('staff_documents', function (Blueprint $table) {
            $table->dropIndex('idx_staff_documents_staff_type');
            $table->dropColumn('type');
        });
    }

    public function down(): void
    {
        Schema::table('staff_documents', function (Blueprint $table) {
            $table->string('type', 40)->nullable()->after('type_id');
        });
        foreach (self::DOCUMENTS as $old => $new) {
            DB::table('staff_documents')
                ->whereIn('type_id', DB::table('lookups')->where(['type' => 'staff_document_type', 'code' => $new])->select('id'))
                ->update(['type' => $old]);
        }
        DB::table('staff_documents')->whereNull('type')->update(['type' => 'other']);
        Schema::table('staff_documents', fn (Blueprint $table) => $table->index(['staff_id', 'type'], 'idx_staff_documents_staff_type'));
        Schema::table('staff_documents', function (Blueprint $table) {
            $table->dropIndex('idx_staff_documents_staff_type_id');
            $table->dropConstrainedForeignId('type_id');
        });

        Schema::table('staff', function (Blueprint $table) {
            $table->string('current_state', 80)->nullable()->after('current_state_id');
            $table->string('permanent_state', 80)->nullable()->after('permanent_state_id');
        });
        foreach (['current_state', 'permanent_state'] as $column) {
            DB::table('staff')->join('lookups', 'lookups.id', '=', "staff.{$column}_id")
                ->update(["staff.{$column}" => DB::raw('lookups.name')]);
        }
        Schema::table('staff', function (Blueprint $table) {
            $table->dropConstrainedForeignId('status_id');
            $table->dropConstrainedForeignId('current_state_id');
            $table->dropConstrainedForeignId('permanent_state_id');
        });
    }
};
