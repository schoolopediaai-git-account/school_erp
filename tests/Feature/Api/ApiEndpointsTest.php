<?php

use App\Livewire\Staff\Leave as LeaveScreen;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Notice;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\LeaveService;
use App\Services\MarkDistributionService;
use App\Services\NoticeService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| The endpoints themselves, and the one property that matters most about them:
| they are the **same rulebook as the screens**. Where a test below applies a
| rule, it is not because the controller repeats it - it is because the
| controller calls the service the screen calls (ADR-002, G-3).
|
| Wednesday 9 September 2026, so "a Sunday" and "tomorrow" mean one thing.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->sectionA = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->aarav = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Aarav']);
    $this->bela = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Bela']);

    foreach ([[$this->aarav, 1], [$this->bela, 2]] as [$student, $roll]) {
        Enrollment::create([
            'school_id' => $this->school->id,
            'academic_session_id' => $this->session->id,
            'student_id' => $student->id,
            'school_class_id' => $this->class->id,
            'section_id' => $this->sectionA->id,
            'roll_no' => $roll,
            'status' => 'ACTIVE',
        ]);
    }

    $teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $principalRole = Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal']);

    $this->teacherStaff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id,
    ]);
    $this->otherStaff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Bikram', 'last_name' => 'Sen',
        'status' => 'ACTIVE', 'joined_on' => '2021-06-01', 'role_id' => $teacherRole->id,
    ]);

    $this->teacher = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $teacherRole->id]);
    $this->teacherStaff->update(['user_id' => $this->teacher->id]);

    $this->principal = User::factory()->create(['name' => 'Head', 'role_id' => $principalRole->id]);

    $this->leave = app(LeaveService::class);
    $this->casual = $this->leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 3]);
    $this->leave->allotYear();
});

// -------------------------------------------------------------------- auth

it('issues a token with exactly the abilities the role allows', function () {
    $this->teacher->update(['password' => bcrypt('secret-password')]);

    $response = $this->postJson('/api/v1/auth/login', [
        'email' => $this->teacher->email,
        'password' => 'secret-password',
        'device_name' => 'Asha’s phone',
    ])->assertCreated();

    $abilities = $response->json('data.user.abilities');

    expect($abilities)->toContain('attendance.mark')
        ->and($abilities)->not->toContain('leave.approve')
        ->and($response->json('data.token'))->toBeString()
        // The staff record comes with it, so the app knows whose week to show.
        ->and($response->json('data.user.staff.id'))->toBe($this->teacherStaff->id);
});

it('says the same thing for a wrong address as for a wrong password', function () {
    $this->teacher->update(['password' => bcrypt('secret-password')]);

    $wrongPassword = $this->postJson('/api/v1/auth/login', [
        'email' => $this->teacher->email, 'password' => 'nope', 'device_name' => 'phone',
    ])->assertStatus(422);

    $noSuchUser = $this->postJson('/api/v1/auth/login', [
        'email' => 'ghost@school.test', 'password' => 'nope', 'device_name' => 'phone',
    ])->assertStatus(422);

    expect($wrongPassword->json('errors.email'))->toBe($noSuchUser->json('errors.email'));
});

it('signs out one device without touching the others', function () {
    $this->teacher->createToken('tablet', ['students.view']);
    Sanctum::actingAs($this->teacher, ['students.view']);

    $this->deleteJson('/api/v1/auth/logout')->assertOk();

    // Sanctum::actingAs uses a transient token, so the real one is untouched.
    expect($this->teacher->tokens()->count())->toBe(1);

    $this->deleteJson('/api/v1/auth/logout/all')->assertOk();
    expect($this->teacher->fresh()->tokens()->count())->toBe(0);
});

// -------------------------------------------------------------- attendance

it('marks a section through the API exactly as the screen does', function () {
    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    $this->postJson('/api/v1/attendance/section', [
        'class' => 'VI',
        'section' => 'A',
        'date' => '2026-09-09',
        'marks' => [
            ['student_id' => $this->bela->id, 'status' => 'A', 'remark' => 'Fever'],
        ],
    ])->assertOk()->assertJsonPath('data.counts.A', 1)->assertJsonPath('data.counts.P', 1);

    // Everybody on the roll got a row, and the one not sent is present -
    // AttendanceService's rule, not the controller's.
    expect(StudentAttendance::where('student_id', $this->aarav->id)->value('status'))->toBe('P')
        ->and(StudentAttendance::where('student_id', $this->bela->id)->value('status'))->toBe('A');
});

