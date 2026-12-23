<?php

use App\Livewire\Dashboard;
use App\Livewire\FrontDesk\AppointmentList;
use App\Livewire\Settings\LookupMaster;
use App\Models\AcademicSession;
use App\Models\Appointment;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Models\Visitor;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Dashboard\DashboardSections;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Navigation\Menu;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| The Appointments page (appointments-plan.md §5, §7): the desk's list of
| parent requests, the drawer's Confirm / Decline / Done, the desk's own
| entry, the bell's ?appointment= link, and the dashboard section. Every
| rule is AppointmentService's; these hold the screen to it.
|
| Tuesday 10 November 2026, 10:00.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-10 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->classV = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->sectionA = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->classV->sections()->attach($this->sectionA->id, ['is_active' => true, 'school_id' => $this->school->id]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->user = fn (string $role, string $name = 'Someone') => User::factory()->create([
        'name' => $name,
        'role_id' => Role::firstOrCreate(['code' => $role], ['name' => ucfirst($role)])->id,
    ]);
    $this->desk = ($this->user)('receptionist', 'Rina Pal');
    $this->teacher = ($this->user)('teacher', 'Asha Rao');

    $this->child = function (string $first, string $parent, string $mobile) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Sharma']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->classV->id, 'section_id' => $this->sectionA->id, 'status' => 'ACTIVE',
        ]);
        $guardian = Guardian::create([
            'school_id' => $this->school->id, 'student_id' => $student->id, 'name' => $parent, 'mobile' => $mobile,
        ]);

        return [$student, $guardian];
    };
    [$this->riya, $this->riyaParent] = ($this->child)('Riya', 'Mohan Sharma', '9876543210');
    [$this->kabir, $this->kabirParent] = ($this->child)('Kabir', 'Sunita Sharma', '9123456780');

    $lookups = app(LookupCatalogue::class);
    $this->with = array_keys($lookups->options('appointment_with'));
    $this->slots = array_keys($lookups->options('appointment_slot'));
    $this->reasons = array_keys($lookups->options('appointment_decline_reason'));
    $this->withId = fn (int $i = 0) => $lookups->id('appointment_with', $this->with[$i]);

    // A request as the parent app leaves it: waiting, with the parent's day and slot.
    $this->ask = fn (Student $student, Guardian $guardian, array $more = []) => Appointment::forceCreate(array_merge([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->session->id,
        'student_id' => $student->id,
        'guardian_id' => $guardian->id,
        'meet_with_id' => ($this->withId)(),
        'slot_id' => $lookups->id('appointment_slot', $this->slots[0]),
        'asked_on' => '2026-11-12',
        'reason' => 'About the fee receipt.',
        'status' => Appointment::WAITING,
        'source' => Appointment::SOURCE_APP,
    ], $more));
});

// ---------------------------------------------------------------- access

it('opens for the desk and is a 403 for a teacher, on the route and the component', function () {
    $this->actingAs($this->desk)->get(route('frontdesk.appointments'))
        ->assertOk()->assertSee('Appointments')->assertSee('Add appointment');

    $this->actingAs($this->teacher)->get(route('frontdesk.appointments'))->assertForbidden();
    Livewire::actingAs($this->teacher)->test(AppointmentList::class)->assertForbidden();
});

it('is on the menu under Front desk, next to Complaints', function () {
    $entries = collect(Menu::sections()['Front desk']);
    $entry = $entries->firstWhere('route', 'frontdesk.appointments');

    expect($entry)->not->toBeNull()
        ->and($entry['ability'])->toBe('frontdesk.appointments')
        ->and($entry['actions'])->toBe(['add', 'edit', 'delete'])
        ->and($entries->search(fn ($e) => $e['route'] === 'frontdesk.appointments'))
        ->toBe($entries->search(fn ($e) => $e['route'] === 'frontdesk.complaints') + 1);
});

