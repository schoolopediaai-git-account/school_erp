<?php

use App\Livewire\Reports\StaffAttendanceReports;
use App\Livewire\Reports\StudentAttendanceReports;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

/*
| The four numbers on the attendance reports open what they count: the
| calendar for the days, the people or rows filtered to the absent or to
| those below the line - keeping the section and order in view.
|
| The clock is pinned to Wednesday 9 September 2026.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
    ]);

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $enrol = function (int $roll, string $first) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first]);
        Enrollment::create([
            'school_id' => $this->school->id,
            'academic_session_id' => $this->session->id,
            'student_id' => $student->id,
            'school_class_id' => $this->class->id,
            'section_id' => $this->section->id,
            'roll_no' => $roll,
            'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol(1, 'Aarav');
    $this->bela = $enrol(2, 'Bela');
    $this->for = $this->class->id.'-'.$this->section->id;

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->attendance = app(AttendanceService::class);

    // Bela away on the 8th: one absence, and below the line.
    $this->attendance->saveSection($this->class, $this->section, Carbon::parse('2026-09-08'), [$this->bela->id => ['status' => 'A']]);
});

/** A link as it prints in an href attribute. */
function attendanceCardHref(string $route, array $query): string
{
    return 'href="'.e(route($route, $query)).'"';
}

it('links the student month cards to the calendar and the filtered people, keeping the section', function () {
    $route = 'reports.attendance.students';
    $keep = ['month' => '2026-09', 'for' => $this->for, 'sort' => 'lowest'];

    Livewire::actingAs($this->user)
        ->withQueryParams($keep)
        ->test(StudentAttendanceReports::class)
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'month', 'month' => '2026-09', 'view' => 'calendar', 'for' => $this->for, 'sort' => 'lowest']))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'month', 'month' => '2026-09', 'view' => 'people', 'absent' => 1, 'for' => $this->for, 'sort' => 'lowest']))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'month', 'month' => '2026-09', 'view' => 'people', 'low' => 1, 'for' => $this->for, 'sort' => 'lowest']));
});

it('links the student year cards to the rows, and working days to the latest month', function () {
    $route = 'reports.attendance.students';

    // Every section: the scope stays out of the link, the month opens the section in view.
    Livewire::actingAs($this->user)
        ->withQueryParams(['report' => 'year'])
        ->test(StudentAttendanceReports::class)
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'year', 'sort' => 'lowest', 'for' => $this->for]))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'month', 'month' => '2026-09', 'view' => 'calendar', 'for' => $this->for]))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'year', 'absent' => 1, 'for' => $this->for]))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'year', 'low' => 1, 'for' => $this->for]));

    // One section's year: the scope is kept, and its month is that section's.
    Livewire::actingAs($this->user)
        ->withQueryParams(['report' => 'year', 'scope' => $this->for])
        ->test(StudentAttendanceReports::class)
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'year', 'low' => 1, 'for' => $this->for, 'scope' => $this->for]))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'month', 'month' => '2026-09', 'view' => 'calendar', 'for' => $this->for, 'scope' => $this->for]));
});

it('links the staff month and year cards on the staff screen', function () {
    $teacher = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $this->attendance->saveStaff(Carbon::parse('2026-09-08'), [$teacher->id => ['status' => 'A']]);
    $route = 'reports.attendance.staff';

    Livewire::actingAs($this->user)
        ->withQueryParams(['month' => '2026-09'])
        ->test(StaffAttendanceReports::class)
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'month', 'month' => '2026-09', 'view' => 'calendar']))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'month', 'month' => '2026-09', 'view' => 'people', 'absent' => 1]))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'month', 'month' => '2026-09', 'view' => 'people', 'low' => 1]))
        ->assertDontSeeHtml(route('reports.attendance.students'));

    Livewire::actingAs($this->user)
        ->withQueryParams(['report' => 'year'])
        ->test(StaffAttendanceReports::class)
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'year', 'sort' => 'lowest']))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'month', 'month' => '2026-09', 'view' => 'calendar']))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'year', 'absent' => 1]))
        ->assertSeeHtml(attendanceCardHref($route, ['report' => 'year', 'low' => 1]));
});

it('opens a closed session\'s working days on its last month', function () {
    $this->travelTo(Carbon::parse('2027-06-10 10:00'));

    Livewire::actingAs($this->user)
        ->withQueryParams(['report' => 'year'])
        ->test(StaffAttendanceReports::class)
        ->assertSeeHtml(attendanceCardHref('reports.attendance.staff', ['report' => 'month', 'month' => '2027-03', 'view' => 'calendar']));
});

it('reads the filters from the address and marks who they keep', function () {
    $html = Livewire::actingAs($this->user)
        ->withQueryParams(['month' => '2026-09', 'for' => $this->for, 'absent' => '1', 'low' => '1'])
        ->test(StudentAttendanceReports::class)
        ->assertSet('absentOnly', true)
        ->assertSet('lowOnly', true)
        ->assertSeeHtml("entangle('absentOnly')")
        ->html();

    // The people list tags each card, and the filters keep only Bela.
    expect(substr_count($html, 'data-absent="1"'))->toBe(1)
        ->and(substr_count($html, 'data-absent="0"'))->toBe(1)
        ->and($html)->toMatch('/data-hay="2 bela[^"]*"\s+data-low="1"\s+data-absent="1"/');

    // The year rows carry the same tags.
    $year = Livewire::actingAs($this->user)
        ->withQueryParams(['report' => 'year', 'scope' => $this->for, 'absent' => '1'])
        ->test(StudentAttendanceReports::class)
        ->assertSet('absentOnly', true);

    expect($year->viewData('yearAbsentCount'))->toBe(1)
        ->and(substr_count($year->html(), 'data-absent="1"'))->toBe(1);

    // Off by default, and off as Livewire writes it back into the address.
    Livewire::actingAs($this->user)
        ->withQueryParams([])
        ->test(StudentAttendanceReports::class)
        ->assertSet('absentOnly', false)
        ->assertSet('lowOnly', false);

    Livewire::actingAs($this->user)
        ->withQueryParams(['absent' => 'false', 'low' => 'true'])
        ->test(StudentAttendanceReports::class)
        ->assertSet('absentOnly', false)
        ->assertSet('lowOnly', true);
});

it('leaves the cards as plain figures for a reader the report would refuse', function () {
    Gate::define('reports.attendance.staff', fn () => false);

    Livewire::actingAs($this->user)
        ->withQueryParams(['month' => '2026-09'])
        ->test(StaffAttendanceReports::class)
        ->assertDontSeeHtml('view=calendar')
        ->assertDontSeeHtml('absent=1');
});
