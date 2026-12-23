<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\Staff;
use App\Models\Subject;
use App\Services\StaffService;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Seeder;

/**
 * Enough teachers to try Academics -> Class teachers and Timetable setup on
 * a school of real size: forty-eight, so every section can have its own
 * class teacher with some to spare, each able to teach one or two of the
 * school's subjects - most of them the core ones, a few art, games or
 * computers.
 *
 * Not part of DatabaseSeeder: run it on its own against a demo database -
 *
 *   php artisan db:seed --class=DemoTeachersSeeder
 *
 * Safe to run again: a teacher whose email is already on a record is left
 * as it is. None of them gets a login, a class or a subject assignment -
 * that is what the screens are for.
 */
class DemoTeachersSeeder extends Seeder
{
    /** First name, last name, gender. */
    private const PEOPLE = [
        ['Aarti', 'Sharma', 'F'], ['Rohit', 'Verma', 'M'], ['Neha', 'Gupta', 'F'], ['Sanjay', 'Mishra', 'M'],
        ['Pooja', 'Singh', 'F'], ['Amit', 'Kumar', 'M'], ['Kavita', 'Joshi', 'F'], ['Rajesh', 'Yadav', 'M'],
        ['Sunita', 'Pandey', 'F'], ['Vikas', 'Tiwari', 'M'], ['Anjali', 'Saxena', 'F'], ['Manoj', 'Chauhan', 'M'],
        ['Rekha', 'Agarwal', 'F'], ['Deepak', 'Srivastava', 'M'], ['Meena', 'Bhatt', 'F'], ['Suresh', 'Rawat', 'M'],
        ['Priya', 'Nair', 'F'], ['Arun', 'Menon', 'M'], ['Lakshmi', 'Pillai', 'F'], ['Ganesh', 'Rao', 'M'],
        ['Shalini', 'Das', 'F'], ['Sourav', 'Ghosh', 'M'], ['Moumita', 'Banerjee', 'F'], ['Anirban', 'Sen', 'M'],
        ['Ritu', 'Malhotra', 'F'], ['Harish', 'Kapoor', 'M'], ['Swati', 'Kulkarni', 'F'], ['Nitin', 'Patil', 'M'],
        ['Divya', 'Reddy', 'F'], ['Kiran', 'Naidu', 'M'], ['Farah', 'Khan', 'F'], ['Imran', 'Qureshi', 'M'],
        ['Jaspreet', 'Kaur', 'F'], ['Gurpreet', 'Singh', 'M'], ['Mary', 'Thomas', 'F'], ['John', 'Mathew', 'M'],
        ['Sneha', 'Deshmukh', 'F'], ['Rahul', 'Jain', 'M'], ['Bhavna', 'Mehta', 'F'], ['Alok', 'Dubey', 'M'],
        ['Nisha', 'Rana', 'F'], ['Pankaj', 'Thakur', 'M'], ['Geeta', 'Negi', 'F'], ['Vivek', 'Bisht', 'M'],
        ['Seema', 'Arora', 'F'], ['Tarun', 'Bansal', 'M'], ['Usha', 'Iyer', 'F'], ['Yogesh', 'Soni', 'M'],
    ];

    /**
     * What each teacher can teach, by subject code, in turn: the core
     * subjects many times over, the rest once or twice. A code the school
     * does not have is skipped.
     */
    private const TEACHES = [
        ['ENG'], ['MATH'], ['HIN'], ['SCI'], ['SST'], ['ENG', 'SST'], ['MATH', 'SCI'], ['HIN', 'SANS'],
        ['SCI', 'PHY'], ['COMP'], ['ENG'], ['MATH'], ['HIN'], ['SCI'], ['SST'], ['PE'],
        ['ART', 'WORK'], ['ENG', 'MORAL'], ['MATH', 'GK'], ['HIN'], ['SCI'], ['SST', 'GK'], ['ENG'], ['MATH'],
    ];

    public function run(): void
    {
        $school = app(SchoolContext::class)->school();

        if ($school === null) {
            $this->command?->warn('No school yet - run the school seeder first.');

            return;
        }

        $service = app(StaffService::class);
        $role = Role::query()->where('code', 'teacher')->value('id');
        $subjects = Subject::query()->where('is_active', true)->pluck('id', 'code');
        $added = 0;

        foreach (self::PEOPLE as $n => [$first, $last, $gender]) {
            $email = strtolower("{$first}.{$last}").($n + 1).'@demo.test';

            if (Staff::withTrashed()->where('email', $email)->exists()) {
                continue;
            }

            $teaches = collect(self::TEACHES[$n % count(self::TEACHES)])
                ->map(fn (string $code) => $subjects[$code] ?? null)
                ->filter()
                ->values();
            $primary = $n % 3 === 0;

            $staff = $service->appoint([
                'role_id' => $role,
                'designation_code' => $primary ? 'PRT' : ($n % 3 === 1 ? 'TGT' : 'PGT'),
                'department_code' => 'OTHER',
                'employment_type_code' => $n % 7 === 0 ? 'CONTRACT' : 'PERMANENT',
                'joined_on' => sprintf('20%02d-%02d-01', 12 + $n % 13, 4 + $n % 3),
                'first_name' => $first,
                'last_name' => $last,
                'dob' => sprintf('19%02d-%02d-%02d', 72 + $n % 25, 1 + $n % 12, 1 + $n % 28),
                'gender' => $gender,
                'nationality' => 'IN',
                'mobile' => (string) (9700000000 + ($n + 1) * 1013),
                'email' => $email,
                'highest_qualification_code' => $primary ? 'GRADUATE' : 'POST_GRADUATE',
                'professional_qualification' => 'B.Ed',
                'subjects_taught' => Subject::query()->whereKey($teaches)->pluck('name')->implode(', '),
                'experience_years' => 2 + $n % 20,
                'status' => 'ACTIVE',
                'is_teaching' => true,
                'is_tet_qualified' => $n % 2 === 0,
                'is_cwsn' => false,
            ]);

            $staff->canTeach()->syncWithoutDetaching(
                $teaches->mapWithKeys(fn (int $id) => [$id => ['school_id' => $staff->school_id]])->all(),
            );
            $added++;
        }

        $this->command?->info("{$added} demo teachers added.");
    }
}
