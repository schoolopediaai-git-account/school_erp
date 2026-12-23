<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\AttendanceDays;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\ExamAttendanceDay;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamAttendanceDaysService;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Services\MarkRegisterService;
use App\Support\Access\Abilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Navigation\Menu;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Exam attendance (ExamAttendanceDaysService, Examination -> Exam
| attendance): days attended out of days counted for an exam, worked out
| from Student attendance and corrected by hand.
|
| Wednesday 9 September 2026, session 2026-27. Class VIII, sections A
| (Aarav 1, Bela 2) and B (Chirag 1), sits Half Yearly in English. The
| register: Aarav present 2-5 June and 1 July, absent 2 July (5 of 6); Bela
| present on the four June days (4 of 4). Asha is VIII A's class teacher.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $this->days = app(ExamAttendanceDaysService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $structure->assignSection($this->eight, $this->a);
    $structure->assignSection($this->eight, $this->b);

    $this->english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33, 'type' => 'THEORY']);
    $structure->assignSubject($this->eight, $this->english);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->exam = $exams->saveExam(['name' => 'Half Yearly', 'classes' => [$this->eight->id]], null, $this->admin->id);
    app(MarkDistributionService::class)->save($this->exam, [$this->eight->id], [['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '100']]);
    $exams->includePaper($this->exam, $this->eight, $this->english);
    $this->theory = app(MarkDistributionService::class)->components($this->exam, $this->eight)->first()->id;

    $enrol = function (string $name, Section $section, int $roll) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'middle_name' => null, 'last_name' => 'Rao']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol('Aarav', $this->a, 1);
    $this->bela = $enrol('Bela', $this->a, 2);
    $this->chirag = $enrol('Chirag', $this->b, 1);

    $mark = function (Student $student, string $day, string $status) {
        StudentAttendance::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'date' => $day, 'status' => $status,
        ]);
    };

    foreach (['2026-06-02', '2026-06-03', '2026-06-04', '2026-06-05'] as $day) {
        $mark($this->aarav, $day, 'P');
        $mark($this->bela, $day, 'P');
    }
    $mark($this->aarav, '2026-07-01', 'P');
    $mark($this->aarav, '2026-07-02', 'A');

    $this->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $asha = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'status' => 'ACTIVE']);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'staff_id' => $asha->id,
    ]);

    // student first name => text, corrected
    $this->figures = fn () => $this->days->totals($this->exam->fresh(), $this->eight->id, $this->a->id)
        ->mapWithKeys(fn ($row, $sid) => [Student::find($sid)->first_name => [$row['text'], $row['corrected']]])
        ->sortKeys()->all();
});

// ------------------------------------------------------------- the figure

it('works out each student’s days from the daily register, session start to today', function () {
    expect(($this->figures)())->toBe([
        'Aarav' => ['5/6', false],
        'Bela' => ['4/4', false],
    ]);

    $period = $this->days->period($this->exam);
    expect($period['from']->toDateString())->toBe('2026-04-01')
        ->and($period['to']->toDateString())->toBe('2026-09-09')
        ->and($period['own_from'])->toBeFalse();
});

it('counts only the exam’s own days once they are set', function () {
    $this->days->setPeriod($this->exam, '2026-07-01', '2026-07-31');

    expect(($this->figures)())->toBe(['Aarav' => ['1/2', false]]);

    $this->days->setPeriod($this->exam->fresh(), null, '2026-06-30');

    expect(($this->figures)())->toBe(['Aarav' => ['4/4', false], 'Bela' => ['4/4', false]]);
});

it('refuses days outside the session, or the last before the first', function () {
    expect(fn () => $this->days->setPeriod($this->exam, '2026-03-01', null))->toThrow(DomainRefusal::class, 'inside the session')
        ->and(fn () => $this->days->setPeriod($this->exam, '2026-08-01', '2026-07-01'))->toThrow(DomainRefusal::class, 'comes before the first');
});

// -------------------------------------------------------------- correcting

it('keeps a typed figure over the register’s, and drops it when typed back or emptied', function () {
    $result = $this->days->save($this->exam, $this->eight, $this->a, [
        $this->aarav->id => ['attended' => '120.5', 'out_of' => '134'],
        $this->bela->id => ['attended' => '4', 'out_of' => '4'],
    ], $this->admin);

    expect($result)->toBe(['saved' => 2, 'errors' => []])
        ->and(($this->figures)())->toBe(['Aarav' => ['120.5/134', true], 'Bela' => ['4/4', false]])
        // The register's own figure is no correction.
        ->and(ExamAttendanceDay::query()->where('student_id', $this->bela->id)->exists())->toBeFalse();

    $this->days->save($this->exam, $this->eight, $this->a, [$this->aarav->id => ['attended' => '', 'out_of' => '']], $this->admin);

    expect(($this->figures)())->toBe(['Aarav' => ['5/6', false], 'Bela' => ['4/4', false]]);
});

