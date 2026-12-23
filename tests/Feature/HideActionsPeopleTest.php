<?php

use App\Livewire\Academics\OptionalSubjects;
use App\Livewire\Academics\Rollover;
use App\Livewire\Attendance\StaffAttendance as StaffAttendanceScreen;
use App\Livewire\Attendance\StudentAttendance as StudentAttendanceScreen;
use App\Livewire\IdCards\StaffCards;
use App\Livewire\IdCards\StudentCards;
use App\Livewire\ParentList;
use App\Livewire\Staff\Leave;
use App\Livewire\StaffList;
use App\Livewire\StudentList;
use App\Livewire\TodoList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Todo;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Services\PermissionService;
use App\Services\RolloverService;
use App\Services\StudentService;
use App\Services\StudentSubjectService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Whatever a person may not do, they do not see (owner, 2026-09-22). A role
| with View only on the people pages - students, staff, parents, to-do, ID
| cards, optional subjects, promotion, attendance and leave - gets every page
| without an Add, Edit or Delete control, and the registers read-only; admin
| gets all of them.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));   // a Wednesday

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->next = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2027-28',
        'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31',
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);

    // View on every page here, and none of their actions - not even the
    // everyday ones a head starts with.
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, [
        'students.view', 'staff.view', 'parents.view', 'todo.use', 'students.id-cards', 'staff.id-cards',
        'academics.optionals', 'sessions.rollover', 'attendance.mark', 'attendance.staff.mark', 'leave.manage',
    ], true);
    $permissions->setMany($role, PageActions::EVERYDAY, false);
    app(RoleAbilities::class)->forget();
    $this->viewer = User::factory()->create(['role_id' => $role->id]);

    // A class with a section, and one family's child in it.
    $structure = app(AcademicStructureService::class);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $structure->assignSection($this->six, $this->a);
    $structure->assignSection($this->seven, $this->a);

    $this->tushar = app(StudentService::class)->admit([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $this->admin->id);

    $this->asha = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01',
    ]);
});

// ------------------------------------------------------------ students

it('shows a viewer the students without admitting, editing or removing', function () {
    Livewire::actingAs($this->viewer)->test(StudentList::class)
        ->assertSee('Tushar')
        ->assertDontSee('New admission')
        ->assertDontSee(route('students.edit', $this->tushar), false)
        ->assertDontSee('confirmDelete(', false)
        ->call('view', $this->tushar->id)
        ->assertSee('Subodh Das')
        ->assertDontSee('Edit record')
        ->assertDontSee('Remove student');

    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->assertSee('New admission')
        ->assertSee(route('students.edit', $this->tushar), false)
        ->assertSee('confirmDelete(', false)
        ->call('view', $this->tushar->id)
        ->assertSee('Edit record')
        ->assertSee('Remove student');
});

it('does not invite a viewer to admit the first student', function () {
    $this->tushar->delete();

    Livewire::actingAs($this->viewer)->test(StudentList::class)
        ->assertSee('No students yet.')
        ->assertDontSee('Add the first admission')
        ->assertDontSee('New admission');

    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->assertSee('Add the first admission');
});

// --------------------------------------------------------------- staff

it('shows a viewer the staff without adding, editing or removing', function () {
    Livewire::actingAs($this->viewer)->test(StaffList::class)
        ->assertSee('Asha')
        ->assertDontSee('Add staff')
        ->assertDontSee(route('staff.edit', $this->asha), false)
        ->assertDontSee('confirmDelete(', false)
        ->call('view', $this->asha->id)
        ->assertDontSee('Edit record')
        ->assertDontSee('Remove staff member');

    Livewire::actingAs($this->admin)->test(StaffList::class)
        ->assertSee('Add staff')
        ->assertSee(route('staff.edit', $this->asha), false)
        ->call('view', $this->asha->id)
        ->assertSee('Edit record')
        ->assertSee('Remove staff member');
});

// ------------------------------------------------------------- parents

it('opens a family read-only for a viewer', function () {
    $family = $this->tushar->fresh()->family;

    Livewire::actingAs($this->viewer)->test(ParentList::class)
        ->assertSee('Subodh Das')
        ->assertDontSee('>Edit<', false)
        ->call('edit', $family->id)
        ->assertSee('Ranu Das')
        ->assertDontSee('tick-all', false)
        ->assertDontSee('Save for all children')
        ->assertDontSee('type="file"', false)
        ->assertDontSee('removePhoto(', false)
        ->assertSee('Close');

    Livewire::actingAs($this->admin)->test(ParentList::class)
        ->call('edit', $family->id)
        ->assertSee('Save for all children')
        ->assertSee('type="file"', false)
        ->assertDontSee('<fieldset disabled', false);
});

// --------------------------------------------------------------- to-do

it('shows a viewer their to-do list without adding, ticking or removing', function () {
    Todo::factory()->for($this->viewer)->create(['title' => 'Staff briefing']);
    Todo::factory()->for($this->admin)->create(['title' => 'Staff briefing']);

    Livewire::actingAs($this->viewer)->test(TodoList::class)
        ->assertSee('Staff briefing')
        ->assertDontSee('wire:submit="add"', false)
        ->assertDontSee('wire:click="toggle(', false)
        ->assertDontSee('confirmingDelete', false);

    Livewire::actingAs($this->admin)->test(TodoList::class)
        ->assertSee('wire:submit="add"', false)
        ->assertSee('wire:click="toggle(', false)
        ->assertSee('confirmingDelete', false);
});

// ------------------------------------------------------------ ID cards