it('keeps to the page actions: without Edit nothing is decided, without Add no desk entry', function () {
    $appointment = ($this->ask)($this->riya, $this->riyaParent);
    $role = Role::where('code', 'receptionist')->firstOrFail();
    app(PermissionService::class)->set($role, 'frontdesk.appointments:edit', false);
    app(PermissionService::class)->set($role, 'frontdesk.appointments:add', false);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->assertDontSee('Add appointment')
        ->call('startAdding')
        ->assertSet('adding', false)
        ->assertDispatched('toast', variant: 'error')
        ->call('view', $appointment->id)
        ->assertDontSeeHtml('dusk="appointment-confirm"')
        ->call('openAct', 'confirm')
        ->assertSet('act', '')
        ->set('confirmForm.confirmed_time', '10:00')
        ->call('confirm')
        ->assertDispatched('toast', variant: 'error');

    expect($appointment->fresh()->status)->toBe(Appointment::WAITING);
});

// --------------------------------------------------------------- the list

it('shows waiting requests first, with the class, the parent and the RTE mark place, and the strip', function () {
    ($this->ask)($this->riya, $this->riyaParent);
    ($this->ask)($this->kabir, $this->kabirParent, [
        'status' => Appointment::CONFIRMED, 'confirmed_on' => '2026-11-10', 'confirmed_time' => '11:00:00',
    ]);

    Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->assertSet('status', Appointment::WAITING)
        ->assertSee('Riya Sharma')
        ->assertSee('Class V')
        ->assertSee('Mohan Sharma')
        ->assertSee('+91 9876543210')
        ->assertDontSee('Kabir Sharma')
        ->assertSee('1 waiting')
        ->assertSee('1 today')
        // The strip's "Show today's": confirmed, today.
        ->call('showToday')
        ->assertSee('Kabir Sharma')
        ->assertDontSee('Riya Sharma');
});

it('filters by status, by day and by whom they meet, and searches', function () {
    ($this->ask)($this->riya, $this->riyaParent, ['asked_on' => '2026-11-10']);
    ($this->ask)($this->kabir, $this->kabirParent, ['asked_on' => '2026-11-20', 'meet_with_id' => ($this->withId)(count($this->with) - 1)]);

    $page = Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->assertSee('Riya Sharma')->assertSee('Kabir Sharma');

    $page->set('when', 'today')->assertSee('Riya Sharma')->assertDontSee('Kabir Sharma');
    $page->set('when', 'custom')->set('from', '2026-11-15')->set('to', '2026-11-30')
        ->assertSee('Kabir Sharma')->assertDontSee('Riya Sharma');
    $page->call('clearFilters')->assertSee('Riya Sharma')->assertSee('Kabir Sharma');

    if (count($this->with) > 1) {
        $page->set('meetWith', $this->with[0])->assertSee('Riya Sharma')->assertDontSee('Kabir Sharma');
        $page->call('clearFilters');
    }

    $page->set('search', 'Kabir')->assertSee('Kabir Sharma')->assertDontSee('Riya Sharma');
    $page->call('clearFilters')->set('status', Appointment::CONFIRMED)
        ->assertDontSee('Riya Sharma')->assertSee('No appointments');
});

// ------------------------------------------------------------- the drawer

it('opens the appointment from the bell link, on the status it has now', function () {
    $done = ($this->ask)($this->riya, $this->riyaParent, [
        'status' => Appointment::CONFIRMED, 'confirmed_on' => '2026-11-12', 'confirmed_time' => '09:30:00',
    ]);

    Livewire::actingAs($this->desk)->withQueryParams(['appointment' => $done->id])
        ->test(AppointmentList::class)
        ->assertSet('viewingId', $done->id)
        ->assertSet('status', Appointment::CONFIRMED)
        ->assertSet('confirmForm.confirmed_on', '2026-11-12')
        ->assertSet('confirmForm.confirmed_time', '09:30')
        ->assertSee('About the fee receipt.')
        ->assertSee('Change the time');

    // An id that is not there opens nothing.
    Livewire::actingAs($this->desk)->withQueryParams(['appointment' => 999999])
        ->test(AppointmentList::class)
        ->assertSet('viewingId', null);
});

