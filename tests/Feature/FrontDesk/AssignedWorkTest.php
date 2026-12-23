<?php

use App\Models\AcademicSession;
use App\Models\AdmissionEnquiry;
use App\Models\AdmissionEnquiryFollowUp;
use App\Models\Appointment;
use App\Models\FrontDesk\Complaint;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Notifications\AppAlert;
use App\Services\EnquiryService;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Push\Notify;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/*
| Assigned (owner, 2026-12-14): the enquiries, parent meetings and complaints
| given to the member of staff signed in - GET /api/v1/assigned, from
| AssignedWorkService. The web ERP has no page of its own for it.
|
| Monday 14 December 2026, 10:00 in Kolkata.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-14 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $role = fn (string $code) => Role::where('code', $code)->value('id');
    $this->admin = User::factory()->create(['name' => 'Asha Admin', 'role_id' => $role('admin')]);
    $this->teacher = User::factory()->create(['name' => 'Tara Teacher', 'role_id' => $role('teacher')]);
    $this->desk = User::factory()->create(['name' => 'Rina Pal', 'role_id' => $role('receptionist')]);
    $this->other = User::factory()->create(['name' => 'Bina Roy', 'role_id' => $role('teacher')]);
    $this->noStaff = User::factory()->create(['name' => 'No Staff', 'role_id' => $role('teacher')]);

    $staff = fn (User $user, string $first) => Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'K',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'user_id' => $user->id,
    ]);
    $this->tara = $staff($this->teacher, 'Tara');
    $this->rina = $staff($this->desk, 'Rina');
    $this->bina = $staff($this->other, 'Bina');

    $this->student = app(StudentService::class)->admit([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Meera', 'last_name' => 'Das', 'dob' => '2014-06-11', 'gender' => 'F',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'mother_name' => 'Sunita Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $this->admin->id);

    $this->parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => $role('parent')]);
    $this->student->fresh()->family->father->update(['user_id' => $this->parent->id]);

    $lookups = app(LookupCatalogue::class);

    $this->enquiry = fn (array $more = []) => AdmissionEnquiry::create(array_merge([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'child_name' => 'Aarav Sharma', 'guardian_name' => 'Rakesh Sharma', 'mobile' => '9810012345',
        'school_class_id' => $this->six->id, 'note' => 'Asked about fees.',
        'enquired_on' => '2026-12-10', 'next_follow_up_on' => '2026-12-14',
        'assigned_staff_id' => $this->tara->id, 'source_id' => $lookups->id('enquiry_source', 'NEWSPAPER'),
        'status' => AdmissionEnquiry::NEW,
    ], $more));

    $this->appointment = fn (array $more = []) => Appointment::create(array_merge([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'guardian_id' => $this->student->fresh()->family->father->id,
        'meet_with_id' => $lookups->id('appointment_with', 'PRINCIPAL'),
        'asked_on' => '2026-12-15', 'reason' => 'Fees', 'status' => Appointment::CONFIRMED,
        'confirmed_on' => '2026-12-15', 'confirmed_time' => '10:30:00', 'meet_staff_id' => $this->tara->id,
        'source' => Appointment::SOURCE_DESK,
    ], $more));

    $this->complaint = fn (array $more = []) => Complaint::forceCreate(array_merge([
        'school_id' => $this->school->id, 'complainant_type' => Complaint::OTHER,
        'complainant_name' => 'Ravi Kumar', 'type_id' => $lookups->id('complaint_type', 'TRANSPORT'),
        'description' => 'Bus came late.', 'complained_on' => '2026-12-13',
        'assigned_staff_id' => $this->tara->id, 'status' => Complaint::OPEN,
    ], $more));
});

it('lists the open work given to this member of staff, in the agreed shape', function () {
    $today = ($this->enquiry)();
    AdmissionEnquiryFollowUp::create([
        'school_id' => $this->school->id, 'admission_enquiry_id' => $today->id, 'followed_on' => '2026-12-12',
        'note' => 'Asked about the bus', 'user_id' => $this->admin->id, 'created_at' => now(),
    ]);
    $appointment = ($this->appointment)();
    $complaint = ($this->complaint)();

    Sanctum::actingAs($this->teacher, []);
    $response = $this->getJson('/api/v1/assigned')->assertOk();

    expect($response->json('data.enquiries'))->toBe([[
        'id' => $today->id, 'child_name' => 'Aarav Sharma', 'guardian_name' => 'Rakesh Sharma', 'mobile' => '9810012345',
        'class_name' => 'Class VI', 'status' => 'NEW', 'status_label' => 'New',
        'enquired_on' => '2026-12-10', 'next_follow_up_on' => '2026-12-14', 'due' => 'today',
        'last_talk_on' => '2026-12-12', 'note' => 'Asked about the bus',
    ]])
        ->and($response->json('data.appointments'))->toBe([[
            'id' => $appointment->id, 'parent_name' => 'Subodh Das', 'student_name' => 'Meera Das', 'class_label' => $response->json('data.appointments.0.class_label'),
            'date' => '2026-12-15', 'time' => '10:30', 'status' => 'confirmed', 'status_label' => 'Confirmed',
            'purpose' => 'Fees', 'is_today' => false,
        ]])
        ->and($response->json('data.appointments.0.class_label'))->toContain('VI')
        ->and($response->json('data.complaints'))->toBe([[
            'id' => $complaint->id, 'complainant_name' => 'Ravi Kumar', 'type_label' => $response->json('data.complaints.0.type_label'),
            'status' => 'OPEN', 'status_label' => 'Open', 'complained_on' => '2026-12-13', 'description' => 'Bus came late.',
        ]])
        ->and($response->json('data.complaints.0.type_label'))->toBeString()
        ->and($response->json('meta'))->toBe(['counts' => ['enquiries' => 1, 'appointments' => 1, 'complaints' => 1], 'total' => 3]);
});

it('shows only this person’s open items, today and later, in the agreed order', function () {
    // Enquiries: late first, then today, later, no date last; closed and others' left out.
    $later = ($this->enquiry)(['next_follow_up_on' => '2026-12-20', 'child_name' => 'Later']);
    $none = ($this->enquiry)(['next_follow_up_on' => null, 'child_name' => 'None']);
    $late = ($this->enquiry)(['next_follow_up_on' => '2026-12-01', 'enquired_on' => '2026-11-30', 'child_name' => 'Late', 'note' => null]);
    $today = ($this->enquiry)(['child_name' => 'Today']);
    ($this->enquiry)(['status' => AdmissionEnquiry::REJECTED, 'child_name' => 'Rejected']);
    ($this->enquiry)(['status' => AdmissionEnquiry::ADMISSION, 'child_name' => 'Admitted']);
    ($this->enquiry)(['assigned_staff_id' => $this->bina->id, 'child_name' => 'Bina’s']);

    // Appointments: waiting (asked for today, no time) and confirmed; past, done and others' left out.
    $tomorrow = ($this->appointment)(['confirmed_on' => '2026-12-15', 'confirmed_time' => '09:00:00']);
    $waiting = ($this->appointment)(['status' => Appointment::WAITING, 'asked_on' => '2026-12-14', 'confirmed_on' => null, 'confirmed_time' => null]);
    ($this->appointment)(['confirmed_on' => '2026-12-13', 'asked_on' => '2026-12-13']);
    ($this->appointment)(['status' => Appointment::DONE]);
    ($this->appointment)(['meet_staff_id' => $this->bina->id]);

    // Complaints: open and being worked on, newest first; solved and others' left out.
    $older = ($this->complaint)(['complained_on' => '2026-12-01', 'status' => Complaint::IN_PROGRESS]);
    $newer = ($this->complaint)(['complained_on' => '2026-12-12', 'description' => str_repeat('a', 400)]);
    ($this->complaint)(['status' => Complaint::RESOLVED]);
    ($this->complaint)(['assigned_staff_id' => $this->bina->id]);

    Sanctum::actingAs($this->teacher, []);
    $r = $this->getJson('/api/v1/assigned?tab=complaints')->assertOk();

    expect($r->json('data.enquiries.*.id'))->toBe([$late->id, $today->id, $later->id, $none->id])
        ->and($r->json('data.enquiries.*.due'))->toBe(['late', 'today', null, null])
        ->and($r->json('data.enquiries.0.note'))->toBeNull()
        ->and($r->json('data.enquiries.0.last_talk_on'))->toBeNull()
        ->and($r->json('data.appointments.*.id'))->toBe([$waiting->id, $tomorrow->id])
        ->and($r->json('data.appointments.0'))->toMatchArray(['time' => null, 'status' => 'waiting', 'status_label' => 'Waiting', 'is_today' => true])
        ->and($r->json('data.complaints.*.id'))->toBe([$newer->id, $older->id])
        ->and($r->json('data.complaints.1.status_label'))->toBe('Being worked on')
        ->and(mb_strlen($r->json('data.complaints.0.description')))->toBeLessThanOrEqual(300)
        ->and($r->json('meta.total'))->toBe(8);
});

it('refuses a parent and gives empty lists to a login without a staff record', function () {
    ($this->enquiry)();

    Sanctum::actingAs($this->parent, []);
    $this->getJson('/api/v1/assigned')->assertForbidden();

    Sanctum::actingAs($this->noStaff, []);
    $this->getJson('/api/v1/assigned')->assertOk()->assertExactJson([
        'data' => ['enquiries' => [], 'appointments' => [], 'complaints' => []],
        'meta' => ['counts' => ['enquiries' => 0, 'appointments' => 0, 'complaints' => 0], 'total' => 0],
    ]);

});

it('marks the notifications about given work read only when the screen says it was opened, and keeps them off the Notifications list', function () {
    foreach (['admissions.enquiries.assigned', 'admissions.enquiries.due', 'complaint.assigned', 'appointment.meeting', 'notice.published'] as $kind) {
        Notify::make($kind)->title($kind)->body('x')->bellOnly()->send($this->teacher);
    }

    Sanctum::actingAs($this->teacher, []);

    $list = $this->getJson('/api/v1/notifications')->assertOk();
    expect($list->json('data.*.kind'))->toBe(['notice.published'])
        ->and($list->json('meta.total'))->toBe(1)
        ->and($list->json('meta.unread'))->toBe(1)
        ->and($this->teacher->unreadNotifications()->count())->toBe(5);

    // Reading the lists (the Home tile, every minute) marks nothing.
    $this->getJson('/api/v1/assigned')->assertOk();
    expect($this->teacher->unreadNotifications()->count())->toBe(5);

    $this->postJson('/api/v1/assigned/seen')->assertOk()->assertJsonPath('message', 'Marked as read.');

    expect($this->teacher->unreadNotifications()->count())->toBe(1)
        ->and($this->teacher->unreadNotifications()->first()->data['kind'])->toBe('notice.published');
});

it('pushes an enquiry given to somebody to the Assigned screen on its Enquiries tab', function () {
    Notification::fake();

    app(EnquiryService::class)->save(null, [
        'child_name' => 'Aarav Sharma', 'guardian_name' => 'Rakesh Sharma', 'mobile' => '9810012345',
        'email' => null, 'address' => null, 'school_class_id' => $this->six->id, 'children_count' => 1,
        'note' => null, 'enquired_on' => '2026-12-14', 'next_follow_up_on' => null,
        'assigned_staff_id' => $this->tara->id, 'source_code' => 'NEWSPAPER', 'reference_code' => null,
        'academic_session_id' => $this->session->id,
    ], $this->admin->id);

    Notification::assertSentTo($this->teacher, AppAlert::class, function (AppAlert $n) {
        $push = $n->toFcm($this->teacher);
        $bell = $n->toDatabase($this->teacher);

        return $push['route'] === '/assigned' && $push['type'] === 'admissions.enquiries.assigned'
            && $push['extra']['tab'] === 'enquiries' && ! isset($push['extra']['category'])
            && str_contains((string) $bell['url'], '/admissions/enquiries?assigned=');
    });
});