it('shows a viewer the card design without a way to change it', function () {
    foreach ([StudentCards::class, StaffCards::class] as $screen) {
        Livewire::actingAs($this->viewer)->test($screen)
            ->assertSee('Card design')
            ->assertDontSee('Change size & design')
            // Even forced open, the panel stays the summary.
            ->set('designOpen', true)
            ->assertDontSee('toggleField(', false)
            ->assertDontSee('dropSignature', false);

        Livewire::actingAs($this->admin)->test($screen)
            ->assertSee('Change size & design')
            ->set('designOpen', true)
            ->assertSee('toggleField(', false);
    }
});

// --------------------------------------------------- optional subjects

it('shows a viewer who chose what, without set-up or picks', function () {
    $structure = app(AcademicStructureService::class);
    $sanskrit = $structure->saveSubject(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY']);
    $french = $structure->saveSubject(['code' => 'FR', 'name' => 'French', 'type' => 'THEORY']);
    $structure->assignSubject($this->six, $sanskrit);
    $structure->assignSubject($this->six, $french);
    app(StudentSubjectService::class)->setOptional($this->six, $sanskrit, true, 'Third language');
    app(StudentSubjectService::class)->setOptional($this->six, $french, true, 'Third language');

    Livewire::actingAs($this->viewer)->test(OptionalSubjects::class)
        ->set('classId', $this->six->id)
        ->set('sectionId', $this->a->id)
        ->assertSee('Tushar')
        ->assertDontSee('setSubject(', false);

    Livewire::actingAs($this->admin)->test(OptionalSubjects::class)
        ->set('classId', $this->six->id)
        ->set('sectionId', $this->a->id)
        ->assertSee('setSubject(', false);
});

// ----------------------------------------------------------- promotion

it('shows a viewer the promotion list without starting, working or closing', function () {
    $rollovers = app(RolloverService::class);
    $move = $rollovers->save(['from_session' => $this->session->id, 'to_session' => $this->next->id, 'result_setup' => '']);
    $rollovers->preview($move);

    Livewire::actingAs($this->viewer)->test(Rollover::class, ['rolloverId' => $move->id])
        ->assertSee('Tushar')
        ->assertDontSee('New move')
        ->assertDontSee('Make the list again')
        ->assertDontSee('Approve the list')
        ->assertDontSee('setDecision(', false)
        ->assertDontSee('Edit the rules')
        ->assertDontSee('Close the year');

    Livewire::actingAs($this->admin)->test(Rollover::class, ['rolloverId' => $move->id])
        ->assertSee('New move')
        ->assertSee('Make the list again')
        ->assertSee('setDecision(', false)
        ->assertSee('Edit the rules')
        ->assertSee('Close the year');
});

// ---------------------------------------------------------- attendance

it('opens a student register read-only for a viewer, with no holiday controls', function () {
    Livewire::actingAs($this->viewer)->test(StudentAttendanceScreen::class)
        ->assertDontSee('Declare holiday')
        ->assertDontSee('>Mark<', false)
        ->call('open', $this->six->id, $this->a->id)
        ->assertSee('Nobody has marked this section for this day yet.')
        ->assertDontSee('All present')
        ->assertDontSee('Everyone present — save');

    app(AttendanceService::class)->saveSection($this->six, $this->a, today(), [$this->tushar->id => ['status' => 'A']], $this->admin->id);

    Livewire::actingAs($this->viewer)->test(StudentAttendanceScreen::class)
        ->call('open', $this->six->id, $this->a->id)
        ->assertSee('Tushar')
        ->assertSee('autosave: false', false)
        ->assertDontSee('All present');

    Livewire::actingAs($this->admin)->test(StudentAttendanceScreen::class)
        ->assertSee('Declare holiday')
        ->call('open', $this->six->id, $this->a->id)
        ->assertSee('All present')
        ->assertSee('autosave: true', false);
});

it('opens the staff register read-only for a viewer, with no holiday controls', function () {
    Livewire::actingAs($this->viewer)->test(StaffAttendanceScreen::class)
        ->assertDontSee('Declare holiday')
        ->assertSee('Nobody has marked the staff register for this day yet.')
        ->assertDontSee('Fill empty')
        ->assertDontSee('Save the register as shown');

    Livewire::actingAs($this->admin)->test(StaffAttendanceScreen::class)
        ->assertSee('Declare holiday')
        ->assertSee('Asha')
        ->assertSee('Fill empty')
        ->assertSee('Save the register as shown');
});

// --------------------------------------------------------------- leave

it('shows a viewer leave without applying, deciding or changing', function () {
    $leave = app(LeaveService::class);
    $casual = $leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 3, 'is_paid' => true, 'half_day_allowed' => true]);
    $leave->allotYear();
    $leave->apply(['staff_id' => $this->asha->id, 'leave_type_id' => $casual->id, 'from_date' => '2026-09-10', 'to_date' => '2026-09-10', 'reason' => 'Bank work.']);

    Livewire::actingAs($this->viewer)->test(Leave::class)
        ->assertSee('Bank work.')
        ->assertDontSee('Apply for leave')
        ->assertDontSee('>Decide<', false)
        ->assertDontSee('Take back')
        ->set('tab', 'balances')
        ->set('balanceStaffId', $this->asha->id)
        ->assertSee('Casual leave')
        ->assertDontSee('Give everybody the year')
        ->assertDontSee('setAllotted(', false)
        ->set('tab', 'types')
        ->assertDontSee('Add a kind')
        ->assertDontSee('editType(', false)
        ->assertDontSee('deleteType(', false);

    Livewire::actingAs($this->admin)->test(Leave::class)
        ->assertSee('Apply for leave')
        ->assertSee('Take back')
        ->set('tab', 'balances')
        ->set('balanceStaffId', $this->asha->id)
        ->assertSee('Give everybody the year')
        ->assertSee('setAllotted(', false)
        ->set('tab', 'types')
        ->assertSee('Add a kind')
        ->assertSee('deleteType(', false);
});
