<?php

namespace Database\Seeders;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Lookup;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Services\LookupService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Seeder;

/**
 * Ten students to work against. Deliberately not ten identical rows: the set
 * covers the cases a screen has to survive - a transfer with a TC, a CWSN
 * student with a UDID, an RTE admission, a single girl child, a long name
 * that will test column widths, and one inactive record.
 */
class StudentSeeder extends Seeder
{
    public function run(): void
    {
        $school = School::query()->firstOrFail();
        $session = AcademicSession::query()->where('is_current', true)->firstOrFail();

        $catalogue = app(LookupCatalogue::class);
        $lists = app(LookupService::class);

        // Houses are the school's own list; these three are the demo school's.
        foreach (['Ganga', 'Yamuna', 'Kaveri'] as $house) {
            if (! Lookup::query()->where(['type' => 'house', 'school_id' => $school->id, 'name' => $house])->exists()) {
                $lists->addSchoolValue('house', $house);
            }
        }

        $codeFor = fn (string $type, string $name) => array_search($name, $catalogue->options($type), true) ?: null;

        foreach ($this->students() as $index => $row) {
            [$guardians, $enrollment] = [$row['guardians'], $row['enrollment']];
            unset($row['guardians'], $row['enrollment']);

            // The rows below read as a person would write them; the record
            // holds list values.
            $row['permanent_state_code'] = $codeFor('state', $row['permanent_state']);
            unset($row['permanent_state']);

            if (isset($row['concession_type'])) {
                $row['concession_type_code'] = $row['concession_type'];
                unset($row['concession_type']);
            }

            if (isset($row['prev_class_code'])) {
                $row['prev_class_id'] = SchoolClass::query()->where('code', $row['prev_class_code'])->value('id');
                unset($row['prev_class_code']);
            }

            if (isset($enrollment['house'])) {
                $enrollment['house_code'] = $codeFor('house', $enrollment['house']);
                unset($enrollment['house']);
            }

            $student = Student::query()->updateOrCreate(
                ['school_id' => $school->id, 'admission_no' => $row['admission_no']],
                $row + ['school_id' => $school->id],
            );

            // Enrolment points at the masters, not at a string.
            $class = SchoolClass::query()->where('code', $enrollment['class_code'])->first();
            $section = isset($enrollment['section'])
                ? Section::query()->where('name', $enrollment['section'])->first()
                : null;

            unset($enrollment['class_code'], $enrollment['section']);

            Enrollment::query()->updateOrCreate(
                ['academic_session_id' => $session->id, 'student_id' => $student->id],
                $enrollment + [
                    'school_id' => $school->id,
                    'school_class_id' => $class?->id,
                    'section_id' => $section?->id,
                    'roll_no' => str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                    'status' => 'ACTIVE',
                ],
            );

            foreach ($guardians as $guardian) {
                Guardian::query()->updateOrCreate(
                    ['student_id' => $student->id, 'relationship_id' => $catalogue->id('relationship', $guardian['relationship'])],
                    $guardian + ['school_id' => $school->id],
                );
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function students(): array
    {
        return [
            [
                'admission_no' => '2026/0001',
                'admission_date' => '2026-04-02', 'admission_type' => 'NEW',
                'first_name' => 'Aarav', 'last_name' => 'Sharma', 'dob' => '2014-06-11',
                'gender' => 'M', 'blood_group' => 'B+', 'category_code' => 'GEN',
                'religion_code' => 'HIN', 'mother_tongue_code' => 'HIN',
                'permanent_address' => '14 Rajouri Garden', 'permanent_city' => 'New Delhi',
                'permanent_district' => 'West Delhi', 'permanent_state' => 'Delhi', 'permanent_pin' => '110027',
                'emergency_name' => 'Rakesh Sharma', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9810012345',
                'enrollment' => ['class_code' => 'VI', 'section' => 'A', 'house' => 'Ganga'],
                'guardians' => [
                    ['relationship' => 'FATHER', 'name' => 'Rakesh Sharma', 'mobile' => '9810012345', 'occupation' => 'Chartered Accountant', 'annual_income' => 1200000, 'is_primary_contact' => true],
                    ['relationship' => 'MOTHER', 'name' => 'Sunita Sharma', 'mobile' => '9810012346', 'occupation' => 'Homemaker'],
                ],
            ],
            [
                'admission_no' => '2026/0002',
                'admission_date' => '2026-04-02', 'admission_type' => 'NEW',
                'first_name' => 'Diya', 'last_name' => 'Nair', 'dob' => '2015-01-23',
                'gender' => 'F', 'blood_group' => 'O+', 'category_code' => 'GEN',
                'religion_code' => 'HIN', 'mother_tongue_code' => 'OTH',
                'is_single_girl_child' => true,
                'permanent_address' => '7 Indiranagar', 'permanent_city' => 'Bengaluru',
                'permanent_district' => 'Bengaluru Urban', 'permanent_state' => 'Karnataka', 'permanent_pin' => '560038',
                'emergency_name' => 'Priya Nair', 'emergency_relationship' => 'MOTHER', 'emergency_mobile' => '9845011122',
                'enrollment' => ['class_code' => 'V', 'section' => 'B', 'house' => 'Yamuna'],
                'guardians' => [
                    ['relationship' => 'FATHER', 'name' => 'Suresh Nair', 'mobile' => '9845011121', 'occupation' => 'Software Engineer', 'annual_income' => 2400000, 'is_primary_contact' => true],
                    ['relationship' => 'MOTHER', 'name' => 'Priya Nair', 'mobile' => '9845011122', 'occupation' => 'Doctor'],
                ],
            ],
            [
                'admission_no' => '2026/0003',
                'admission_date' => '2026-04-08', 'admission_type' => 'TRANSFER',
                'first_name' => 'Mohammed', 'middle_name' => 'Ayaan', 'last_name' => 'Qureshi', 'dob' => '2011-09-30',
                'gender' => 'M', 'blood_group' => 'A+', 'category_code' => 'OBC',
                'religion_code' => 'MUS', 'mother_tongue_code' => 'URD',
                'prev_school_name' => 'St Xavier High School', 'prev_board_code' => 'ICSE', 'prev_class_code' => 'VIII',
                'tc_number' => 'TC/2026/0451', 'tc_date' => '2026-03-28',
                'permanent_address' => '22 Mohammed Ali Road', 'permanent_city' => 'Mumbai',
                'permanent_district' => 'Mumbai City', 'permanent_state' => 'Maharashtra', 'permanent_pin' => '400003',
                'emergency_name' => 'Imran Qureshi', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9820033344',
                'enrollment' => ['class_code' => 'IX', 'section' => 'A', 'house' => 'Kaveri'],
                'guardians' => [
                    ['relationship' => 'FATHER', 'name' => 'Imran Qureshi', 'mobile' => '9820033344', 'occupation' => 'Businessman', 'annual_income' => 900000, 'is_primary_contact' => true],
                    ['relationship' => 'MOTHER', 'name' => 'Fatima Qureshi', 'mobile' => '9820033345'],
                ],
            ],
            [
                'admission_no' => '2026/0004',
                'admission_date' => '2026-04-10', 'admission_type' => 'NEW',
                'first_name' => 'Ishaan', 'last_name' => 'Bandyopadhyay', 'dob' => '2016-11-05',
                'gender' => 'M', 'blood_group' => 'AB+', 'category_code' => 'GEN',
                'religion_code' => 'HIN', 'mother_tongue_code' => 'BEN',
                'allergies' => 'Peanuts, dust', 'chronic_conditions' => 'Mild asthma',
                'permanent_address' => '31 Salt Lake Sector II', 'permanent_city' => 'Kolkata',
                'permanent_district' => 'North 24 Parganas', 'permanent_state' => 'West Bengal', 'permanent_pin' => '700091',
                'emergency_name' => 'Anirban Bandyopadhyay', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9830044455',
                'enrollment' => ['class_code' => 'III', 'section' => 'A', 'house' => 'Ganga'],
                'guardians' => [
                    ['relationship' => 'FATHER', 'name' => 'Anirban Bandyopadhyay', 'mobile' => '9830044455', 'occupation' => 'Professor', 'annual_income' => 1100000, 'is_primary_contact' => true],
                    ['relationship' => 'MOTHER', 'name' => 'Moushumi Bandyopadhyay', 'mobile' => '9830044456', 'occupation' => 'Architect'],
                ],
            ],
            [
                'admission_no' => '2026/0005',
                'admission_date' => '2026-04-12', 'admission_type' => 'NEW',
                'first_name' => 'Anaya', 'last_name' => 'Patel', 'dob' => '2013-02-19',
                'gender' => 'F', 'blood_group' => 'O-', 'category_code' => 'EWS',
                'religion_code' => 'HIN', 'mother_tongue_code' => 'GUJ',
                'is_rte' => true, 'concession_type' => 'RTE',
                'permanent_address' => '5 Maninagar', 'permanent_city' => 'Ahmedabad',
                'permanent_district' => 'Ahmedabad', 'permanent_state' => 'Gujarat', 'permanent_pin' => '380008',
                'emergency_name' => 'Kiran Patel', 'emergency_relationship' => 'MOTHER', 'emergency_mobile' => '9724055566',
                'enrollment' => ['class_code' => 'VII', 'section' => 'B', 'house' => 'Yamuna'],
                'guardians' => [
                    ['relationship' => 'FATHER', 'name' => 'Jignesh Patel', 'mobile' => '9724055565', 'occupation' => 'Driver', 'annual_income' => 180000, 'is_primary_contact' => true],
                    ['relationship' => 'MOTHER', 'name' => 'Kiran Patel', 'mobile' => '9724055566', 'occupation' => 'Tailor'],
                ],
            ],
            [
                'admission_no' => '2026/0006',
                'admission_date' => '2026-04-15', 'admission_type' => 'NEW',
                'first_name' => 'Vihaan', 'last_name' => 'Reddy', 'dob' => '2012-07-14',
                'gender' => 'M', 'blood_group' => 'B+', 'category_code' => 'SC',
                'religion_code' => 'HIN', 'mother_tongue_code' => 'TEL',
                'is_cwsn' => true, 'udid' => 'TG0120250001234',
                'permanent_address' => '18 Banjara Hills', 'permanent_city' => 'Hyderabad',
                'permanent_district' => 'Hyderabad', 'permanent_state' => 'Telangana', 'permanent_pin' => '500034',
                'emergency_name' => 'Lakshmi Reddy', 'emergency_relationship' => 'MOTHER', 'emergency_mobile' => '9866066677',
                'enrollment' => ['class_code' => 'VIII', 'section' => 'A', 'house' => 'Kaveri'],
                'guardians' => [
                    ['relationship' => 'FATHER', 'name' => 'Venkat Reddy', 'mobile' => '9866066676', 'occupation' => 'Farmer', 'annual_income' => 350000, 'is_primary_contact' => true],
                    ['relationship' => 'MOTHER', 'name' => 'Lakshmi Reddy', 'mobile' => '9866066677'],
                ],
            ],
            [
                'admission_no' => '2026/0007',
                'admission_date' => '2026-04-18', 'admission_type' => 'NEW',
                'first_name' => 'Saanvi', 'last_name' => 'Krishnamurthy', 'dob' => '2010-12-02',
                'gender' => 'F', 'blood_group' => 'A+', 'category_code' => 'GEN',
                'religion_code' => 'HIN', 'mother_tongue_code' => 'TAM',
                'needs_transport' => true,
                'permanent_address' => '9 Adyar', 'permanent_city' => 'Chennai',
                'permanent_district' => 'Chennai', 'permanent_state' => 'Tamil Nadu', 'permanent_pin' => '600020',
                'emergency_name' => 'Raghav Krishnamurthy', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9840077788',
                'enrollment' => ['class_code' => 'X', 'section' => 'A', 'house' => 'Ganga'],
                'guardians' => [
                    ['relationship' => 'FATHER', 'name' => 'Raghav Krishnamurthy', 'mobile' => '9840077788', 'occupation' => 'Bank Manager', 'annual_income' => 1500000, 'is_primary_contact' => true],
                    ['relationship' => 'MOTHER', 'name' => 'Meena Krishnamurthy', 'mobile' => '9840077789', 'occupation' => 'Teacher'],
                ],
            ],
            [
                'admission_no' => '2026/0008',
                'admission_date' => '2026-04-20', 'admission_type' => 'NEW',
                'first_name' => 'Arjun', 'last_name' => 'Singh', 'dob' => '2009-05-27',
                'gender' => 'M', 'blood_group' => 'O+', 'category_code' => 'GEN',
                'religion_code' => 'SIK', 'mother_tongue_code' => 'PUN',
                'permanent_address' => '44 Model Town', 'permanent_city' => 'Ludhiana',
                'permanent_district' => 'Ludhiana', 'permanent_state' => 'Punjab', 'permanent_pin' => '141002',
                'emergency_name' => 'Harpreet Singh', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9878088899',
                'enrollment' => ['class_code' => 'XI', 'section' => 'A', 'stream_code' => 'SCI', 'house' => 'Yamuna'],
                'guardians' => [
                    ['relationship' => 'FATHER', 'name' => 'Harpreet Singh', 'mobile' => '9878088899', 'occupation' => 'Transporter', 'annual_income' => 800000, 'is_primary_contact' => true],
                    ['relationship' => 'MOTHER', 'name' => 'Jasleen Kaur', 'mobile' => '9878088890'],
                ],
            ],
            [
                'admission_no' => '2026/0009',
                'admission_date' => '2026-04-22', 'admission_type' => 'READMISSION',
                'first_name' => 'Kavya', 'last_name' => 'Deshmukh', 'dob' => '2008-08-16',
                'gender' => 'F', 'blood_group' => 'AB-', 'category_code' => 'OBC',
                'religion_code' => 'HIN', 'mother_tongue_code' => 'MAR',
                'is_single_parent' => true,
                'permanent_address' => '3 Shivaji Nagar', 'permanent_city' => 'Pune',
                'permanent_district' => 'Pune', 'permanent_state' => 'Maharashtra', 'permanent_pin' => '411005',
                'emergency_name' => 'Shalini Deshmukh', 'emergency_relationship' => 'MOTHER', 'emergency_mobile' => '9822099900',
                'enrollment' => ['class_code' => 'XII', 'section' => 'B', 'stream_code' => 'COM', 'house' => 'Kaveri'],
                'guardians' => [
                    ['relationship' => 'MOTHER', 'name' => 'Shalini Deshmukh', 'mobile' => '9822099900', 'occupation' => 'Nurse', 'annual_income' => 420000, 'is_primary_contact' => true],
                ],
            ],
            [
                'admission_no' => '2026/0010',
                'admission_date' => '2026-04-25', 'admission_type' => 'NEW',
                'first_name' => 'Advait', 'last_name' => 'Venkataraghavan', 'dob' => '2017-03-09',
                'gender' => 'M', 'blood_group' => 'B-', 'category_code' => 'GEN',
                'religion_code' => 'HIN', 'mother_tongue_code' => 'TAM',
                'status' => 'INACTIVE',
                'permanent_address' => '77 Jayanagar 4th Block', 'permanent_city' => 'Bengaluru',
                'permanent_district' => 'Bengaluru Urban', 'permanent_state' => 'Karnataka', 'permanent_pin' => '560011',
                'emergency_name' => 'Sridhar Venkataraghavan', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9880100011',
                'enrollment' => ['class_code' => 'II', 'section' => 'A', 'house' => 'Ganga'],
                'guardians' => [
                    ['relationship' => 'FATHER', 'name' => 'Sridhar Venkataraghavan', 'mobile' => '9880100011', 'occupation' => 'Consultant', 'annual_income' => 1800000, 'is_primary_contact' => true],
                    ['relationship' => 'MOTHER', 'name' => 'Revathi Venkataraghavan', 'mobile' => '9880100012', 'occupation' => 'Lawyer'],
                ],
            ],
        ];
    }
}
