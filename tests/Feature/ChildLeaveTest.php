<?php

use App\Livewire\Attendance\ChildLeaveList;
use App\Livewire\Dashboard;
use App\Models\AcademicSession;
use App\Models\ChildLeaveRequest;
use App\Models\ClassTeacher;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Models\UserAbility;
use App\Notifications\ChildLeaveAsked;
use App\Notifications\ChildLeaveDecided;
use App\Services\AttendanceService;
use App\Services\ChildLeaveService;
use App\Services\PermissionService;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Leave for a child: a parent sends a leave request from the app, the class
| teacher of the child's section approves or refuses it, and an approved note
| puts the child on Leave in the register. Every rule is ChildLeaveService's;
| the screen and /api/v1/child-leave repeat none of them.
|
| Wednesday 14 October 2026, 09:00 in Kolkata. Sunday was the 11th.
*/

const CHILD_LEAVE_ASK = ['attendance.child-leave.ask'];
const CHILD_LEAVE_DECIDE = ['attendance.child-leave', 'attendance.mark', 'attendance.mark:edit'];

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-14 09:00:00'));
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    foreach ([$this->a, $this->b] as $section) {
        $this->six->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    // Asha is class teacher of VI A; Bina of VI B.
    $teacherRole = Role::where('code', 'teacher')->firstOrFail();
    $teacher = function (string $first, Section $section) use ($teacherRole) {
        $user = User::factory()->create(['name' => $first.' Rao', 'role_id' => $teacherRole->id]);
        $staff = Staff::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Rao',
            'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $user->id,
        ]);
        ClassTeacher::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'school_class_id' => $this->six->id, 'section_id' => $section->id, 'staff_id' => $staff->id,
        ]);

        return $user;
    };
    $this->asha = $teacher('Asha', $this->a);
    $this->bina = $teacher('Bina', $this->b);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $child = fn (Section $section, array $overrides = []) => app(StudentService::class)->admit(array_merge([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $section->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2014-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $overrides), $this->admin->id);
    $stranger = fn (string $first, string $mobile) => [
        'first_name' => $first, 'last_name' => 'Sen', 'father_name' => $first.' Sen Sr', 'father_mobile' => $mobile,
        'mother_name' => 'Rita Sen', 'emergency_name' => $first.' Sen Sr', 'emergency_mobile' => $mobile,
    ];

    $this->tushar = $child($this->a);
    $this->anil = $child($this->a, $stranger('Anil', '9830000001'));
    $this->ravi = $child($this->b, $stranger('Ravi', '9830000002'));

    $parentRole = Role::where('code', 'parent')->value('id');
    $this->parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => $parentRole]);
    $this->tushar->fresh()->family->father->update(['user_id' => $this->parent->id]);
    $this->raviParent = User::factory()->create(['name' => 'Ravi Sen Sr', 'role_id' => $parentRole]);
    $this->ravi->fresh()->family->father->update(['user_id' => $this->raviParent->id]);

    app(TeachingScope::class)->forget();
});

/** A note sent the way the app sends it. */
function sendChildLeaveNote(array $overrides = []): ChildLeaveRequest
{
    Sanctum::actingAs(test()->parent, CHILD_LEAVE_ASK);

    $id = test()->postJson('/api/v1/child-leave', array_merge([
        'student_id' => test()->tushar->id, 'from_date' => '2026-10-10', 'to_date' => '2026-10-13', 'reason' => 'Fever, the doctor said rest.',
    ], $overrides))->assertCreated()->json('data.id');

    app(TeachingScope::class)->forget();

    return ChildLeaveRequest::findOrFail($id);
}

// ---------------------------------------------------------------- asking

