<?php

namespace Database\Seeders;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Twenty students in every class, spread across its sections, so the
 * register, attendance and every report show a school-sized roll rather than
 * one child per class.
 *
 * Ages follow the class (Nursery at three, Class XII at seventeen), roll
 * numbers run on from whoever is already in the section, and admission numbers
 * continue the year's sequence. A class that already has twenty or more on the
 * roll is left alone, so running this twice adds nobody.
 */
class ClassRosterSeeder extends Seeder
{
    private const PER_CLASS = 20;

    private const BOYS = [
        'Aarav', 'Vivaan', 'Aditya', 'Vihaan', 'Arjun', 'Sai', 'Reyansh', 'Ayaan', 'Krishna', 'Ishaan',
        'Shaurya', 'Atharv', 'Kabir', 'Dhruv', 'Rudra', 'Arnav', 'Yash', 'Pranav', 'Rohan', 'Kartik',
        'Aniket', 'Siddharth', 'Harsh', 'Nikhil', 'Farhan', 'Zaid', 'Gurpreet', 'Joseph', 'Tenzin', 'Omkar',
    ];

    private const GIRLS = [
        'Saanvi', 'Aanya', 'Diya', 'Pari', 'Ananya', 'Myra', 'Aadhya', 'Kiara', 'Ira', 'Navya',
        'Anika', 'Riya', 'Sara', 'Meera', 'Avni', 'Kavya', 'Tanvi', 'Ishita', 'Nandini', 'Pooja',
        'Sneha', 'Aisha', 'Zoya', 'Harleen', 'Mary', 'Pema', 'Gauri', 'Shreya', 'Lavanya', 'Trisha',
    ];

    private const SURNAMES = [
        'Sharma', 'Verma', 'Gupta', 'Singh', 'Kumar', 'Patel', 'Shah', 'Mehta', 'Joshi', 'Iyer',
        'Nair', 'Menon', 'Reddy', 'Rao', 'Naidu', 'Das', 'Bose', 'Chatterjee', 'Banerjee', 'Mukherjee',
        'Deshmukh', 'Kulkarni', 'Patil', 'Jain', 'Agarwal', 'Khan', 'Qureshi', 'Gill', 'Dsouza', 'Bhutia',
    ];

    private const FATHER_JOBS = ['Engineer', 'Teacher', 'Shopkeeper', 'Doctor', 'Accountant', 'Farmer', 'Government service', 'Business', 'Driver', 'Bank officer'];

    private const MOTHER_JOBS = ['Homemaker', 'Teacher', 'Nurse', 'Doctor', 'Business', 'Government service', 'Homemaker', 'Designer'];

    /**
     * The facts about a child that the rest of the application reads.
     *
     * A roll of three hundred where nobody takes the bus and nobody has a
     * concession is not a school-sized roll in the ways that now matter: the
     * fee module reads `needs_transport`, `is_rte` and the concession recorded
     * at admission, and with none of them set every one of its screens looks
     * emptier than a real school's.
     *
     * Spread by position, not at random, so two runs agree - and applied to a
     * class that is already full, because this seeder grew before those
     * columns had a reader.
     */
    private function spreadTheFacts(AcademicSession $session, SchoolClass $class): void
    {
        $students = Student::query()
            ->whereHas('enrollments', fn ($q) => $q->where('academic_session_id', $session->id)
                ->where('school_class_id', $class->id))
            ->orderBy('id')
            ->get();

        // Roughly a quarter on the bus, one in twelve on a concession, one in
        // twenty-five admitted under RTE - about what a Kota school looks like.
        // Only what the school's own concession_type list offers - a code it
        // has never heard of would fail the lookup on save.
        $concessions = ['SIBLING', 'STAFF_WARD', 'SCHOLARSHIP'];

        foreach ($students->values() as $i => $student) {
            $changes = [];

            if ($i % 4 === 1 && ! $student->needs_transport) {
                $changes['needs_transport'] = true;
            }

            if ($i % 25 === 3 && ! $student->is_rte) {
                $changes['is_rte'] = true;
                $changes['concession_type_code'] = 'RTE';
            } elseif ($i % 12 === 5 && $student->concession_type_id === null) {
                $changes['concession_type_code'] = $concessions[($i + $class->id) % count($concessions)];
            }

            if ($changes !== []) {
                $student->update($changes);
            }
        }
    }