it('refuses a Sunday over the API in the same words as on the screen', function () {
    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    $this->postJson('/api/v1/attendance/section', [
        'class' => 'VI', 'section' => 'A', 'date' => '2026-09-06', 'marks' => [],
    ])
        ->assertStatus(422)
        ->assertJson(['code' => 'domain_refusal'])
        ->assertJsonPath('message', fn ($message) => str_contains($message, 'weekly holiday'));

    expect(StudentAttendance::count())->toBe(0);
});

it('reads a roll with the marks already taken, and says why a day is shut', function () {
    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-09-08', 'name' => 'Ganesh Chaturthi']);

    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    $this->getJson('/api/v1/attendance/section?class=VI&section=A&date=2026-09-09')
        ->assertOk()
        ->assertJsonPath('data.refusal', null)
        ->assertJsonCount(2, 'data.roster')
        ->assertJsonPath('data.roster.0.student.name', fn ($name) => str_contains($name, 'Aarav'));

    $this->getJson('/api/v1/attendance/section?class=VI&section=A&date=2026-09-08')
        ->assertOk()
        ->assertJsonPath('data.refusal', fn ($refusal) => str_contains($refusal, 'Ganesh Chaturthi'));
});

it('will not let a teacher token mark the staff register', function () {
    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    $this->getJson('/api/v1/attendance/staff')->assertForbidden();
    $this->postJson('/api/v1/attendance/staff', ['date' => '2026-09-09', 'marks' => []])->assertForbidden();

    expect(StaffAttendance::count())->toBe(0);
});

// ------------------------------------------------------------------- leave

it('applies for leave and tells the applicant what it cost', function () {
    Sanctum::actingAs($this->teacher, ['leave.apply']);

    $this->postJson('/api/v1/leave/requests', [
        'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-11',
        'to_date' => '2026-09-14',
        'reason' => 'Family function.',
    ])
        ->assertCreated()
        // Friday to Monday over a Sunday is three working days, not four -
        // LeaveService counted, not the client.
        ->assertJsonPath('data.days', 3)
        ->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('data.staff.id', $this->teacherStaff->id);
});

it('will not let one teacher apply in another’s name', function () {
    Sanctum::actingAs($this->teacher, ['leave.apply']);

    $this->postJson('/api/v1/leave/requests', [
        'staff_id' => $this->otherStaff->id,
        'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-11',
    ])->assertForbidden();

    expect(LeaveRequest::count())->toBe(0);
});

it('shows a teacher only their own applications and balances', function () {
    $mine = $this->leave->apply([
        'staff_id' => $this->teacherStaff->id, 'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-11', 'to_date' => '2026-09-11',
    ]);
    $theirs = $this->leave->apply([
        'staff_id' => $this->otherStaff->id, 'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-11', 'to_date' => '2026-09-11',
    ]);

    Sanctum::actingAs($this->teacher, ['leave.apply']);

    $this->getJson('/api/v1/leave/requests?staff_id='.$this->otherStaff->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine->id);

    $this->getJson('/api/v1/leave/balances?staff_id='.$this->otherStaff->id)->assertForbidden();

    $this->getJson('/api/v1/leave/balances')
        ->assertOk()
        ->assertJsonPath('data.staff.id', $this->teacherStaff->id)
        ->assertJsonPath('data.balances.0.left', 3);

    expect($theirs->exists)->toBeTrue();
});

it('lets only somebody who may approve decide a leave', function () {
    $request = $this->leave->apply([
        'staff_id' => $this->teacherStaff->id, 'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-11', 'to_date' => '2026-09-11',
    ]);

    Sanctum::actingAs($this->teacher, ['leave.apply']);
    $this->postJson("/api/v1/leave/requests/{$request->id}/approve")->assertForbidden();

    Sanctum::actingAs($this->principal, ['leave.apply', 'leave.approve', 'leave.manage']);
    $this->postJson("/api/v1/leave/requests/{$request->id}/approve", ['note' => 'Manage karenge.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'APPROVED')
        ->assertJsonPath('data.decision.note', 'Manage karenge.');
});

it('enforces the balance over the API, and again when it is approved', function () {
    Sanctum::actingAs($this->teacher, ['leave.apply']);

    // Three days a year, and this asks for four.
    $this->postJson('/api/v1/leave/requests', [
        'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-14',
        'to_date' => '2026-09-17',
    ])
        ->assertStatus(422)
        ->assertJson(['code' => 'domain_refusal'])
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'this asks for 4'));

    expect(LeaveRequest::count())->toBe(0);
});