it('takes a parent’s note for their own child, counts school days only, and tells the class teacher', function () {
    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);

    $response = $this->postJson('/api/v1/child-leave', [
        'student_id' => $this->tushar->id, 'from_date' => '2026-10-10', 'to_date' => '2026-10-13', 'reason' => 'Fever, the doctor said rest.',
    ])->assertCreated()->assertJsonPath('message', 'Leave request sent. The class teacher will decide it.');

    // Saturday, Monday, Tuesday - the Sunday between does not count.
    expect($response->json('data'))->toMatchArray([
        'from_date' => '2026-10-10', 'to_date' => '2026-10-13', 'days' => 3, 'status' => 'PENDING',
        'status_label' => 'Waiting', 'class_label' => 'VI / A', 'asked_by' => 'Subodh Das',
        'can_cancel' => true, 'can_decide' => false, 'attachment' => null,
    ])->and($response->json('data.student'))->toMatchArray(['id' => $this->tushar->id, 'name' => 'Tushar Das']);

    // Only Asha, the class teacher of VI A, hears about it.
    $notice = $this->asha->notifications()->sole();
    expect($notice->type)->toBe(ChildLeaveAsked::class)
        ->and($notice->data['kind'])->toBe('child-leave.asked')
        ->and($notice->data['title'])->toBe('Leave request for Tushar Das')
        ->and($notice->data['url'])->toBe('/attendance/leave-notes?note='.$response->json('data.id'))
        ->and(DatabaseNotification::query()->count())->toBe(1);
});

it('refuses a note for somebody else’s child', function () {
    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);

    $this->postJson('/api/v1/child-leave', [
        'student_id' => $this->ravi->id, 'from_date' => '2026-10-15', 'reason' => 'Wedding',
    ])->assertForbidden()->assertJsonPath('code', 'forbidden');

    expect(ChildLeaveRequest::count())->toBe(0);
});

it('refuses a token without the asking ability', function () {
    Sanctum::actingAs($this->parent, ['students.view']);

    $this->postJson('/api/v1/child-leave', ['student_id' => $this->tushar->id, 'from_date' => '2026-10-15', 'reason' => 'x'])
        ->assertForbidden();
});

it('refuses closed days, overlapping notes, reversed dates and a missing reason', function () {
    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);
    $note = fn (array $data) => $this->postJson('/api/v1/child-leave', $data + ['student_id' => $this->tushar->id, 'reason' => 'Unwell']);

    // Only a Sunday.
    $note(['from_date' => '2026-10-18', 'to_date' => '2026-10-18'])->assertStatus(422)->assertJsonPath('code', 'domain_refusal');
    $note(['from_date' => '2026-10-20', 'to_date' => '2026-10-19'])->assertStatus(422);
    $note(['from_date' => '2026-02-30'])->assertStatus(422);
    $this->postJson('/api/v1/child-leave', ['student_id' => $this->tushar->id, 'from_date' => '2026-10-20'])->assertStatus(422);
    // Outside the school year.
    $note(['from_date' => '2027-04-05'])->assertStatus(422);

    $note(['from_date' => '2026-10-15', 'to_date' => '2026-10-16'])->assertCreated();
    $note(['from_date' => '2026-10-16', 'to_date' => '2026-10-17'])->assertStatus(422);

    expect(ChildLeaveRequest::count())->toBe(1);
});

it('keeps a photo of a doctor’s note behind a short-lived signed address', function () {
    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);

    $response = $this->post('/api/v1/child-leave', [
        'student_id' => $this->tushar->id, 'from_date' => '2026-10-15', 'reason' => 'Fever',
        'attachment' => UploadedFile::fake()->image('doctor-note.jpg', 600, 800),
    ], ['Accept' => 'application/json'])->assertCreated();

    $url = $response->json('data.attachment.url');
    expect($response->json('data.attachment.mime'))->toBe('image/jpeg')
        ->and($url)->toContain('signature=');

    $this->get($url)->assertOk();
    $this->get(route('child-leave.attachment', ['note' => $response->json('data.id')]))->assertForbidden();
});

