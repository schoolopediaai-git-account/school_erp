<?php

use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Guardian;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\Timetable;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\MarkDistributionService;
use App\Services\StudentSubjectService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Dashboard\DashboardSections;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Laravel\Sanctum\Sanctum;

/*
| The parent app's child screens: /students/{id}/attendance, /timetable,
| /exams, /fees (+ receipt PDF), /holidays and the children on /auth/me.
| (Results live with the result engine's fixtures, in ResultEngineTest.)
|
| Riya (VI A) and her brother Arjun (VII A) are one family; their parent
| signs in. Kabir sits beside Riya in VI A and is another family's child -
| every endpoint must refuse him to Riya's parent. Asha is VI A's class
| teacher; Bikram teaches nothing in VI.
|
| Wednesday 16 September 2026.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-16 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    $family = Family::create(['school_id' => $this->school->id]);
    $enrol = function (string $name, SchoolClass $class, int $roll, ?int $familyId) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Das', 'family_id' => $familyId]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $this->a->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };
    $this->riya = $enrol('Riya', $this->six, 7, $family->id);
    $this->arjun = $enrol('Arjun', $this->seven, 3, $family->id);
    $this->kabir = $enrol('Kabir', $this->six, 8, null);

    $this->parent = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent'])->id]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'name' => 'Subodh', 'user_id' => $this->parent->id]);

    $teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $staff = fn (string $first) => Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id,
    ]);
    $this->ashaStaff = $staff('Asha');
    $this->asha = User::factory()->create(['role_id' => $teacherRole->id]);
    $this->ashaStaff->update(['user_id' => $this->asha->id]);
    $this->bikramStaff = $staff('Bikram');
    $this->bikram = User::factory()->create(['role_id' => $teacherRole->id]);
    $this->bikramStaff->update(['user_id' => $this->bikram->id]);

    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $this->ashaStaff->id,
    ]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->seven->id, 'section_id' => $this->a->id, 'staff_id' => $this->bikramStaff->id,
    ]);

    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();

    $this->asParent = fn () => Sanctum::actingAs($this->parent, Abilities::for($this->parent));
    $this->teacherAbilities = ['students.view', 'attendance.mark', 'timetable.view', 'exams.view', 'exams.results'];
});

/** Every child endpoint, for one student. */
function childEndpoints(Student $student): array
{
    return [
        "/api/v1/students/{$student->id}/attendance",
        "/api/v1/students/{$student->id}/timetable",
        "/api/v1/students/{$student->id}/exams",
        "/api/v1/students/{$student->id}/results",
        "/api/v1/students/{$student->id}/fees",
    ];
}

// ----------------------------------------------------------------- IDOR

it('asks a parent for each screen’s own tick, one at a time', function () {
    $screens = [
        Abilities::CHILD_ATTENDANCE => "/api/v1/students/{$this->riya->id}/attendance",
        Abilities::CHILD_TIMETABLE => "/api/v1/students/{$this->riya->id}/timetable",
        Abilities::CHILD_EXAMS => "/api/v1/students/{$this->riya->id}/exams",
        Abilities::CHILD_RESULTS => "/api/v1/students/{$this->riya->id}/results",
        Abilities::CHILD_FEES => "/api/v1/students/{$this->riya->id}/fees",
        Abilities::HOLIDAYS => '/api/v1/holidays',
        Abilities::CHILD_LIBRARY => '/api/v1/library/my-issues',
    ];

    // Parents hold every one by default.
    expect(Abilities::for($this->parent))->toContain(...Abilities::PARENT_APP);

    foreach ($screens as $ability => $url) {
        // The admin unticks just this one: only this screen is refused, and it says what it needs.
        Sanctum::actingAs($this->parent, array_values(array_diff(Abilities::for($this->parent), [$ability])));
        $this->getJson($url)->assertForbidden()->assertJsonPath('code', 'missing_ability');

        foreach (array_diff_key($screens, [$ability => true]) as $other) {
            expect($this->getJson($other)->status())->not->toBe(403, $other);
        }
    }

    // Staff are not asked for a parent's ticks: the holiday list stays open to them.
    Sanctum::actingAs($this->asha, ['attendance.mark']);
    $this->getJson('/api/v1/holidays')->assertOk();
});

it('takes the fees card off a parent’s home with Fees of my children', function () {
    Sanctum::actingAs($this->parent, array_values(array_diff(Abilities::for($this->parent), [Abilities::CHILD_FEES])));

    expect(DashboardSections::visible($this->parent))->not->toContain('dashboard.child-fees');
});

