<?php

use App\Livewire\Staff\Leave as LeaveScreen;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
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
use App\Services\StaffService;
use App\Support\Access\Abilities;
use App\Support\Auth\SignInScreen;
use App\Support\Content\UiTextStore;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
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

    // Asha is VI A's class teacher: a teacher reads and marks her own class.
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->class->id, 'section_id' => $this->sectionA->id, 'staff_id' => $this->teacherStaff->id,
    ]);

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

it('gives the app its sign-in screen from Settings, before anybody has signed in', function () {
    Storage::fake('public');
    Storage::disk('public')->put('logos/school.webp', 'webp-bytes');
    $this->school->update([
        'name' => 'St. Sophia School', 'affiliation_no' => '1730123', 'city' => 'Pune',
        'logo_disk' => 'public', 'logo_path' => 'logos/school.webp',
    ]);
    app(SchoolContext::class)->forget();

    // No token: there is none yet on a sign-in screen.
    $response = $this->getJson('/api/v1/sign-in')
        ->assertOk()
        ->assertJsonPath('data.school.name', 'St. Sophia School')
        ->assertJsonPath('data.school.initial', 'S')
        // The same facts, in the same order, as under the name on the web.
        ->assertJsonPath('data.school.facts', $this->school->fresh()->identityFacts())
        ->assertJsonPath('data.texts', SignInScreen::texts())
        ->assertJsonStructure(['data' => ['look' => ['brand', 'mode', 'sizes']]]);

    // The logo is served under /api, so a browser client is not stopped by CORS.
    $logo = $response->json('data.school.logo_url');
    expect($logo)->toContain('/api/v1/sign-in/logo?v=');
    $this->get($logo)->assertOk();
});

it('says the school’s own words on the app’s sign-in screen once it rewords them', function () {
    // Settings → Content: the same rewording the web's sign-in page picks up.
    app(UiTextStore::class)->set('Please use the login credentials provided by your school.', 'Sign in with the email the office gave you.');

    $this->getJson('/api/v1/sign-in')
        ->assertOk()
        ->assertJsonPath('data.texts.lead', 'Sign in with the email the office gave you.');

    $this->get('/login')->assertSee('Sign in with the email the office gave you.');
});

it('sends the school’s own wording in API messages the app shows', function () {
    // Settings -> Content / the pencil: one JSON file for the web and the app.
    app(UiTextStore::class)->set('Those details do not match any account.', 'Wrong email or password.');

    $this->postJson('/api/v1/auth/login', [
        'email' => 'ghost@school.test', 'password' => 'nope', 'device_name' => 'phone',
    ])->assertStatus(422)->assertJsonPath('errors.email.0', 'Wrong email or password.');
});

it('gives a school with no logo its initial and no address to fetch', function () {
    $this->getJson('/api/v1/sign-in')
        ->assertOk()
        ->assertJsonPath('data.school.logo_url', null)
        ->assertJsonPath('data.school.initial', 'T');

    $this->get('/api/v1/sign-in/logo')->assertNotFound();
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
    Sanctum::actingAs($this->teacher, ['attendance.mark', 'attendance.mark:edit']);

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
    Sanctum::actingAs($this->teacher, ['attendance.mark', 'attendance.mark:edit']);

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

    Sanctum::actingAs($this->teacher, ['attendance.mark', 'attendance.mark:edit']);

    $this->getJson('/api/v1/attendance/section?class=VI&section=A&date=2026-09-09')
        ->assertOk()
        ->assertJsonPath('data.refusal', null)
        ->assertJsonCount(2, 'data.roster')
        // The codes, and the word for each: a client that had to keep its own
        // dictionary of them would drift from ours the first time one changed.
        ->assertJsonPath('data.statuses.0', 'P')
        ->assertJsonPath('data.status_labels.P', 'Present')
        ->assertJsonPath('data.status_labels.LV', 'Leave')
        ->assertJsonPath('data.roster.0.student.name', fn ($name) => str_contains($name, 'Aarav'));

    $this->getJson('/api/v1/attendance/section?class=VI&section=A&date=2026-09-08')
        ->assertOk()
        ->assertJsonPath('data.refusal', fn ($refusal) => str_contains($refusal, 'Ganesh Chaturthi'));
});

