<?php

use App\Livewire\Dashboard;
use App\Models\AcademicSession;
use App\Models\Appointment;
use App\Models\AppointmentUpdate;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserAbility;
use App\Models\Visitor;
use App\Notifications\AppointmentCancelled;
use App\Notifications\AppointmentDecided;
use App\Notifications\AppointmentMeetingAssigned;
use App\Notifications\AppointmentReminder;
use App\Notifications\AppointmentRequested;
use App\Services\AppointmentService;
use App\Services\Chatbot\ChatbotService;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use App\Support\Dashboard\DashboardSections;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Parent appointments (docs/design/appointments-plan.md): a parent asks from
| the app, whoever holds frontdesk.appointments is told and answers - from
| the staff app or the Appointments page - and the parent is told. Every rule
| is AppointmentService's; /api/v1 repeats none of them.
|
| Wednesday 11 November 2026, 09:00 in Kolkata. Sunday is the 15th.
*/

const APPOINTMENT_ASK = ['appointments.child'];
const APPOINTMENT_DESK = ['frontdesk.appointments', 'frontdesk.appointments:add', 'frontdesk.appointments:edit'];

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-11 09:00:00'));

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
    $this->desk = User::factory()->create(['name' => 'Rina Pal', 'role_id' => $role('receptionist')]);
    $this->desk2 = User::factory()->create(['name' => 'Mohan Lal', 'role_id' => $role('receptionist')]);
    $this->teacher = User::factory()->create(['name' => 'Tara Teacher', 'role_id' => $role('teacher')]);
    $this->accountant = User::factory()->create(['name' => 'Arun Accounts', 'role_id' => $role('accountant')]);

    $child = fn (array $overrides = []) => app(StudentService::class)->admit(array_merge([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2014-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $overrides), $this->admin->id);

    $this->tushar = $child();
    $this->ravi = $child([
        'first_name' => 'Ravi', 'last_name' => 'Sen', 'father_name' => 'Ravi Sen Sr', 'father_mobile' => '9830000002',
        'mother_name' => 'Rita Sen', 'emergency_name' => 'Ravi Sen Sr', 'emergency_mobile' => '9830000002',
    ]);

    $this->parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => $role('parent')]);
    $this->tushar->fresh()->family->father->update(['user_id' => $this->parent->id]);
    $this->raviParent = User::factory()->create(['name' => 'Ravi Sen Sr', 'role_id' => $role('parent')]);
    $this->ravi->fresh()->family->father->update(['user_id' => $this->raviParent->id]);

    $lookups = app(LookupCatalogue::class);
    $this->principal = $lookups->id('appointment_with', 'PRINCIPAL');
    $this->accounts = $lookups->id('appointment_with', 'ACCOUNTS');
    $this->slot = $lookups->id('appointment_slot', 'S10_11');

    app(ParentScope::class)->forget();
    app(TeachingScope::class)->forget();
    app(RoleAbilities::class)->forget();
});

/** A request sent the way the app sends it. */
function askAppointment(array $overrides = []): Appointment
{
    Sanctum::actingAs(test()->parent, APPOINTMENT_ASK);

    $id = test()->postJson('/api/v1/appointments', array_merge([
        'student_id' => test()->tushar->id, 'meet_with_id' => test()->principal, 'slot_id' => test()->slot,
        'asked_on' => '2026-11-13', 'reason' => 'About his maths marks.',
    ], $overrides))->assertCreated()->json('data.id');

    return Appointment::findOrFail($id);
}

function appointmentService(): AppointmentService
{
    app(ParentScope::class)->forget();
    app(RoleAbilities::class)->forget();

    return app(AppointmentService::class);
}

// ---------------------------------------------------------------- a parent

it('builds the form from the lists, the parent’s own children and the open days', function () {
    Holiday::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'date' => '2026-11-14', 'name' => 'Children’s Day', 'applies_to' => Holiday::APPLIES_STUDENTS]);
    Sanctum::actingAs($this->parent, APPOINTMENT_ASK);

    $data = $this->getJson('/api/v1/appointments/options')->assertOk()->json('data');

    expect(collect($data['children'])->pluck('name')->all())->toBe(['Tushar Das'])
        ->and(collect($data['meet_with'])->pluck('code')->all())->toBe(['FRONT_OFFICE', 'ACCOUNTS', 'PRINCIPAL'])
        ->and(collect($data['meet_with'])->firstWhere('code', 'PRINCIPAL')['id'])->toBe($this->principal)
        ->and(collect($data['slots'])->pluck('name')->all())->toBe(['9–10', '10–11', '11–12', '12–1', '2–3'])
        ->and($data['min_date'])->toBe('2026-11-11')
        ->and($data['max_date'])->toBe('2026-11-25')
        ->and($data['closed_dates'])->toBe(['2026-11-14', '2026-11-15', '2026-11-22'])
        ->and($data['max_reason_length'])->toBe(500);
});

