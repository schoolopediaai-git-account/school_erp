<?php

use App\Livewire\Attendance\MyAttendance;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\User;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Staff -> My attendance (owner, 2026-12-15): a staff member's own month on
| the website, read only, only their own record, months inside the session.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $teacher = Role::where('code', 'teacher')->value('id');
    $this->teacher = User::factory()->create(['role_id' => $teacher]);
    $this->asha = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'first_name' => 'Asha', 'status' => 'ACTIVE']);
    $this->colleague = User::factory()->create(['role_id' => $teacher]);
    $this->bharat = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $this->colleague->id, 'first_name' => 'Bharat', 'status' => 'ACTIVE']);

    $this->mark = fn (Staff $staff, string $date, string $status, array $extra = []) => StaffAttendance::query()->create($extra + [
        'staff_id' => $staff->id, 'date' => $date, 'status' => $status,
    ]);
});

it('shows a staff member their own month with its figures, and nobody else’s', function () {
    ($this->mark)($this->asha, '2026-09-07', 'P', ['source' => StaffAttendance::SOURCE_FACE]);
    ($this->mark)($this->asha, '2026-09-08', 'A');
    ($this->mark)($this->bharat, '2026-09-08', 'L');

    $this->actingAs($this->teacher)->get(route('attendance.mine'))->assertOk()->assertSee('My attendance');

    Livewire::actingAs($this->teacher)->test(MyAttendance::class)
        ->assertSet('month', '2026-09')
        ->assertSee('September 2026')
        ->assertSeeHtml('data-day="2026-09-07"')
        ->assertSee('Face')
        ->assertViewHas('data', fn (array $data) => $data['staff']['id'] === $this->asha->id
            && $data['totals']['P'] === 1 && $data['totals']['A'] === 1 && $data['totals']['L'] === 0);
});

it('moves month by month inside the session only', function () {
    Livewire::actingAs($this->teacher)->test(MyAttendance::class)
        ->call('previous')->assertSet('month', '2026-08')
        ->set('month', '2025-01')->assertSet('month', '2026-04')
        ->call('previous')->assertSet('month', '2026-04')
        ->set('month', '2030-05')->assertSet('month', '2027-03')
        ->call('next')->assertSet('month', '2027-03')
        ->set('month', 'nonsense')->assertSet('month', '2026-09');
});

it('says so when the login has no staff record, and needs the My attendance tick', function () {
    $clerkNoStaff = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    Livewire::actingAs($clerkNoStaff)->test(MyAttendance::class)->assertSee('This account is not linked to a staff record.');

    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    $this->actingAs($parent)->get(route('attendance.mine'))->assertForbidden();
});
