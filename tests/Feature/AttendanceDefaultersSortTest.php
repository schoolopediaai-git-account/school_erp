<?php

use App\Livewire\Reports\StudentAttendanceReports;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Attendance reports -> Below N%: Student, Class, Days marked, Absent and
| Attendance sort the list. Lowest attendance first by default, as always.
|
| The clock is pinned to Wednesday 9 September 2026.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    $enrol = function (SchoolClass $class, ?Section $section, ?string $roll, string $first) use ($session) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Kumar']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $section?->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    // As text, roll "10" would come before roll "2".
    $bina = $enrol($six, $a, '10', 'Bina');
    $chetan = $enrol($six, $a, '2', 'Chetan');
    $dev = $enrol($six, $a, null, 'Dev');
    $arya = $enrol($seven, null, '2', 'Arya');

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    // Class VI A, four days: Bina away three (25%), Chetan two (50%), Dev one (75%).
    $attendance = app(AttendanceService::class);
    $away = [
        '2026-09-01' => [$bina, $chetan, $dev],
        '2026-09-02' => [$bina, $chetan],
        '2026-09-03' => [$bina],
        '2026-09-04' => [],
    ];
    foreach ($away as $day => $absent) {
        $attendance->saveSection($six, $a, Carbon::parse($day), collect($absent)->mapWithKeys(fn ($s) => [$s->id => ['status' => 'A']])->all());
    }

    // Class VII, two days: Arya away one (50%).
    $attendance->saveSection($seven, null, Carbon::parse('2026-09-01'), [$arya->id => ['status' => 'A']]);
    $attendance->saveSection($seven, null, Carbon::parse('2026-09-02'), []);
});

function defaultersScreen()
{
    return Livewire::actingAs(test()->admin)
        ->withQueryParams(['report' => 'defaulters', 'from' => '2026-09-01', 'to' => '2026-09-09', 'below' => 90])
        ->test(StudentAttendanceReports::class);
}

it('puts the lowest attendance first by default', function () {
    defaultersScreen()
        ->assertSet('defaultersBy', 'percent')
        ->assertSee('lowest first')
        ->assertSeeInOrder(['Bina Kumar', 'Arya Kumar', 'Chetan Kumar', 'Dev Kumar']);
});

it('turns the direction round on a second click', function () {
    defaultersScreen()
        ->call('sortOn', 'percent')
        ->assertSet('defaultersDir', 'desc')
        ->assertDontSee('lowest first')
        ->assertSeeInOrder(['Dev Kumar', 'Arya Kumar', 'Chetan Kumar', 'Bina Kumar']);
});

it('sorts by class, then roll number as a number, a blank roll last either way', function () {
    defaultersScreen()
        ->call('sortOn', 'class')
        ->assertSeeInOrder(['Chetan Kumar', 'Bina Kumar', 'Dev Kumar', 'Arya Kumar'])
        ->call('sortOn', 'class')
        ->assertSeeInOrder(['Arya Kumar', 'Bina Kumar', 'Chetan Kumar', 'Dev Kumar']);
});

it('sorts by days marked and by absences', function () {
    defaultersScreen()
        ->call('sortOn', 'marked')
        ->assertSeeInOrder(['Arya Kumar', 'Bina Kumar', 'Chetan Kumar', 'Dev Kumar'])
        ->call('sortOn', 'absent')
        ->call('sortOn', 'absent')
        ->assertSeeInOrder(['Bina Kumar', 'Chetan Kumar', 'Arya Kumar', 'Dev Kumar']);
});

it('leaves the month report its own sort, and ignores a column it does not sort by', function () {
    defaultersScreen()
        ->call('sortOn', 'admission')
        ->assertSet('defaultersBy', 'percent')
        ->assertSet('defaultersDir', 'asc')
        ->call('sortOn', 'name')
        ->assertSet('sort', 'roll');
});

it('exports the list in the order on screen', function () {
    defaultersScreen()
        ->call('sortOn', 'name')
        ->call('export')
        ->assertFileDownloaded('attendance-below-90-2026-09-01-to-2026-09-09.xlsx');
});
