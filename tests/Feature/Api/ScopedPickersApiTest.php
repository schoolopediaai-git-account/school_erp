<?php

use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\Timetable;
use App\Models\User;
use App\Services\TimetableSetupService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/*
| What the app's pickers and calendar are built from, sent by the server
| rather than worked out on a phone: the attendance month's own count of days
| still to take and the school's today; the student list's Class and Section
| filters; the timetable's class list; and the school's working days on a
| week. A teacher is offered only the sections she is class teacher of.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    foreach ([$this->six, $this->seven] as $class) {
        foreach ([$this->a, $this->b] as $section) {
            $class->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
        }
    }

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $this->aarav = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Aarav']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->aarav->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'roll_no' => 1, 'status' => 'ACTIVE',
    ]);

    $this->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'first_name' => 'Jyoti', 'last_name' => 'Verma']);

    // Jyoti is class teacher of VI A only.
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $this->staff->id,
    ]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
});

// ------------------------------------------------------ attendance calendar

it('counts the month’s days still to take, and says what today is', function () {
    // The 8th is fully marked: it is not still to take.
    StudentAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->aarav->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'date' => '2026-09-08', 'status' => 'P',
    ]);

    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    $data = $this->getJson('/api/v1/attendance/calendar?month=2026-09')
        ->assertOk()
        ->assertJsonPath('data.today', '2026-09-09')
        ->json('data');

    $toTake = collect($data['days'])->whereIn('state', ['none', 'part']);

    expect($data['pending'])->toBe($toTake->count())
        ->and($data['pending'])->toBeGreaterThan(0)
        ->and($toTake->pluck('date')->all())->not->toContain('2026-09-08')
        // Neither a Sunday nor a day still to come is waiting to be taken.
        ->and($toTake->pluck('date')->all())->not->toContain('2026-09-06')
        ->and($toTake->pluck('date')->all())->not->toContain('2026-09-10');
});

// ----------------------------------------------------- student list filters

it('offers a teacher only her own class-teacher sections to filter the students by', function () {
    Sanctum::actingAs($this->teacher, ['students.view']);

    $this->getJson('/api/v1/students/filters')
        ->assertOk()
        ->assertJsonPath('data.classes', [[
            'id' => $this->six->id, 'code' => 'VI', 'name' => 'Class VI',
            'sections' => [['id' => $this->a->id, 'name' => 'A']],
        ]]);
});

it('offers the office every class, each with its own sections', function () {
    Sanctum::actingAs($this->admin, ['students.view']);

    $classes = $this->getJson('/api/v1/students/filters')->assertOk()->json('data.classes');

    expect(collect($classes)->pluck('code')->all())->toBe(['VI', 'VII'])
        ->and(collect($classes[1]['sections'])->pluck('name')->all())->toBe(['A', 'B']);
});

it('offers a whole class with every section to its class teacher, and nothing to somebody who teaches nothing', function () {
    ClassTeacher::query()->update(['section_id' => null]);
    app(TeachingScope::class)->forget();

    Sanctum::actingAs($this->teacher, ['students.view']);
    $classes = $this->getJson('/api/v1/students/filters')->assertOk()->json('data.classes');
    expect(collect($classes)->pluck('code')->all())->toBe(['VI'])
        ->and(collect($classes[0]['sections'])->pluck('name')->all())->toBe(['A', 'B']);

    ClassTeacher::query()->delete();
    app(TeachingScope::class)->forget();
    $this->getJson('/api/v1/students/filters')->assertOk()->assertJsonPath('data.classes', []);
});

// ----------------------------------------------------------------- timetable

it('offers a teacher only her own class-teacher sections on the timetable', function () {
    Sanctum::actingAs($this->teacher, ['timetable.view']);

    $this->getJson('/api/v1/timetable/classes')
        ->assertOk()
        ->assertJsonPath('data.classes.0.code', 'VI')
        ->assertJsonPath('data.classes.0.sections', [['id' => $this->a->id, 'name' => 'A']])
        ->assertJsonCount(1, 'data.classes');

    Sanctum::actingAs($this->admin, ['timetable.view']);
    $this->getJson('/api/v1/timetable/classes')->assertOk()->assertJsonCount(2, 'data.classes');
});

it('sends the school’s working days with a week, from the class’s bell', function () {
    app(TimetableSetupService::class)->saveSchedule(['name' => 'Main', 'days' => [1 => 2, 2 => 2, 3 => 2, 4 => 2, 5 => 2], 'slots' => [
        ['kind' => 'PERIOD', 'starts_at' => '08:00', 'ends_at' => '08:40'],
        ['kind' => 'PERIOD', 'starts_at' => '08:40', 'ends_at' => '09:20'],
    ]]);
    Timetable::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'name' => 'Term 1', 'status' => Timetable::PUBLISHED, 'effective_from' => '2026-06-01', 'published_at' => now()]);

    Sanctum::actingAs($this->teacher, ['timetable.view']);

    // A five-day school: Monday to Friday, never an assumed Saturday.
    $this->getJson('/api/v1/timetable/section?class=VI&section=A')->assertOk()
        ->assertJsonPath('data.days', [1, 2, 3, 4, 5]);
    $this->getJson('/api/v1/timetable/mine')->assertOk()
        ->assertJsonPath('data.days', [1, 2, 3, 4, 5]);
});

it('opens a section’s week only for a section the person may open, as the picker offers', function () {
    Timetable::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'name' => 'Term 1', 'status' => Timetable::PUBLISHED, 'effective_from' => '2026-06-01', 'published_at' => now()]);

    Sanctum::actingAs($this->teacher, ['timetable.view']);

    // Her own VI A opens; VI B, VII A and the whole of VI do not.
    $this->getJson('/api/v1/timetable/section?class=VI&section=A')->assertOk()
        ->assertJsonPath('data.for', ['class' => 'VI', 'section' => 'A']);

    foreach (['class=VI&section=B', 'class=VII&section=A', 'class=VI'] as $query) {
        $this->getJson("/api/v1/timetable/section?{$query}")->assertForbidden()
            ->assertJson(['code' => 'forbidden', 'message' => 'This is not a class you teach.']);
    }

    // Her own week still opens.
    $this->getJson('/api/v1/timetable/mine')->assertOk();

    // The office (students.all) opens any section.
    Sanctum::actingAs($this->admin, ['timetable.view']);
    $this->getJson('/api/v1/timetable/section?class=VII&section=B')->assertOk()
        ->assertJsonPath('data.for', ['class' => 'VII', 'section' => 'B']);
});