it('takes a 2.5 MB PDF, and refuses a photo over 2 MB and a PDF over 3 MB with their sizes', function () {
    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);
    $note = fn (UploadedFile $file, string $from) => $this->post('/api/v1/child-leave', [
        'student_id' => $this->tushar->id, 'from_date' => $from, 'reason' => 'Fever', 'attachment' => $file,
    ], ['Accept' => 'application/json']);

    $note(UploadedFile::fake()->image('doctor-note.jpg')->size(3482), '2026-10-15')
        ->assertStatus(422)
        ->assertJsonPath('code', 'domain_refusal')
        ->assertJsonPath('errors.attachment.0', 'This photo is 3.5 MB. A photo can be at most 2 MB.');

    $note(UploadedFile::fake()->create('report.pdf', 4198, 'application/pdf'), '2026-10-15')
        ->assertStatus(422)
        ->assertJsonPath('errors.attachment.0', 'This PDF is 4.1 MB. A PDF can be at most 3 MB.');

    // A 2.5 MB photo is too big; the same size as a PDF is fine.
    $note(UploadedFile::fake()->image('doctor-note.png')->size(2560), '2026-10-15')
        ->assertStatus(422)
        ->assertJsonPath('errors.attachment.0', 'This photo is 2.5 MB. A photo can be at most 2 MB.');

    expect(ChildLeaveRequest::count())->toBe(0);

    $note(UploadedFile::fake()->create('report.pdf', 2560, 'application/pdf'), '2026-10-15')
        ->assertCreated()
        ->assertJsonPath('data.attachment.mime', 'application/pdf')
        ->assertJsonPath('data.attachment.label', 'PDF · 2.5 MB');
});

it('refuses a file from a parent the school has not allowed to attach, with a 403', function () {
    UserAbility::create(['user_id' => $this->parent->id, 'ability' => ChildLeaveService::ATTACH, 'granted' => false]);
    app(RoleAbilities::class)->forget();

    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);

    $this->getJson('/api/v1/child-leave/form')->assertOk()->assertJsonPath('data.can_attach', false);

    $this->post('/api/v1/child-leave', [
        'student_id' => $this->tushar->id, 'from_date' => '2026-10-15', 'reason' => 'Fever',
        'attachment' => UploadedFile::fake()->create('doctor-note.pdf', 100, 'application/pdf'),
    ], ['Accept' => 'application/json'])
        ->assertForbidden()
        ->assertJsonPath('message', 'You are not allowed to attach a document to a leave request. Send the request without it, or ask the school.');

    expect(ChildLeaveRequest::count())->toBe(0);

    // Without the file the note still goes.
    $this->postJson('/api/v1/child-leave', ['student_id' => $this->tushar->id, 'from_date' => '2026-10-15', 'reason' => 'Fever'])
        ->assertCreated()
        ->assertJsonPath('data.attachment', null);
});

// --------------------------------------------------------------- reading

it('shows a parent only their own children’s notes, and a teacher only their own section’s', function () {
    $mine = sendChildLeaveNote();

    Sanctum::actingAs($this->raviParent, CHILD_LEAVE_ASK);
    $this->postJson('/api/v1/child-leave', ['student_id' => $this->ravi->id, 'from_date' => '2026-10-15', 'reason' => 'Wedding'])->assertCreated();

    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);
    $this->getJson('/api/v1/child-leave')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine->id)
        ->assertJsonPath('counts.PENDING', 1);

    // Another student's id does not widen it.
    $this->getJson('/api/v1/child-leave?student_id='.$this->ravi->id)->assertOk()->assertJsonCount(0, 'data');

    app(TeachingScope::class)->forget();
    Sanctum::actingAs($this->bina, CHILD_LEAVE_DECIDE);
    $this->getJson('/api/v1/child-leave')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.student.id', $this->ravi->id);

    app(TeachingScope::class)->forget();
    Sanctum::actingAs($this->admin, CHILD_LEAVE_DECIDE);
    $this->getJson('/api/v1/child-leave')->assertOk()->assertJsonCount(2, 'data');
});

