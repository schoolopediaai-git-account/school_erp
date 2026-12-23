<?php

use App\Livewire\Settings\BoardProfile;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamGrade;
use App\Models\ExamMark;
use App\Models\GradeScale;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\MarkRegisterService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Marks register with a marks-or-grade subject (docs/design/marks-or-grade-plan.md
| 2b-2c): each student has either marks or a grade picked directly. The
| register shows what was entered, counts a grade as a filled box in every
| part, saves a grade typed into a marks box as the grade, and the subject is
| left out of the subjects that count in a total.
|
| The school of MarkRegisterServiceTest; English is made MARKS_OR_GRADE and
| read on the three-grade scale (A, B, C).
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

    $this->structure = $structure = app(AcademicStructureService::class);
    $this->exams = $exams = app(ExamService::class);
    $this->marks = $marks = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);
    $this->register = app(MarkRegisterService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    $this->subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $this->english = ($this->subject)(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
    $this->sanskrit = ($this->subject)(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY']);
    $this->french = ($this->subject)(['code' => 'FR', 'name' => 'French', 'type' => 'THEORY']);
    $this->art = ($this->subject)(['code' => 'ART', 'name' => 'Art Education', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);

    foreach ([$this->english, $this->sanskrit, $this->french, $this->art] as $s) {
        $structure->assignSubject($this->eight, $s);
    }

    $options = app(StudentSubjectService::class);
    $options->setOptional($this->eight, $this->sanskrit, true, 'Third language');
    $options->setOptional($this->eight, $this->french, true, 'Third language');

    $this->enrol = function (string $name, SchoolClass $class, ?Section $section, int $roll): Student {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $section?->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = ($this->enrol)('Aarav', $this->eight, $this->a, 1);
    $this->bela = ($this->enrol)('Bela', $this->eight, $this->a, 2);
    $this->chirag = ($this->enrol)('Chirag', $this->eight, $this->a, 3);
    $this->dev = ($this->enrol)('Dev', $this->eight, $this->b, 1);

    $options->pick($this->aarav, $this->sanskrit);
    $options->pick($this->chirag, $this->sanskrit);
    $options->pick($this->bela, $this->french);

    $this->teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $this->teacher = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $this->teacherRole->id]);
    $staff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $this->teacherRole->id, 'user_id' => $this->teacher->id,
    ]);
    DB::table('subject_teachers')->insert([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'school_class_id' => $this->eight->id,
        'section_id' => $this->a->id, 'subject_id' => $this->english->id, 'staff_id' => $staff->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->principal = User::factory()->create(['name' => 'Meera Iyer', 'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    $test = function (string $name, string $from, array $papers) use ($exams, $marks) {
        $exam = $exams->saveExam(['name' => $name, 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => $from, 'ends_on' => Carbon::parse($from)->addDays(5)->toDateString(), 'classes' => [$this->eight->id]]);
        $marks->save($exam, [$this->eight->id], [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '40']], null, '14');
        foreach ($papers as [$subject, $on]) {
            $exams->savePaper($exam, $this->eight, $subject, ['exam_on' => $on]);
        }

        return $exams->publish($exam);
    };

    $this->pt1 = $test('Periodic Test 1', '2026-07-20', [[$this->english, '2026-07-20'], [$this->sanskrit, '2026-07-21']]);
    $this->pt2 = $test('Periodic Test 2', '2026-08-17', [[$this->english, '2026-08-17']]);

    $this->exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->eight->id]]);
    $marks->save($this->exam, [$this->eight->id], [
        ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '10', 'from' => [$this->pt1->id, $this->pt2->id]],
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');

    foreach ([[$this->english, '2026-09-14'], [$this->sanskrit, '2026-09-15'], [$this->french, '2026-09-15'], [$this->art, '2026-09-16']] as [$s, $on]) {
        $exams->savePaper($this->exam, $this->eight, $s, ['exam_on' => $on]);
    }

    $exams->publish($this->exam);

    $part = fn (Exam $exam, string $title) => $marks->components($exam, $this->eight)->firstWhere('title', $title)->id;
    $this->notebook = $part($this->exam, 'Notebook');
    $this->term = $part($this->exam, 'Term exam');
    $this->carried = $part($this->exam, 'Periodic test');
    $this->pt1Paper = $part($this->pt1, 'Test paper');
    $this->pt2Paper = $part($this->pt2, 'Test paper');

    // Art takes grades once a scale applies to it.
    $this->withScale = function (): void {
        $grades = app(GradeScaleService::class);
        $grades->setUses($grades->createFromTemplate('cbse-coscholastic-3'), [], []);
    };

    // One Marks entry list of the Half Yearly, typed by the principal.
    $this->fill = fn (?Section $section, Subject $subject, array $rows, ?User $who = null, ?Exam $exam = null) => $this->entry
        ->saveRows($exam ?? $this->exam, $this->eight, $section, $subject, $rows, $who ?? $this->principal);

    // A register page as the test reads it: first name => [subject code => cell].
    $this->cells = function (array $grid): array {
        $codes = $grid['columns']->mapWithKeys(fn (array $c) => [$c['id'] => $c['subject']->code]);

        return $grid['rows']->mapWithKeys(fn (array $r) => [
            $r['student']->first_name => collect($r['cells'])->mapWithKeys(fn ($v, $id) => [$codes[$id] => $v])->all(),
        ])->all();
    };

    // An exam of Class VIII with Art as its only paper.
    $this->artOnly = function (): Exam {
        $exam = $this->exams->saveExam(['name' => 'Art Fest', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-09', 'classes' => [$this->eight->id]]);
        $this->marks->save($exam, [$this->eight->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '20']], null, '7');
        $this->exams->savePaper($exam, $this->eight, $this->art, ['exam_on' => '2026-10-05']);

        return $exam;
    };

    // English as marks or grade, on the A/B/C scale for every part and class.
    $this->either = function (): Subject {
        $grades = app(GradeScaleService::class);
        $grades->createFromTemplate('cbse-coscholastic-3');
        $grades->setUses(GradeScale::sole(), [], []);

        return app(AcademicStructureService::class)->setResultAs($this->english, 'MARKS_OR_GRADE');
    };

    // A Unit test of Class VIII: one part, Written out of 50, English only.
    $this->unitTest = function (): Exam {
        $exam = $this->exams->saveExam(['name' => 'Unit Test', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-09', 'classes' => [$this->eight->id]]);
        $this->marks->save($exam, [$this->eight->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '50']], null, '17');
        $this->exams->savePaper($exam, $this->eight, $this->english, ['exam_on' => '2026-10-05']);

        return $exam;
    };

    $this->written = fn (Exam $exam): int => (int) $this->marks->components($exam, $this->eight)->firstWhere('title', 'Written')->id;
});

it('shows marks for one student and the grade for another, and counts both as filled', function () {
    $english = ($this->either)();

    ($this->fill)($this->a, $english, [
        $this->aarav->id => [$this->notebook => '8', $this->term => '60'],
        $this->bela->id => [MarkEntryService::GRADE => 'A'],
    ]);

    $term = $this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal);
    $column = $term['columns']->firstWhere('subject_id', $english->id);

    // A marks column that also takes the scale's grades.
    expect($column['graded'])->toBeFalse()
        ->and($column['either'])->toBeTrue()
        ->and($column['bands'])->toBe(['A', 'B', 'C'])
        ->and($column['max'])->toBe(80)
        ->and(($this->cells)($term)['Aarav']['ENG'])->toBe('60')
        ->and(($this->cells)($term)['Bela']['ENG'])->toBe('A')
        ->and(($this->cells)($term)['Chirag']['ENG'])->toBe('')
        // Aarav's marks and Bela's grade: two of three filled.
        ->and($column['students'])->toBe(3)
        ->and($column['filled'])->toBe(2);

    // The grade is one an exam, so it fills the Notebook part too.
    $notebook = $this->register->grid($this->exam, $this->eight, $this->a, $this->notebook, $this->principal);

    expect(($this->cells)($notebook)['Aarav']['ENG'])->toBe('8')
        ->and(($this->cells)($notebook)['Bela']['ENG'])->toBe('A')
        ->and($notebook['columns']->firstWhere('subject_id', $english->id)['filled'])->toBe(2);

    // Only Chirag is still behind in English.
    $missing = $this->register->missing($this->exam, $this->eight, $this->a, $this->term, $this->principal)
        ->mapWithKeys(fn ($m) => [$m['student']->first_name => $m['subjects']])->all();

    expect($missing['Bela'] ?? [])->not->toContain('English')
        ->and($missing['Chirag'])->toContain('English')
        ->and($missing['Aarav'] ?? [])->not->toContain('English');
});

