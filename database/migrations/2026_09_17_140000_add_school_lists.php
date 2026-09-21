<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The built-in values of every choice that used to be a hard-coded array.
 *
 * A school renames them and adds its own on Settings -> Lists; the records
 * that hold them get foreign keys in the migrations after this one. Where the
 * code branches on a value, `maps_to` says which built-in behaviour the value
 * has - a school's "Left for abroad" status behaves like RESIGNED.
 */
return new class extends Migration
{
    private const TYPES = [
        'board', 'state', 'stream', 'house', 'concession_type', 'admission_type', 'student_status',
        'student_document_type', 'staff_status', 'staff_document_type', 'exam_kind', 'exam_term', 'room_kind',
    ];

    public function up(): void
    {
        LookupBackfill::seed('board', [
            ['CBSE', 'CBSE', 'CBSE'],
            ['ICSE', 'ICSE / CISCE', 'ICSE'],
            ['STATE', 'State board', 'STATE'],
            ['OTHER', 'Other', 'OTHER'],
        ]);

        // ISO 3166-2:IN, so a code still means the same state after a restore.
        LookupBackfill::seed('state', array_map(fn ($code, $name) => [$code, $name], array_keys(self::STATES), self::STATES));

        LookupBackfill::seed('stream', [
            ['SCI', 'Science'],
            ['COM', 'Commerce'],
            ['HUM', 'Humanities'],
        ]);

        LookupBackfill::seed('concession_type', [
            ['RTE', 'RTE (25% seats)'],
            ['STAFF_WARD', 'Staff ward'],
            ['SIBLING', 'Sibling'],
            ['SCHOLARSHIP', 'Scholarship'],
        ]);

        LookupBackfill::seed('admission_type', [
            ['NEW', 'New admission', 'NEW'],
            ['TRANSFER', 'Transfer (with TC)', 'TRANSFER'],
            ['READMISSION', 'Re-admission', 'READMISSION'],
        ]);

        LookupBackfill::seed('student_status', [
            ['ACTIVE', 'Active', 'ACTIVE'],
            ['INACTIVE', 'Inactive', 'INACTIVE'],
            ['TRANSFERRED', 'Transferred', 'TRANSFERRED'],
        ]);

        LookupBackfill::seed('student_document_type', [
            ['STUDENT_PHOTO', 'Student photograph', 'PHOTO'],
            ['FATHER_PHOTO', 'Father photograph', 'DOCUMENT'],
            ['MOTHER_PHOTO', 'Mother photograph', 'DOCUMENT'],
            ['GUARDIAN_PHOTO', 'Guardian photograph', 'DOCUMENT'],
            ['BIRTH_CERTIFICATE', 'Birth certificate', 'DOCUMENT'],
            ['ADDRESS_PROOF', 'Address proof', 'DOCUMENT'],
            ['TC', 'Transfer certificate', 'DOCUMENT'],
            ['LAST_MARKSHEET', 'Report card of last class', 'DOCUMENT'],
            ['AADHAAR', 'Aadhaar card', 'DOCUMENT'],
            ['CASTE_CERTIFICATE', 'Caste certificate', 'DOCUMENT'],
            ['INCOME_CERTIFICATE', 'Income certificate', 'DOCUMENT'],
            ['DISABILITY_CERT', 'Disability certificate', 'DOCUMENT'],
            ['MEDICAL', 'Medical / immunisation', 'DOCUMENT'],
            ['OTHER', 'Other', 'DOCUMENT'],
        ]);

        LookupBackfill::seed('staff_status', [
            ['ACTIVE', 'Active', 'ACTIVE'],
            ['ON_LEAVE', 'On long leave', 'ON_LEAVE'],
            ['RESIGNED', 'Resigned', 'RESIGNED'],
            ['RETIRED', 'Retired', 'RETIRED'],
            ['TERMINATED', 'Terminated', 'TERMINATED'],
        ]);

        LookupBackfill::seed('staff_document_type', [
            ['STAFF_PHOTO', 'Photograph', 'PHOTO'],
            ['AADHAAR', 'Aadhaar card', 'DOCUMENT'],
            ['PAN', 'PAN card', 'DOCUMENT'],
            ['QUAL_10', 'Class 10 marksheet', 'DOCUMENT'],
            ['QUAL_12', 'Class 12 marksheet', 'DOCUMENT'],
            ['QUAL_GRADUATION', 'Graduation degree', 'DOCUMENT'],
            ['QUAL_POST_GRAD', 'Post-graduation degree', 'DOCUMENT'],
            ['PROFESSIONAL_DEGREE', 'B.Ed / D.El.Ed / professional degree', 'DOCUMENT'],
            ['TET_CERTIFICATE', 'TET / CTET certificate', 'DOCUMENT'],
            ['EXPERIENCE_CERT', 'Experience certificate', 'DOCUMENT'],
            ['RELIEVING_LETTER', 'Relieving letter', 'DOCUMENT'],
            ['APPOINTMENT_LETTER', 'Appointment letter', 'DOCUMENT'],
            ['POLICE_VERIFICATION', 'Police verification', 'EXPIRING'],
            ['MEDICAL_FITNESS', 'Medical fitness certificate', 'EXPIRING'],
            ['BANK_PROOF', 'Bank proof (cancelled cheque / passbook)', 'DOCUMENT'],
            ['CASTE_CERTIFICATE', 'Caste certificate', 'DOCUMENT'],
            ['DISABILITY_CERT', 'Disability certificate', 'DOCUMENT'],
            ['TRAINING_CERT', 'Training certificate', 'DOCUMENT'],
            ['OTHER', 'Other', 'DOCUMENT'],
        ]);

        LookupBackfill::seed('exam_kind', [
            ['UNIT_TEST', 'Unit test', 'UNIT_TEST'],
            ['PERIODIC_TEST', 'Periodic test', 'PERIODIC_TEST'],
            ['TERM', 'Term exam', 'TERM'],
            ['PRE_BOARD', 'Pre-board', 'PRE_BOARD'],
            ['PRACTICAL', 'Practical exam', 'PRACTICAL'],
            ['OTHER', 'Other', 'OTHER'],
        ]);

        LookupBackfill::seed('exam_term', [
            ['TERM_1', 'Term 1'],
            ['TERM_2', 'Term 2'],
            ['TERM_3', 'Term 3'],
        ]);

        LookupBackfill::seed('room_kind', [
            ['CLASSROOM', 'Classroom', 'CLASSROOM'],
            ['SCIENCE_LAB', 'Science lab', 'SCIENCE_LAB'],
            ['COMPUTER_LAB', 'Computer lab', 'COMPUTER_LAB'],
            ['LIBRARY', 'Library', 'LIBRARY'],
            ['GROUND', 'Ground', 'GROUND'],
            ['ACTIVITY', 'Activity room', 'ACTIVITY'],
            ['HALL', 'Hall', 'HALL'],
        ]);
    }

    public function down(): void
    {
        DB::table('lookups')->whereIn('type', self::TYPES)->delete();
    }

    private const STATES = [
        'AN' => 'Andaman and Nicobar Islands',
        'AP' => 'Andhra Pradesh',
        'AR' => 'Arunachal Pradesh',
        'AS' => 'Assam',
        'BR' => 'Bihar',
        'CH' => 'Chandigarh',
        'CG' => 'Chhattisgarh',
        'DH' => 'Dadra and Nagar Haveli and Daman and Diu',
        'DL' => 'Delhi',
        'GA' => 'Goa',
        'GJ' => 'Gujarat',
        'HR' => 'Haryana',
        'HP' => 'Himachal Pradesh',
        'JK' => 'Jammu and Kashmir',
        'JH' => 'Jharkhand',
        'KA' => 'Karnataka',
        'KL' => 'Kerala',
        'LA' => 'Ladakh',
        'LD' => 'Lakshadweep',
        'MP' => 'Madhya Pradesh',
        'MH' => 'Maharashtra',
        'MN' => 'Manipur',
        'ML' => 'Meghalaya',
        'MZ' => 'Mizoram',
        'NL' => 'Nagaland',
        'OD' => 'Odisha',
        'PY' => 'Puducherry',
        'PB' => 'Punjab',
        'RJ' => 'Rajasthan',
        'SK' => 'Sikkim',
        'TN' => 'Tamil Nadu',
        'TG' => 'Telangana',
        'TR' => 'Tripura',
        'UP' => 'Uttar Pradesh',
        'UK' => 'Uttarakhand',
        'WB' => 'West Bengal',
    ];
};