it('takes a request for the parent’s own child and tells everybody holding the Appointments page', function () {
    Sanctum::actingAs($this->parent, APPOINTMENT_ASK);

    $response = $this->postJson('/api/v1/appointments', [
        'student_id' => $this->tushar->id, 'meet_with' => 'PRINCIPAL', 'slot' => 'S10_11',
        'asked_on' => '2026-11-13', 'reason' => 'About his maths marks.',
    ])->assertCreated()->assertJsonPath('message', 'Request sent. The school will confirm the time.');

    $id = $response->json('data.id');
    expect($response->json('data'))->toMatchArray([
        'status' => 'waiting', 'status_label' => 'Waiting', 'asked_on' => '2026-11-13', 'day' => '2026-11-13',
        'time_label' => '10–11', 'source' => 'app', 'class_label' => 'VI / A', 'asked_by' => 'Subodh Das',
        'can_cancel' => true, 'can_act' => false,
    ])->and($response->json('data.meet_with.code'))->toBe('PRINCIPAL')
        ->and($response->json('data'))->not->toHaveKey('history');

    $appointment = Appointment::findOrFail($id);
    expect($appointment->updates()->count())->toBe(1)
        ->and($appointment->updates()->first()->status_to)->toBe('waiting');

    // The receptionists and the admin - by ability; never the teacher, the
    // accountant or the parent.
    foreach ([$this->desk, $this->desk2, $this->admin] as $user) {
        $notice = $user->notifications()->sole();
        expect($notice->type)->toBe(AppointmentRequested::class)
            ->and($notice->data['kind'])->toBe('appointment.requested')
            ->and($notice->data['url'])->toBe('/front-desk/appointments?appointment='.$id)
            ->and($notice->data['title'])->toBe('Appointment asked for Tushar Das');
    }

    foreach ([$this->teacher, $this->accountant, $this->parent] as $user) {
        expect($user->notifications()->count())->toBe(0);
    }
});

it('tells whoever the school gave the page to, and not a blocked login', function () {
    UserAbility::create(['user_id' => $this->accountant->id, 'ability' => 'frontdesk.appointments', 'granted' => true]);
    UserAbility::create(['user_id' => $this->desk2->id, 'ability' => 'frontdesk.appointments', 'granted' => false]);
    $this->desk->forceFill(['blocked_at' => now()])->save();

    askAppointment();

    expect($this->accountant->notifications()->count())->toBe(1)
        ->and($this->desk2->notifications()->count())->toBe(0)
        ->and($this->desk->notifications()->count())->toBe(0)
        ->and($this->admin->notifications()->count())->toBe(1);
});

it('keeps the reason off the lock screen', function () {
    $appointment = askAppointment();
    $push = (new AppointmentRequested($appointment->load(['student', 'meetWith', 'slot'])))->toFcm($this->desk);

    expect($push)->toMatchArray([
        'title' => 'New appointment request',
        'body' => 'Tushar’s parent asked to meet Principal on 13/11/2026.',
        'route' => '/more/appointments', 'type' => 'appointment.requested', 'id' => (string) $appointment->id,
    ])->and(json_encode($push))->not->toContain('maths')->not->toContain('Das');
});

it('refuses somebody else’s child, and a token without the ability', function () {
    Sanctum::actingAs($this->parent, APPOINTMENT_ASK);

    $this->postJson('/api/v1/appointments', [
        'student_id' => $this->ravi->id, 'meet_with_id' => $this->principal, 'slot_id' => $this->slot,
        'asked_on' => '2026-11-13', 'reason' => 'x',
    ])->assertForbidden();

    Sanctum::actingAs($this->parent, ['students.view']);
    $this->getJson('/api/v1/appointments')->assertForbidden();
    $this->postJson('/api/v1/appointments', ['student_id' => $this->tushar->id])->assertForbidden();

    expect(Appointment::count())->toBe(0);
});

