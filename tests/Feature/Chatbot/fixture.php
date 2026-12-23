<?php

use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\Subject;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/*
| One school for the chatbot tests, on Wednesday 9 September 2026:
|
|   VI A  Rahul Sharma (absent today), Rohan Gupta (present), Rahul Verma (leave)
|   VI B  Bela Singh (absent today)
|   VII A Chirag Rao (attendance not marked today)
|
| The teacher is class teacher of VI A only. Roles that need an action the
| shipped roles do not have (students.view:aadhaar and friends) are made as
| configured roles with exactly their role_abilities rows.
*/

if (! function_exists('chatbotSchool')) {
    function chatbotSchool(TestCase $test): void
    {
        $test->travelTo(Carbon::parse('2026-09-09 10:00'));

        // A fixed corpus, so a help doc written for another module tomorrow
        // cannot turn these questions' expected answers into something else.
        // The live setting ('*' = every doc) has a test of its own.
        config(['chatbot.help_docs' => ['students', 'attendance', 'attendance-reports', 'incomplete-data']]);

        $test->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'TS']);
        $test->session = AcademicSession::create([
            'school_id' => $test->school->id, 'name' => '2026-27',
            'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
        ]);

        $test->six = SchoolClass::create(['school_id' => $test->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
        $test->seven = SchoolClass::create(['school_id' => $test->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
        $test->a = Section::create(['school_id' => $test->school->id, 'name' => 'A']);
        $test->b = Section::create(['school_id' => $test->school->id, 'name' => 'B']);

        foreach ([$test->six, $test->seven] as $class) {
            foreach ([$test->a, $test->b] as $section) {
                $class->sections()->attach($section->id, ['school_id' => $test->school->id, 'is_active' => true]);
            }
        }

        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();
        app(TeachingScope::class)->forget();

        $test->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

        $admit = fn (SchoolClass $class, Section $section, string $first, string $last, int $roll, array $more = []) => app(StudentService::class)->admit(array_merge([
            'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
            'school_class_id' => $class->id, 'section_id' => $section->id, 'roll_no' => $roll,
            'first_name' => $first, 'last_name' => $last, 'dob' => '2014-06-11', 'gender' => 'M',
            'category_code' => 'GEN', 'nationality' => 'IN',
            'father_name' => 'Father of '.$first, 'father_mobile' => '98765432'.str_pad((string) $roll, 2, '0', STR_PAD_LEFT),
            'mother_name' => 'Mother of '.$first,
            'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
            'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
            'emergency_name' => 'Father of '.$first, 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9800000000',
            'status' => 'ACTIVE',
        ], $more), $test->admin->id);

        $test->rahulS = $admit($test->six, $test->a, 'Rahul', 'Sharma', 1, ['aadhaar' => '234567890123', 'father_name' => 'Mahesh Sharma', 'father_mobile' => '9876543210']);
        $test->rohan = $admit($test->six, $test->a, 'Rohan', 'Gupta', 2);
        $test->rahulV = $admit($test->six, $test->a, 'Rahul', 'Verma', 3);
        $test->bela = $admit($test->six, $test->b, 'Bela', 'Singh', 1, ['aadhaar' => '345678901234', 'father_mobile' => '9123456780']);
        $test->chirag = $admit($test->seven, $test->a, 'Chirag', 'Rao', 1);

        $mark = function (Student $student, SchoolClass $class, Section $section, string $date, string $status) use ($test) {
            StudentAttendance::create([
                'school_id' => $test->school->id, 'academic_session_id' => $test->session->id, 'student_id' => $student->id,
                'school_class_id' => $class->id, 'section_id' => $section->id, 'date' => $date, 'status' => $status,
            ]);
        };

        $mark($test->rahulS, $test->six, $test->a, '2026-09-09', 'A');
        $mark($test->rohan, $test->six, $test->a, '2026-09-09', 'P');
        $mark($test->rahulV, $test->six, $test->a, '2026-09-09', 'LV');
        $mark($test->bela, $test->six, $test->b, '2026-09-09', 'A');

        // Rohan's August: present, absent, present, late - 3 of 4 (75%).
        foreach (['2026-08-03' => 'P', '2026-08-04' => 'A', '2026-08-05' => 'P', '2026-08-06' => 'L'] as $day => $status) {
            $mark($test->rohan, $test->six, $test->a, $day, $status);
        }

        $test->teacher = chatbotStaffUser($test, Role::where('code', 'teacher')->value('id'));
        ClassTeacher::create([
            'school_id' => $test->school->id, 'academic_session_id' => $test->session->id,
            'school_class_id' => $test->six->id, 'section_id' => $test->a->id, 'staff_id' => $test->teacher->staff->id,
        ]);

        app(RoleAbilities::class)->forget();
    }

    /** A user with a staff record, on the given role. */
    function chatbotStaffUser(TestCase $test, int $roleId): User
    {
        $user = User::factory()->create(['role_id' => $roleId]);
        Staff::factory()->create(['school_id' => $test->school->id, 'user_id' => $user->id]);

        return $user->fresh();
    }

    /**
     * A role the school has configured with exactly these abilities.
     *
     * @param  list<string>  $abilities
     */
    function chatbotRole(string $code, array $abilities): int
    {
        $role = Role::create(['code' => $code, 'name' => ucfirst($code), 'scope' => 'staff', 'abilities_configured_at' => now()]);

        foreach (array_unique([...$abilities, 'chatbot.use']) as $ability) {
            RoleAbility::create(['role_id' => $role->id, 'ability' => $ability]);
        }

        app(RoleAbilities::class)->forget();

        return $role->id;
    }

    /**
     * The Class teacher role, configured with exactly these abilities: only
     * a teacher role is kept to a class (TeachingScope).
     *
     * @param  list<string>  $abilities
     */
    function chatbotClassTeacherRole(array $abilities): int
    {
        $role = Role::where('code', 'class_teacher')->firstOrFail();
        $role->forceFill(['abilities_configured_at' => now()])->save();
        RoleAbility::query()->where('role_id', $role->id)->delete();

        foreach (array_unique([...$abilities, 'chatbot.use']) as $ability) {
            RoleAbility::create(['role_id' => $role->id, 'ability' => $ability]);
        }

        app(RoleAbilities::class)->forget();

        return $role->id;
    }

    /**
     * The class teacher of VI A on a configured role - a subject teacher
     * would not see the class's students. VI A has one class teacher, so
     * this one takes over from $test->teacher.
     *
     * @param  list<string>  $abilities
     */
    function chatbotTeacherWith(TestCase $test, array $abilities): User
    {
        $user = chatbotStaffUser($test, chatbotClassTeacherRole($abilities));
        ClassTeacher::query()->updateOrCreate([
            'academic_session_id' => $test->session->id,
            'school_class_id' => $test->six->id, 'section_id' => $test->a->id,
        ], ['school_id' => $test->school->id, 'staff_id' => $user->staff->id]);
        app(TeachingScope::class)->forget();

        return $user;
    }
}