it('refuses another family’s child on every endpoint, even a classmate', function () {
    ($this->asParent)();

    foreach (childEndpoints($this->kabir) as $url) {
        $this->getJson($url)->assertForbidden()->assertJsonPath('code', 'forbidden')
            ->assertJsonPath('message', 'This is not one of your children.');
    }
});

it('refuses a child id that does not exist', function () {
    ($this->asParent)();

    $ghost = new Student;
    $ghost->id = 999999;

    foreach (childEndpoints($ghost) as $url) {
        $this->getJson($url)->assertNotFound()->assertJsonPath('code', 'not_found');
    }
});

it('refuses a teacher a student of a class they do not teach', function () {
    Sanctum::actingAs($this->bikram, [...$this->teacherAbilities, 'fees.collect']);

    foreach (childEndpoints($this->riya) as $url) {
        $this->getJson($url)->assertForbidden()->assertJsonPath('message', 'This student is not in a class you teach.');
    }
});

it('asks staff for the ability of the matching desk screen', function () {
    Sanctum::actingAs($this->asha, ['students.view']);

    $this->getJson("/api/v1/students/{$this->riya->id}/attendance")->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->getJson("/api/v1/students/{$this->riya->id}/fees")->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->getJson("/api/v1/students/{$this->riya->id}/results")->assertForbidden()->assertJsonPath('code', 'missing_ability');
});

it('turns down a token without students.view, and no token at all', function () {
    Sanctum::actingAs($this->parent, ['homework.view']);
    $this->getJson("/api/v1/students/{$this->riya->id}/attendance")->assertForbidden()->assertJsonPath('code', 'missing_ability');
});

it('turns down anybody without a token', function () {
    foreach ([...childEndpoints($this->riya), '/api/v1/holidays'] as $url) {
        $this->getJson($url)->assertUnauthorized();
    }
});

// ----------------------------------------------------------- /auth/me

it('tells the app a login is a parent’s and lists only their children', function () {
    ($this->asParent)();

    $me = $this->getJson('/api/v1/auth/me')->assertOk();

    expect($me->json('data.is_parent'))->toBeTrue()
        ->and(collect($me->json('data.children'))->pluck('name')->all())->toBe(['Arjun Das', 'Riya Das']);

    expect(collect($me->json('data.children'))->firstWhere('id', $this->riya->id))->toMatchArray([
        'id' => $this->riya->id,
        'name' => 'Riya Das',
        'class' => ['id' => $this->six->id, 'code' => 'VI', 'name' => 'Class VI'],
        'section' => ['id' => $this->a->id, 'name' => 'A'],
        'roll_no' => '7',
        'photo_url' => null,
    ]);
    expect($me->getContent())->not->toContain('Kabir');
});

it('gives a teacher no children and is_parent false', function () {
    Sanctum::actingAs($this->asha, Abilities::for($this->asha));

    $this->getJson('/api/v1/auth/me')->assertOk()
        ->assertJsonPath('data.is_parent', false)
        ->assertJsonPath('data.children', []);
});

// --------------------------------------------------------- attendance