it('sends the rules a note is written within, from the service’s own constants', function () {
    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);

    $this->getJson('/api/v1/child-leave/form')->assertOk()
        ->assertJsonPath('data.can_attach', true)
        ->assertJsonPath('data.attachment_limits', [
            ['kind' => 'photo', 'label' => 'Photo', 'types' => ['jpg', 'jpeg', 'png', 'webp'], 'max_kb' => 2048, 'max_label' => '2 MB'],
            ['kind' => 'pdf', 'label' => 'PDF', 'types' => ['pdf'], 'max_kb' => 3072, 'max_label' => '3 MB'],
        ])
        // Kept for app builds made before the per-kind limits: the largest.
        ->assertJsonPath('data.max_attachment_kb', 3072)
        ->assertJsonPath('data.attachment_types', ['jpg', 'png', 'webp', 'pdf'])
        ->assertJsonPath('data.max_reason_length', ChildLeaveService::MAX_REASON)
        ->assertJsonPath('data.max_decision_note_length', ChildLeaveService::MAX_DECISION_NOTE)
        // Inside the session, at most MAX_SPAN_DAYS - what ask() refuses beyond.
        ->assertJsonPath('data.dates', ['earliest' => '2026-04-01', 'latest' => '2027-03-31', 'max_days' => ChildLeaveRequest::MAX_SPAN_DAYS])
        ->assertJsonPath('data.statuses.4', ['code' => 'ALL', 'label' => 'All']);

    // A teacher reads the same, for the reason they write when refusing.
    Sanctum::actingAs($this->asha, CHILD_LEAVE_DECIDE);
    $this->getJson('/api/v1/child-leave/form')->assertOk()
        ->assertJsonPath('data.max_decision_note_length', ChildLeaveService::MAX_DECISION_NOTE);

    // Neither ability, no rules.
    Sanctum::actingAs($this->asha, ['attendance.mark']);
    $this->getJson('/api/v1/child-leave/form')->assertForbidden();
});

it('lists the statuses with their words, in order, alongside the counts', function () {
    sendChildLeaveNote();

    Sanctum::actingAs($this->asha, CHILD_LEAVE_DECIDE);
    $this->getJson('/api/v1/child-leave')->assertOk()
        ->assertJsonPath('statuses', [
            ['code' => 'PENDING', 'label' => 'Waiting'],
            ['code' => 'APPROVED', 'label' => 'Approved'],
            ['code' => 'REJECTED', 'label' => 'Not approved'],
            ['code' => 'CANCELLED', 'label' => 'Taken back'],
            ['code' => 'ALL', 'label' => 'All'],
        ])
        ->assertJsonPath('counts.PENDING', 1)
        ->assertJsonPath('counts.CANCELLED', 0);
});

// -------------------------------------------------------------- deciding