it('will not let a teacher token mark the staff register', function () {
    Sanctum::actingAs($this->teacher, ['attendance.mark', 'attendance.mark:edit']);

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

it('says on each application whether the caller may take it back, and sends the half-day choices', function () {
    $mine = $this->leave->apply([
        'staff_id' => $this->teacherStaff->id, 'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-11', 'to_date' => '2026-09-11',
    ]);
    $refused = $this->leave->apply([
        'staff_id' => $this->teacherStaff->id, 'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-15', 'to_date' => '2026-09-15',
    ]);
    $this->leave->reject($refused, $this->principal->id, 'Exam week.');
    $theirs = $this->leave->apply([
        'staff_id' => $this->otherStaff->id, 'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-11', 'to_date' => '2026-09-11',
    ]);

    // LeaveService's rule, not the status: own, and not refused or taken back.
    Sanctum::actingAs($this->teacher, ['leave.apply']);
    $rows = collect($this->getJson('/api/v1/leave/requests')->assertOk()->json('data'))->keyBy('id');
    expect($rows[$mine->id]['can_cancel'])->toBeTrue()
        ->and($rows[$refused->id]['can_cancel'])->toBeFalse();

    $this->getJson('/api/v1/leave/types')->assertOk()->assertJsonPath('half_days', [
        ['code' => null, 'label' => 'Full day'],
        ['code' => 'FIRST', 'label' => 'First half'],
        ['code' => 'SECOND', 'label' => 'Second half'],
    ]);

    // The office may take back anybody's.
    Sanctum::actingAs($this->principal, ['leave.apply', 'leave.approve', 'leave.manage']);
    $all = collect($this->getJson('/api/v1/leave/requests?status=ALL')->assertOk()->json('data'))->keyBy('id');
    expect($all[$theirs->id]['can_cancel'])->toBeTrue();
});

it('lets a teacher add a missing kind of leave by name, always unpaid', function () {
    Sanctum::actingAs($this->teacher, ['leave.apply']);
    $this->getJson('/api/v1/leave/types')->assertOk()->assertJsonPath('can_add_type', true);

    // Paid is not theirs to say.
    $id = $this->postJson('/api/v1/leave/types', ['name' => 'Marriage leave', 'is_paid' => true])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Marriage leave')
        ->assertJsonPath('data.is_paid', false)
        ->assertJsonPath('data.days_per_year', null)
        ->json('data.id');

    $this->postJson('/api/v1/leave/types', ['name' => 'marriage LEAVE'])->assertOk()->assertJsonPath('data.id', $id);
    $this->postJson('/api/v1/leave/types', ['name' => ''])->assertUnprocessable();

    $this->postJson('/api/v1/leave/requests', ['leave_type_id' => $id, 'from_date' => '2026-09-11'])
        ->assertCreated()
        ->assertJsonPath('data.type.name', 'Marriage leave');

    Sanctum::actingAs($this->teacher, ['homework.view']);
    $this->postJson('/api/v1/leave/types', ['name' => 'Study leave'])->assertForbidden();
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

it('gives a teacher an exam once it has subjects, and nothing still without', function () {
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
    // Pass marks are the subject's, from Settings -> Subjects (owner, 2026-09-30).
    $english->update(['theory_pass_marks' => 14]);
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
        // The subject's own pass marks.
        ->assertJsonPath('data.papers.0.marks.pass', 14)
        // A graded paper has no marks block, not zeros.
        ->assertJsonPath('data.papers.1.marks', null);

    // Nothing is put out first: an exam with no subjects yet has none to list.
    $this->getJson("/api/v1/exams/{$draft->id}/date-sheet?class=VI")
        ->assertOk()->assertJsonCount(0, 'data.papers');

    $this->getJson("/api/v1/exams/{$out->id}/date-sheet")
        ->assertStatus(422)->assertJsonPath('errors.class.0', 'Say which class — ?class=VIII.');

    // Setting exams up has no endpoint at all.
    $this->postJson('/api/v1/exams', ['name' => 'From a phone'])->assertStatus(405);
});
// ------------------------------------------------ the app's home, and "me"

it('gives a teacher a dashboard of their own classes, in one request', function () {
    // A class she does not teach, with a child on its roll: neither may
    // appear anywhere below. TeachingScope decides that, not the controller.
    $eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $stranger = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Chirag']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $stranger->id, 'school_class_id' => $eight->id, 'section_id' => $this->sectionA->id,
        'roll_no' => 1, 'status' => 'ACTIVE',
    ]);

    // The board and the diary come through the same NoticeService the board
    // screen reads, so a notice she may not see cannot appear here either.
    $notices = app(NoticeService::class);
    $notices->publish($notices->save([
        'title' => 'School closes at 12:30', 'audience' => 'ALL', 'publish_on' => '2026-09-09',
    ]), $this->principal->id);
    $notices->publish($notices->save([
        'title' => 'Affiliation file review', 'audience' => 'HEADS', 'publish_on' => '2026-09-09',
    ]), $this->principal->id);
    $notices->publish($notices->save([
        'title' => 'Sports day', 'kind' => 'EVENT', 'event_on' => '2026-09-20',
        'audience' => 'ALL', 'publish_on' => '2026-09-09',
    ]), $this->principal->id);

    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    $response = $this->getJson('/api/v1/dashboard')
        ->assertOk()
        ->assertJsonPath('data.events.0.title', 'Sports day')
        ->assertJsonPath('data.events.0.event.on', '2026-09-20')
        ->assertJsonPath('data.me.name', 'Asha Rao')
        ->assertJsonPath('data.me.staff_id', $this->teacherStaff->id)
        // Wednesday: the school is open, and the server says so.
        ->assertJsonPath('data.today.date', '2026-09-09')
        ->assertJsonPath('data.today.closed', null)
        // Her two children in VI A, never Chirag in VIII.
        ->assertJsonPath('data.roll.students', 2)
        ->assertJsonPath('data.attendance.pending', 1)
        ->assertJsonCount(1, 'data.attendance.sections')
        ->assertJsonPath('data.attendance.sections.0.class', 'VI')
        ->assertJsonPath('data.attendance.sections.0.section', 'A')
        ->assertJsonPath('data.attendance.sections.0.total', 2)
        ->assertJsonPath('data.attendance.sections.0.marked', 0)
        // Nothing published: false and an empty list, not a refusal - the
        // rest of the dashboard is still worth drawing.
        ->assertJsonPath('data.periods.published', false);

    // The board is NoticeService's answer, so the heads-only notice is not
    // on the phone either.
    expect($response->json('data.notices.*.title'))->toContain('School closes at 12:30')
        ->and($response->json('data.notices.*.title'))->not->toContain('Affiliation file review')
        ->and($response->getContent())->not->toContain('Chirag')
        ->and($response->getContent())->not->toContain('VIII');
});

it('counts the register as marked on the dashboard once the roll is taken', function () {
    foreach ([$this->aarav, $this->bela] as $student) {
        StudentAttendance::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->class->id, 'section_id' => $this->sectionA->id,
            'date' => '2026-09-09', 'status' => $student->is($this->bela) ? 'A' : 'P',
        ]);
    }

    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    $this->getJson('/api/v1/dashboard')
        ->assertOk()
        ->assertJsonPath('data.attendance.pending', 0)
        ->assertJsonPath('data.attendance.marked', 2)
        // One of two present - the same figure the register shows.
        ->assertJsonPath('data.attendance.percent', 50)
        ->assertJsonPath('data.attendance.sections.0.marked_at', '10:00');
});

