<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\Staff;
use App\Services\StaffService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Seeder;

/**
 * Ten staff covering the cases that break a badly built form, not ten copies of
 * the same teacher:
 *
 *   - a principal nobody reports to, and everybody else who reports to her
 *   - non-teaching staff, so "subjects" must not be required for everyone
 *   - a guest teacher on contract with no PF number yet
 *   - a teacher without TET, which CBSE treats differently from one with it
 *   - somebody who has resigned, so the leaving date rules get exercised
 *   - a person with a disability and a UDID
 *   - a very long name, and a single-word surname
 */
class StaffSeeder extends Seeder
{
    public function run(): void
    {
        $context = app(SchoolContext::class);
        $service = app(StaffService::class);
        $school = $context->school();

        if ($school === null || Staff::query()->exists()) {
            return;
        }

        $roles = Role::query()->pluck('id', 'code');

        $principal = $this->make($service, [
            'role_id' => $roles['principal'],
            'designation_code' => 'PRINCIPAL',
            'department_code' => 'ADMIN',
            'employment_type_code' => 'PERMANENT',
            'joined_on' => '2014-04-01',
            'is_teaching' => true,
            'first_name' => 'Meenakshi', 'last_name' => 'Iyer',
            'dob' => '1971-08-19', 'gender' => 'F', 'blood_group' => 'B+',
            'category_code' => 'GEN', 'religion_code' => 'HIN', 'nationality' => 'IN',
            'marital_status_code' => 'MARRIED', 'father_name' => 'Subramanian Iyer',
            'spouse_name' => 'Ravi Iyer', 'pan' => 'AABPI1234K',
            'mobile' => '9810011001', 'email' => 'principal@school.test',
            'current_address' => '4 Rajpur Road', 'current_city' => 'New Delhi',
            'current_district' => 'New Delhi', 'current_state' => 'Delhi', 'current_pin' => '110054',
            'emergency_name' => 'Ravi Iyer', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9810011002',
            'highest_qualification_code' => 'PHD', 'professional_qualification' => 'M.Ed',
            'specialisation' => 'Education administration', 'subjects_taught' => 'English',
            'classes_taught' => 'XI, XII', 'experience_years' => 28.5,
            'is_tet_qualified' => true, 'tet_roll_no' => 'CT2009114455', 'tet_year' => 2009,
            'training_hours' => 62, 'teacher_code' => 'DL0710001',
            'pf_uan' => '100200300400', 'bank_name' => 'State Bank of India',
            'bank_account_no' => '30124567890', 'bank_ifsc' => 'SBIN0001234',
            'gross_salary' => 145000,
        ]);

        $rows = [
            [
                'role_id' => $roles['vice_principal'],
                'designation_code' => 'VICE_PRINCIPAL', 'department_code' => 'ADMIN',
                'employment_type_code' => 'PERMANENT', 'joined_on' => '2016-06-13',
                'first_name' => 'Arvind', 'middle_name' => 'Kumar', 'last_name' => 'Deshpande',
                'dob' => '1978-02-11', 'gender' => 'M', 'blood_group' => 'O+',
                'category_code' => 'OBC', 'religion_code' => 'HIN', 'marital_status_code' => 'MARRIED',
                'mobile' => '9820022002', 'email' => 'arvind.deshpande@school.test',
                'current_address' => '22 Shivaji Nagar', 'current_city' => 'Pune',
                'current_state' => 'Maharashtra', 'current_pin' => '411005',
                'emergency_name' => 'Sunita Deshpande', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9820022003',
                'highest_qualification_code' => 'POST_GRADUATE', 'professional_qualification' => 'B.Ed',
                'subjects_taught' => 'Mathematics', 'classes_taught' => 'IX, X',
                'experience_years' => 19, 'is_tet_qualified' => true,
                'tet_roll_no' => 'CT2012554433', 'tet_year' => 2012, 'training_hours' => 54,
                'pf_uan' => '100200300401', 'bank_ifsc' => 'HDFC0000123', 'gross_salary' => 98000,
            ],
            [
                'role_id' => $roles['head_of_department'],
                'designation_code' => 'PGT', 'department_code' => 'PHYSICS',
                'employment_type_code' => 'PERMANENT', 'joined_on' => '2018-04-02',
                'first_name' => 'Sreelakshmi', 'last_name' => 'Venkataraghavan',
                'dob' => '1985-12-02', 'gender' => 'F', 'blood_group' => 'A+',
                'category_code' => 'GEN', 'religion_code' => 'HIN', 'marital_status_code' => 'MARRIED',
                'mobile' => '9840033003', 'email' => 'sreelakshmi.v@school.test',
                'current_address' => '7 Besant Nagar', 'current_city' => 'Chennai',
                'current_state' => 'Tamil Nadu', 'current_pin' => '600090',
                'emergency_name' => 'Sridhar Venkataraghavan', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9840033004',
                'highest_qualification_code' => 'M_PHIL', 'professional_qualification' => 'B.Ed',
                'specialisation' => 'Physics', 'subjects_taught' => 'Physics',
                'classes_taught' => 'XI, XII', 'experience_years' => 14,
                'is_tet_qualified' => true, 'tet_roll_no' => 'CT2013889900', 'tet_year' => 2013,
                'training_hours' => 50, 'pf_uan' => '100200300402', 'gross_salary' => 76000,
            ],
            [
                'role_id' => $roles['class_teacher'],
                'designation_code' => 'TGT', 'department_code' => 'SOCIAL_SCIENCE',
                'employment_type_code' => 'PERMANENT', 'joined_on' => '2019-07-01',
                'first_name' => 'Imran', 'last_name' => 'Sheikh',
                'dob' => '1989-03-23', 'gender' => 'M', 'blood_group' => 'B-',
                'category_code' => 'OBC', 'religion_code' => 'MUS', 'marital_status_code' => 'MARRIED',
                'mobile' => '9830044004', 'email' => 'imran.sheikh@school.test',
                'current_address' => '19 Park Circus', 'current_city' => 'Kolkata',
                'current_state' => 'West Bengal', 'current_pin' => '700017',
                'emergency_name' => 'Nasreen Sheikh', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9830044005',
                'highest_qualification_code' => 'POST_GRADUATE', 'professional_qualification' => 'B.Ed',
                'subjects_taught' => 'History, Civics', 'classes_taught' => 'VI, VII, VIII',
                'experience_years' => 9, 'is_tet_qualified' => true,
                'tet_roll_no' => 'WB2016223344', 'tet_year' => 2016, 'training_hours' => 48,
                'pf_uan' => '100200300403', 'gross_salary' => 54000,
            ],
            [
                // No TET: CBSE treats this appointment differently, and the
                // record has to be able to say so rather than pretend.
                'role_id' => $roles['teacher'],
                'designation_code' => 'PRT', 'department_code' => 'PRIMARY',
                'employment_type_code' => 'PROBATION', 'joined_on' => '2026-04-01',
                'first_name' => 'Ananya', 'last_name' => 'Patel',
                'dob' => '1997-09-14', 'gender' => 'F', 'blood_group' => 'O-',
                'category_code' => 'GEN', 'religion_code' => 'HIN', 'marital_status_code' => 'SINGLE',
                'mobile' => '9724055005', 'email' => 'ananya.patel@school.test',
                'current_address' => '11 Satellite Road', 'current_city' => 'Ahmedabad',
                'current_state' => 'Gujarat', 'current_pin' => '380015',
                'emergency_name' => 'Kiran Patel', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9724055006',
                'highest_qualification_code' => 'GRADUATE', 'professional_qualification' => 'D.El.Ed',
                'subjects_taught' => 'All primary subjects', 'classes_taught' => 'I, II',
                'experience_years' => 2, 'is_tet_qualified' => false, 'training_hours' => 20,
                'gross_salary' => 32000,
            ],
            [
                // Guest faculty: on contract, no PF yet. The form must not
                // insist on numbers that do not exist for this person.
                'role_id' => $roles['teacher'],
                'designation_code' => 'PGT', 'department_code' => 'COMPUTER',
                'employment_type_code' => 'GUEST', 'joined_on' => '2026-07-15',
                'first_name' => 'Harpreet', 'last_name' => 'Singh',
                'dob' => '1992-01-30', 'gender' => 'M', 'blood_group' => 'A+',
                'category_code' => 'GEN', 'religion_code' => 'SIK', 'marital_status_code' => 'MARRIED',
                'mobile' => '9878066006', 'email' => 'harpreet.singh@school.test',
                'current_address' => '5 Sector 34A', 'current_city' => 'Chandigarh',
                'current_state' => 'Punjab', 'current_pin' => '160022',
                'emergency_name' => 'Manjit Kaur', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9878066007',
                'highest_qualification_code' => 'POST_GRADUATE', 'specialisation' => 'Computer science',
                'subjects_taught' => 'Computer science', 'classes_taught' => 'IX, X',
                'experience_years' => 6, 'is_tet_qualified' => false, 'gross_salary' => 41000,
            ],
            [
                // Special educator with a disability of her own - CWSN is not
                // only a student field, and UDISE+ asks about both.
                'role_id' => $roles['teacher'],
                'designation_code' => 'SPECIAL_EDUCATOR', 'department_code' => 'PRIMARY',
                'employment_type_code' => 'PERMANENT', 'joined_on' => '2021-06-01',
                'first_name' => 'Lakshmi', 'last_name' => 'Reddy',
                'dob' => '1990-05-08', 'gender' => 'F', 'blood_group' => 'AB+',
                'category_code' => 'SC', 'religion_code' => 'HIN', 'marital_status_code' => 'SINGLE',
                'is_cwsn' => true, 'udid' => 'TS0212345678',
                'mobile' => '9866077007', 'email' => 'lakshmi.reddy@school.test',
                'current_address' => '9 Banjara Hills', 'current_city' => 'Hyderabad',
                'current_state' => 'Telangana', 'current_pin' => '500034',
                'emergency_name' => 'Padma Reddy', 'emergency_relationship' => 'MOTHER', 'emergency_mobile' => '9866077008',
                'highest_qualification_code' => 'POST_GRADUATE', 'professional_qualification' => 'B.Ed (Special education)',
                'subjects_taught' => 'Remedial support', 'classes_taught' => 'I to V',
                'experience_years' => 8, 'is_tet_qualified' => true,
                'tet_roll_no' => 'TS2018776655', 'tet_year' => 2018, 'training_hours' => 55,
                'pf_uan' => '100200300406', 'gross_salary' => 58000,
            ],
            [
                // Non-teaching: "subjects" must not be required for everyone.
                'role_id' => $roles['accountant'],
                'designation_code' => 'ACCOUNTANT', 'department_code' => 'ACCOUNTS',
                'employment_type_code' => 'PERMANENT', 'joined_on' => '2017-09-11',
                'is_teaching' => false,
                'first_name' => 'Rakesh', 'last_name' => 'Sharma',
                'dob' => '1983-11-27', 'gender' => 'M', 'blood_group' => 'B+',
                'category_code' => 'GEN', 'religion_code' => 'HIN', 'marital_status_code' => 'MARRIED',
                'mobile' => '9810088008', 'email' => 'accounts@school.test',
                'current_address' => '14 Rajouri Garden', 'current_city' => 'New Delhi',
                'current_state' => 'Delhi', 'current_pin' => '110027',
                'emergency_name' => 'Sunita Sharma', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9810088009',
                'highest_qualification_code' => 'POST_GRADUATE', 'professional_qualification' => 'M.Com',
                'experience_years' => 15, 'pf_uan' => '100200300407',
                'bank_ifsc' => 'ICIC0000456', 'gross_salary' => 62000,
            ],
            [
                'role_id' => $roles['librarian'],
                'designation_code' => 'LIBRARIAN', 'department_code' => 'LIBRARY',
                'employment_type_code' => 'PERMANENT', 'joined_on' => '2020-01-06',
                'is_teaching' => false,
                'first_name' => 'Bhavna', 'last_name' => 'Rao',
                'dob' => '1993-04-17', 'gender' => 'F', 'blood_group' => 'O+',
                'category_code' => 'GEN', 'religion_code' => 'HIN', 'marital_status_code' => 'MARRIED',
                'mobile' => '9880099009', 'email' => 'library@school.test',
                'current_address' => '3 Jayanagar', 'current_city' => 'Bengaluru',
                'current_state' => 'Karnataka', 'current_pin' => '560041',
                'emergency_name' => 'Vinay Rao', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9880099010',
                'highest_qualification_code' => 'POST_GRADUATE', 'professional_qualification' => 'M.Lib.Sc',
                'experience_years' => 7, 'pf_uan' => '100200300408', 'gross_salary' => 38000,
            ],
            [
                'role_id' => $roles['support_staff'],
                'designation_code' => 'HOUSEKEEPING', 'department_code' => 'MAINTENANCE',
                'employment_type_code' => 'CONTRACT', 'joined_on' => '2023-02-01',
                'is_teaching' => false,
                'first_name' => 'Sarita', 'last_name' => 'Devi',
                'dob' => '1986-06-21', 'gender' => 'F',
                'category_code' => 'ST', 'religion_code' => 'HIN', 'marital_status_code' => 'WIDOWED',
                'mobile' => '9835010010',
                'current_address' => '48 Kadru', 'current_city' => 'Ranchi',
                'current_state' => 'Jharkhand', 'current_pin' => '834002',
                'emergency_name' => 'Anil Oraon', 'emergency_relationship' => 'SIBLING', 'emergency_mobile' => '9835010011',
                'highest_qualification_code' => 'SECONDARY',
                'experience_years' => 11, 'gross_salary' => 16000,
            ],
            [
                // Resigned: the leaving-date rules only mean something if a
                // record actually exercises them.
                'role_id' => $roles['teacher'],
                'designation_code' => 'TGT', 'department_code' => 'HINDI',
                'employment_type_code' => 'PERMANENT', 'joined_on' => '2015-04-06',
                'status' => 'RESIGNED', 'left_on' => '2026-03-31',
                'first_name' => 'Vandana', 'last_name' => 'Mishra',
                'dob' => '1987-10-05', 'gender' => 'F', 'blood_group' => 'A-',
                'category_code' => 'GEN', 'religion_code' => 'HIN', 'marital_status_code' => 'MARRIED',
                'mobile' => '9451011011', 'email' => 'vandana.mishra@school.test',
                'current_address' => '27 Gomti Nagar', 'current_city' => 'Lucknow',
                'current_state' => 'Uttar Pradesh', 'current_pin' => '226010',
                'emergency_name' => 'Alok Mishra', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9451011012',
                'highest_qualification_code' => 'POST_GRADUATE', 'professional_qualification' => 'B.Ed',
                'subjects_taught' => 'Hindi', 'classes_taught' => 'VI, VII',
                'experience_years' => 12, 'is_tet_qualified' => true,
                'tet_roll_no' => 'UP2014334455', 'tet_year' => 2014,
                'pf_uan' => '100200300410', 'gross_salary' => 51000,
            ],
        ];

        foreach ($rows as $row) {
            $this->make($service, $row + ['reports_to_id' => $principal->id]);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function make(StaffService $service, array $attributes): Staff
    {
        // The rows name states as a person writes them; the record holds the
        // state list's code.
        $states = array_flip(app(LookupCatalogue::class)->options('state'));

        foreach (['current_state', 'permanent_state'] as $field) {
            if (isset($attributes[$field])) {
                $attributes[$field.'_code'] = $states[$attributes[$field]] ?? null;
                unset($attributes[$field]);
            }
        }

        return $service->appoint($attributes + [
            'nationality' => 'IN',
            'status' => 'ACTIVE',
            'is_teaching' => true,
            'is_tet_qualified' => false,
            'is_cwsn' => false,
        ]);
    }
}