it('approves: Absent becomes Leave, Present stays, an untaken register is left for the teacher', function () {
    $service = app(AttendanceService::class);
    // Saturday: Tushar was marked absent. Monday: he came.
    $service->saveSection($this->six, $this->a, Carbon::parse('2026-10-10'), [$this->tushar->id => ['status' => 'A']], $this->asha->id);
    $service->saveSection($this->six, $this->a, Carbon::parse('2026-10-12'), [], $this->asha->id);

    $note = sendChildLeaveNote();

    Sanctum::actingAs($this->asha, CHILD_LEAVE_DECIDE);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/approve', ['note' => 'Get well soon'])
        ->assertOk()
        ->assertJsonPath('data.status', 'APPROVED')
        ->assertJsonPath('data.decided_by', 'Asha Rao')
        ->assertJsonPath('data.decision_note', 'Get well soon')
        ->assertJsonPath('meta.attendance_days_marked', 1);

    $mark = fn (string $date) => StudentAttendance::query()->where('student_id', $this->tushar->id)->whereDate('date', $date)->value('status');
    expect($mark('2026-10-10'))->toBe(AttendanceStatus::LEAVE)
        ->and($mark('2026-10-12'))->toBe(AttendanceStatus::PRESENT)
        // Tuesday's register was never taken: no lone row in it.
        ->and($mark('2026-10-13'))->toBeNull()
        ->and(StudentAttendance::query()->whereDate('date', '2026-10-13')->count())->toBe(0);

    // The parent is told.
    $notice = $this->parent->notifications()->sole();
    expect($notice->type)->toBe(ChildLeaveDecided::class)
        ->and($notice->data['title'])->toBe('Leave approved for Tushar Das')
        ->and($notice->data['status'])->toBe('APPROVED');

    // Tuesday's register opens with Tushar on leave, and saving it keeps him there.
    $roster = collect($this->getJson('/api/v1/attendance/section?class=VI&section=A&date=2026-10-13')->json('data.roster'))->keyBy('student.id');
    expect($roster[$this->tushar->id]['defaults_to'])->toBe('LV')
        ->and($roster[$this->tushar->id]['leave_note']['id'])->toBe($note->id)
        ->and($roster[$this->anil->id]['defaults_to'])->toBe('P')
        ->and($roster[$this->anil->id]['leave_note'])->toBeNull();

    $this->postJson('/api/v1/attendance/section', ['class' => 'VI', 'section' => 'A', 'date' => '2026-10-13', 'marks' => []])->assertOk();
    expect($mark('2026-10-13'))->toBe(AttendanceStatus::LEAVE)
        ->and(StudentAttendance::query()->where('student_id', $this->anil->id)->whereDate('date', '2026-10-13')->value('status'))->toBe('P');

    // Decided once: a second approve is refused.
    $this->postJson('/api/v1/child-leave/'.$note->id.'/approve')->assertStatus(422);
});

it('refuses with a reason the parent is told', function () {
    $note = sendChildLeaveNote();

    Sanctum::actingAs($this->asha, CHILD_LEAVE_DECIDE);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/reject', [])->assertStatus(422);
    expect($note->fresh()->status)->toBe('PENDING');

    $this->postJson('/api/v1/child-leave/'.$note->id.'/reject', ['reason' => 'Unit test that week'])
        ->assertOk()
        ->assertJsonPath('data.status', 'REJECTED')
        ->assertJsonPath('data.decision_note', 'Unit test that week');

    expect(StudentAttendance::query()->count())->toBe(0)
        ->and($this->parent->notifications()->sole()->data['title'])->toBe('Leave not approved for Tushar Das');
});

it('refuses a teacher of another section, and a parent, the decision', function () {
    $note = sendChildLeaveNote();

    Sanctum::actingAs($this->bina, CHILD_LEAVE_DECIDE);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/approve')->assertForbidden();
    $this->postJson('/api/v1/child-leave/'.$note->id.'/reject', ['reason' => 'No'])->assertForbidden();

    app(TeachingScope::class)->forget();
    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/approve')->assertForbidden();

    expect($note->fresh()->status)->toBe('PENDING');
});

// ------------------------------------------------------------ taking back

it('lets the parent take back a waiting note, and nobody else’s', function () {
    $note = sendChildLeaveNote();

    Sanctum::actingAs($this->raviParent, CHILD_LEAVE_ASK);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/cancel')->assertForbidden();

    app(TeachingScope::class)->forget();
    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/cancel')->assertOk()->assertJsonPath('data.status', 'CANCELLED');
    $this->postJson('/api/v1/child-leave/'.$note->id.'/cancel')->assertStatus(422);

    // A decided note cannot be taken back.
    $other = sendChildLeaveNote(['from_date' => '2026-10-20', 'to_date' => '2026-10-20']);
    app(ChildLeaveService::class)->approve($this->asha, $other);
    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);
    $this->postJson('/api/v1/child-leave/'.$other->id.'/cancel')->assertStatus(422);
});