it('puts the school own sentence on a day nobody may mark', function () {
    // Sunday.
    $this->travelTo(Carbon::parse('2026-09-13 09:00'));

    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    $this->getJson('/api/v1/dashboard')
        ->assertOk()
        ->assertJsonPath('data.today.closed', __('Sunday — the weekly holiday'));
});

it('sends the school logo on the dashboard, the same address as the sign-in screen', function () {
    Sanctum::actingAs($this->teacher, ['dashboard.view']);

    // No logo uploaded: no address, the app draws the initial.
    $this->getJson('/api/v1/dashboard')
        ->assertOk()
        ->assertJsonPath('data.school.logo_url', null);

    Storage::fake('public');
    Storage::disk('public')->put('logos/school.webp', 'webp-bytes');
    $this->school->update(['logo_disk' => 'public', 'logo_path' => 'logos/school.webp']);
    app(SchoolContext::class)->forget();

    $logo = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.school.logo_url');

    expect($logo)->toContain('/api/v1/sign-in/logo?v=')
        ->and($logo)->toBe($this->getJson('/api/v1/sign-in')->json('data.school.logo_url'));
    $this->get($logo)->assertOk();
});

it('leaves out the blocks a token may not have, rather than emptying them', function () {
    // A deliberately narrow token: the dashboard and nothing else.
    Sanctum::actingAs($this->teacher, ['dashboard.view']);

    $data = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');

    // `sections` is always sent: what the home may draw (DashboardSections);
    // `license` too, for the app's licence banner (Support\License).
    expect(array_keys($data))->toBe(['greeting', 'me', 'today', 'school', 'license', 'sections'])
        ->and($data)->not->toHaveKey('attendance')
        ->and($data)->not->toHaveKey('notices');
});