it('confirms with the parent’s day filled in, then changes the time', function () {
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Meera', 'last_name' => 'Sen', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $appointment = ($this->ask)($this->riya, $this->riyaParent);

    $page = Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->call('view', $appointment->id)
        ->call('openAct', 'confirm')
        ->assertSet('act', 'confirm')
        ->assertSet('confirmForm.confirmed_on', '2026-11-12')
        ->set('confirmForm.confirmed_time', '10:15')
        ->set('confirmForm.meet_staff_id', (string) $staff->id)
        ->set('confirmForm.note_to_parent', 'Please bring the receipt.')
        ->call('confirm')
        ->assertHasNoErrors()
        ->assertSet('act', '')
        ->assertDispatched('toast', variant: 'success');

    $fresh = $appointment->fresh();
    expect($fresh->status)->toBe(Appointment::CONFIRMED)
        ->and($fresh->confirmed_on->toDateString())->toBe('2026-11-12')
        ->and(substr((string) $fresh->confirmed_time, 0, 5))->toBe('10:15')
        ->and($fresh->meet_staff_id)->toBe($staff->id)
        ->and($fresh->note_to_parent)->toBe('Please bring the receipt.');

    // Reschedule: the same form, from the time already given.
    $page->call('openAct', 'confirm')
        ->assertSet('confirmForm.confirmed_time', '10:15')
        ->set('confirmForm.confirmed_on', '2026-11-13')
        ->call('confirm')
        ->assertHasNoErrors();

    expect($appointment->fresh()->confirmed_on->toDateString())->toBe('2026-11-13')
        ->and($appointment->fresh()->updates()->count())->toBeGreaterThanOrEqual(2);
});

it('declines with a reason from the list, and asks for one first', function () {
    $appointment = ($this->ask)($this->riya, $this->riyaParent);

    Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->call('view', $appointment->id)
        ->call('openAct', 'decline')
        ->call('decline')
        ->assertHasErrors('declineForm.reason')
        ->set('declineForm.reason', $this->reasons[0])
        ->set('declineForm.note', 'Principal is away this week.')
        ->call('decline')
        ->assertHasNoErrors();

    $fresh = $appointment->fresh();
    expect($fresh->status)->toBe(Appointment::DECLINED)
        ->and($fresh->decline_reason_id)->toBe(app(LookupCatalogue::class)->id('appointment_decline_reason', $this->reasons[0]))
        ->and($fresh->decline_note)->toBe('Principal is away this week.');
});

it('marks a meeting done and writes the parent in the visitor book, or marks no show', function () {
    $met = ($this->ask)($this->riya, $this->riyaParent, [
        'status' => Appointment::CONFIRMED, 'asked_on' => '2026-11-10', 'confirmed_on' => '2026-11-10', 'confirmed_time' => '09:00:00',
    ]);
    $missed = ($this->ask)($this->kabir, $this->kabirParent, [
        'status' => Appointment::CONFIRMED, 'asked_on' => '2026-11-10', 'confirmed_on' => '2026-11-10', 'confirmed_time' => '09:30:00',
    ]);
    $later = ($this->ask)($this->kabir, $this->kabirParent, [
        'status' => Appointment::CONFIRMED, 'asked_on' => '2026-11-20', 'confirmed_on' => '2026-11-20', 'confirmed_time' => '09:30:00',
    ]);

    $page = Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->call('view', $met->id)
        ->assertSee('Done / No show')
        ->call('openAct', 'done')
        ->set('addToVisitorBook', true)
        ->call('markDone')
        ->assertHasNoErrors();

    expect($met->fresh()->status)->toBe(Appointment::DONE)
        ->and(Visitor::query()->count())->toBe(1)
        ->and($met->fresh()->visitor_id)->not->toBeNull();

    $page->call('view', $missed->id)->call('openAct', 'done')->call('markNoShow');
    expect($missed->fresh()->status)->toBe(Appointment::NO_SHOW)
        ->and(Visitor::query()->count())->toBe(1);

    // Not before the day: no Done button.
    $page->call('view', $later->id)->assertDontSee('Done / No show')->assertSee('Change the time');
});