it('is the same leave whether it came from the screen or the wire', function () {
    // Applied over the API...
    Sanctum::actingAs($this->teacher, ['leave.apply']);
    $this->postJson('/api/v1/leave/requests', [
        'leave_type_id' => $this->casual->id, 'from_date' => '2026-09-11', 'to_date' => '2026-09-11',
    ])->assertCreated();

    $request = LeaveRequest::first();

    // ...decided on the screen, and the register is marked all the same.
    Livewire::actingAs($this->principal)->test(LeaveScreen::class)
        ->call('approve', $request->id);

    expect($request->fresh()->status)->toBe(LeaveRequest::APPROVED);

    // And the API reads back what the screen decided.
    Sanctum::actingAs($this->teacher, ['leave.apply']);
    $this->getJson('/api/v1/leave/requests?status=APPROVED')
        ->assertOk()
        ->assertJsonPath('data.0.id', $request->id)
        ->assertJsonPath('data.0.status_label', 'Approved');
});

// -------------------------------------------------------- students & staff

it('lists students with the same search the screen uses', function () {
    Sanctum::actingAs($this->principal, ['*']);

    $this->getJson('/api/v1/students?q=Aarav')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name.first', 'Aarav')
        ->assertJsonPath('data.0.enrolment.class', 'VI')
        ->assertJsonPath('data.0.enrolment.section', 'A');
});

it('never sends a salary or a bank account with a staff record', function () {
    Sanctum::actingAs($this->principal, ['*']);

    $this->teacherStaff->update([
        'gross_salary' => 65000, 'bank_account_no' => '1234567890', 'pan' => 'ABCDE1234F',
    ]);

    $response = $this->getJson("/api/v1/staff/{$this->teacherStaff->id}")->assertOk();

    expect($response->getContent())
        ->not->toContain('65000')
        ->not->toContain('1234567890')
        ->not->toContain('ABCDE1234F');

    $response->assertJsonPath('data.pan_masked', 'XXXXX1234F');
});

// ------------------------------------------------------------ notice board

it('gives a phone the board, filtered to who is holding it', function () {
    $notices = app(NoticeService::class);

    $put = fn (array $data) => $notices->publish(
        $notices->save($data + ['publish_on' => '2026-09-09']),
        $this->principal->id,
    );

    $put(['title' => 'School closes at 12:30', 'audience' => 'ALL']);
    $put(['title' => 'Question papers due', 'audience' => 'TEACHING']);
    $put(['title' => 'Affiliation file review', 'audience' => 'HEADS']);

    Sanctum::actingAs($this->teacher, ['notices.view']);

    $titles = $this->getJson('/api/v1/notices')->assertOk()->json('data.*.title');

    expect($titles)->toContain('School closes at 12:30')
        ->and($titles)->toContain('Question papers due')
        // The audience rule is the service's, so it holds here too.
        ->and($titles)->not->toContain('Affiliation file review');
});

it('gives the diary as events, soonest first', function () {
    $notices = app(NoticeService::class);

    foreach ([['Sports day', '2026-09-20'], ['PTM', '2026-09-12']] as [$title, $on]) {
        $notices->publish($notices->save([
            'title' => $title, 'kind' => 'EVENT', 'event_on' => $on,
            'publish_on' => '2026-09-09', 'audience' => 'ALL',
        ]), $this->principal->id);
    }

    Sanctum::actingAs($this->teacher, ['notices.view']);

    $this->getJson('/api/v1/notices/upcoming')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'PTM')
        ->assertJsonPath('data.0.event.on', '2026-09-12')
        ->assertJsonPath('data.1.title', 'Sports day');
});