// ------------------------------------------------------------------ screen

it('lets the class teacher approve on the Leave notes page, with the consequence spelled out', function () {
    $note = sendChildLeaveNote();

    $this->actingAs($this->asha)->get(route('attendance.child-leave'))->assertOk()->assertSee('Tushar Das');

    Livewire::actingAs($this->asha)->test(ChildLeaveList::class)
        ->assertSee('Tushar Das')
        ->call('view', $note->id)
        ->assertSee('Fever, the doctor said rest.')
        ->call('confirmApprove')
        ->assertSee('Approve this leave?')
        ->assertSee('3 school days')
        ->call('approve')
        ->assertDispatched('toast');

    expect($note->fresh()->status)->toBe('APPROVED');
});

it('needs a reason to refuse on the page', function () {
    $note = sendChildLeaveNote();

    Livewire::actingAs($this->asha)->test(ChildLeaveList::class)
        ->call('view', $note->id)
        ->call('reject')
        ->assertHasErrors(['reason' => 'required'])
        ->set('reason', 'Exams that week')
        ->call('reject')
        ->assertHasNoErrors();

    expect($note->fresh()->status)->toBe('REJECTED');
});

it('shows a teacher only their section on the page, and keeps out a parent and a clerk', function () {
    $note = sendChildLeaveNote();

    Livewire::actingAs($this->bina)->test(ChildLeaveList::class)
        ->assertDontSee('Tushar Das')
        ->call('view', $note->id)
        ->assertSet('viewingId', null);

    $this->actingAs($this->parent)->get(route('attendance.child-leave'))->assertForbidden();

    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);
    $this->actingAs($clerk)->get(route('attendance.child-leave'))->assertForbidden();
});

it('tells a teacher who is class teacher of no section why the page is empty', function () {
    $loose = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'user_id' => $loose->id]);

    Livewire::actingAs($loose)->test(ChildLeaveList::class)
        ->assertSee('You are not class teacher of any section this year');
});

// --------------------------------------------------------- app home + details
//
// Owner's rule (2026-11-12): a class teacher sees and counts only the notes
// of the sections they are class teacher of; the principal - anyone who sees
// every class - all of them. Always ChildLeaveService's query, never another.

/** The app's home for this person, over a token minted as login mints it. */
function childLeaveHome(User $user, ?array $abilities = null): array
{
    app(RoleAbilities::class)->forget();
    app(TeachingScope::class)->forget();
    Sanctum::actingAs($user, $abilities ?? Abilities::for($user));

    return test()->getJson('/api/v1/dashboard')->assertOk()->json('data');
}

/** The web dashboard's "Leave notes from parents" figure for this person; null when it is not drawn. */
function childLeaveTile(User $user): ?string
{
    app(RoleAbilities::class)->forget();
    app(TeachingScope::class)->forget();
    $html = Livewire::actingAs($user)->test(Dashboard::class)->html();

    if (! str_contains($html, 'data-section="dashboard.leave-notes"')) {
        return null;
    }

    preg_match('/data-section="dashboard\.leave-notes".*?Student leave.*?>\s*([0-9,]+)\s*</s', $html, $m);

    return $m[1] ?? 'drawn, unread';
}

/** VI A: one note waiting, one already approved. VI B: one waiting (returned). */
function childLeaveNotesInTwoSections(): ChildLeaveRequest
{
    sendChildLeaveNote();
    $decided = sendChildLeaveNote(['from_date' => '2026-10-20', 'to_date' => '2026-10-20']);
    app(ChildLeaveService::class)->approve(test()->asha, $decided);

    Sanctum::actingAs(test()->raviParent, CHILD_LEAVE_ASK);
    $id = test()->postJson('/api/v1/child-leave', ['student_id' => test()->ravi->id, 'from_date' => '2026-10-15', 'reason' => 'Wedding'])->assertCreated()->json('data.id');
    app(TeachingScope::class)->forget();

    return ChildLeaveRequest::findOrFail($id);
}