it('says who got there first when the phone already decided, and shows it as it is now', function () {
    $appointment = ($this->ask)($this->riya, $this->riyaParent);
    $other = ($this->user)('receptionist', 'Sonal Das');

    $mine = Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->call('view', $appointment->id)
        ->call('openAct', 'decline');

    Livewire::actingAs($other)->test(AppointmentList::class)
        ->call('view', $appointment->id)
        ->call('openAct', 'confirm')
        ->set('confirmForm.confirmed_time', '10:00')
        ->call('confirm')
        ->assertHasNoErrors();

    $mine->set('declineForm.reason', $this->reasons[0])
        ->call('decline')
        ->assertDispatched('toast', fn ($name, $params) => ($params['variant'] ?? '') === 'error' && str_contains($params['message'] ?? '', 'Sonal Das'))
        ->assertSet('act', '');

    expect($appointment->fresh()->status)->toBe(Appointment::CONFIRMED);
});

// -------------------------------------------------------------- desk entry

it('writes in a parent who phoned, picked by class then section then name, confirmed straight away', function () {
    Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->call('startAdding')
        ->assertSet('adding', true)
        ->call('saveDesk')
        ->assertHasErrors(['form.student_id', 'form.meet_with', 'form.confirmed_time', 'form.reason'])
        ->set('pickClass', (string) $this->classV->id)
        ->assertViewHas('pickSections', fn ($s) => isset($s[$this->sectionA->id]))
        ->set('pickSection', (string) $this->sectionA->id)
        ->assertViewHas('pickStudents', fn ($s) => isset($s[$this->riya->id]))
        ->set('form.student_id', (string) $this->riya->id)
        ->set('form.meet_with', $this->with[0])
        ->set('form.confirmed_on', '2026-11-11')
        ->set('form.confirmed_time', '12:00')
        ->set('form.reason', 'Wants to talk about the bus.')
        // A new class empties the section and the student.
        ->set('pickClass', (string) $this->classV->id)
        ->assertSet('pickSection', '')
        ->assertSet('form.student_id', '')
        ->set('pickSection', (string) $this->sectionA->id)
        ->set('form.student_id', (string) $this->riya->id)
        ->call('saveDesk')
        ->assertHasNoErrors()
        ->assertSet('adding', false)
        ->assertSet('status', Appointment::CONFIRMED);

    $saved = Appointment::query()->latest('id')->firstOrFail();
    expect($saved->status)->toBe(Appointment::CONFIRMED)
        ->and($saved->source)->toBe(Appointment::SOURCE_DESK)
        ->and($saved->student_id)->toBe($this->riya->id)
        ->and($saved->confirmed_on->toDateString())->toBe('2026-11-11');
});

it('reads a slot’s start as the time the desk can change', function () {
    expect(AppointmentList::slotStart('S14_15', '2–3'))->toBe('14:00')
        ->and(AppointmentList::slotStart('MORNING', '9–10'))->toBe('09:00')
        ->and(AppointmentList::slotStart(null, '12–1'))->toBe('12:00')
        ->and(AppointmentList::slotStart(null, '2–3'))->toBe('14:00')
        ->and(AppointmentList::slotStart(null, '10:30 am'))->toBe('10:30')
        ->and(AppointmentList::slotStart('ANY', 'Any time'))->toBeNull();
});

// ---------------------------------------------------------------- dashboard