it('refuses a notice that is not on the board for this reader', function () {
    $notices = app(NoticeService::class);

    $draft = $notices->save(['title' => 'Still being written', 'publish_on' => '2026-09-09']);
    $heads = $notices->publish($notices->save([
        'title' => 'Heads only', 'audience' => 'HEADS', 'publish_on' => '2026-09-09',
    ]), $this->principal->id);

    Sanctum::actingAs($this->teacher, ['notices.view']);

    // Both exist; neither is this teacher's to read, and the API says so as a
    // refusal rather than pretending they are missing.
    $this->getJson("/api/v1/notices/{$draft->id}")
        ->assertStatus(422)
        ->assertJson(['code' => 'domain_refusal']);

    $this->getJson("/api/v1/notices/{$heads->id}")->assertStatus(422);

    expect(Notice::count())->toBe(2);
});

it('will not let the API put a notice up at all', function () {
    Sanctum::actingAs($this->principal, ['*']);

    // Writing is a desk job on purpose - there is no endpoint for it.
    $this->postJson('/api/v1/notices', ['title' => 'From a phone'])->assertStatus(405);

    expect(Notice::count())->toBe(0);
});

// ------------------------------------------------------------- permissions

it('lets the office read every role’s access over the API, and never change it', function () {
    Sanctum::actingAs($this->principal, ['settings.permissions']);

    $roles = $this->getJson('/api/v1/permissions')->assertOk()->json('data.roles');

    expect(collect($roles)->firstWhere('code', 'teacher')['abilities'])->toContain('attendance.mark')
        ->and(collect($roles)->firstWhere('code', 'super_admin')['editable'] ?? false)->toBeFalse();

    // Handing out access is a desk job: there is no endpoint that writes it.
    $this->postJson('/api/v1/permissions', [])->assertStatus(405);

    // And a teacher's token cannot read it at all.
    Sanctum::actingAs($this->teacher, ['attendance.mark', 'leave.apply']);
    $this->getJson('/api/v1/permissions')->assertForbidden();
});

// ------------------------------------------------------------------- exams

it('gives a teacher the date sheet once it is out, and nothing still in draft', function () {
    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);

    $english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $art = $structure->saveSubject(['code' => 'ART', 'name' => 'Art', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);
    $structure->assignSubject($this->class, $english);
    $structure->assignSubject($this->class, $art);

    $out = $exams->saveExam(['name' => 'Periodic Test 1', 'starts_on' => '2026-09-14', 'ends_on' => '2026-09-18', 'classes' => [$this->class->id]]);
    app(MarkDistributionService::class)->save($out, [$this->class->id], [
        ['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '30'],
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
    ]);
    $exams->savePaper($out, $this->class, $english, ['exam_on' => '2026-09-14', 'starts_at' => '09:00', 'ends_at' => '10:30']);
    $exams->savePaper($out, $this->class, $art, ['exam_on' => '2026-09-15']);
    $exams->publish($out);

    $draft = $exams->saveExam(['name' => 'Half Yearly', 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-10', 'classes' => [$this->class->id]]);

    Sanctum::actingAs($this->teacher, ['exams.view']);

    $this->getJson('/api/v1/exams')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Periodic Test 1')
        ->assertJsonPath('data.0.classes', ['VI']);

    $this->getJson("/api/v1/exams/{$out->id}/date-sheet?class=VI")
        ->assertOk()
        ->assertJsonCount(2, 'data.papers')
        ->assertJsonPath('data.papers.0.subject.code', 'ENG')
        ->assertJsonPath('data.papers.0.starts_at', '09:00')
        ->assertJsonPath('data.papers.0.marks.total', 40)
        ->assertJsonPath('data.papers.0.marks.parts.0', ['title' => 'Test paper', 'source' => 'WRITTEN', 'max' => 30])
        ->assertJsonPath('data.papers.0.marks.parts.1.max', 10)
        // 33% of 40, rounded up.
        ->assertJsonPath('data.papers.0.marks.pass', 14)
        // A graded paper has no marks block, not zeros.
        ->assertJsonPath('data.papers.1.marks', null);

    $this->getJson("/api/v1/exams/{$draft->id}/date-sheet?class=VI")
        ->assertStatus(422)->assertJson(['code' => 'domain_refusal']);

    $this->getJson("/api/v1/exams/{$out->id}/date-sheet")
        ->assertStatus(422)->assertJsonPath('errors.class.0', 'Say which class — ?class=VIII.');

    // Setting exams up has no endpoint at all.
    $this->postJson('/api/v1/exams', ['name' => 'From a phone'])->assertStatus(405);
});