function childLeavePrincipal(): User
{
    return User::factory()->create(['name' => 'Principal', 'role_id' => Role::where('code', 'principal')->value('id')]);
}

/** A teacher who is class teacher of no section. */
function childLeavePlainTeacher(): User
{
    $role = Role::where('code', 'teacher')->firstOrFail();
    $user = User::factory()->create(['name' => 'Chandra Rao', 'role_id' => $role->id]);
    Staff::factory()->create([
        'school_id' => test()->school->id, 'first_name' => 'Chandra', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $role->id, 'user_id' => $user->id,
    ]);

    return $user;
}

it('counts on the app home only the notes waiting for this person: their section, or every section for the principal', function () {
    childLeaveNotesInTwoSections();

    $home = childLeaveHome($this->asha);
    expect($home['leave_notes'])->toBe(['waiting' => 1])
        ->and($home['sections'])->toContain('dashboard.leave-notes')
        // The staff leave block is its own, and stays off for a teacher.
        ->and($home)->not->toHaveKey('leave');

    expect(childLeaveHome($this->bina)['leave_notes'])->toBe(['waiting' => 1])
        ->and(childLeaveHome(childLeavePrincipal())['leave_notes'])->toBe(['waiting' => 2])
        ->and(childLeaveHome($this->admin)['leave_notes'])->toBe(['waiting' => 2])
        ->and(childLeaveHome(childLeavePlainTeacher())['leave_notes'])->toBe(['waiting' => 0]);

    // A phone signed in before the card existed: its token lists sections but not this one.
    $old = array_values(array_diff(Abilities::for($this->asha), ['dashboard.leave-notes']));
    expect(childLeaveHome($this->asha, $old)['leave_notes'])->toBe(['waiting' => 1]);

    // Never on a parent's home, whatever is ticked.
    UserAbility::create(['user_id' => $this->parent->id, 'ability' => 'dashboard.leave-notes', 'granted' => true]);
    UserAbility::create(['user_id' => $this->parent->id, 'ability' => 'attendance.child-leave', 'granted' => true]);
    $parentHome = childLeaveHome($this->parent);
    expect($parentHome)->not->toHaveKey('leave_notes')
        ->and($parentHome['sections'])->not->toContain('dashboard.leave-notes');
});

it('shows the same count as a figure on the web dashboard, with the staff Leave requests figure untouched', function () {
    childLeaveNotesInTwoSections();

    expect(childLeaveTile($this->asha))->toBe('1')
        ->and(childLeaveTile($this->bina))->toBe('1')
        ->and(childLeaveTile(childLeavePrincipal()))->toBe('2')
        ->and(childLeaveTile(childLeavePlainTeacher()))->toBe('0');

    app(RoleAbilities::class)->forget();
    app(TeachingScope::class)->forget();
    Livewire::actingAs($this->asha)->test(Dashboard::class)
        ->assertSee('1 waiting for your answer')
        ->assertSeeHtml('href="'.route('attendance.child-leave').'"');

    // Staff leave stays its own figure: no staff leave is waiting, so 0.
    app(RoleAbilities::class)->forget();
    app(TeachingScope::class)->forget();
    $principalHtml = Livewire::actingAs(childLeavePrincipal())->test(Dashboard::class)->html();
    expect(preg_match('/data-section="dashboard\.figure-leave".*?Pending leave approvals.*?>\s*0\s*</s', $principalHtml))->toBe(1);

    // A parent's dashboard is the family one: no such figure.
    expect(childLeaveTile($this->parent))->toBeNull();
});