it('gives a parent their child’s month, day by day, with the register’s percentage', function () {
    Holiday::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'date' => '2026-09-05', 'name' => 'Teachers’ Day', 'applies_to' => Holiday::APPLIES_STUDENTS]);
    // A staff-only day is a school day for a child.
    Holiday::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'date' => '2026-09-12', 'name' => 'Staff training', 'applies_to' => Holiday::APPLIES_STAFF]);

    foreach (['2026-09-01' => 'P', '2026-09-02' => 'A', '2026-09-03' => 'L', '2026-09-04' => 'LV'] as $date => $status) {
        StudentAttendance::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $this->riya->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
            'date' => $date, 'status' => $status,
        ]);
    }
    // Kabir's absence must never reach Riya's calendar.
    StudentAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->kabir->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'date' => '2026-09-01', 'status' => 'A',
    ]);

    ($this->asParent)();

    $res = $this->getJson("/api/v1/students/{$this->riya->id}/attendance?month=2026-09")->assertOk();
    $days = collect($res->json('data.days'))->keyBy('date');

    expect($res->json('data.month'))->toBe('2026-09')
        ->and($days)->toHaveCount(30)
        ->and($days['2026-09-01'])->toMatchArray(['state' => 'present', 'code' => 'P', 'label' => 'Present'])
        ->and($days['2026-09-02']['state'])->toBe('absent')
        ->and($days['2026-09-03']['state'])->toBe('late')
        ->and($days['2026-09-04']['state'])->toBe('leave')
        ->and($days['2026-09-05'])->toMatchArray(['state' => 'holiday', 'note' => 'Teachers’ Day', 'code' => null])
        ->and($days['2026-09-06']['state'])->toBe('sunday')
        ->and($days['2026-09-07']['state'])->toBe('not_marked')
        ->and($days['2026-09-12']['state'])->toBe('not_marked')
        ->and($days['2026-09-17']['state'])->toBe('future');

    // 1-16 Sept: 16 days, less two Sundays and Teachers' Day = 13 open days.
    // P + L of 4 marked = 50%.
    expect($res->json('data.totals'))->toMatchArray([
        'present' => 1, 'absent' => 1, 'late' => 1, 'leave' => 1, 'half_day' => 0, 'prep_leave' => 0,
        'working_days' => 13, 'marked' => 4, 'not_marked' => 9, 'holidays' => 1, 'percent' => 50,
    ]);

    // The words for the days with no mark come from the server too, so the
    // app's legend and a tapped day write none of them.
    expect($res->json('data.day_labels'))->toBe([
        'holiday' => 'Holiday', 'sunday' => 'Sunday', 'out_of_session' => 'Outside the session',
        'not_marked' => 'Not marked', 'future' => 'Not marked yet',
    ])->and($res->json('data.status_labels.absent'))->toBe('Absent');

    // This month by default; a malformed month is a 422.
    $this->getJson("/api/v1/students/{$this->riya->id}/attendance")->assertOk()->assertJsonPath('data.month', '2026-09');
    $this->getJson("/api/v1/students/{$this->riya->id}/attendance?month=09-2026")->assertUnprocessable()->assertJsonPath('code', 'validation_failed');

    // An empty month: nothing marked, no percentage.
    $this->getJson("/api/v1/students/{$this->riya->id}/attendance?month=2026-08")->assertOk()
        ->assertJsonPath('data.totals.marked', 0)->assertJsonPath('data.totals.percent', null);
});

it('gives the class teacher the same month for a child of her class', function () {
    Sanctum::actingAs($this->asha, $this->teacherAbilities);

    $this->getJson("/api/v1/students/{$this->riya->id}/attendance?month=2026-09")->assertOk()
        ->assertJsonPath('data.student.id', $this->riya->id);
});

// ------------------------------------------------------------ holidays

it('lists the students’ holidays for anybody signed in, without staff-only days', function () {
    Holiday::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'date' => '2026-10-02', 'name' => 'Gandhi Jayanti', 'applies_to' => Holiday::APPLIES_BOTH]);
    Holiday::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'date' => '2026-09-05', 'name' => 'Teachers’ Day', 'applies_to' => Holiday::APPLIES_STUDENTS]);
    Holiday::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'date' => '2026-09-12', 'name' => 'Staff training', 'applies_to' => Holiday::APPLIES_STAFF]);
    Holiday::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'date' => '2027-01-26', 'name' => 'Republic Day', 'applies_to' => Holiday::APPLIES_BOTH]);

    ($this->asParent)();

    $all = $this->getJson('/api/v1/holidays')->assertOk();
    expect(collect($all->json('data'))->pluck('name')->all())->toBe(['Teachers’ Day', 'Gandhi Jayanti', 'Republic Day'])
        ->and($all->json('data.0'))->toBe(['date' => '2026-09-05', 'weekday' => 6, 'name' => 'Teachers’ Day', 'past' => true, 'days_away' => -11, 'when_label' => null, 'past_label' => 'Past'])
        ->and($all->json('data.1'))->toMatchArray(['past' => false, 'days_away' => 16, 'when_label' => 'In 16 days', 'past_label' => null])
        ->and($all->json('meta'))->toBe(['from' => '2026-04-01', 'to' => '2027-03-31', 'session' => '2026-27']);

    $this->getJson('/api/v1/holidays?year=2027')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Republic Day');
    $this->getJson('/api/v1/holidays?year=abc')->assertUnprocessable();

    // Today and tomorrow are said as words, counted from the server's today.
    $this->travelTo(Carbon::parse('2026-10-01 18:00'));
    expect($this->getJson('/api/v1/holidays')->json('data.1'))->toMatchArray(['days_away' => 1, 'when_label' => 'Tomorrow']);
    $this->travelTo(Carbon::parse('2026-10-02 08:00'));
    expect($this->getJson('/api/v1/holidays')->json('data.1'))->toMatchArray(['past' => false, 'days_away' => 0, 'when_label' => 'Today']);
});