it('gives a student the register never marked a typed figure', function () {
    $this->days->save($this->exam, $this->eight, $this->b, [$this->chirag->id => ['attended' => '100', 'out_of' => '110']], $this->admin);

    expect($this->days->totals($this->exam, $this->eight->id, $this->b->id)[$this->chirag->id]['text'])->toBe('100/110');
});

it('refuses a figure that cannot be, and saves the rest', function () {
    $result = $this->days->save($this->exam, $this->eight, $this->a, [
        $this->aarav->id => ['attended' => '140', 'out_of' => '134'],
        $this->bela->id => ['attended' => '12.3', 'out_of' => '20'],
        $this->chirag->id => ['attended' => '10', 'out_of' => '10'],
    ], $this->admin);

    expect($result['saved'])->toBe(0)
        ->and($result['errors'][$this->aarav->id])->toContain('cannot be more than 134')
        ->and($result['errors'][$this->bela->id])->toContain('120.5 for a half day')
        // Chirag is in B, not on A's list.
        ->and($result['errors'][$this->chirag->id])->toContain('not on this list');

    $result = $this->days->save($this->exam, $this->eight, $this->a, [$this->aarav->id => ['attended' => '5', 'out_of' => '0']], $this->admin);
    expect($result['errors'][$this->aarav->id])->toContain('whole number from 1 to 366');

    expect(ExamAttendanceDay::query()->exists())->toBeFalse();
});

it('is the figure the marks register shows', function () {
    $this->days->save($this->exam, $this->eight, $this->a, [$this->aarav->id => ['attended' => '120', 'out_of' => '134']], $this->admin);

    $grid = app(MarkRegisterService::class)->grid($this->exam, $this->eight, $this->a, $this->theory, $this->admin);
    $rows = $grid['rows']->mapWithKeys(fn ($r) => [$r['student']->first_name => $r['attendance']])->all();

    expect($rows)->toBe([
        'Aarav' => ['attended' => 120.0, 'marked' => 134],
        'Bela' => ['attended' => 4.0, 'marked' => 4],
    ]);
});

// ------------------------------------------------------------------ screen

it('is in the menu under Examination, for teachers and the office', function () {
    $entry = collect(Menu::sections()[__('Examination')])->firstWhere('route', 'exams.attendance');

    expect($entry['ability'])->toBe('exam.attendance')
        ->and(Abilities::all())->toContain('exam.attendance');

    foreach (['teacher', 'class_teacher', 'clerk', 'principal', 'admin'] as $code) {
        expect(Abilities::defaults($code))->toContain('exam.attendance');
    }

    $guard = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'security'], ['name' => 'Security'])->id]);

    $this->actingAs($this->admin)->get(route('exams.attendance'))->assertOk()->assertSee('Exam attendance');
    $this->actingAs($guard)->get(route('exams.attendance'))->assertForbidden();
});

it('lists a section with the register’s figure, saves a correction, and puts it back', function () {
    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id])
        ->test(AttendanceDays::class)
        ->assertSee('5/6')
        ->assertSet('rows.'.$this->aarav->id, ['attended' => '5', 'out_of' => '6']);

    $screen->set('rows.'.$this->aarav->id.'.attended', '118')
        ->set('rows.'.$this->aarav->id.'.out_of', '130')
        ->call('save')
        ->assertSee('Corrected');

    expect(($this->figures)()['Aarav'])->toBe(['118/130', true]);

    $screen->call('useRegister', $this->aarav->id)
        ->assertSet('rows.'.$this->aarav->id, ['attended' => '5', 'out_of' => '6']);

    expect(($this->figures)()['Aarav'])->toBe(['5/6', false]);
});

it('gives a teacher only the section they are class teacher of', function () {
    $screen = Livewire::actingAs($this->teacher)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id])
        ->test(AttendanceDays::class);

    expect(array_keys($screen->viewData('sectionOptions')))->toBe([$this->a->id]);

    // B named in the address is dropped.
    Livewire::actingAs($this->teacher)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->b->id])
        ->test(AttendanceDays::class)
        ->assertSet('sectionId', null)
        ->assertDontSee('Chirag');
});

it('saves the exam’s days counted from the screen, and says what is wrong', function () {
    Livewire::actingAs($this->admin)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(AttendanceDays::class)
        ->set('from', '2026-08-01')
        ->set('to', '2026-07-01')
        ->call('savePeriod')
        ->assertHasErrors('to')
        ->set('from', '2026-07-01')
        ->set('to', '2026-07-31')
        ->call('savePeriod')
        ->assertHasNoErrors()
        ->assertSee('01/07/2026');

    expect($this->exam->fresh()->attendance_to->toDateString())->toBe('2026-07-31');
});
