<?php

use App\Livewire\Dashboard;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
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
    Livewire::actingAs(User::factory()->create())
        ->test(Dashboard::class)
        ->assertSee('Attendance today')
        ->assertSee('Staff attendance today')
        ->call('setRange', 'week')
        ->assertSee('Average attendance')
        ->assertSee('Staff attendance')
        // Standing figures are a position, not a period total.
        ->assertSee('Students enrolled')
        ->assertSee('Leave requests')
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

    Livewire::actingAs(User::factory()->create())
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
    Livewire::actingAs(User::factory()->create())
        ->test(Dashboard::class)
        ->assertSee('Students enrolled')
        ->assertDontSeeHtml('wire:navigate class="flex flex-col gap-5');
});