it('leaves the count off the app home and the web when the card is switched off, or Leave notes is not held', function () {
    sendChildLeaveNote();
    $teachers = Role::where('code', 'teacher')->firstOrFail();

    app(PermissionService::class)->set($teachers, 'dashboard.leave-notes', false);
    $home = childLeaveHome($this->asha);
    expect($home)->not->toHaveKey('leave_notes')
        ->and($home['sections'])->not->toContain('dashboard.leave-notes')
        ->and(childLeaveTile($this->asha))->toBeNull();

    app(PermissionService::class)->set($teachers, 'dashboard.leave-notes', true);
    $narrow = array_values(array_diff(Abilities::for($this->asha), ['attendance.child-leave']));
    expect(childLeaveHome($this->asha, $narrow))->not->toHaveKey('leave_notes');

    app(PermissionService::class)->set($teachers, 'attendance.child-leave', false);
    expect(childLeaveTile($this->asha))->toBeNull();
});

it('opens one note for the class teacher of its section, the principal and the child’s parent, and 404s anybody else', function () {
    $ravis = childLeaveNotesInTwoSections();
    $note = ChildLeaveRequest::query()->where('student_id', $this->tushar->id)->where('status', 'PENDING')->sole();
    // Tushar is an RTE student: the badge goes beside his name on the app too.
    $this->tushar->forceFill(['is_rte' => true])->save();

    Sanctum::actingAs($this->asha, CHILD_LEAVE_DECIDE);
    $this->getJson('/api/v1/child-leave/'.$note->id)->assertOk()
        ->assertJsonPath('data.id', $note->id)
        ->assertJsonPath('data.student.id', $this->tushar->id)
        ->assertJsonPath('data.student.is_rte', true)
        ->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('data.can_decide', true)
        ->assertJsonPath('data.can_cancel', false);
    // VI B's note is not Asha's to see.
    $this->getJson('/api/v1/child-leave/'.$ravis->id)->assertNotFound()->assertJsonPath('code', 'not_found');

    app(TeachingScope::class)->forget();
    Sanctum::actingAs(childLeavePrincipal(), CHILD_LEAVE_DECIDE);
    $this->getJson('/api/v1/child-leave/'.$note->id)->assertOk();
    $this->getJson('/api/v1/child-leave/'.$ravis->id)->assertOk()->assertJsonPath('data.can_decide', true)->assertJsonPath('data.student.is_rte', false);
    // The list carries the same flag.
    $this->getJson('/api/v1/child-leave')->assertOk()
        ->assertJsonPath('data.0.student.is_rte', fn ($v) => is_bool($v));

    app(TeachingScope::class)->forget();
    Sanctum::actingAs($this->parent, CHILD_LEAVE_ASK);
    $this->getJson('/api/v1/child-leave/'.$note->id)->assertOk()
        ->assertJsonPath('data.can_decide', false)
        ->assertJsonPath('data.can_cancel', true);
    $this->getJson('/api/v1/child-leave/'.$ravis->id)->assertNotFound();

    // Another section's teacher, a teacher of no section, another family: as if it did not exist.
    app(TeachingScope::class)->forget();
    Sanctum::actingAs($this->bina, CHILD_LEAVE_DECIDE);
    $this->getJson('/api/v1/child-leave/'.$note->id)->assertNotFound();

    app(TeachingScope::class)->forget();
    Sanctum::actingAs(childLeavePlainTeacher(), CHILD_LEAVE_DECIDE);
    $this->getJson('/api/v1/child-leave/'.$note->id)->assertNotFound();

    app(TeachingScope::class)->forget();
    Sanctum::actingAs($this->raviParent, CHILD_LEAVE_ASK);
    $this->getJson('/api/v1/child-leave/'.$note->id)->assertNotFound();

    // No such note; neither ability; and /form is still the rules.
    $this->getJson('/api/v1/child-leave/999999')->assertNotFound();
    $this->getJson('/api/v1/child-leave/form')->assertOk()->assertJsonStructure(['data' => ['statuses']]);
    Sanctum::actingAs($this->asha, ['attendance.mark']);
    $this->getJson('/api/v1/child-leave/'.$note->id)->assertForbidden();
});
