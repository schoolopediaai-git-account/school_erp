<?php

use App\Events\AttendanceMarked;
use App\Livewire\Attendance\HolidayList;
use App\Livewire\Attendance\StaffAttendance as StaffAttendanceScreen;
use App\Livewire\Attendance\StudentAttendance as StudentAttendanceScreen;
use App\Livewire\Dashboard;
use App\Livewire\Reports\StaffAttendanceReports;
use App\Livewire\Reports\StudentAttendanceReports;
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
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

/*
| Attendance for students and staff: which days can be marked, saving a whole
| section at once, the staff register, the monthly register, holidays, and the
| dashboard reading it all back.
|
| The clock is pinned to Wednesday 9 September 2026, so "Sunday", "tomorrow"
| and "a holiday" are the same days on every run.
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
    $this->sectionA = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->sectionB = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    foreach ([$this->sectionA, $this->sectionB] as $section) {
        $this->class->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $enrol = function (Section $section, int $roll, string $first) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first]);
        Enrollment::create([
            'school_id' => $this->school->id,
            'academic_session_id' => $this->session->id,
            'student_id' => $student->id,
            'school_class_id' => $this->class->id,
            'section_id' => $section->id,
            'roll_no' => $roll,
            'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol($this->sectionA, 1, 'Aarav');
    $this->bela = $enrol($this->sectionA, 2, 'Bela');
    $this->chirag = $enrol($this->sectionA, 3, 'Chirag');
    $this->other = $enrol($this->sectionB, 1, 'Dhruv');

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->attendance = app(AttendanceService::class);
});

// ------------------------------------------------------------------ calendar

it('refuses Sundays, holidays, tomorrow and days outside the session', function () {
    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-09-08', 'name' => 'Ganesh Chaturthi']);

    expect($this->attendance->markingRefusal(Carbon::parse('2026-09-09')))->toBeNull()
        ->and($this->attendance->markingRefusal(Carbon::parse('2026-09-06')))->toContain('weekly holiday')
        ->and($this->attendance->markingRefusal(Carbon::parse('2026-09-08')))->toContain('Ganesh Chaturthi')
        ->and($this->attendance->markingRefusal(Carbon::parse('2026-09-10')))->toContain('not come yet')
        ->and($this->attendance->markingRefusal(Carbon::parse('2026-03-20')))->toContain('outside');
});

it('walks back over Sundays and holidays for the recent working days', function () {
    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-09-08', 'name' => 'Holiday']);

    $days = array_map(fn ($d) => $d->toDateString(), $this->attendance->recentWorkingDays(Carbon::parse('2026-09-09'), 4));

    expect($days)->toBe(['2026-09-04', '2026-09-05', '2026-09-07', '2026-09-09']);
});

// ------------------------------------------------------------------ students

it('saves a whole section, marking anyone not sent as present', function () {
    Event::fake([AttendanceMarked::class]);

    $counts = $this->attendance->saveSection($this->class, $this->sectionA, today(), [
        $this->bela->id => ['status' => 'A', 'remark' => 'Fever'],
    ], $this->user->id);

    expect($counts)->toMatchArray(['P' => 2, 'A' => 1])
        ->and(StudentAttendance::where('student_id', $this->aarav->id)->value('status'))->toBe('P')
        ->and(StudentAttendance::where('student_id', $this->bela->id)->first()->remark)->toBe('Fever')
        // Section B is somebody else's register.
        ->and(StudentAttendance::where('student_id', $this->other->id)->exists())->toBeFalse();

    Event::assertDispatched(AttendanceMarked::class, fn ($e) => $e->scope === 'students' && $e->absentIds === [$this->bela->id]);
});

it('updates a day on a second save instead of counting it twice', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, today(), [$this->aarav->id => ['status' => 'A']]);
    $this->attendance->saveSection($this->class, $this->sectionA, today(), [$this->aarav->id => ['status' => 'L']]);

    expect(StudentAttendance::where('student_id', $this->aarav->id)->count())->toBe(1)
        ->and(StudentAttendance::where('student_id', $this->aarav->id)->value('status'))->toBe('L');
});

it('saves preparation leave for a student and counts it as a day attended', function () {
    $counts = $this->attendance->saveSection($this->class, $this->sectionA, today(), [
        $this->aarav->id => ['status' => 'PL'],
    ]);

    expect($counts)->toMatchArray(['P' => 2, 'PL' => 1])
        ->and(StudentAttendance::where('student_id', $this->aarav->id)->value('status'))->toBe('PL')
        ->and(AttendanceStatus::weight('PL'))->toBe(1.0)
        // Staff have no preparation leave.
        ->and(AttendanceStatus::forStaff())->not->toContain('PL');
});

it('marks RTE students with a badge beside the name on the marking screen', function () {
    $this->aarav->update(['is_rte' => true]);
    $this->bela->update(['concession_type_id' => app(LookupCatalogue::class)->id('concession_type', 'RTE')]);

    $html = Livewire::actingAs($this->user)
        ->test(StudentAttendanceScreen::class)
        ->call('open', $this->class->id, $this->sectionA->id)
        ->html();
    $html = preg_replace('/<!--\[if (?:END)?BLOCK\]><!\[endif\]-->/', '', $html); // Livewire's @if markers

    // Ticked RTE and RTE as the concession both get it; Chirag does not.
    expect($html)->toMatch('/Aarav [^<]*<\/span>\s*<span data-rte/')
        ->and($html)->toMatch('/Bela [^<]*<\/span>\s*<span data-rte/')
        ->and($html)->not->toMatch('/Chirag [^<]*<\/span>\s*<span data-rte/')
        ->and(substr_count($html, 'data-rte'))->toBe(2);
});

it('ignores a student who is not on the section\'s roll', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, today(), [$this->other->id => ['status' => 'A']]);

    expect(StudentAttendance::where('student_id', $this->other->id)->exists())->toBeFalse();
});

it('marks a section from the screen in one call', function () {
    Livewire::actingAs($this->user)
        ->test(StudentAttendanceScreen::class)
        ->assertSee('VI / A')
        ->call('open', $this->class->id, $this->sectionA->id)
        ->assertSee('Aarav')
        ->assertDontSee('Dhruv')
        ->call('save', [$this->aarav->id => 'P', $this->bela->id => 'A', $this->chirag->id => 'H'], [$this->bela->id => ['remark' => 'Wedding']])
        ->assertReturned(true)
        ->assertDispatched('toast');

    expect(StudentAttendance::count())->toBe(3)
        ->and(StudentAttendance::where('student_id', $this->chirag->id)->value('status'))->toBe('H')
        ->and(StudentAttendance::where('student_id', $this->bela->id)->value('marked_by'))->toBe($this->user->id);
});

it('opens a register from the class and section pickers', function () {
    Livewire::actingAs($this->user)
        ->test(StudentAttendanceScreen::class)
        ->set('classId', $this->class->id)
        // Two sections: the teacher has to say which.
        ->assertSet('sectionId', null)
        ->assertSee('Now choose the section to mark.')
        ->set('sectionId', $this->sectionB->id)
        ->assertSee('Dhruv')
        ->assertDontSee('Aarav');
});

it('leaves even the only section for you to pick', function () {
    $solo = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $solo->sections()->attach($this->sectionA->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Esha']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
        'school_class_id' => $solo->id, 'section_id' => $this->sectionA->id, 'roll_no' => 1, 'status' => 'ACTIVE',
    ]);

    Livewire::actingAs($this->user)
        ->test(StudentAttendanceScreen::class)
        ->set('classId', $solo->id)
        ->assertSet('sectionId', null)
        ->assertSee('Now choose the section to mark.')
        ->set('sectionId', $this->sectionA->id)
        ->assertSee('Esha');
});

it('declares a holiday for the whole school from the marking screen, and takes it back', function () {
    $component = Livewire::actingAs($this->user)
        ->test(StaffAttendanceScreen::class)
        ->set('date', '2026-09-08')
        ->set('declaring', true)
        ->set('holidayReason', '')
        ->call('declareHoliday')
        ->assertHasErrors('holidayReason')
        ->set('holidayReason', 'Heavy rain')
        ->call('declareHoliday')
        ->assertHasNoErrors()
        ->assertSee('Heavy rain');

    expect(Holiday::whereDate('date', '2026-09-08')->value('name'))->toBe('Heavy rain')
        // Every class shuts, not just the one on screen.
        ->and($this->attendance->markingRefusal(Carbon::parse('2026-09-08')))->toContain('Heavy rain');

    $component->call('undoHoliday');

    expect(Holiday::count())->toBe(0);
});

it('says no on a Sunday and saves nothing', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['date' => '2026-09-06', 'class' => $this->class->id, 'section' => $this->sectionA->id])
        ->test(StudentAttendanceScreen::class)
        ->assertSee('Holiday — no attendance')
        ->assertSee('weekly holiday')
        ->call('save', [$this->aarav->id => 'P'])
        ->assertReturned(false);

    expect(StudentAttendance::count())->toBe(0);
});

it('refuses a status it does not know', function () {
    Livewire::actingAs($this->user)
        ->test(StudentAttendanceScreen::class)
        ->call('open', $this->class->id, $this->sectionA->id)
        ->call('save', [$this->aarav->id => 'X'])
        ->assertReturned(false);

    expect(StudentAttendance::count())->toBe(0);
});

it('falls back to today for a date that is not a date', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['date' => 'yesterday-ish'])
        ->test(StudentAttendanceScreen::class)
        ->assertSet('date', '2026-09-09');
});

it('shows each section\'s state on the day sheet', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, today(), [$this->bela->id => ['status' => 'A']]);

    $sheet = $this->attendance->daySheet(today())->keyBy(fn ($r) => $r['section']->name);

    expect($sheet['A']['marked'])->toBe(3)
        ->and($sheet['A']['counts']['A'])->toBe(1)
        ->and($sheet['A']['percent'])->toBe(66.7)
        ->and($sheet['B']['marked'])->toBe(0);
});

// ------------------------------------------------------------------ staff

it('saves the staff register, starting somebody on long leave on leave', function () {
    $teacher = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $away = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ON_LEAVE', 'joined_on' => '2019-06-01']);
    $gone = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'RESIGNED', 'joined_on' => '2018-06-01', 'left_on' => '2026-08-31']);

    Livewire::actingAs($this->user)
        ->test(StaffAttendanceScreen::class)
        ->assertSee($teacher->fullName())
        ->assertDontSee($gone->fullName())
        ->call('save', [$teacher->id => 'L'], [$teacher->id => ['check_in' => '09:20', 'check_out' => '15:30']])
        ->assertReturned(true);

    $mark = StaffAttendance::where('staff_id', $teacher->id)->first();

    expect($mark->status)->toBe('L')
        ->and($mark->checkIn())->toBe('09:20')
        ->and(StaffAttendance::where('staff_id', $away->id)->value('status'))->toBe('LV')
        ->and(StaffAttendance::where('staff_id', $gone->id)->exists())->toBeFalse();
});

it('refuses a check-out before the check-in', function () {
    $teacher = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE']);

    Livewire::actingAs($this->user)
        ->test(StaffAttendanceScreen::class)
        ->call('save', [$teacher->id => 'P'], [$teacher->id => ['check_in' => '15:00', 'check_out' => '09:00']])
        ->assertReturned(false);

    expect(StaffAttendance::count())->toBe(0);
});

// ------------------------------------------------------------------ register

it('counts a month over the days actually marked, half day as half', function () {
    // Mon 7, Tue 8, Wed 9: present, half day, absent - then late on Fri 4.
    foreach (['2026-09-04' => 'L', '2026-09-07' => 'P', '2026-09-08' => 'H', '2026-09-09' => 'A'] as $day => $code) {
        $this->attendance->saveSection($this->class, $this->sectionA, Carbon::parse($day), [$this->aarav->id => ['status' => $code]]);
    }

    $register = $this->attendance->studentRegister($this->class, $this->sectionA, 2026, 9);
    $row = collect($register['rows'])->firstWhere('id', $this->aarav->id);

    expect($row['marked'])->toBe(4)
        ->and($row['attended'])->toBe(2.5)
        ->and($row['percent'])->toBe(62.5)
        ->and($row['marks']['2026-09-08'])->toBe('H')
        ->and(collect($register['days'])->firstWhere(fn ($d) => $d['date']->toDateString() === '2026-09-06')['closed'])->toBe('Sunday');
});

it('draws the register and exports it to Excel', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, today(), [$this->bela->id => ['status' => 'A']]);

    Livewire::actingAs($this->user)
        ->withQueryParams(['month' => '2026-09', 'for' => $this->class->id.'-'.$this->sectionA->id])
        ->test(StudentAttendanceReports::class)
        ->assertSee('Bela')
        ->assertSee('Low')
        ->call('export')
        ->assertFileDownloaded('attendance-class-vi-a-2026-09.xlsx');
});

it('reads the month as people, lowest first, or as a calendar of who was away', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, Carbon::parse('2026-09-08'), [$this->bela->id => ['status' => 'A']]);
    $this->attendance->saveSection($this->class, $this->sectionA, Carbon::parse('2026-09-09'), [
        $this->bela->id => ['status' => 'A'],
        $this->chirag->id => ['status' => 'L'],
    ]);

    $screen = Livewire::actingAs($this->user)
        ->withQueryParams(['month' => '2026-09', 'for' => $this->class->id.'-'.$this->sectionA->id, 'sort' => 'lowest'])
        ->test(StudentAttendanceReports::class)
        ->assertSet('view', 'people')
        ->assertSee('See the month');

    expect($screen->viewData('people')->pluck('name')->first())->toContain('Bela')
        ->and($screen->viewData('absences'))->toBe(2);

    $screen->call('setView', 'calendar')->assertSet('view', 'calendar')->assertSee('Tap a day');
    $calendar = $screen->viewData('calendar');
    $ninth = collect($calendar['days'])->firstWhere('day', 9);

    // 1 September 2026 is a Tuesday: one blank before it in a Monday-first week.
    expect($calendar['blanks'])->toBe(1)
        ->and($ninth['counts'])->toMatchArray(['P' => 1, 'A' => 1, 'L' => 1])
        ->and($ninth['percent'])->toBe(66.7)
        ->and($ninth['names']['A'][0])->toContain('Bela')
        ->and(collect($calendar['days'])->firstWhere('day', 6)['closed'])->toBe('Sunday');

    $screen->call('setView', 'sheet')->assertSet('view', 'sheet')
        ->call('setView', 'nonsense')->assertSet('view', 'people');
});

it('reads the staff month on its own screen', function () {
    $teacher = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $this->attendance->saveStaff(today(), [$teacher->id => ['status' => 'OD']]);

    Livewire::actingAs($this->user)
        ->withQueryParams(['month' => '2026-09'])
        ->test(StaffAttendanceReports::class)
        ->assertSee('Staff attendance reports')
        ->assertSee($teacher->fullName())
        ->assertSee('On duty')
        ->assertDontSee('Aarav')
        ->call('export')
        ->assertFileDownloaded('attendance-staff-2026-09.xlsx');
});

it('sums the session month by month, April to March, for one section', function () {
    // Two days in August, one in September; Sundays and the future are not working days.
    $this->attendance->saveSection($this->class, $this->sectionA, Carbon::parse('2026-08-10'), [$this->bela->id => ['status' => 'A']]);
    $this->attendance->saveSection($this->class, $this->sectionA, Carbon::parse('2026-08-11'), [$this->bela->id => ['status' => 'H']]);
    $this->attendance->saveSection($this->class, $this->sectionA, Carbon::parse('2026-09-09'), [$this->aarav->id => ['status' => 'A']]);

    $year = $this->attendance->studentYear($this->class, $this->sectionA);
    $bela = collect($year['rows'])->first(fn ($r) => str_contains($r['name'], 'Bela'));

    expect(array_column($year['months'], 'key'))->toBe(['2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12', '2027-01', '2027-02', '2027-03'])
        // 1-9 September 2026: nine days, one of them a Sunday.
        ->and($year['months'][5]['working'])->toBe(8)
        ->and($year['months'][6]['working'])->toBe(0)
        ->and($year['months'][6]['future'])->toBeTrue()
        ->and($bela['months']['2026-08']['percent'])->toBe(25.0)
        ->and($bela['months']['2026-09']['percent'])->toBe(100.0)
        ->and($bela['year']['marked'])->toBe(3)
        ->and($bela['year']['percent'])->toBe(50.0)
        ->and($year['totals']['2026-09']['percent'])->toBe(66.7)
        ->and($year['total']['absent'])->toBe(2);
});

it('shows every section by the year, and opens one to its students', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, Carbon::parse('2026-08-10'), [$this->bela->id => ['status' => 'A']]);
    $this->attendance->saveSection($this->class, $this->sectionB, Carbon::parse('2026-08-10'), []);

    $screen = Livewire::actingAs($this->user)
        ->withQueryParams(['report' => 'year'])
        ->test(StudentAttendanceReports::class)
        ->assertSet('scope', 'all')
        ->assertSee('Class VI · A')
        ->assertSee('Class VI · B')
        ->assertSee('Whole school');

    $rows = collect($screen->viewData('year')['rows'])->keyBy('name');

    expect($rows['Class VI · A']['months']['2026-08']['percent'])->toBe(66.7)
        ->and($rows['Class VI · B']['months']['2026-08']['percent'])->toBe(100.0);

    $key = $this->class->id.'-'.$this->sectionA->id;

    $screen->call('setScope', $key)
        ->assertSet('scope', $key)
        ->assertSee('Bela')
        ->assertDontSee('Dhruv')
        ->call('export')
        ->assertFileDownloaded('attendance-year-class-vi-a-2026-27.xlsx');

    // The section carries over to its month report.
    $screen->call('show', 'month')->assertSet('for', $key)
        ->call('show', 'year')->call('setScope', 'nonsense')->assertSet('scope', 'all');
});

it('sums the staff year month by month', function () {
    $teacher = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $this->attendance->saveStaff(Carbon::parse('2026-07-06'), [$teacher->id => ['status' => 'LV']]);
    $this->attendance->saveStaff(Carbon::parse('2026-07-07'), [$teacher->id => ['status' => 'P']]);

    $screen = Livewire::actingAs($this->user)
        ->withQueryParams(['report' => 'year'])
        ->test(StaffAttendanceReports::class)
        ->assertSee($teacher->fullName())
        ->assertSee('All staff');

    expect($screen->viewData('year')['rows'][0]['months']['2026-07']['percent'])->toBe(50.0)
        ->and($screen->viewData('yearLowCount'))->toBe(1);
});

// ------------------------------------------------------------------ holidays

it('adds a holiday break, skipping the Sunday inside it', function () {
    Livewire::actingAs($this->user)
        ->test(HolidayList::class)
        ->set('form.name', 'Diwali break')
        ->set('form.from', '2026-11-07')
        ->set('form.to', '2026-11-10')
        ->call('add')
        ->assertHasNoErrors();

    expect(Holiday::orderBy('date')->pluck('date')->map->toDateString()->all())
        ->toBe(['2026-11-07', '2026-11-09', '2026-11-10']);
});

it('will not turn a day that was already marked into a holiday', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, today(), []);

    Livewire::actingAs($this->user)
        ->test(HolidayList::class)
        ->set('form.name', 'Surprise')
        ->set('form.from', '2026-09-09')
        ->call('add')
        ->assertHasErrors('form.from');

    expect(Holiday::count())->toBe(0);
});

it('removes a holiday so the day can be marked again', function () {
    $holiday = Holiday::create(['school_id' => $this->school->id, 'date' => '2026-09-08', 'name' => 'Holiday']);

    Livewire::actingAs($this->user)
        ->test(HolidayList::class)
        ->set('confirmingDelete', $holiday->id)
        ->call('delete');

    expect(Holiday::count())->toBe(0)
        ->and($this->attendance->markingRefusal(Carbon::parse('2026-09-08')))->toBeNull();
});

// ------------------------------------------------------------------ dashboard

it('puts today\'s real attendance on the dashboard', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, today(), [$this->bela->id => ['status' => 'A']]);

    Livewire::actingAs($this->user)
        ->test(Dashboard::class)
        ->assertSee('66.7%')
        ->assertSee('2 present · 1 absent')
        // Section B has not been marked yet.
        ->assertSee('1 section still has to mark attendance today.');
});

it('draws today\'s attendance class by class, each bar opening that class\'s register', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, today(), [$this->bela->id => ['status' => 'A']]);

    // A second class with one section, nobody marked yet.
    $seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->session->id,
        'student_id' => Student::factory()->create(['school_id' => $this->school->id])->id,
        'school_class_id' => $seven->id,
        'section_id' => $this->sectionA->id,
        'roll_no' => 1,
        'status' => 'ACTIVE',
    ]);

    Livewire::actingAs($this->user)
        ->test(Dashboard::class)
        ->assertSee('Attendance today, by class')
        ->assertSee('1 of 2 classes marked')
        // VI: 3 of its 4 marked (section B not yet), 2 present of those 3.
        ->assertSee('3/4')
        ->assertSee('0/1')
        // VI is split into A and B: its bar opens today's sheet with VI picked.
        ->assertSeeHtml('href="'.e(route('attendance.index', ['date' => '2026-09-09', 'class' => $this->class->id])).'" wire:navigate')
        // VII has one register, so its bar opens that register straight away.
        ->assertSeeHtml('href="'.e(route('attendance.index', ['date' => '2026-09-09', 'class' => $seven->id, 'section' => $this->sectionA->id])).'" wire:navigate');
});

it('reads the class graph for the day picked above it, and today again after', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, Carbon::parse('2026-09-08'), [$this->bela->id => ['status' => 'A']]);

    Livewire::actingAs($this->user)
        ->withUrlParams(['day' => '2026-09-08'])
        ->test(Dashboard::class)
        ->assertSet('day', '2026-09-08')
        ->assertSee('Attendance on Tue, 8 Sep, by class')
        ->assertSee('3/4')
        // The bars open that day's register, not today's.
        ->assertSeeHtml('href="'.e(route('attendance.index', ['date' => '2026-09-08', 'class' => $this->class->id])).'" wire:navigate')
        // The tiles above are still about today.
        ->assertSee('Attendance today')
        ->call('today')
        ->assertSet('day', '')
        ->assertSee('Attendance today, by class');
});

it('reads a future or broken day on the graph as today', function () {
    Livewire::actingAs($this->user)->withUrlParams(['day' => '2026-09-10'])->test(Dashboard::class)->assertSet('day', '');
    Livewire::actingAs($this->user)->withUrlParams(['day' => 'yesterday'])->test(Dashboard::class)->assertSet('day', '');
});

it('says the school was closed when the graph is set to a Sunday', function () {
    Livewire::actingAs($this->user)
        ->withUrlParams(['day' => '2026-09-06'])
        ->test(Dashboard::class)
        ->assertSee('School closed');
});

// ------------------------------------------------------------------ reports

it('lists the students below the line, lowest first', function () {
    // Bela absent twice out of three, Chirag once, Aarav never.
    foreach (['2026-09-07', '2026-09-08', '2026-09-09'] as $i => $day) {
        $this->attendance->saveSection($this->class, $this->sectionA, Carbon::parse($day), array_filter([
            $this->bela->id => $i < 2 ? ['status' => 'A'] : null,
            $this->chirag->id => $i === 0 ? ['status' => 'A'] : null,
        ]));
    }

    Livewire::actingAs($this->user)
        ->withQueryParams(['report' => 'defaulters', 'from' => '2026-09-01', 'to' => '2026-09-09'])
        ->test(StudentAttendanceReports::class)
        ->assertSeeInOrder(['Bela', 'Chirag'])
        ->assertDontSee('Aarav')
        ->assertSee('33.3%')
        ->call('export')
        ->assertFileDownloaded('attendance-below-75-2026-09-01-to-2026-09-09.xlsx');
});

it('summarises every section over a range', function () {
    $this->attendance->saveSection($this->class, $this->sectionA, today(), [$this->bela->id => ['status' => 'A']]);

    $summary = $this->attendance->sectionTotals(Carbon::parse('2026-09-01'), today())->keyBy(fn ($r) => $r['section']->name);

    expect($summary['A']['roll'])->toBe(3)
        ->and($summary['A']['days'])->toBe(1)
        ->and($summary['A']['absences'])->toBe(1)
        ->and($summary['A']['percent'])->toBe(66.7)
        ->and($summary['B']['percent'])->toBeNull();

    Livewire::actingAs($this->user)
        ->withQueryParams(['report' => 'summary'])
        ->test(StudentAttendanceReports::class)
        ->assertSee('VI / A')
        ->assertSee('Not marked')
        ->call('export')
        ->assertFileDownloaded();
});

it('sends the old register and holiday addresses to their new homes', function () {
    $this->actingAs($this->user)->get('/attendance/register?month=2026-09')->assertRedirect(route('reports.attendance.students', ['month' => '2026-09']));
    $this->actingAs($this->user)->get('/attendance/holidays')->assertRedirect(route('settings.holidays'));
});

it('keeps marking, reports and holidays as separate menu entries', function () {
    $this->actingAs($this->user)
        ->get(route('attendance.index'))
        ->assertOk()
        ->assertSee('Student attendance')
        ->assertSee('Attendance · students')
        ->assertSee('Attendance · staff')
        ->assertSee('Holidays');
});

it('sends the old combined report address to the right screen', function () {
    $this->actingAs($this->user)->get('/reports/attendance?for=staff&month=2026-09')->assertRedirect(route('reports.attendance.staff', ['month' => '2026-09']));
    $this->actingAs($this->user)->get('/reports/attendance?report=register')->assertRedirect(route('reports.attendance.students', ['report' => 'register']));
});

it('hides a menu entry once its ability is defined and refused', function () {
    // What M01-09 will do: define the gate, and the menu follows.
    Gate::define('reports.attendance.staff', fn () => false);

    $this->actingAs($this->user)
        ->get(route('attendance.index'))
        ->assertOk()
        ->assertDontSee(route('reports.attendance.staff'))
        ->assertSee(route('reports.attendance.students'))
        ->assertSee(route('attendance.staff'));
});

it('opens on the session’s last day once the picked session is over, and keeps days inside it', function () {
    // Session rule (owner, 2026-12-06).
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31',
    ]);
    $this->user->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->user)->test(StudentAttendanceScreen::class)
        ->assertSet('date', '2026-03-31')
        ->call('shiftDay', 1)->assertSet('date', '2026-03-31')
        ->call('shiftDay', -1)->assertSet('date', '2026-03-30')
        ->call('goToday')->assertSet('date', '2026-03-31');

    // A bookmark from this year lands on the old year's nearest day.
    Livewire::actingAs($this->user)
        ->withQueryParams(['date' => '2026-09-01'])
        ->test(StudentAttendanceScreen::class)
        ->assertSet('date', '2026-03-31');

    Livewire::actingAs($this->user)
        ->withQueryParams(['date' => '2025-01-15'])
        ->test(StudentAttendanceScreen::class)
        ->assertSet('date', '2025-04-01');
});

it('stays on today when the picked session has not started yet', function () {
    // Owner, 2026-12-06: a coming session opens on today, never on a future day.
    $next = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2030-31', 'starts_on' => '2030-04-01', 'ends_on' => '2031-03-31',
    ]);
    $this->user->forceFill(['academic_session_id' => $next->id])->save();
    app(SchoolContext::class)->forget();

    $today = today()->toDateString();

    Livewire::actingAs($this->user)->test(StudentAttendanceScreen::class)
        ->assertSet('date', $today)
        ->call('shiftDay', 1)->assertSet('date', $today)
        ->call('goToday')->assertSet('date', $today);

    Livewire::actingAs($this->user)
        ->withQueryParams(['date' => '2030-06-01'])
        ->test(StudentAttendanceScreen::class)
        ->assertSet('date', $today);
});
