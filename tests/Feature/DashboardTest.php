<?php

use App\Livewire\Dashboard;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/** The opening of a stat tile that is a link - what "this tile is clickable" looks like in the HTML. */
function tileLink(string $url): string
{
    return 'href="'.$url.'" wire:navigate class="flex flex-col gap-5';
}

/**
 * A login with a role. An account with no role holds nothing - not even a
 * dashboard section - so the tiles are read as a teacher, who has them all.
 */
function dashboardRoleUser(string $code = 'teacher'): User
{
    return User::factory()->create(['role_id' => Role::where('code', $code)->value('id')]);
}

it('renders the dashboard for a signed-in user', function () {
    $this->actingAs(User::factory()->create(['name' => 'School Admin']))
        ->get('/dashboard')
        ->assertOk()
        ->assertSee('Dashboard')
        ->assertSee('School Admin');
});

it('defaults the range filter to today', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(Dashboard::class)
        ->assertSet('range', 'today');
});

it('changes the range filter', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(Dashboard::class)
        ->call('setRange', 'week')
        ->assertSet('range', 'week');
});

it('ignores a range value it does not know', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(Dashboard::class)
        ->call('setRange', 'century')
        ->assertSet('range', 'today');
});

it('falls back to today when the URL carries a bad range', function () {
    Livewire::actingAs(User::factory()->create())
        ->withUrlParams(['range' => 'century'])
        ->test(Dashboard::class)
        ->assertSet('range', 'today');
});

it('moves the attendance tiles with the range filter', function () {
    Livewire::actingAs(dashboardRoleUser())
        ->test(Dashboard::class)
        ->assertSee('Attendance today')
        ->assertSee('Staff attendance today')
        ->call('setRange', 'week')
        ->assertSee('Average attendance')
        ->assertSee('Staff attendance')
        // Standing figures are a position, not a period total.
        ->assertSee('Students enrolled')
        ->assertSee('Pending leave approvals')
        // No invented money on the tiles: fees return with the Fees module.
        ->assertDontSee('₹1,86,400')
        ->assertDontSee('₹4,12,300');
});

it('reads the staff attendance and leave tiles from the records', function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $asha = Staff::factory()->create(['school_id' => $school->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $bikram = Staff::factory()->create(['school_id' => $school->id, 'status' => 'ACTIVE', 'joined_on' => '2021-06-01']);

    // Today's register: Asha present by default, Bikram absent.
    app(AttendanceService::class)->saveStaff(Carbon::parse('2026-09-09'), [$bikram->id => ['status' => 'A']], null);

    // One application waiting: Thursday and Friday.
    $leave = app(LeaveService::class);
    $casual = $leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 3, 'is_paid' => true, 'half_day_allowed' => true]);
    $leave->allotYear();
    $leave->apply(['staff_id' => $asha->id, 'leave_type_id' => $casual->id, 'from_date' => '2026-09-10', 'to_date' => '2026-09-11', 'reason' => 'Bank work.']);

    Livewire::actingAs(dashboardRoleUser())
        ->test(Dashboard::class)
        ->assertSee('50.0%')
        ->assertSee('1 present · 1 absent')
        ->assertSee('1 waiting · 2 days asked');
});

it('links each tile to the page behind it for someone allowed to open it', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    Livewire::actingAs($admin)
        ->test(Dashboard::class)
        ->assertSeeHtml(tileLink(route('students.index')))
        ->assertSeeHtml(tileLink(route('attendance.index')))
        ->assertSeeHtml(tileLink(route('attendance.staff')))
        ->assertSeeHtml(tileLink(route('staff.leave')))
        // A month is read on the reports, not on today's register.
        ->call('setRange', 'month')
        ->assertSeeHtml(tileLink(route('reports.attendance.students')))
        ->assertSeeHtml(tileLink(route('reports.attendance.staff')));
});

it('leaves a tile a plain figure for someone who may not open its page', function () {
    // Security: every dashboard section, none of the pages behind the tiles.
    Livewire::actingAs(dashboardRoleUser('security'))
        ->test(Dashboard::class)
        ->assertSee('Students enrolled')
        ->assertDontSeeHtml('wire:navigate class="flex flex-col gap-5');
});

it('says under the greeting what the person is, and which sections they are class teacher of', function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $session = AcademicSession::create([
        'school_id' => $school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $user = dashboardRoleUser();
    $staff = Staff::factory()->create(['user_id' => $user->id, 'designation_code' => 'PGT']);
    $six = SchoolClass::create(['school_id' => $school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $sectionA = Section::create(['school_id' => $school->id, 'name' => 'A']);
    ClassTeacher::create([
        'school_id' => $school->id, 'academic_session_id' => $session->id,
        'school_class_id' => $six->id, 'section_id' => $sectionA->id, 'staff_id' => $staff->id,
    ]);

    expect($staff->fresh()->lookupLabel('designation_code'))->not->toBeEmpty();

    Livewire::actingAs($user)->test(Dashboard::class)
        ->assertSee($staff->fresh()->lookupLabel('designation_code'))
        ->assertSee('Class teacher of Class VI A');

    // Not a class teacher, no designation: the role says what they are.
    $clerk = dashboardRoleUser('clerk');
    Livewire::actingAs($clerk)->test(Dashboard::class)
        ->assertSee($clerk->role->name)
        ->assertDontSee('Class teacher of');
});

it('counts enrolled students without LWTC, TC taken or removed ones, and says so on the tile', function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $session = AcademicSession::create([
        'school_id' => $school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $class = SchoolClass::create(['school_id' => $school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $section = Section::create(['school_id' => $school->id, 'name' => 'A']);
    $lookups = app(LookupCatalogue::class);

    $enrol = function (array $attributes = []) use ($school, $session, $class, $section) {
        $student = Student::factory()->create(['school_id' => $school->id, ...$attributes]);
        Enrollment::create([
            'school_id' => $school->id, 'academic_session_id' => $session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $section->id, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $enrol();
    $enrol(['is_rte' => true]);
    $enrol(['status_id' => $lookups->id('student_status', $lookups->firstMappedTo('student_status', 'LWTC'))]);
    $enrol(['status_id' => $lookups->id('student_status', $lookups->firstMappedTo('student_status', 'TRANSFERRED'))]);
    $enrol()->delete();

    Livewire::actingAs(dashboardRoleUser('super_admin'))
        ->test(Dashboard::class)
        ->assertViewHas('stats', fn (array $stats) => collect($stats)->firstWhere('section', 'dashboard.figure-students')['value'] === '2')
        // The note lists the types found, with counts - the school's own.
        ->assertSee('RTE 1')
        ->assertSee('no LWTC or TC')
        ->assertDontSee('TC taken 1');

    // The session the person has picked, not always the current one.
    $next = AcademicSession::create([
        'school_id' => $school->id, 'name' => '2027-28',
        'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31', 'is_current' => false,
    ]);
    $user = dashboardRoleUser('super_admin');
    $user->forceFill(['academic_session_id' => $next->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::actingAs($user)
        ->test(Dashboard::class)
        ->assertViewHas('stats', fn (array $stats) => collect($stats)->firstWhere('section', 'dashboard.figure-students')['value'] === '0');
});