it('counts a student given a grade as done on the summary', function () {
    $english = ($this->either)();
    $exam = ($this->unitTest)();

    $missing = fn () => collect($this->register->summary($exam, $this->principal)->sole()['parts'])
        ->firstWhere('title', 'Written')['sections'];
    $read = fn () => collect($missing())->map(fn ($s) => [$s['section']?->name, $s['students'], $s['missing']])->all();

    expect($read())->toBe([['A', 3, 3], ['B', 1, 1]]);

    $this->entry->saveRows($exam, $this->eight, $this->a, $english, [
        $this->aarav->id => [($this->written)($exam) => '41'],
        $this->bela->id => [MarkEntryService::GRADE => 'B'],
    ], $this->principal);

    // Aarav on marks, Bela on a grade: both done, Chirag behind.
    expect($read())->toBe([['A', 3, 1], ['B', 1, 1]]);
});

it('saves a grade typed into a marks box as the grade, and marks over a grade as marks', function () {
    $english = ($this->either)();
    $exam = ($this->unitTest)();
    $written = ($this->written)($exam);

    $this->entry->saveRows($exam, $this->eight, $this->a, $english, [
        $this->bela->id => [MarkEntryService::GRADE => 'B'],
    ], $this->principal);

    $result = $this->register->save($exam, $this->eight, $this->a, $written, [
        $this->aarav->id => [$english->id => 'a'],
        $this->bela->id => [$english->id => '33.5'],
        $this->chirag->id => [$english->id => 'AB'],
    ], $this->principal);

    expect($result['errors'])->toBe([])
        // Shown as entered: Aarav's grade, Bela's marks, Chirag absent.
        ->and($result['saved'][$this->aarav->id][$english->id])->toBe('A')
        ->and($result['saved'][$this->bela->id][$english->id])->toBe('33.5')
        ->and($result['saved'][$this->chirag->id][$english->id])->toBe(MarkEntryService::ABSENT)
        ->and(ExamGrade::where('student_id', $this->aarav->id)->where('subject_id', $english->id)->first()?->band?->grade)->toBe('A')
        // Bela's marks took her grade away.
        ->and(ExamGrade::where('student_id', $this->bela->id)->where('subject_id', $english->id)->exists())->toBeFalse()
        ->and((float) ExamMark::where('student_id', $this->bela->id)->where('subject_id', $english->id)->value('marks'))->toBe(33.5);

    $grid = $this->register->grid($exam, $this->eight, $this->a, $written, $this->principal);

    expect(($this->cells)($grid))->toMatchArray([
        'Aarav' => ['ENG' => 'A'],
        'Bela' => ['ENG' => '33.5'],
        'Chirag' => ['ENG' => MarkEntryService::ABSENT],
    ]);

    // A grade not on the scale is refused in its box; emptying a box takes
    // the grade away.
    $bad = $this->register->save($exam, $this->eight, $this->a, $written, [
        $this->chirag->id => [$english->id => 'Z9'],
        $this->aarav->id => [$english->id => ''],
    ], $this->principal);

    expect($bad['errors'][$this->chirag->id])->toHaveKey($english->id)
        ->and(ExamGrade::where('student_id', $this->aarav->id)->where('subject_id', $english->id)->exists())->toBeFalse()
        ->and(($this->cells)($this->register->grid($exam, $this->eight, $this->a, $written, $this->principal))['Aarav']['ENG'])->toBe('');
});

it('lists a grade given instead of marks in the log, under the grades', function () {
    $english = ($this->either)();

    ($this->fill)($this->a, $english, [$this->bela->id => [MarkEntryService::GRADE => 'C']]);

    $grades = $this->register->entries($this->exam, $this->principal, ['part' => MarkRegisterService::GRADES]);

    expect(collect($grades->items())->map(fn ($e) => [$e['student']?->first_name, $e['subject'], $e['value']])->all())
        ->toContain(['Bela', 'English', 'C']);
});

it('leaves a marks-or-grade subject out of the totals, and out of the board rules’ subjects', function () {
    $english = ($this->either)();

    expect($english->countsInTotal())->toBeFalse()
        ->and($english->decidesPass())->toBeFalse()
        ->and($this->sanskrit->fresh()->countsInTotal())->toBeTrue();

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]));

    $subjects = Livewire::test(BoardProfile::class)->viewData('subjects');

    expect($subjects)->toHaveKey('SANS')
        ->and($subjects)->not->toHaveKey('ENG')
        ->and($subjects)->not->toHaveKey('ART');
});