it('puts today’s confirmed appointments and the waiting count on the desk’s dashboard, not the teacher’s', function () {
    ($this->ask)($this->riya, $this->riyaParent);
    $today = ($this->ask)($this->kabir, $this->kabirParent, [
        'status' => Appointment::CONFIRMED, 'confirmed_on' => '2026-11-10', 'confirmed_time' => '11:00:00',
    ]);

    expect(DashboardSections::visible($this->desk))->toContain('dashboard.appointments');
    $this->actingAs($this->desk);
    Livewire::test(Dashboard::class)
        ->assertSeeHtml('data-section="dashboard.appointments"')
        ->assertSee('Appointments today')
        ->assertSee('Kabir Sharma')
        ->assertSeeHtml('data-appointments="waiting"')
        ->assertSeeHtml(e(route('frontdesk.appointments', ['appointment' => $today->id, 'status' => Appointment::CONFIRMED])));

    expect(DashboardSections::visible($this->teacher))->not->toContain('dashboard.appointments');
    $this->actingAs($this->teacher);
    Livewire::test(Dashboard::class)->assertDontSeeHtml('data-section="dashboard.appointments"');
});

// ------------------------------------------------------- Settings -> Lists

it('lets the school manage the three appointment lists under Front desk', function () {
    expect(LookupMaster::types())->toHaveKeys(['appointment_with', 'appointment_slot', 'appointment_decline_reason']);

    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    Livewire::actingAs($admin)->test(LookupMaster::class)
        ->set('type', 'appointment_with')->assertSee('Front office')->assertSee('Principal')
        ->set('type', 'appointment_slot')->assertSee('9–10')->assertSee('2–3')
        ->set('type', 'appointment_decline_reason')->assertSee('Not available that day')->assertSee('Other');
});

// ---------------------------------------------------------------- remove

it('shows Remove only to a role the school allowed, and keeps the removed one with its history', function () {
    $appointment = ($this->ask)($this->riya, $this->riyaParent);

    // The receptionist starts without it: no button, and the call is refused.
    Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->call('view', $appointment->id)
        ->assertDontSeeHtml('dusk="appointment-remove"')
        ->call('confirmRemove')
        ->assertSet('removingId', null);

    // Admin or principal ticks it on Settings -> Permissions.
    $role = Role::where('code', 'receptionist')->firstOrFail();
    app(PermissionService::class)->set($role, 'frontdesk.appointments:delete', true);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->call('view', $appointment->id)
        ->assertSeeHtml('dusk="appointment-remove"')
        ->call('confirmRemove')
        ->assertSet('removingId', $appointment->id)
        ->assertSet('viewingId', null)
        ->assertSee('Remove this appointment?')
        ->call('remove')
        ->assertSet('removingId', null)
        ->assertDispatched('toast');

    expect(Appointment::find($appointment->id))->toBeNull()
        ->and(Appointment::withTrashed()->find($appointment->id))->not->toBeNull()
        ->and($appointment->updates()->latest('id')->value('note'))->toBe('Removed from the list.');
});

it('lets the admin name who checks appointments, and nobody else', function () {
    $admin = ($this->user)('admin', 'Asha Admin');
    $clerk = ($this->user)('accountant', 'Arun Accounts');
    Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $clerk->id, 'status' => 'ACTIVE', 'first_name' => 'Arun', 'last_name' => 'Accounts']);

    Livewire::actingAs($this->desk)->test(AppointmentList::class)
        ->assertDontSeeHtml('dusk="appointment-handler"');

    Livewire::actingAs($admin)->test(AppointmentList::class)
        ->assertSeeHtml('dusk="appointment-handler"')
        ->call('startChoosingHandler')
        ->assertSet('choosingHandler', true)
        ->assertSee('Arun Accounts')
        ->set('handlerId', (string) $clerk->id)
        ->call('saveHandler')
        ->assertHasNoErrors()
        ->assertSet('choosingHandler', false)
        ->assertSeeHtml('data-handler-note');

    app(RoleAbilities::class)->forget();
    $this->actingAs($clerk)->get(route('frontdesk.appointments'))->assertOk();
});