it('lets a person read their own staff file without the staff directory', function () {
    $this->teacherStaff->update([
        'aadhaar' => '123412341234', 'pan' => 'ABCDE1234F',
        'gross_salary' => 61000, 'bank_account_no' => '00112233445566', 'pf_uan' => '100200300400',
    ]);

    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    // A teacher never carries staff.view - that is everybody else's file.
    $this->getJson("/api/v1/staff/{$this->teacherStaff->id}")
        ->assertForbidden()
        ->assertJson(['code' => 'missing_ability']);

    $response = $this->getJson('/api/v1/auth/profile')
        ->assertOk()
        ->assertJsonPath('data.id', $this->teacherStaff->id)
        ->assertJsonPath('data.name.full', 'Asha Rao')
        ->assertJsonPath('data.employee_code', $this->teacherStaff->employee_code)
        ->assertJsonPath('data.joined_on', '2020-06-01')
        // What the school actually gave her this session, from the same rows
        // TeachingScope reads - not the free text on the staff form.
        ->assertJsonPath('data.teaching.assignments.0.role', 'class_teacher')
        // Worded by the server, so the app writes no "Class teacher" itself.
        ->assertJsonPath('data.teaching.assignments.0.role_label', 'Class teacher')
        ->assertJsonPath('data.teaching.assignments.0.class', 'VI')
        ->assertJsonPath('data.teaching.assignments.0.section', 'A')
        // Masked even for the person themselves: the app never holds them.
        ->assertJsonPath('data.aadhaar_masked', 'XXXX XXXX 1234');

    // No payroll, ever - not even your own, on a phone in a staff room.
    expect($response->getContent())->not->toContain('61000')
        ->and($response->getContent())->not->toContain('00112233445566')
        ->and($response->getContent())->not->toContain('100200300400')
        ->and($response->getContent())->not->toContain('123412341234');
});

it('tells a login with no staff record why there is no profile to show', function () {
    // The principal here was never given a staff file.
    Sanctum::actingAs($this->principal, Abilities::for($this->principal));

    $this->getJson('/api/v1/auth/profile')
        ->assertStatus(422)
        ->assertJson(['code' => 'domain_refusal'])
        ->assertJsonPath('message', 'This account is not linked to a staff record.');
});

it('serves a person their own photograph, and nobody elses', function () {
    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    // Nothing uploaded yet.
    $this->getJson('/api/v1/auth/profile/photo')->assertNotFound();
    $this->getJson('/api/v1/auth/profile')->assertOk()->assertJsonPath('data.photo_url', null);

    app(StaffService::class)->attachDocument(
        $this->teacherStaff,
        app(LookupCatalogue::class)->firstMappedTo('staff_document_type', 'PHOTO'),
        UploadedFile::fake()->image('asha.jpg', 300, 375),
    );

    $url = $this->getJson('/api/v1/auth/profile')->assertOk()->json('data.photo_url');

    // No id in the address at all: it is this token's own photo or nothing,
    // so there is nothing for anybody to tamper with.
    expect($url)->toContain('/api/v1/auth/profile/photo');

    $this->get('/api/v1/auth/profile/photo')->assertOk();
});

// ------------------------------------------- the office, on the same phone

