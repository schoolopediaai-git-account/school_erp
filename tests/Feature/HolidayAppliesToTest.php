<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Attendance\HolidayList;
use App\Livewire\Attendance\StaffAttendance as StaffAttendanceScreen;
use App\Livewire\Attendance\StudentAttendance as StudentAttendanceScreen;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Who a holiday is for (payroll design §5.3): students only (a PTM day - the
| staff still come), staff only, or both. Student attendance reads student
| holidays, staff attendance, staff working days and leave read staff ones.
|
| Clock: Wednesday 9 September 2026. 8 Sept is a Tuesday, 10 Sept a Thursday.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Aarav']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $this->class->id,
        'section_id' => $this->section->id, 'roll_no' => 1, 'status' => 'ACTIVE',
    ]);

    $this->staff = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->user);

    $this->attendance = app(AttendanceService::class);
});

function holiday(string $date, string $for, string $name = 'Day off'): Holiday
{
    return Holiday::create(['date' => $date, 'name' => $name, 'applies_to' => $for]);
}

it('treats an existing holiday as one for both, as before the choice existed', function () {
    $old = Holiday::create(['date' => '2026-09-08', 'name' => 'Old holiday']);

    expect($old->fresh()->applies_to)->toBe(Holiday::APPLIES_BOTH)
        ->and($this->attendance->markingRefusal(Carbon::parse('2026-09-08'), Holiday::APPLIES_STUDENTS))->toContain('Old holiday')
        ->and($this->attendance->markingRefusal(Carbon::parse('2026-09-08'), Holiday::APPLIES_STAFF))->toContain('Old holiday')
        ->and($this->attendance->markingRefusal(Carbon::parse('2026-09-08')))->toContain('Old holiday');
});

it('shuts a students-only holiday for students and keeps it a working day for staff', function () {
    holiday('2026-09-08', Holiday::APPLIES_STUDENTS, 'PTM');
    $day = Carbon::parse('2026-09-08');

    expect($this->attendance->markingRefusal($day, Holiday::APPLIES_STUDENTS))->toContain('PTM')
        ->and($this->attendance->markingRefusal($day, Holiday::APPLIES_STAFF))->toBeNull()
        ->and($this->attendance->holidayOn($day, Holiday::APPLIES_STAFF))->toBeNull()
        ->and($this->attendance->pickerHolidays(Holiday::APPLIES_STAFF))->toBe([])
        ->and($this->attendance->pickerHolidays(Holiday::APPLIES_STUDENTS))->toBe(['2026-09-08' => 'PTM']);

    // The staff register takes the day; the class register refuses it.
    $this->attendance->saveStaff($day, []);
    expect(StaffAttendance::whereDate('date', '2026-09-08')->count())->toBe(1);

    expect(fn () => $this->attendance->saveSection($this->class, $this->section, $day, []))->toThrow(DomainRefusal::class, 'PTM');
});

it('shuts a staff-only holiday for staff and keeps it a school day for students', function () {
    holiday('2026-09-08', Holiday::APPLIES_STAFF, 'Staff picnic');
    $day = Carbon::parse('2026-09-08');

    $this->attendance->saveSection($this->class, $this->section, $day, []);

    expect(StudentAttendance::whereDate('date', '2026-09-08')->count())->toBe(1)
        ->and(fn () => $this->attendance->saveStaff($day, []))->toThrow(DomainRefusal::class, 'Staff picnic')
        ->and(fn () => $this->attendance->markStaffDay($this->staff, $day, Status::PRESENT))->toThrow(DomainRefusal::class);
});

it('paints each register with its own holidays', function () {
    holiday('2026-09-08', Holiday::APPLIES_STUDENTS, 'PTM');
    holiday('2026-09-10', Holiday::APPLIES_STAFF, 'Staff day');

    $closed = fn (array $days) => collect($days)->filter(fn ($d) => $d['closed'] && ! $d['date']->isSunday() && $d['date']->month === 9)
        ->map(fn ($d) => $d['date']->toDateString())->values()->all();

    expect($closed($this->attendance->staffRegister(2026, 9)['days']))->toBe(['2026-09-10'])
        ->and($closed($this->attendance->studentRegister($this->class, $this->section, 2026, 9)['days']))->toBe(['2026-09-08'])
        ->and($closed($this->attendance->monthDays(2026, 9)))->toBe(['2026-09-08', '2026-09-10']);
});