it('says the holidays are not in the licence when attendance is off', function () {
    License::fake(new LicenseState(reason: null, modules: array_values(array_diff(LicenseModules::CODES, ['attendance']))));
    ($this->asParent)();

    $this->getJson('/api/v1/holidays')->assertForbidden()->assertJsonPath('code', 'forbidden');
    $this->getJson("/api/v1/students/{$this->riya->id}/attendance")->assertForbidden()
        ->assertJsonPath('message', 'Attendance is not part of this school’s licence.');
});

// ----------------------------------------------------------- timetable

it('gives a parent the week of their child’s own section', function () {
    $structure = app(AcademicStructureService::class);
    $english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY', 'category' => 'SCHOLASTIC']);
    $maths = $structure->saveSubject(['code' => 'MATH', 'name' => 'Maths', 'type' => 'THEORY', 'category' => 'SCHOLASTIC']);

    $tt = Timetable::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'name' => 'Term 1', 'status' => Timetable::PUBLISHED, 'effective_from' => '2026-06-01', 'published_at' => now()]);
    $slot = fn (SchoolClass $class, $subject, int $weekday, int $period, string $from, string $to) => TimetableEntry::create([
        'school_id' => $this->school->id, 'timetable_id' => $tt->id, 'school_class_id' => $class->id, 'section_id' => $this->a->id,
        'subject_id' => $subject->id, 'staff_id' => $class->is($this->six) ? $this->ashaStaff->id : $this->bikramStaff->id, 'weekday' => $weekday, 'period_no' => $period, 'starts_at' => $from, 'ends_at' => $to,
    ]);
    $slot($this->six, $english, 1, 1, '08:00', '08:40');
    $slot($this->six, $maths, 1, 2, '08:40', '09:20');
    $slot($this->seven, $maths, 1, 1, '08:00', '08:40');

    ($this->asParent)();

    $this->getJson("/api/v1/students/{$this->riya->id}/timetable")->assertOk()
        ->assertJsonPath('data.for', ['class' => 'VI', 'section' => 'A'])
        ->assertJsonPath('data.timetable.name', 'Term 1')
        ->assertJsonCount(2, 'data.week.1')
        ->assertJsonPath('data.week.1.0', ['period' => 1, 'starts_at' => '08:00', 'ends_at' => '08:40', 'subject' => 'English', 'subject_code' => 'ENG', 'teacher' => 'Asha Rao']);

    $this->getJson("/api/v1/students/{$this->arjun->id}/timetable")->assertOk()
        ->assertJsonPath('data.for.class', 'VII')->assertJsonCount(1, 'data.week.1');
});

it('says so when no timetable is published, and when a child has no class', function () {
    ($this->asParent)();

    $this->getJson("/api/v1/students/{$this->riya->id}/timetable")->assertStatus(422)->assertJsonPath('code', 'domain_refusal');

    Enrollment::query()->where('student_id', $this->arjun->id)->delete();
    $this->getJson("/api/v1/students/{$this->arjun->id}/timetable")->assertStatus(422)
        ->assertJsonPath('message', 'Arjun Das is not enrolled in a class this session.');
});

// --------------------------------------------------------------- exams

