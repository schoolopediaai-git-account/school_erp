<?php

use App\Models\AcademicSession;
use App\Models\AdmissionEnquiry;
use App\Models\AdmissionEnquiryFollowUp;
use App\Models\Appointment;
use App\Models\AppointmentUpdate;
use App\Models\FrontDesk\Complaint;
use App\Models\FrontDesk\ComplaintUpdate;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Access\ViewAs;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/*
| Assigned, one item and its action (2026-12-14): the detail of an enquiry,
| parent meeting or complaint given to the member of staff signed in, and
| the one thing they do on it from the app - a follow up, "met", a note or
| status. Only their own item is found (404 otherwise); a parent or a
| parent view is 403; the rules stay in each module's service.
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

// ------------------------------------------------------------- enquiries

it('shows an enquiry given to this person with its talks and the follow up choices', function () {
    $lookups = app(LookupCatalogue::class);
    $enquiry = ($this->enquiry)(['email' => 'rakesh@example.com', 'children_count' => 2]);
    AdmissionEnquiryFollowUp::create([
        'school_id' => $this->school->id, 'admission_enquiry_id' => $enquiry->id, 'followed_on' => '2026-12-11',
        'mode_id' => $lookups->id('followup_mode', 'PHONE'), 'note' => 'First call', 'status_from' => 'NEW', 'status_to' => 'FOLLOW_UP',
        'next_follow_up_on' => '2026-12-14', 'user_id' => $this->admin->id,
    ]);
    $newer = AdmissionEnquiryFollowUp::create([
        'school_id' => $this->school->id, 'admission_enquiry_id' => $enquiry->id, 'followed_on' => '2026-12-12',
        'note' => 'Asked about the bus', 'user_id' => $this->teacher->id,
    ]);

    Sanctum::actingAs($this->teacher, []);
    $r = $this->getJson("/api/v1/assigned/enquiries/{$enquiry->id}")->assertOk();
    $listRow = $this->getJson('/api/v1/assigned')->json('data.enquiries.0');

    // Every list field, with the same values, plus the extra ones.
    foreach ($listRow as $key => $value) {
        expect($r->json("data.{$key}"))->toBe($value);
    }

    expect($r->json('data'))->toMatchArray([
        'email' => 'rakesh@example.com', 'address' => null, 'children_count' => 2,
        'source_label' => $lookups->labelFor('enquiry_source', 'NEWSPAPER'), 'reference_label' => null,
        'can_follow_up' => true,
    ])
        ->and($r->json('data.follow_ups.*.id'))->toBe([$newer->id, $newer->id - 1])
        ->and($r->json('data.follow_ups.1'))->toBe([
            'id' => $newer->id - 1, 'followed_on' => '2026-12-11', 'mode_label' => 'Phone call', 'note' => 'First call',
            'status_from_label' => 'New', 'status_to_label' => 'Follow up', 'next_follow_up_on' => '2026-12-14', 'by' => 'Asha Admin',
        ])
        ->and($r->json('data.follow_ups.0'))->toMatchArray(['mode_label' => null, 'status_from_label' => null, 'status_to_label' => null, 'by' => 'Tara Teacher'])
        ->and($r->json('options.modes.0'))->toBe(['code' => 'PHONE', 'label' => 'Phone call'])
        ->and($r->json('options.statuses'))->toBe([
            ['code' => 'FOLLOW_UP', 'label' => 'Follow up'],
            ['code' => 'REGISTRATION', 'label' => 'Registered'],
            ['code' => 'REJECTED', 'label' => 'Not joining'],
        ])
        ->and(collect($r->json('options.reject_reasons'))->firstWhere('code', 'FEES_HIGH'))->toBe(['code' => 'FEES_HIGH', 'label' => 'Fees too high', 'needs_note' => false])
        ->and(collect($r->json('options.reject_reasons'))->firstWhere('code', 'OTHER'))->toBe(['code' => 'OTHER', 'label' => 'Other', 'needs_note' => true]);
});

it('cannot follow up an admitted enquiry', function () {
    $enquiry = ($this->enquiry)(['status' => AdmissionEnquiry::ADMISSION]);

    Sanctum::actingAs($this->teacher, []);
    $this->getJson("/api/v1/assigned/enquiries/{$enquiry->id}")->assertOk()->assertJsonPath('data.can_follow_up', false);

    $this->postJson("/api/v1/assigned/enquiries/{$enquiry->id}/follow-ups", ['followed_on' => '2026-12-14', 'note' => 'x'])
        ->assertStatus(422)->assertJsonPath('message', 'This child is already admitted. There is nothing more to follow up.');
});

it('writes a follow up, moves the status and answers with the fresh enquiry', function () {
    $enquiry = ($this->enquiry)();

    Sanctum::actingAs($this->teacher, []);
    $r = $this->postJson("/api/v1/assigned/enquiries/{$enquiry->id}/follow-ups", [
        'followed_on' => '2026-12-14', 'mode_code' => 'PHONE', 'note' => 'Called the father',
        'status' => 'REGISTRATION', 'next_follow_up_on' => '2026-12-18',
    ])->assertOk();

    expect($r->json('data'))->toMatchArray([
        'id' => $enquiry->id, 'status' => 'REGISTRATION', 'status_label' => 'Registered',
        'next_follow_up_on' => '2026-12-18', 'last_talk_on' => '2026-12-14', 'note' => 'Called the father',
    ])
        ->and($r->json('data.follow_ups.0'))->toMatchArray([
            'followed_on' => '2026-12-14', 'mode_label' => 'Phone call', 'note' => 'Called the father',
            'status_from_label' => 'New', 'status_to_label' => 'Registered', 'by' => 'Tara Teacher',
        ])
        ->and($r->json('options.statuses'))->toHaveCount(3)
        ->and(AdmissionEnquiryFollowUp::where('admission_enquiry_id', $enquiry->id)->value('user_id'))->toBe($this->teacher->id);

    // The first talk on a NEW enquiry with no status chosen makes it Follow up.
    $second = ($this->enquiry)(['child_name' => 'Second']);
    $this->postJson("/api/v1/assigned/enquiries/{$second->id}/follow-ups", ['followed_on' => '2026-12-14', 'note' => 'Said hello'])
        ->assertOk()->assertJsonPath('data.status', 'FOLLOW_UP');
});

it('checks a follow up the way the Enquiries page does', function () {
    $enquiry = ($this->enquiry)();
    $url = "/api/v1/assigned/enquiries/{$enquiry->id}/follow-ups";

    Sanctum::actingAs($this->teacher, []);

    $this->postJson($url, ['followed_on' => '2026-12-14'])
        ->assertStatus(422)->assertJsonPath('errors.note.0', 'Write what was said.');

    $this->postJson($url, ['followed_on' => '2026-12-15', 'note' => 'x'])
        ->assertStatus(422)->assertJsonPath('errors.followed_on.0', 'The date cannot be in the future.');

    $this->postJson($url, ['followed_on' => '2026-12-14', 'note' => 'x', 'status' => 'ADMISSION'])
        ->assertStatus(422)->assertJsonValidationErrors(['status']);

    $this->postJson($url, ['followed_on' => '2026-12-14', 'note' => 'x', 'status' => 'REJECTED'])
        ->assertStatus(422)->assertJsonPath('errors.reject_reason_code.0', 'Choose why the family is not joining.');

    $this->postJson($url, ['followed_on' => '2026-12-14', 'note' => 'x', 'status' => 'REJECTED', 'reject_reason_code' => 'OTHER'])
        ->assertStatus(422)->assertJsonPath('errors.reject_note.0', 'Write the reason in a few words.');

    expect(AdmissionEnquiryFollowUp::where('admission_enquiry_id', $enquiry->id)->count())->toBe(0);

    // A reason that is not OTHER needs no note; a rejected enquiry has no next date.
    $this->postJson($url, ['followed_on' => '2026-12-14', 'note' => 'Too costly', 'status' => 'REJECTED', 'reject_reason_code' => 'FEES_HIGH', 'next_follow_up_on' => '2026-12-20'])
        ->assertOk()
        ->assertJsonPath('data.status', 'REJECTED')
        ->assertJsonPath('data.next_follow_up_on', null)
        ->assertJsonPath('data.follow_ups.0.note', 'Too costly — Reason: Fees too high');
});

// ---------------------------------------------------------- appointments

it('shows a meeting this person is to take, with the full reason and the parent’s mobile', function () {
    $long = str_repeat('Fees and the bus. ', 30);
    $appointment = ($this->appointment)(['reason' => $long, 'note_to_parent' => 'Please bring the receipt.']);

    Sanctum::actingAs($this->teacher, []);
    $r = $this->getJson("/api/v1/assigned/appointments/{$appointment->id}")->assertOk();
    $listRow = $this->getJson('/api/v1/assigned')->json('data.appointments.0');

    foreach ($listRow as $key => $value) {
        expect($r->json("data.{$key}"))->toBe($value);
    }

    expect($r->json('data'))->toMatchArray([
        'parent_mobile' => '9804349062', 'reason' => trim($long), 'admission_no' => $this->student->fresh()->admission_no,
        'desk_note' => 'Please bring the receipt.', 'can_mark_done' => false,
    ])
        ->and(mb_strlen($r->json('data.purpose')))->toBeLessThanOrEqual(300);

    // On its day, or after, a confirmed meeting can be marked done; a waiting one cannot.
    $today = ($this->appointment)(['confirmed_on' => '2026-12-14']);
    $past = ($this->appointment)(['confirmed_on' => '2026-12-10', 'asked_on' => '2026-12-10']);
    $waiting = ($this->appointment)(['status' => Appointment::WAITING, 'asked_on' => '2026-12-14', 'confirmed_on' => null, 'confirmed_time' => null]);

    $this->getJson("/api/v1/assigned/appointments/{$today->id}")->assertJsonPath('data.can_mark_done', true);
    $this->getJson("/api/v1/assigned/appointments/{$past->id}")->assertJsonPath('data.can_mark_done', true);
    $this->getJson("/api/v1/assigned/appointments/{$waiting->id}")->assertJsonPath('data.can_mark_done', false);
});

it('lets the member of staff who meets the parent mark the meeting done, without the desk’s permission', function () {
    $appointment = ($this->appointment)(['confirmed_on' => '2026-12-14']);

    Sanctum::actingAs($this->teacher, []);
    $this->postJson("/api/v1/assigned/appointments/{$appointment->id}/done", ['note' => 'Talked about the bus.'])
        ->assertOk()
        ->assertJsonPath('data.id', $appointment->id)
        ->assertJsonPath('data.status', 'done')
        ->assertJsonPath('data.status_label', 'Done')
        ->assertJsonPath('data.can_mark_done', false);

    $update = AppointmentUpdate::where('appointment_id', $appointment->id)->latest('id')->first();
    expect($appointment->fresh()->decided_by)->toBe($this->teacher->id)
        ->and($update->status_to)->toBe('done')
        ->and($update->note)->toBe('Talked about the bus.')
        ->and($update->user_name)->toBe('Tara Teacher');

    // A second press: already done.
    $this->postJson("/api/v1/assigned/appointments/{$appointment->id}/done")
        ->assertStatus(422)->assertJsonPath('errors.status.0', 'Already marked done by Tara Teacher.');
});

it('refuses to mark a meeting done before its day or before a time is confirmed', function () {
    $tomorrow = ($this->appointment)();
    $waiting = ($this->appointment)(['status' => Appointment::WAITING, 'asked_on' => '2026-12-14', 'confirmed_on' => null, 'confirmed_time' => null]);

    Sanctum::actingAs($this->teacher, []);
    $this->postJson("/api/v1/assigned/appointments/{$tomorrow->id}/done")
        ->assertStatus(422)->assertJsonPath('errors.status.0', 'This appointment is on 15/12/2026. Mark it on that day or after.');
    $this->postJson("/api/v1/assigned/appointments/{$waiting->id}/done")
        ->assertStatus(422)->assertJsonPath('errors.status.0', 'Confirm a time before marking it done.');
    $this->postJson("/api/v1/assigned/appointments/{$tomorrow->id}/done", ['note' => str_repeat('a', 2001)])
        ->assertStatus(422)->assertJsonValidationErrors(['note']);

    expect($tomorrow->fresh()->status)->toBe('confirmed')
        ->and($waiting->fresh()->status)->toBe('waiting');
});

// ------------------------------------------------------------ complaints

it('shows a complaint given to this person with its history and the statuses they may choose', function () {
    $lookups = app(LookupCatalogue::class);
    $complaint = ($this->complaint)(['mobile' => '9810012345', 'source_id' => $lookups->id('complaint_source', 'PHONE'), 'description' => str_repeat('Late bus. ', 50)]);
    $first = ComplaintUpdate::create(['school_id' => $this->school->id, 'complaint_id' => $complaint->id, 'note' => 'Written down.', 'status_from' => null, 'status_to' => 'OPEN', 'user_id' => $this->desk->id, 'user_name' => 'Rina Pal', 'created_at' => '2026-12-13 10:30:00']);
    $second = ComplaintUpdate::create(['school_id' => $this->school->id, 'complaint_id' => $complaint->id, 'note' => 'Given to Tara K.', 'status_from' => 'OPEN', 'status_to' => 'OPEN', 'user_id' => $this->desk->id, 'user_name' => 'Rina Pal', 'created_at' => '2026-12-13 10:31:00']);

    Sanctum::actingAs($this->teacher, []);
    $r = $this->getJson("/api/v1/assigned/complaints/{$complaint->id}")->assertOk();
    $listRow = $this->getJson('/api/v1/assigned')->json('data.complaints.0');

    foreach ($listRow as $key => $value) {
        if ($key !== 'description') {
            expect($r->json("data.{$key}"))->toBe($value);
        }
    }

    expect($r->json('data'))->toMatchArray([
        'description' => str_repeat('Late bus. ', 50), 'complainant_mobile' => '9810012345', 'source_label' => 'Phone',
        'can_update' => true, 'can_resolve' => true,
    ])
        ->and($r->json('data.updates.*.id'))->toBe([$second->id, $first->id])
        ->and($r->json('data.updates.1'))->toBe([
            'id' => $first->id, 'at' => '2026-12-13 10:30', 'by' => 'Rina Pal', 'note' => 'Written down.',
            'status_from_label' => null, 'status_to_label' => 'Open',
        ])
        ->and($r->json('options.statuses.*.code'))->toBe(['IN_PROGRESS', 'RESOLVED', 'CLOSED'])
        ->and($r->json('options.statuses.0.label'))->toBe('Being worked on');
});

it('writes a note and moves the status of a complaint, answering with the fresh complaint', function () {
    $complaint = ($this->complaint)();
    $url = "/api/v1/assigned/complaints/{$complaint->id}/updates";

    Sanctum::actingAs($this->teacher, []);

    $this->postJson($url, ['note' => 'Spoke to the driver.', 'status' => 'IN_PROGRESS', 'seen_status' => 'OPEN'])
        ->assertOk()
        ->assertJsonPath('data.status', 'IN_PROGRESS')
        ->assertJsonPath('data.updates.0.note', 'Spoke to the driver.')
        ->assertJsonPath('data.updates.0.by', 'Tara Teacher')
        ->assertJsonPath('data.updates.0.status_from_label', 'Open')
        ->assertJsonPath('data.updates.0.status_to_label', 'Being worked on')
        ->assertJsonPath('options.statuses.*.code', ['OPEN', 'RESOLVED', 'CLOSED']);

    // Solved needs what was done.
    $this->postJson($url, ['status' => 'RESOLVED', 'seen_status' => 'IN_PROGRESS'])
        ->assertStatus(422)->assertJsonPath('errors.resolution.0', 'Write what was done to solve it.');

    // Closed without a fix needs a note.
    $this->postJson($url, ['status' => 'CLOSED', 'seen_status' => 'IN_PROGRESS'])
        ->assertStatus(422)->assertJsonPath('errors.note.0', 'Write why it is being closed without a fix.');

    // A note alone, with nothing in it.
    $this->postJson($url, ['seen_status' => 'IN_PROGRESS'])
        ->assertStatus(422)->assertJsonPath('errors.note.0', 'Write a note, or choose a new status.');

    // seen_status is needed, and must still hold.
    $this->postJson($url, ['note' => 'x'])->assertStatus(422)->assertJsonValidationErrors(['seen_status']);
    $this->postJson($url, ['note' => 'x', 'seen_status' => 'OPEN'])
        ->assertStatus(422)->assertJsonPath('message', 'Somebody else changed this complaint just now. It is now Being worked on. Look again before you save.');

    $this->postJson($url, ['status' => 'RESOLVED', 'resolution' => 'New driver from Monday.', 'seen_status' => 'IN_PROGRESS'])
        ->assertOk()
        ->assertJsonPath('data.status', 'RESOLVED')
        ->assertJsonPath('data.updates.0.note', 'New driver from Monday.');

    expect($complaint->fresh()->resolution)->toBe('New driver from Monday.')
        ->and(ComplaintUpdate::where('complaint_id', $complaint->id)->count())->toBe(2);
});

// ---------------------------------------------------------------- access

it('finds only this person’s own items: anybody else’s is 404', function () {
    $enquiry = ($this->enquiry)(['assigned_staff_id' => $this->bina->id]);
    $appointment = ($this->appointment)(['meet_staff_id' => $this->bina->id, 'confirmed_on' => '2026-12-14']);
    $complaint = ($this->complaint)(['assigned_staff_id' => $this->bina->id]);

    // The admin sees them all on the web, but here only their own work counts.
    foreach ([$this->teacher, $this->admin, $this->noStaff] as $user) {
        Sanctum::actingAs($user, []);
        $this->getJson("/api/v1/assigned/enquiries/{$enquiry->id}")->assertNotFound();
        $this->postJson("/api/v1/assigned/enquiries/{$enquiry->id}/follow-ups", ['followed_on' => '2026-12-14', 'note' => 'x'])->assertNotFound();
        $this->getJson("/api/v1/assigned/appointments/{$appointment->id}")->assertNotFound();
        $this->postJson("/api/v1/assigned/appointments/{$appointment->id}/done")->assertNotFound();
        $this->getJson("/api/v1/assigned/complaints/{$complaint->id}")->assertNotFound();
        $this->postJson("/api/v1/assigned/complaints/{$complaint->id}/updates", ['note' => 'x', 'seen_status' => 'OPEN'])->assertNotFound();
    }

    $this->getJson('/api/v1/assigned/enquiries/999999')->assertNotFound();

    expect(AdmissionEnquiryFollowUp::count())->toBe(0)
        ->and($appointment->fresh()->status)->toBe('confirmed')
        ->and(ComplaintUpdate::where('complaint_id', $complaint->id)->count())->toBe(0);
});

it('refuses a parent, and a member of staff in parent view', function () {
    $enquiry = ($this->enquiry)();
    $appointment = ($this->appointment)(['confirmed_on' => '2026-12-14']);
    $complaint = ($this->complaint)();

    $calls = fn (array $headers = []) => [
        $this->getJson("/api/v1/assigned/enquiries/{$enquiry->id}", $headers),
        $this->postJson("/api/v1/assigned/enquiries/{$enquiry->id}/follow-ups", ['followed_on' => '2026-12-14', 'note' => 'x'], $headers),
        $this->getJson("/api/v1/assigned/appointments/{$appointment->id}", $headers),
        $this->postJson("/api/v1/assigned/appointments/{$appointment->id}/done", [], $headers),
        $this->getJson("/api/v1/assigned/complaints/{$complaint->id}", $headers),
        $this->postJson("/api/v1/assigned/complaints/{$complaint->id}/updates", ['note' => 'x', 'seen_status' => 'OPEN'], $headers),
    ];

    Sanctum::actingAs($this->parent, []);
    foreach ($calls() as $response) {
        $response->assertForbidden();
    }

    // Tara is also the child's mother on the parents' list: in parent view she is a parent.
    $this->student->fresh()->family->father->update(['user_id' => null]);
    $this->student->fresh()->family->mother->update(['user_id' => $this->teacher->id]);
    app(TeachingScope::class)->forget();

    Sanctum::actingAs($this->teacher, []);
    foreach ($calls([ViewAs::HEADER => ViewAs::PARENT]) as $response) {
        $response->assertForbidden();
    }

    // And as staff, the same login is let in.
    $this->getJson("/api/v1/assigned/enquiries/{$enquiry->id}", [ViewAs::HEADER => ViewAs::STAFF])->assertOk();

    expect(AdmissionEnquiryFollowUp::count())->toBe(0)
        ->and($appointment->fresh()->status)->toBe('confirmed')
        ->and(ComplaintUpdate::where('complaint_id', $complaint->id)->count())->toBe(0);
});