it('gives the office the desk blocks a teacher never sees', function () {
    // Both children were taken in this session, one of them today.
    $this->aarav->update(['admission_date' => '2026-04-08']);
    $this->bela->update(['admission_date' => '2026-09-09']);

    // Bikram is away today, approved; Asha has an application waiting.
    $this->leave->approve($this->leave->apply([
        'staff_id' => $this->otherStaff->id, 'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-09', 'to_date' => '2026-09-09', 'reason' => 'Family work',
    ]), $this->principal->id);
    $this->leave->apply([
        'staff_id' => $this->teacherStaff->id, 'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-11', 'to_date' => '2026-09-11', 'reason' => 'Bank',
    ]);

    Sanctum::actingAs($this->principal, Abilities::for($this->principal));

    $data = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');

    // Two on the roll, and one of them away on approved leave - which the
    // approval already entered on the register, so one is still to mark.
    expect($data['staff'])->toMatchArray([
        'total' => 2, 'marked' => 1, 'pending' => 1, 'present' => 0, 'on_leave' => 1,
    ])
        // Admissions this session: the two children in the setup.
        ->and($data['admissions']['session'])->toBe(2)
        ->and($data['admissions']['this_month'])->toBe(1)
        ->and($data['admissions']['recent'][0]['name'])->toBe($this->bela->fullName())
        // The date comes written - "Today", "8 Apr" - never formatted on a phone.
        ->and($data['admissions']['recent'][0]['admitted_label'])->toBe('Today')
        ->and($data['admissions']['recent'][0]['class'])->toBe('VI')
        // One application waiting, and it is named.
        ->and($data['leave']['waiting'])->toBe(1)
        ->and($data['leave']['away_today'])->toBe(1)
        ->and($data['leave']['list'][0]['staff'])->toBe('Asha Rao');

    // The same request from a teacher's token carries none of the three.
    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));
    $teacher = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');

    expect($teacher)->not->toHaveKey('staff')
        ->and($teacher)->not->toHaveKey('admissions')
        ->and($teacher)->not->toHaveKey('leave');
});

it('counts the staff register on the dashboard once the office has taken it', function () {
    StaffAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $this->teacherStaff->id, 'date' => '2026-09-09', 'status' => 'P',
    ]);
    StaffAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $this->otherStaff->id, 'date' => '2026-09-09', 'status' => 'A',
    ]);

    Sanctum::actingAs($this->principal, Abilities::for($this->principal));

    $this->getJson('/api/v1/dashboard')
        ->assertOk()
        ->assertJsonPath('data.staff.marked', 2)
        ->assertJsonPath('data.staff.pending', 0)
        ->assertJsonPath('data.staff.present', 1)
        ->assertJsonPath('data.staff.absent', 1)
        ->assertJsonPath('data.staff.percent', 50);
});

// ---------------------------------------------------- admitting on a phone