it('counts a students-only holiday inside a leave as leave, and a staff holiday not', function () {
    $leave = app(LeaveService::class);

    // Mon 14 - Fri 18 September: five working days.
    expect($leave->workingDays(Carbon::parse('2026-09-14'), Carbon::parse('2026-09-18')))->toBe(5.0);

    holiday('2026-09-15', Holiday::APPLIES_STUDENTS, 'PTM');
    expect($leave->workingDays(Carbon::parse('2026-09-14'), Carbon::parse('2026-09-18')))->toBe(5.0);

    holiday('2026-09-16', Holiday::APPLIES_STAFF, 'Staff day');
    holiday('2026-09-17', Holiday::APPLIES_BOTH, 'Festival');
    expect($leave->workingDays(Carbon::parse('2026-09-14'), Carbon::parse('2026-09-18')))->toBe(3.0)
        ->and($leave->pickerHolidays())->toBe(['2026-09-16' => 'Staff day', '2026-09-17' => 'Festival']);
});

it('refuses a holiday only over the register it shuts, and widens a day to both', function () {
    $this->attendance->saveStaff(Carbon::parse('2026-09-08'), []);

    // Staff were marked on the 8th: a staff holiday is refused, a students' one is not.
    expect(fn () => $this->attendance->declareHoliday(Carbon::parse('2026-09-08'), null, 'Rain', Holiday::APPLIES_STAFF))
        ->toThrow(DomainRefusal::class, 'already been taken');

    expect($this->attendance->declareHoliday(Carbon::parse('2026-09-08'), null, 'PTM', Holiday::APPLIES_STUDENTS))->toBe(1)
        ->and(Holiday::sole()->applies_to)->toBe(Holiday::APPLIES_STUDENTS);

    // The 7th, staff only, then students as well: one holiday for both.
    $this->attendance->declareHoliday(Carbon::parse('2026-09-07'), null, 'Staff day', Holiday::APPLIES_STAFF);
    expect($this->attendance->declareHoliday(Carbon::parse('2026-09-07'), null, 'Staff day', Holiday::APPLIES_STUDENTS))->toBe(1)
        ->and(Holiday::whereDate('date', '2026-09-07')->sole()->applies_to)->toBe(Holiday::APPLIES_BOTH)
        ->and($this->attendance->declareHoliday(Carbon::parse('2026-09-07'), null, 'Staff day', Holiday::APPLIES_STAFF))->toBe(0);
});

it('adds a holiday for whom the screen says, both by default', function () {
    Livewire::test(HolidayList::class)
        ->assertSet('form.applies_to', Holiday::APPLIES_BOTH)
        ->assertSee('Holiday for')
        ->assertSee('Students only')
        ->set('form.name', 'PTM')
        ->set('form.from', '2026-09-12')
        ->set('form.applies_to', Holiday::APPLIES_STUDENTS)
        ->call('add')
        ->assertHasNoErrors()
        ->assertSet('form.applies_to', Holiday::APPLIES_BOTH)
        ->assertSee('PTM');

    expect(Holiday::sole()->applies_to)->toBe(Holiday::APPLIES_STUDENTS);

    Livewire::test(HolidayList::class)
        ->set('form.name', 'Diwali')
        ->set('form.from', '2026-09-14')
        ->call('add')
        ->assertHasNoErrors();

    expect(Holiday::whereDate('date', '2026-09-14')->sole()->applies_to)->toBe(Holiday::APPLIES_BOTH);
});

it('refuses an audience that is not one', function () {
    Livewire::test(HolidayList::class)
        ->set('form.name', 'Odd')
        ->set('form.from', '2026-09-12')
        ->set('form.applies_to', 'teachers')
        ->call('add')
        ->assertHasErrors('form.applies_to');

    expect(Holiday::count())->toBe(0);
});

it('shows each marking screen only its own holidays', function () {
    holiday('2026-09-08', Holiday::APPLIES_STUDENTS, 'PTM');

    Livewire::test(StaffAttendanceScreen::class)
        ->set('date', '2026-09-08')
        ->assertDontSee('Holiday — no attendance')
        ->assertSee('Asha');

    Livewire::withQueryParams(['date' => '2026-09-08', 'class' => $this->class->id, 'section' => $this->section->id])
        ->test(StudentAttendanceScreen::class)
        ->assertSee('Holiday — no attendance');
});