it('refuses a closed day, a past day, a day too far ahead and a missing reason', function () {
    Holiday::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'date' => '2026-11-16', 'name' => 'Staff training', 'applies_to' => Holiday::APPLIES_STAFF]);
    Sanctum::actingAs($this->parent, APPOINTMENT_ASK);
    $ask = fn (array $data) => $this->postJson('/api/v1/appointments', $data + [
        'student_id' => $this->tushar->id, 'meet_with_id' => $this->principal, 'slot_id' => $this->slot, 'reason' => 'Fees',
    ]);

    $ask(['asked_on' => '2026-11-15'])->assertStatus(422)->assertJsonPath('errors.asked_on.0', 'The school is closed on 15/11/2026. Choose another day.');
    $ask(['asked_on' => '2026-11-16'])->assertStatus(422);
    $ask(['asked_on' => '2026-11-10'])->assertStatus(422)->assertJsonPath('errors.asked_on.0', 'Choose today or a later day.');
    $ask(['asked_on' => '2026-11-26'])->assertStatus(422);
    $ask(['asked_on' => '2026-02-30'])->assertStatus(422);
    $this->postJson('/api/v1/appointments', ['student_id' => $this->tushar->id, 'meet_with_id' => $this->principal, 'slot_id' => $this->slot, 'asked_on' => '2026-11-13'])->assertStatus(422);
    // A value switched off on Settings -> Lists is not offered, nor taken.
    $ask(['asked_on' => '2026-11-13', 'meet_with_id' => 999999])->assertStatus(422);

    $ask(['asked_on' => '2026-11-25'])->assertCreated();
    $ask(['asked_on' => '2026-11-11'])->assertCreated();
    expect(Appointment::count())->toBe(2);
});

it('holds one open request per day per person to meet, for the whole family', function () {
    $first = askAppointment();

    Sanctum::actingAs($this->parent, APPOINTMENT_ASK);
    $base = ['student_id' => $this->tushar->id, 'slot_id' => $this->slot, 'asked_on' => '2026-11-13', 'reason' => 'Again'];

    $this->postJson('/api/v1/appointments', $base + ['meet_with_id' => $this->principal])
        ->assertStatus(422)->assertJsonPath('errors.asked_on.0', 'You already have an appointment to meet Principal on 13/11/2026.');
    $this->postJson('/api/v1/appointments', $base + ['meet_with_id' => $this->accounts])->assertCreated();

    // Cancelled, the day is free again.
    $this->postJson('/api/v1/appointments/'.$first->id.'/cancel')->assertOk();
    $this->postJson('/api/v1/appointments', $base + ['meet_with_id' => $this->principal])->assertCreated();
});

it('lets the parent cancel, tells the desk, and refuses a second cancel and other families', function () {
    $appointment = askAppointment();

    Sanctum::actingAs($this->raviParent, APPOINTMENT_ASK);
    $this->postJson('/api/v1/appointments/'.$appointment->id.'/cancel')->assertForbidden();

    Sanctum::actingAs($this->parent, APPOINTMENT_ASK);
    $this->postJson('/api/v1/appointments/'.$appointment->id.'/cancel', ['note' => 'He is better now.'])
        ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.can_cancel', false);

    $this->postJson('/api/v1/appointments/'.$appointment->id.'/cancel')
        ->assertStatus(422)->assertJsonPath('errors.status.0', 'Already cancelled by Subodh Das.');

    $last = $appointment->updates()->get()->last();
    expect($last->status_from)->toBe('waiting')->and($last->status_to)->toBe('cancelled')->and($last->note)->toBe('He is better now.')
        ->and($this->desk->notifications()->where('type', AppointmentCancelled::class)->count())->toBe(1);
});

it('shows a parent only their own children’s appointments, and the next confirmed one', function () {
    $mine = askAppointment();
    Sanctum::actingAs($this->raviParent, APPOINTMENT_ASK);
    $this->postJson('/api/v1/appointments', [
        'student_id' => $this->ravi->id, 'meet_with_id' => $this->principal, 'slot_id' => $this->slot,
        'asked_on' => '2026-11-13', 'reason' => 'Bus',
    ])->assertCreated();

    Sanctum::actingAs($this->parent, APPOINTMENT_ASK);
    expect($this->getJson('/api/v1/appointments')->assertOk()->json('data.*.id'))->toBe([$mine->id]);

    expect(appointmentService()->nextForParent($this->parent))->toBeNull();
    appointmentService()->confirm($this->desk, $mine, ['confirmed_on' => '2026-11-13', 'confirmed_time' => '10:15']);
    expect(appointmentService()->nextForParent($this->parent)?->id)->toBe($mine->id)
        ->and(appointmentService()->nextForParent($this->raviParent))->toBeNull();
});

// ---------------------------------------------------------------- the desk