/**
 * The short admission a phone sends: who the child is, which class, their
 * parents and where they live. Everything else is the office's, on the web.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function phoneAdmission(array $overrides = []): array
{
    return array_merge([
        'school_class_id' => test()->class->id,
        'section_id' => test()->sectionA->id,
        'roll_no' => '7',
        'first_name' => 'Ishaan',
        'last_name' => 'Bandyopadhyay',
        'dob' => '2014-06-11',
        'gender' => 'M',
        'category_code' => 'GEN',
        'father_name' => 'Rakesh Bandyopadhyay',
        'father_mobile' => '9810012345',
        'mother_name' => 'Sunita Bandyopadhyay',
        'permanent_address' => '14 Rajouri Garden',
        'permanent_city' => 'New Delhi',
        'permanent_district' => 'West Delhi',
        'permanent_state_code' => 'DL',
        'permanent_pin' => '110027',
    ], $overrides);
}

it('admits a child from a phone through the service the admission form uses', function () {
    Sanctum::actingAs($this->principal, Abilities::for($this->principal));

    $response = $this->postJson('/api/v1/students', phoneAdmission())
        ->assertCreated()
        ->assertJsonPath('data.name.full', 'Ishaan Bandyopadhyay')
        ->assertJsonPath('data.enrolment.class', 'VI')
        ->assertJsonPath('data.enrolment.section', 'A');

    $student = Student::where('first_name', 'Ishaan')->firstOrFail();

    expect($student->admission_no)->not->toBeEmpty()
        // The defaults the blank form opens with, filled on the server so a
        // phone does not have to know them.
        ->and($student->admission_date->toDateString())->toBe('2026-09-09')
        ->and($student->nationality)->toBe('IN')
        // The emergency contact is the father, taken from the Parents step
        // rather than typed a second time (StudentRequest).
        ->and($student->emergency_name)->toBe('Rakesh Bandyopadhyay')
        ->and($student->emergency_mobile)->toBe('9810012345')
        // The enrolment and the guardians came with it, in one transaction.
        ->and($student->currentEnrollment->school_class_id)->toBe($this->class->id)
        ->and($student->currentEnrollment->roll_no)->toBe('7')
        ->and($student->father?->name)->toBe('Rakesh Bandyopadhyay')
        ->and($student->mother?->name)->toBe('Sunita Bandyopadhyay')
        ->and($response->json('data.admission_no'))->toBe($student->admission_no);
});

it('refuses an admission the form would refuse, in the same words', function () {
    Sanctum::actingAs($this->principal, Abilities::for($this->principal));

    $this->postJson('/api/v1/students', phoneAdmission([
        'first_name' => '',
        // Tomorrow: a child cannot be born tomorrow, and the sentence that
        // says so is StudentRequest's, not this controller's.
        'dob' => '2026-09-10',
        'father_mobile' => '1234567890',
    ]))
        ->assertStatus(422)
        ->assertJson(['code' => 'validation_failed'])
        ->assertJsonPath('errors.dob.0', 'Date of birth cannot be in the future.')
        ->assertJsonPath('errors.father_mobile.0', 'An Indian mobile number starts with 6, 7, 8 or 9.')
        ->assertJsonStructure(['errors' => ['first_name', 'dob', 'father_mobile']]);

    expect(Student::where('first_name', 'Ishaan')->exists())->toBeFalse();
});

it('will not let a token without Add admit a child', function () {
    // A teacher's token carries students.view and never students.view:add.
    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    $this->postJson('/api/v1/students', phoneAdmission())
        ->assertForbidden()
        ->assertJson(['code' => 'missing_ability'])
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'students.view:add'));

    $this->getJson('/api/v1/students/form')->assertForbidden();

    expect(Student::count())->toBe(2);
});

it('gives the admission form the classes it may admit into and the school own lists', function () {
    $this->class->sections()->attach($this->sectionA->id, ['school_id' => $this->school->id, 'is_active' => true]);

    Sanctum::actingAs($this->principal, Abilities::for($this->principal));

    $data = $this->getJson('/api/v1/students/form')->assertOk()->json('data');

    expect($data['classes'][0]['code'])->toBe('VI')
        ->and($data['classes'][0]['sections'][0]['name'])->toBe('A')
        ->and($data['admission_no_preview'])->toBeString()
        ->and($data['admission_date'])->toBe('2026-09-09')
        // The vocabularies are the school's own lists, as ordered pairs -
        // never a list written into the app (ADR-017).
        ->and(collect($data['lists']['gender'])->pluck('code')->all())->toContain('M')
        ->and(collect($data['lists']['category'])->pluck('code')->all())->toContain('GEN')
        ->and(collect($data['lists']['state'])->pluck('code')->all())->toContain('DL')
        ->and($data['defaults']['emergency_source'])->toBe('FATHER');
});

// -------------------------------------------- picking the day, then the class

it('says on the calendar how far each day has got', function () {
    // Tuesday the 8th: both children marked, so that day is done. Monday the
    // 7th: one of the two, so it is only part done.
    foreach ([[$this->aarav, '2026-09-08'], [$this->bela, '2026-09-08'], [$this->aarav, '2026-09-07']] as [$student, $date]) {
        StudentAttendance::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->class->id, 'section_id' => $this->sectionA->id,
            'date' => $date, 'status' => $student->is($this->bela) ? 'A' : 'P',
        ]);
    }

    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    $response = $this->getJson('/api/v1/attendance/calendar?month=2026-09');
    // An unmarked day's counts are an object, never a list.
    expect($response->getContent())->toContain('"counts":{}')->not->toContain('"counts":[]');

    $days = collect($response
        ->assertOk()
        ->assertJsonPath('data.roll', 2)
        ->assertJsonPath('data.statuses', ['P', 'A', 'L', 'H', 'LV', 'PL'])
        ->assertJsonPath('data.status_labels.PL', 'Preparation leave')
        ->assertJsonPath('data.totals', ['P' => 2, 'A' => 1, 'L' => 0, 'H' => 0, 'LV' => 0, 'PL' => 0])
        ->json('data.days'))
        ->keyBy('date');

    expect($days['2026-09-08']['state'])->toBe('done')
        ->and($days['2026-09-08']['marked'])->toBe(2)
        ->and($days['2026-09-08']['counts'])->toEqual(['P' => 1, 'A' => 1])
        ->and($days['2026-09-07']['state'])->toBe('part')
        ->and($days['2026-09-09']['state'])->toBe('none')
        // A Sunday and a day still to come are neither marked nor unmarked.
        ->and($days['2026-09-13']['state'])->toBe('closed')
        ->and($days['2026-09-13']['closed'])->toBe(__('Sunday'))
        ->and($days['2026-09-30']['state'])->toBe('future');
});

it('reads the staff register on the same calendar, for a token that may', function () {
    StaffAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $this->teacherStaff->id, 'date' => '2026-09-08', 'status' => 'P',
    ]);

    Sanctum::actingAs($this->principal, Abilities::for($this->principal));

    $days = collect($this->getJson('/api/v1/attendance/calendar?month=2026-09&register=staff')
        ->assertOk()
        ->assertJsonPath('data.register', 'staff')
        ->assertJsonPath('data.roll', 2)
        ->assertJsonPath('data.statuses', ['P', 'A', 'L', 'H', 'LV', 'OD'])
        ->assertJsonPath('data.totals.P', 1)
        ->json('data.days'))
        ->keyBy('date');

    // One of the two on the staff roll.
    expect($days['2026-09-08']['state'])->toBe('part');

    // A teacher's token reads the children's calendar and not this one.
    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));
    $this->getJson('/api/v1/attendance/calendar?month=2026-09&register=staff')->assertForbidden();
    $this->getJson('/api/v1/attendance/calendar?month=2026-09')->assertOk();
});

it('offers the registers of one day, class by class, with how far each has got', function () {
    // A class this teacher does not teach, so it may not be on her list.
    $eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $stranger = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Chirag']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $stranger->id, 'school_class_id' => $eight->id, 'section_id' => $this->sectionA->id,
        'roll_no' => 1, 'status' => 'ACTIVE',
    ]);

    StudentAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->aarav->id, 'school_class_id' => $this->class->id, 'section_id' => $this->sectionA->id,
        'date' => '2026-09-09', 'status' => 'P',
    ]);

    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    $response = $this->getJson('/api/v1/attendance/registers?date=2026-09-09')
        ->assertOk()
        ->assertJsonPath('data.refusal', null)
        ->assertJsonCount(1, 'data.classes')
        ->assertJsonPath('data.classes.0.code', 'VI')
        ->assertJsonPath('data.classes.0.registers.0.section', 'A')
        ->assertJsonPath('data.classes.0.registers.0.total', 2)
        ->assertJsonPath('data.classes.0.registers.0.marked', 1)
        // Half the roll: not finished, so there is no time on it yet.
        ->assertJsonPath('data.classes.0.registers.0.marked_at', null);

    expect($response->getContent())->not->toContain('VIII');

    // The office gets both classes on the same call.
    Sanctum::actingAs($this->principal, Abilities::for($this->principal));
    $this->getJson('/api/v1/attendance/registers?date=2026-09-09')
        ->assertOk()
        ->assertJsonCount(2, 'data.classes');
});

it('says why a day cannot be taken before it offers a class on it', function () {
    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    // The Sunday just gone. (A Sunday still to come refuses for the other
    // reason - the day has not happened.)
    $this->getJson('/api/v1/attendance/registers?date=2026-09-06')
        ->assertOk()
        ->assertJsonPath('data.refusal', __('Sunday — the weekly holiday'));
});