    public function run(): void
    {
        $school = School::query()->first();
        $session = AcademicSession::query()->where('is_current', true)->first();

        if (! $school || ! $session) {
            return;
        }

        mt_srand(11);
        $next = $this->lastAdmissionSequence($session) + 1;
        $classes = SchoolClass::query()->ordered()->with('sections')->get();

        foreach ($classes->values() as $index => $class) {
            $onRoll = Enrollment::query()
                ->where('academic_session_id', $session->id)
                ->where('school_class_id', $class->id)
                ->count();

            if ($onRoll >= self::PER_CLASS) {
                // The roll is full, but the things a fee run reads may not be
                // set - this seeder grew before the fees module existed.
                $this->spreadTheFacts($session, $class);

                continue;
            }

            $sections = $class->sections->filter(fn ($s) => $s->pivot->is_active)->values();
            $age = 3 + $index;

            for ($i = 0; $i < self::PER_CLASS; $i++) {
                $section = $sections->isEmpty() ? null : $sections[$i % $sections->count()];
                $this->admit($school, $session, $class, $section, $age, sprintf('%s/%04d', $session->starts_on->year, $next++));
            }

            // Roll numbers by name within each section, after anyone who was
            // there first - the way a class teacher numbers a register.
            foreach ($sections->isEmpty() ? [null] : $sections as $section) {
                $this->renumber($session, $class->id, $section?->id);
            }
        }
    }

    private function admit(School $school, AcademicSession $session, SchoolClass $class, $section, int $age, string $admissionNo): void
    {
        $girl = mt_rand(0, 1) === 1;
        $first = $girl ? self::GIRLS[array_rand(self::GIRLS)] : self::BOYS[array_rand(self::BOYS)];
        $last = self::SURNAMES[array_rand(self::SURNAMES)];
        $father = self::BOYS[array_rand(self::BOYS)].' '.$last;
        $mother = self::GIRLS[array_rand(self::GIRLS)].' '.$last;
        $fatherMobile = '9'.mt_rand(100000000, 999999999);

        $student = Student::factory()->create([
            'school_id' => $school->id,
            'admission_no' => $admissionNo,
            'admission_date' => Carbon::parse($session->starts_on)->addDays(mt_rand(0, 20)),
            'admission_type' => mt_rand(1, 10) > 8 ? 'TRANSFER' : 'NEW',
            'first_name' => $first,
            'last_name' => $last,
            'gender' => $girl ? 'F' : 'M',
            // Old enough for the class on 31 March, give or take a few months.
            'dob' => Carbon::create($session->starts_on->year - $age - 1, mt_rand(4, 12), mt_rand(1, 28)),
            'emergency_name' => $father,
            'emergency_relationship' => 'FATHER',
            'emergency_mobile' => $fatherMobile,
            'status' => 'ACTIVE',
        ]);

        Guardian::query()->create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'relationship' => 'FATHER',
            'name' => $father,
            'mobile' => $fatherMobile,
            'occupation' => self::FATHER_JOBS[array_rand(self::FATHER_JOBS)],
            'is_primary_contact' => true,
        ]);

        Guardian::query()->create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'relationship' => 'MOTHER',
            'name' => $mother,
            'mobile' => '8'.mt_rand(100000000, 999999999),
            'occupation' => self::MOTHER_JOBS[array_rand(self::MOTHER_JOBS)],
            'is_primary_contact' => false,
        ]);

        Enrollment::query()->create([
            'school_id' => $school->id,
            'academic_session_id' => $session->id,
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'section_id' => $section?->id,
            'status' => 'ACTIVE',
        ]);
    }

    private function renumber(AcademicSession $session, int $classId, ?int $sectionId): void
    {
        $enrollments = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('school_class_id', $classId)
            ->where('section_id', $sectionId)
            ->with('student')
            ->get();

        // Whoever already had a number keeps it; the new names follow.
        $taken = $enrollments->whereNotNull('roll_no');
        $number = (int) $taken->max(fn ($e) => (int) $e->roll_no);

        $enrollments->whereNull('roll_no')
            ->sortBy(fn ($e) => $e->student?->first_name.' '.$e->student?->last_name)
            ->each(function (Enrollment $e) use (&$number) {
                $e->update(['roll_no' => str_pad((string) ++$number, 2, '0', STR_PAD_LEFT)]);
            });
    }

    private function lastAdmissionSequence(AcademicSession $session): int
    {
        $last = Student::withTrashed()
            ->where('admission_no', 'like', $session->starts_on->year.'/%')
            ->orderByRaw('LENGTH(admission_no) DESC, admission_no DESC')
            ->value('admission_no');

        return $last ? (int) substr($last, strrpos($last, '/') + 1) : 0;
    }
}