it('gives a parent the exams their child sits, with only the subjects they take', function () {
    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);

    $english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $sanskrit = $structure->saveSubject(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $structure->assignSubject($this->six, $english);
    $structure->assignSubject($this->six, $sanskrit);
    // Sanskrit is optional and Riya did not choose it.
    app(StudentSubjectService::class)->setOptional($this->six, $sanskrit, true, 'Third language');

    $pt = $exams->saveExam(['name' => 'Periodic Test 1', 'starts_on' => '2026-09-21', 'ends_on' => '2026-09-25', 'classes' => [$this->six->id]]);
    app(MarkDistributionService::class)->save($pt, [$this->six->id], [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '40']]);
    $exams->savePaper($pt, $this->six, $english, []);
    $exams->savePaper($pt, $this->six, $sanskrit, []);

    // Another class's exam, and one with no subjects yet: neither is Riya's.
    $exams->saveExam(['name' => 'VII only', 'starts_on' => '2026-09-21', 'ends_on' => '2026-09-25', 'classes' => [$this->seven->id]]);
    $exams->saveExam(['name' => 'Half Yearly', 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-10', 'classes' => [$this->six->id]]);

    ($this->asParent)();

    $this->getJson("/api/v1/students/{$this->riya->id}/exams")->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.exam.name', 'Periodic Test 1')
        ->assertJsonPath('data.0.class', 'VI')
        ->assertJsonCount(1, 'data.0.papers')
        ->assertJsonPath('data.0.papers.0.subject.code', 'ENG')
        ->assertJsonPath('data.0.papers.0.marks.total', 40);

    // Arjun's class has an exam with no subjects yet: nothing to list.
    $this->getJson("/api/v1/students/{$this->arjun->id}/exams")->assertOk()->assertJsonCount(0, 'data');
});

// ---------------------------------------------------------------- fees

it('gives a parent what is owed and the receipts, and the receipt PDF', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($admin);

    $fees = app(FeeStructureService::class);
    $ledger = app(FeeLedgerService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 45496]]);
    $fees->setScopes($version, [['school_class_id' => $this->six->id]]);
    $fees->publish($version);

    foreach ([$this->riya, $this->kabir] as $child) {
        $ledger->raiseDemands($ledger->assign($child, $version), '2026-04-01');
    }

    $mine = app(FeeCollectionService::class)->collect($this->riya, 11374, ['on' => '2026-04-20']);
    $theirs = app(FeeCollectionService::class)->collect($this->kabir, 11374, ['on' => '2026-04-20']);

    ($this->asParent)();

    $res = $this->getJson("/api/v1/students/{$this->riya->id}/fees")->assertOk();

    // Q1 paid; Q2 (due 20 July) late; Q3 and Q4 still to come.
    expect($res->json('data.dues'))->toHaveCount(3)
        ->and($res->json('data.dues.0'))->toMatchArray([
            'head' => 'Tuition', 'instalment' => 2, 'period' => 'July 2026', 'due_date' => '2026-07-20',
            'overdue' => true, 'amount' => '11374.00', 'paid' => '0.00',
        ])
        ->and($res->json('data.dues.1'))->toMatchArray(['instalment' => 3, 'due_date' => '2026-10-20', 'overdue' => false, 'fine' => '0.00', 'balance' => '11374.00'])
        ->and($res->json('data.receipts'))->toHaveCount(1)
        ->and($res->json('data.receipts.0'))->toMatchArray([
            'id' => $mine->id, 'receipt_no' => $mine->receipt_no, 'date' => '2026-04-20', 'session' => '2026-27',
            'amount' => '11374.00', 'status' => 'ISSUED', 'status_label' => 'Issued', 'cancelled' => false,
        ])
        // "Pay by": the first instalment not yet past due - Q3, not late Q2.
        ->and($res->json('data.pay_by'))->toBe('2026-10-20')
        ->and($res->json('data.receipts.0.lines.0'))->toMatchArray(['head' => 'Tuition', 'instalment' => 1, 'amount' => '11374.00'])
        ->and($res->json('data.receipts.0.pdf_url'))->toEndWith("/api/v1/students/{$this->riya->id}/fees/receipts/{$mine->id}/pdf");

    // Every fee assigned, paid ones too: Q1 paid (with its receipt), Q2 late, Q3 and Q4 due.
    expect($res->json('data.fees'))->toHaveCount(4)
        ->and($res->json('data.fees.0'))->toMatchArray([
            'head' => 'Tuition', 'instalment' => 1, 'amount' => '11374.00', 'paid' => '11374.00', 'balance' => '0.00',
            'status' => 'PAID', 'status_label' => 'Paid',
        ])
        ->and($res->json('data.fees.0.receipts'))->toBe([['id' => $mine->id, 'receipt_no' => $mine->receipt_no, 'date' => '2026-04-20', 'amount' => '11374.00']])
        ->and($res->json('data.fees.1'))->toMatchArray(['instalment' => 2, 'status' => 'OVERDUE', 'status_label' => 'Overdue', 'receipts' => []])
        ->and($res->json('data.fees.2'))->toMatchArray(['instalment' => 3, 'status' => 'DUE', 'status_label' => 'Due'])
        ->and($res->json('data.fees_totals'))->toMatchArray(['paid' => '11374.00']);
    expect((float) $res->json('data.fees_totals.amount'))->toEqual(collect($res->json('data.fees'))->sum(fn ($d) => (float) $d['amount']));

    // The total is the sum of the balances, as strings with two decimals.
    expect((float) $res->json('data.totals.due'))->toEqual(collect($res->json('data.dues'))->sum(fn ($d) => (float) $d['balance']));

    $this->get("/api/v1/students/{$this->riya->id}/fees/receipts/{$mine->id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');

    // Another family's receipt: not under Kabir's address, not under Riya's.
    $this->getJson("/api/v1/students/{$this->kabir->id}/fees/receipts/{$theirs->id}/pdf")->assertForbidden();
    $this->getJson("/api/v1/students/{$this->riya->id}/fees/receipts/{$theirs->id}/pdf")->assertNotFound();
    $this->getJson("/api/v1/students/{$this->kabir->id}/fees")->assertForbidden();

    // Reading never moves money: no fine was posted by opening the page.
    expect(FeeLedgerEntry::query()->where('student_id', $this->riya->id)->where('type', FeeLedgerEntry::FINE)->count())->toBe(0);
    expect($res->json('data.receipts_shown'))->toBeTrue();

    // Fee receipts of my children unticked: paid and due stay, receipts go,
    // and the PDF is refused with what it needs.
    Sanctum::actingAs($this->parent, array_values(array_diff(Abilities::for($this->parent), [Abilities::CHILD_FEE_RECEIPTS])));
    $hidden = $this->getJson("/api/v1/students/{$this->riya->id}/fees")->assertOk();
    expect($hidden->json('data.receipts_shown'))->toBeFalse()
        ->and($hidden->json('data.receipts'))->toBe([])
        ->and($hidden->json('data.fees.0'))->toMatchArray(['paid' => '11374.00', 'status' => 'PAID', 'receipts' => []])
        ->and($hidden->json('data.dues'))->toHaveCount(3)
        ->and($hidden->json('data.totals.due'))->toBe($res->json('data.totals.due'));
    $this->getJson("/api/v1/students/{$this->riya->id}/fees/receipts/{$mine->id}/pdf")
        ->assertForbidden()->assertJsonPath('code', 'missing_ability');
    ($this->asParent)();

    // Receipts follow the selected session (POST /sessions/switch), like
    // the quote and the fee sheet: last year's receipt is not in this year's
    // list, and this year's is not in last year's.
    $lastYear = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $old = FeeReceipt::create([
        'school_id' => $this->school->id, 'academic_session_id' => $lastYear->id, 'student_id' => $this->riya->id,
        'receipt_no' => '2025-26/00009', 'receipt_date' => '2026-02-10', 'mode_id' => $mine->mode_id,
        'total_amount' => 5000, 'status' => 'ISSUED',
    ]);
    app(SchoolContext::class)->forget();
    expect($this->getJson("/api/v1/students/{$this->riya->id}/fees")->assertOk()->json('data.receipts.*.id'))->toBe([$mine->id]);

    $this->postJson('/api/v1/sessions/switch', ['academic_session_id' => $lastYear->id])->assertOk();
    app(SchoolContext::class)->forget();
    $res = $this->getJson("/api/v1/students/{$this->riya->id}/fees")->assertOk();
    expect($res->json('data.receipts.*.id'))->toBe([$old->id])
        ->and($res->json('data.receipts.0.session'))->toBe('2025-26');

    $this->postJson('/api/v1/sessions/switch', ['academic_session_id' => null])->assertOk();
    app(SchoolContext::class)->forget();

    // Staff: only with a fee ability.
    Sanctum::actingAs($this->asha, $this->teacherAbilities);
    $this->getJson("/api/v1/students/{$this->riya->id}/fees")->assertForbidden()->assertJsonPath('code', 'missing_ability');
    Sanctum::actingAs($this->asha, [...$this->teacherAbilities, 'fees.dues']);
    $this->getJson("/api/v1/students/{$this->riya->id}/fees")->assertOk();

    // Fees switched off in the licence: nobody reads them here.
    License::fake(new LicenseState(reason: null, modules: array_values(array_diff(LicenseModules::CODES, ['fees']))));
    ($this->asParent)();
    $this->getJson("/api/v1/students/{$this->riya->id}/fees")->assertForbidden()->assertJsonPath('message', 'Fees is not part of this school’s licence.');
});