it('shows the desk every appointment, and nobody without the page', function () {
    askAppointment();
    askAppointment(['meet_with_id' => $this->accounts]);

    Sanctum::actingAs($this->desk, APPOINTMENT_DESK);
    $list = $this->getJson('/api/v1/frontdesk/appointments')->assertOk();
    expect($list->json('data'))->toHaveCount(2)
        ->and($list->json('counts'))->toBe(['waiting' => 2, 'today' => 0])
        ->and($list->json('data.0.history'))->toHaveCount(1)
        ->and($list->json('data.0.can_act'))->toBeTrue();

    expect($this->getJson('/api/v1/frontdesk/appointments?meet_with=ACCOUNTS')->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/frontdesk/appointments?status=confirmed')->json('data'))->toHaveCount(0)
        ->and($this->getJson('/api/v1/frontdesk/appointments?q=tushar')->json('data'))->toHaveCount(2)
        ->and($this->getJson('/api/v1/frontdesk/appointments?from=2026-11-14')->json('data'))->toHaveCount(0);

    Sanctum::actingAs($this->teacher, ['students.view']);
    $this->getJson('/api/v1/frontdesk/appointments')->assertForbidden();
    $this->postJson('/api/v1/frontdesk/appointments/1/confirm', ['confirmed_on' => '2026-11-13', 'confirmed_time' => '10:00'])->assertForbidden();

    // View without Edit reads, but cannot act.
    Sanctum::actingAs($this->desk, ['frontdesk.appointments']);
    $id = Appointment::query()->value('id');
    $this->getJson('/api/v1/frontdesk/appointments/'.$id)->assertOk();
    $this->postJson('/api/v1/frontdesk/appointments/'.$id.'/confirm', ['confirmed_on' => '2026-11-13', 'confirmed_time' => '10:00'])->assertForbidden();

    expect(appointmentService()->staffQuery($this->teacher)->count())->toBe(0)
        ->and(appointmentService()->staffQuery($this->parent)->count())->toBe(0)
        ->and(appointmentService()->counts($this->teacher))->toBe(['waiting' => 0, 'today' => 0]);
});

it('lists and counts only the appointments of the session picked in the top bar', function () {
    askAppointment();

    $this->actingAs($this->desk);
    app(SchoolContext::class)->forget();
    expect(appointmentService()->staffQuery($this->desk)->count())->toBe(1)
        ->and(appointmentService()->counts($this->desk))->toBe(['waiting' => 1, 'today' => 0]);

    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->desk->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    expect(appointmentService()->staffQuery($this->desk)->count())->toBe(0)
        ->and(appointmentService()->counts($this->desk))->toBe(['waiting' => 0, 'today' => 0]);
});

it('confirms, tells the parent, and moves the time with a second push', function () {
    $appointment = askAppointment();
    $meets = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Meera', 'last_name' => 'Roy', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);

    Sanctum::actingAs($this->desk, APPOINTMENT_DESK);
    $this->postJson('/api/v1/frontdesk/appointments/'.$appointment->id.'/confirm', [
        'confirmed_on' => '2026-11-13', 'confirmed_time' => '10:30', 'meet_staff_id' => $meets->id, 'note_to_parent' => 'Please bring the report card.',
        'seen_status' => 'waiting',
    ])->assertOk()
        ->assertJsonPath('message', 'Appointment confirmed. The parent is told on the app.')
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.confirmed_time', '10:30')
        ->assertJsonPath('data.time_label', '10:30 AM')
        ->assertJsonPath('data.meet_staff.name', 'Meera Roy');

    $notice = $this->parent->notifications()->sole();
    expect($notice->type)->toBe(AppointmentDecided::class)
        ->and($notice->data['kind'])->toBe('appointment.confirmed')
        ->and($notice->data['title'])->toBe('Appointment confirmed for Tushar Das');

    $push = (new AppointmentDecided($appointment->fresh(['student', 'meetWith', 'slot']), AppointmentDecided::CONFIRMED))->toFcm($this->parent);
    expect($push)->toMatchArray([
        'title' => 'Appointment confirmed', 'body' => 'The appointment for Tushar is on 13/11/2026 at 10:30 AM.',
        'route' => '/appointments', 'type' => 'appointment.confirmed',
    ])->and(json_encode($push))->not->toContain('maths')->not->toContain('report card');

    $this->postJson('/api/v1/frontdesk/appointments/'.$appointment->id.'/confirm', [
        'confirmed_on' => '2026-11-17', 'confirmed_time' => '11:00',
    ])->assertOk()->assertJsonPath('message', 'Time changed. The parent is told on the app.');

    expect($this->parent->notifications()->count())->toBe(2)
        ->and($this->parent->notifications()->latest('created_at')->get()->pluck('data.kind')->all())->toContain('appointment.rescheduled')
        ->and($appointment->updates()->pluck('status_to')->all())->toBe(['waiting', 'confirmed', 'confirmed']);
});

it('refuses the second person - phone or desktop - with who got there first', function () {
    $appointment = askAppointment();

    appointmentService()->confirm($this->desk, $appointment, ['confirmed_on' => '2026-11-13', 'confirmed_time' => '10:00']);

    // Mohan's phone still showed it waiting.
    Sanctum::actingAs($this->desk2, APPOINTMENT_DESK);
    $this->postJson('/api/v1/frontdesk/appointments/'.$appointment->id.'/confirm', [
        'confirmed_on' => '2026-11-13', 'confirmed_time' => '12:00', 'seen_status' => 'waiting',
    ])->assertStatus(422)->assertJsonPath('errors.status.0', 'Already confirmed by Rina Pal.');

    expect($appointment->fresh()->confirmed_time)->toBe('10:00:00');

    $reason = app(LookupCatalogue::class)->id('appointment_decline_reason', 'NOT_AVAILABLE');
    appointmentService()->decline($this->desk, $appointment, $reason);

    $this->postJson('/api/v1/frontdesk/appointments/'.$appointment->id.'/decline', ['decline_reason' => 'NOT_AVAILABLE'])
        ->assertStatus(422)->assertJsonPath('errors.status.0', 'Already declined by Rina Pal.');
    $this->postJson('/api/v1/frontdesk/appointments/'.$appointment->id.'/done')
        ->assertStatus(422)->assertJsonPath('errors.status.0', 'Already declined by Rina Pal.');
});

it('declines with a reason, asks for a note when the reason is Other, and tells the parent', function () {
    $appointment = askAppointment();
    Sanctum::actingAs($this->desk, APPOINTMENT_DESK);

    $this->postJson('/api/v1/frontdesk/appointments/'.$appointment->id.'/decline', ['decline_reason' => 'OTHER'])
        ->assertStatus(422)->assertJsonPath('errors.decline_note.0', 'Write why it is declined. The parent will read it.');

    $this->postJson('/api/v1/frontdesk/appointments/'.$appointment->id.'/decline', ['decline_reason' => 'OTHER', 'decline_note' => 'The principal is on leave.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'declined')
        ->assertJsonPath('data.decline_reason.code', 'OTHER')
        ->assertJsonPath('data.decline_note', 'The principal is on leave.');

    $notice = $this->parent->notifications()->sole();
    expect($notice->data['kind'])->toBe('appointment.declined')
        ->and($notice->data['body'])->toBe('Other — The principal is on leave.');

    $push = (new AppointmentDecided($appointment->fresh(['student', 'meetWith', 'declineReason']), AppointmentDecided::DECLINED))->toFcm($this->parent);
    expect(json_encode($push))->not->toContain('leave')->and($push['type'])->toBe('appointment.declined');
});

it('marks done only once confirmed and on its day, and writes the visitor book when asked', function () {
    $appointment = askAppointment(['asked_on' => '2026-11-11']);
    Sanctum::actingAs($this->desk, APPOINTMENT_DESK);
    $done = fn (array $body = []) => $this->postJson('/api/v1/frontdesk/appointments/'.$appointment->id.'/done', $body);

    $done()->assertStatus(422)->assertJsonPath('errors.status.0', 'Confirm a time before marking it done.');

    // Confirmed for Friday: not yet.
    appointmentService()->confirm($this->desk, $appointment, ['confirmed_on' => '2026-11-13', 'confirmed_time' => '10:00']);
    $done()->assertStatus(422)->assertJsonPath('errors.status.0', 'This appointment is on 13/11/2026. Mark it on that day or after.');

    // Moved to today, 08:30 - the parent came.
    appointmentService()->confirm($this->desk, $appointment, ['confirmed_on' => '2026-11-11', 'confirmed_time' => '08:30']);
    $done(['add_to_visitor_book' => true])->assertOk()
        ->assertJsonPath('message', 'Marked as met, and written in the visitor book.')
        ->assertJsonPath('data.status', 'done')
        ->assertJsonPath('data.in_visitor_book', true);

    $visit = Visitor::query()->sole();
    expect($visit->name)->toBe('Subodh Das')
        ->and($visit->mobile)->toBe('9804349062')
        ->and($visit->student_id)->toBe($this->tushar->id)
        ->and($visit->purpose?->code)->toBe('PARENT_MEETING')
        ->and($visit->visited_on->toDateString())->toBe('2026-11-11')
        // The visitor book keeps in_at on the school clock: 08:30 in Kolkata.
        ->and($visit->getRawOriginal('in_at'))->toStartWith('2026-11-11 08:30');

    $done()->assertStatus(422)->assertJsonPath('errors.status.0', 'Already marked done by Rina Pal.');
});

it('marks a parent who did not come, without a visit', function () {
    $appointment = askAppointment(['asked_on' => '2026-11-11']);
    appointmentService()->confirm($this->desk, $appointment, ['confirmed_on' => '2026-11-11', 'confirmed_time' => '08:00']);

    $saved = appointmentService()->markDone($this->desk, $appointment, noShow: true, addToVisitorBook: true);

    expect($saved->status)->toBe(Appointment::NO_SHOW)
        ->and(Visitor::count())->toBe(0)
        ->and($saved->updates->last()->status_to)->toBe('no_show');
});

it('writes one in at the desk, confirmed, and tells the family', function () {
    $saved = appointmentService()->createAtDesk($this->desk, [
        'student_id' => $this->tushar->id, 'meet_with_id' => $this->accounts, 'slot_id' => null,
        'confirmed_on' => '2026-11-12', 'confirmed_time' => '11:00', 'reason' => 'Fee receipt lost.',
    ]);

    expect($saved->status)->toBe(Appointment::CONFIRMED)
        ->and($saved->source)->toBe(Appointment::SOURCE_DESK)
        ->and($saved->guardian?->name)->toBe('Subodh Das')
        ->and($saved->requested_by)->toBeNull()
        ->and($saved->updates)->toHaveCount(1)
        ->and($this->parent->notifications()->sole()->data['kind'])->toBe('appointment.confirmed');

    expect(fn () => appointmentService()->createAtDesk($this->teacher, ['student_id' => $this->tushar->id]))
        ->toThrow(AuthorizationException::class);
    expect(fn () => appointmentService()->createAtDesk($this->desk, ['student_id' => $this->tushar->id, 'meet_with_id' => $this->accounts, 'confirmed_on' => '2026-11-10', 'confirmed_time' => '11:00', 'reason' => 'x']))
        ->toThrow(ValidationException::class, 'The day cannot be before today.');
});

it('tells the person named under Who will meet, by bell and push, and shows the meeting on their dashboard', function () {
    $meets = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Tara', 'last_name' => 'Teacher', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'user_id' => $this->teacher->id]);
    Notification::fake();

    // Written in at the desk with somebody named.
    $saved = appointmentService()->createAtDesk($this->desk, [
        'student_id' => $this->tushar->id, 'meet_with_id' => $this->accounts, 'slot_id' => null,
        'confirmed_on' => '2026-11-12', 'confirmed_time' => '11:00', 'reason' => 'Fee receipt lost.', 'meet_staff_id' => $meets->id,
    ]);

    Notification::assertSentToTimes($this->teacher, AppointmentMeetingAssigned::class, 1);
    Notification::assertSentTo($this->teacher, AppointmentMeetingAssigned::class, function (AppointmentMeetingAssigned $n) use ($saved) {
        $push = $n->toFcm($this->teacher);
        $bell = $n->toDatabase($this->teacher);

        return $push['type'] === 'appointment.meeting' && $push['id'] === (string) $saved->id
            && $push['route'] === '/assigned' && $push['extra'] === ['tab' => 'appointments']
            && str_contains($push['body'], 'Tushar') && ! str_contains($push['body'], 'Fee receipt')
            && $bell['kind'] === 'appointment.meeting' && $bell['url'] === '/dashboard';
    });

    // A parent's request confirmed with them named: told; the same again: not; moved: told it moved.
    $asked = askAppointment();
    appointmentService()->confirm($this->desk, $asked, ['confirmed_on' => '2026-11-13', 'confirmed_time' => '10:00', 'meet_staff_id' => $meets->id]);
    Notification::assertSentToTimes($this->teacher, AppointmentMeetingAssigned::class, 2);

    appointmentService()->confirm($this->desk, $asked->fresh(), ['confirmed_on' => '2026-11-13', 'confirmed_time' => '10:00', 'meet_staff_id' => $meets->id, 'note_to_parent' => 'Bring the receipt.']);
    Notification::assertSentToTimes($this->teacher, AppointmentMeetingAssigned::class, 2);

    appointmentService()->confirm($this->desk, $asked->fresh(), ['confirmed_on' => '2026-11-14', 'confirmed_time' => '10:00', 'meet_staff_id' => $meets->id]);
    Notification::assertSentToTimes($this->teacher, AppointmentMeetingAssigned::class, 3);

    // Their dashboard: the meetings still to come, the next first.
    $meetings = appointmentService()->meetingsFor($this->teacher);
    expect($meetings->pluck('id')->all())->toBe([$saved->id, $asked->id]);

    $this->actingAs($this->teacher);
    Livewire::test(Dashboard::class)
        ->assertSee('Parent meetings for you')
        ->assertSee('Tushar Das’s parent, 12/11/2026, 11:00 AM');
});

it('keeps the history insert only', function () {
    $update = askAppointment()->updates()->first();

    expect(fn () => $update->update(['note' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => $update->delete())->toThrow(LogicException::class)
        ->and(AppointmentUpdate::count())->toBe(1);
});

// ---------------------------------------------------------------- reminder

it('reminds the parent once on the morning of the day', function () {
    $appointment = askAppointment();
    appointmentService()->confirm($this->desk, $appointment, ['confirmed_on' => '2026-11-13', 'confirmed_time' => '10:00']);

    $this->travelTo(Carbon::parse('2026-11-13 07:00:00'));
    app(SchoolContext::class)->forget();

    $this->artisan('appointments:remind')->expectsOutput('1 appointment reminder sent.')->assertSuccessful();
    $this->artisan('appointments:remind')->expectsOutput('0 appointment reminders sent.')->assertSuccessful();

    expect($this->parent->notifications()->where('type', AppointmentReminder::class)->count())->toBe(1)
        ->and($appointment->fresh()->reminded_at)->not->toBeNull();

    $push = (new AppointmentReminder($appointment->fresh(['student', 'meetWith'])))->toFcm($this->parent);
    expect($push['body'])->toBe('Your appointment at school for Tushar is today at 10:00 AM.')
        ->and($push['route'])->toBe('/appointments');
});

it('needs no reminder for one confirmed on its own day', function () {
    $appointment = askAppointment(['asked_on' => '2026-11-11']);
    appointmentService()->confirm($this->desk, $appointment, ['confirmed_on' => '2026-11-11', 'confirmed_time' => '12:00']);

    expect($appointment->fresh()->reminded_at)->not->toBeNull()
        ->and(appointmentService()->remindToday())->toBe(0);
});

// ---------------------------------------------------------------- the rest

it('carries the desk’s day and a parent’s next appointment on the app home', function () {
    $appointment = askAppointment(['asked_on' => '2026-11-11']);
    askAppointment(['asked_on' => '2026-11-12']);
    appointmentService()->confirm($this->desk, $appointment, ['confirmed_on' => '2026-11-11', 'confirmed_time' => '12:00']);

    Sanctum::actingAs($this->desk, [...APPOINTMENT_DESK, 'dashboard.view', 'dashboard.appointments']);
    $block = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.appointments');
    expect($block['waiting'])->toBe(1)->and($block['today_count'])->toBe(1)
        ->and(collect($block['today'])->pluck('id')->all())->toBe([$appointment->id]);

    Sanctum::actingAs($this->parent, [...APPOINTMENT_ASK, 'dashboard.view', 'dashboard.child-appointments']);
    $home = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');
    expect($home['child_appointment']['id'])->toBe($appointment->id)
        ->and($home)->not->toHaveKey('appointments');

    Sanctum::actingAs($this->teacher, ['dashboard.view', 'dashboard.appointments']);
    expect($this->getJson('/api/v1/dashboard')->json('data'))->not->toHaveKey('appointments');
});

it('gives the receptionist, the admin and the parent their defaults, and goes with the front desk licence', function () {
    expect(Abilities::defaults('receptionist'))->toContain('frontdesk.appointments', 'frontdesk.appointments:add', 'frontdesk.appointments:edit', 'dashboard.appointments')
        ->and(Abilities::defaults('receptionist'))->not->toContain('frontdesk.appointments:delete')
        ->and(Abilities::defaults('principal'))->toContain('frontdesk.appointments')
        ->and(Abilities::defaults('parent'))->toContain('appointments.child', 'dashboard.child-appointments')
        ->and(Abilities::defaults('clerk'))->not->toContain('frontdesk.appointments')
        ->and(Abilities::defaults('teacher'))->not->toContain('frontdesk.appointments')
        ->and(LicenseModules::isOff('appointments.child', ['front_desk']))->toBeTrue()
        ->and(LicenseModules::isOff('frontdesk.appointments:edit', ['front_desk']))->toBeTrue();
});

it('answers "when is my appointment" for a parent and "appointments today" for the desk on the chatbot', function () {
    $appointment = askAppointment(['asked_on' => '2026-11-12']);
    askAppointment(['asked_on' => '2026-11-13', 'meet_with_id' => $this->accounts]);
    appointmentService()->confirm($this->desk, $appointment, ['confirmed_on' => '2026-11-12', 'confirmed_time' => '10:00']);

    $ask = function (User $user, string $text) {
        app(Factory::class)->guard('web')->setUser($user);
        app(ParentScope::class)->forget();
        app(RoleAbilities::class)->forget();

        return app(ChatbotService::class)->ask($user, $text, null);
    };

    $reply = $ask($this->parent, 'when is my appointment');
    expect($reply->matchedKey)->toBe('intent:appointment_parent_next')
        ->and($reply->text)->toBe('Your next appointment is on 12/11/2026 at 10:00 AM, with Principal (for Tushar). 1 request is waiting for the school to answer.');

    $reply = $ask($this->desk, 'how many appointments today');
    expect($reply->matchedKey)->toBe('intent:appointment_desk_today')
        ->and($reply->text)->toBe('No appointment is confirmed for today. 1 request is waiting for an answer.');

    expect($ask($this->teacher, 'how many appointments today')->outcome)->toBe(ChatReply::DENIED);
});

it('lets only a login with the Remove tick take one off the list, over the API', function () {
    $appointment = askAppointment();

    // The receptionist has no Remove by default - even with the token ability.
    Sanctum::actingAs($this->desk, [...APPOINTMENT_DESK, 'frontdesk.appointments:delete']);
    expect($this->getJson('/api/v1/frontdesk/appointments/'.$appointment->id)->json('data.can_remove'))->toBeFalse();
    $this->deleteJson('/api/v1/frontdesk/appointments/'.$appointment->id)->assertForbidden();

    // A token without the ability is refused at the door.
    Sanctum::actingAs($this->admin, APPOINTMENT_DESK);
    $this->deleteJson('/api/v1/frontdesk/appointments/'.$appointment->id)->assertForbidden();

    // Admin starts with it.
    Sanctum::actingAs($this->admin, [...APPOINTMENT_DESK, 'frontdesk.appointments:delete']);
    expect($this->getJson('/api/v1/frontdesk/appointments/'.$appointment->id)->json('data.can_remove'))->toBeTrue();
    $this->deleteJson('/api/v1/frontdesk/appointments/'.$appointment->id)->assertOk();

    expect(Appointment::find($appointment->id))->toBeNull()
        ->and(Appointment::withTrashed()->find($appointment->id))->not->toBeNull();
    $this->getJson('/api/v1/frontdesk/appointments/'.$appointment->id)->assertNotFound();
});

it('moves the notifications, the page and the dashboard card to the one member of staff named', function () {
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $this->accountant->id, 'status' => 'ACTIVE']);
    $service = appointmentService();

    // Before: the accountant has no page; the receptionist has the card.
    expect(Abilities::allows($this->accountant, 'frontdesk.appointments'))->toBeFalse()
        ->and(DashboardSections::visible($this->desk))->toContain('dashboard.appointments');

    // Only somebody who decides permissions may name them.
    expect(fn () => $service->setHandler($this->desk, $this->accountant->id))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $service->setHandler($this->admin, $this->parent->id))
        ->toThrow(ValidationException::class);

    $service->setHandler($this->admin, $this->accountant->id);
    $service = appointmentService();

    expect(Abilities::allows($this->accountant, 'frontdesk.appointments:edit'))->toBeTrue()
        ->and(DashboardSections::visible($this->accountant))->toContain('dashboard.appointments')
        ->and(DashboardSections::visible($this->desk))->not->toContain('dashboard.appointments')
        ->and(DashboardSections::visible($this->admin))->not->toContain('dashboard.appointments');

    Notification::fake();
    askAppointment();
    Notification::assertSentTo($this->accountant, AppointmentRequested::class);
    Notification::assertNotSentTo([$this->desk, $this->desk2, $this->admin], AppointmentRequested::class);

    // Blocked: nobody is left out in the cold - everybody with the page is told again.
    $this->accountant->forceFill(['blocked_at' => now()])->save();
    expect(appointmentService()->handler())->toBeNull()
        ->and(appointmentService()->deskUsers()->pluck('id'))->toContain($this->desk->id);
    $this->accountant->forceFill(['blocked_at' => null])->save();

    // Back to everybody: the page goes with the job.
    appointmentService()->setHandler($this->admin, null);
    appointmentService();
    expect(Abilities::allows($this->accountant, 'frontdesk.appointments'))->toBeFalse()
        ->and(DashboardSections::visible($this->desk))->toContain('dashboard.appointments');
});
