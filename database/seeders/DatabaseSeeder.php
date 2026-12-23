<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            SchoolSeeder::class,
            AcademicStructureSeeder::class,
            StudentSeeder::class,
            // Twenty per class on top of the hand-written cases above.
            ClassRosterSeeder::class,
        ]);

        // The account that set the school up runs it (ADR-004). The roles
        // themselves ship with the migration, not from here.
        User::query()->updateOrCreate(
            ['email' => 'admin@school.test'],
            [
                'name' => 'School Admin',
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
                'role_id' => Role::query()->where('code', 'super_admin')->value('id'),
            ],
        );

        // Subjects need the classes the academic structure seeder made.
        $this->call([SubjectSeeder::class]);

        // Staff last: they report to a principal who has to exist first.
        $this->call([StaffSeeder::class]);

        // Needs the admin account above.
        $this->call([TodoSeeder::class]);

        // Needs students in sections and staff on the roll.
        $this->call([AttendanceSeeder::class]);

        // Bell, rooms, weekly loads and enough teachers for a whole school,
        // then the routine itself, generated from them and published.
        $this->call([TimetableSeeder::class, TimetableRoutineSeeder::class]);

        // The choices a class offers, and what its students picked.
        $this->call([OptionalSubjectSeeder::class]);

        // Kinds of leave, the year's balances, and a term of applications.
        // After AttendanceSeeder: approving writes into the staff register.
        $this->call([LeaveSeeder::class]);

        // The notice board. After LeaveSeeder, which makes the principal's
        // login - the notices are signed by a person, not by the system.
        $this->call([NoticeSeeder::class]);

        // Exams: a periodic test already sat and out, and the half yearly
        // being set up. After the subjects, classes and their options.
        $this->call([ExamSeeder::class]);

        // Periodic Test 1's marks: most lists in, some submitted, some half done.
        $this->call([MarksSeeder::class]);

        // What comes after the marks: grade scales, a seated hall, a day's
        // attendance and a result that has been made.
        $this->call([ResultSeeder::class]);

        // A year's fees, part way through: the price list, the bills, a few
        // concessions and an uneven spread of payments, so the dues list has
        // people in every aging bucket. After the roll is complete - it bills
        // whoever is enrolled.
        $this->call([FeeSeeder::class]);

        // The chart of accounts, settings and this financial year (M10-14).
        $this->call([AccountsSeeder::class]);

        // Two libraries with their librarians, books and two months of
        // lending, some of it late (L-19). Needs the roll and the staff.
        $this->call([LibrarySeeder::class]);

        // A face for everyone without one, so identity cards have something to
        // print on a demonstration database. Local only.
        $this->call([DemoPhotoSeeder::class]);
    }
}
