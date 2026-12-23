<?php

use App\Livewire\Exams\ExamReports;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\ExamSheetService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\MarkRegisterService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Report rules added for the school's 2026-27 half-yearly cards
| (2026-27 Half Yearly/*.pdf): a mark from earlier tests to one decimal, a test
| the student was absent for counted as 0 or left out, each exam's percentage
| and grade, the overall grade, and rounding the percentage before grading.
| Every expected figure below is printed on one of those cards.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-31 10:00'));

    $this->school = School::create(['name' => 'Sophia School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->structure = app(AcademicStructureService::class);
    $this->exams = app(ExamService::class);
    $this->marks = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);
    $this->grades = app(GradeScaleService::class);
    $this->engine = app(ExamSheetService::class);

    $this->principal = User::factory()->create([
        'name' => 'Meera Iyer',
        'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id,
    ]);

    $this->section = Section::firstOrCreate(['school_id' => $this->school->id, 'name' => 'A']);

    $this->klass = fn (string $code) => SchoolClass::create([
        'school_id' => $this->school->id, 'code' => $code, 'name' => "Class {$code}", 'sequence' => 10,
    ]);

    // code => name, all marked scholastic subjects of the class.
    $this->subjects = function (SchoolClass $class, array $list): array {
        $out = [];

        foreach ($list as $code => $name) {
            $subject = $this->structure->saveSubject([
                'code' => $code, 'name' => $name, 'type' => 'THEORY', 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33,
            ]);
            $this->structure->assignSubject($class, $subject);
            $out[$code] = $subject;
        }

        return $out;
    };

    $this->enrol = function (string $first, SchoolClass $class): Student {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Test']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $this->section->id, 'roll_no' => 1, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    // An exam: its parts, and its papers [subject, [part title => marks] | null].
    $this->exam = function (string $name, SchoolClass $class, array $parts, array $papers, string $from, string $kind = 'TERM'): Exam {
        $exam = $this->exams->saveExam(['name' => $name, 'kind' => $kind, 'term' => 1, 'classes' => [$class->id]]);
        $this->marks->save($exam, [$class->id], $parts, null, '');

        foreach (array_values($papers) as $i => [$subject, $override]) {
            $titles = $this->marks->components($exam, $class)->pluck('id', 'title');
            $data = ['exam_on' => Carbon::parse($from)->addWeekdays($i)->toDateString()];

            if ($override) {
                $data['marks'] = collect($override)->mapWithKeys(fn ($v, $title) => [$titles[$title] => (string) $v])->all();
            }

            $this->exams->savePaper($exam, $class, $subject, $data);
        }

        return $this->exams->publish($exam)->fresh();
    };

    // Marks entry for one subject: [part title => value] for one student.
    $this->type = function (Exam $exam, SchoolClass $class, Subject $subject, Student $student, array $row): void {
        $titles = $this->marks->components($exam, $class)->pluck('id', 'title');
        $cells = collect($row)->mapWithKeys(fn ($v, $title) => [$titles[$title] => (string) $v])->all();

        expect($this->entry->saveRows($exam, $class, $this->section, $subject, [$student->id => $cells], $this->principal)['errors'])->toBe([]);
    };

    // ------------------------------------------------------- XI Humanities
    // Report Card XI ARTS.pdf (Arjun) and XI MATHS.pdf (Physical Education):
    // Unit Test I out of 30, shown out of 20; Half Yearly Theory + Practical
    // out of 100, shown out of 30; the term's total out of 50. Modelled as a
    // "Term I" exam whose two parts are brought in from the two tests, best
    // 1 of 1 each, so the engine itself gives 8 + 19.5 = 27.5.
    $this->eleventh = function (): array {
        $xi = ($this->klass)('XI');
        $s = ($this->subjects)($xi, ['ENG' => 'English', 'POL' => 'Political Science', 'GEO' => 'Geography', 'PE' => 'Physical Education', 'HIS' => 'History']);
        $split = ['ENG' => [80, 20], 'POL' => [80, 20], 'GEO' => [70, 30], 'PE' => [70, 30], 'HIS' => [80, 20]];

        $ut = ($this->exam)('Unit Test I', $xi, [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '30']],
            array_map(fn ($subject) => [$subject, null], array_values($s)), '2026-07-13', 'PERIODIC_TEST');
        $hy = ($this->exam)('Half Yearly', $xi, [
            ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '80'],
            ['title' => 'Practical', 'source' => 'PRACTICAL', 'marks' => '20'],
        ], array_map(fn ($code) => [$s[$code], ['Theory' => $split[$code][0], 'Practical' => $split[$code][1]]], array_keys($s)), '2026-09-14');
        $term = ($this->exam)('Term I', $xi, [
            ['title' => 'Unit Test', 'source' => 'CARRIED', 'marks' => '20', 'from' => [$ut->id], 'best_of' => '1'],
            ['title' => 'Half Yearly', 'source' => 'CARRIED', 'marks' => '30', 'from' => [$hy->id], 'best_of' => '1'],
        ], array_map(fn ($subject) => [$subject, null], array_values($s)), '2026-10-05');

        $arjun = ($this->enrol)('Arjun', $xi);
        $marks = ['ENG' => [12, 47, 18], 'POL' => [18, 32, 18], 'GEO' => [16, 51, 23], 'PE' => [20, 49, 29], 'HIS' => [18, 27, 16]];

        foreach ($marks as $code => [$test, $theory, $practical]) {
            ($this->type)($ut, $xi, $s[$code], $arjun, ['Test paper' => $test]);
            ($this->type)($hy, $xi, $s[$code], $arjun, ['Theory' => $theory, 'Practical' => $practical]);
        }

        return ['class' => $xi, 'subjects' => $s, 'ut' => $ut, 'hy' => $hy, 'term' => $term, 'arjun' => $arjun];
    };

    // One student's subject results in one exam: code => [parts by title, total].
    $this->line = function (array $sheet, Exam $exam, string $first = 'Arjun'): array {
        $student = collect($sheet['students'])->first(fn ($s) => $s['student']->first_name === $first);
        $codes = collect($sheet['subjects'])->pluck('code', 'id');
        $titles = collect($sheet['parts'][$exam->id])->pluck('title', 'id');

        return collect($student['exams'][$exam->id]['subjects'])->mapWithKeys(fn ($r, $id) => [$codes[$id] => [
            collect($r['parts'])->mapWithKeys(fn ($v, $part) => [$titles[$part] => $v])->all(),
            $r['total'],
        ]])->all();
    };
});

// ============================================================ one decimal

it('works a mark out from tests to one decimal - XI Arjun’s term of 149', function () {
    $xi = ($this->eleventh)();
    $this->engine->saveSettings(['carried_rounding' => 'one'], $this->principal);

    $sheet = $this->engine->sheet($xi['term'], $xi['class'], null);

    // Report Card XI ARTS.pdf: UT converted, HY converted, Total (50).
    expect(($this->line)($sheet, $xi['term']))->toBe([
        'ENG' => [['Unit Test' => '8', 'Half Yearly' => '19.5'], 27.5],     // 12/30 of 20; 65/100 of 30
        'POL' => [['Unit Test' => '12', 'Half Yearly' => '15'], 27.0],
        'GEO' => [['Unit Test' => '10.7', 'Half Yearly' => '22.2'], 32.9],  // 16/30 of 20 = 10.666…
        'PE' => [['Unit Test' => '13.3', 'Half Yearly' => '23.4'], 36.7],
        'HIS' => [['Unit Test' => '12', 'Half Yearly' => '12.9'], 24.9],
    ]);

    $arjun = $sheet['students'][0];

    // TOTAL 149 of 250; the card prints 60 % (59.6, rounded by the print).
    expect($arjun['exams'][$xi['term']->id]['total'])->toBe(149.0)
        ->and($arjun['exams'][$xi['term']->id]['max'])->toBe(250)
        ->and($arjun['exams'][$xi['term']->id]['percent'])->toBe(59.6)
        ->and($arjun['percent'])->toBe(59.6);
});

it('keeps the other roundings as they were, from the same figures', function () {
    $xi = ($this->eleventh)();
    $geo = function (string $rounding) use ($xi) {
        $this->engine->saveSettings(['carried_rounding' => $rounding], $this->principal);

        return ($this->line)($this->engine->sheet($xi['term'], $xi['class'], null), $xi['term'])['GEO'];
    };

    expect($geo('up'))->toBe([['Unit Test' => '11', 'Half Yearly' => '23'], 34.0])
        ->and($geo('half'))->toBe([['Unit Test' => '11', 'Half Yearly' => '22'], 33.0])
        ->and($geo('none'))->toBe([['Unit Test' => '10.67', 'Half Yearly' => '22.2'], 32.87])
        ->and($geo('one'))->toBe([['Unit Test' => '10.7', 'Half Yearly' => '22.2'], 32.9]);
});

// ===================================================== absent for a test

it('counts a test the student was absent for as 0 by default, or leaves it out', function () {
    $xi = ($this->eleventh)();
    $pe = $xi['subjects']['PE'];
    $this->engine->saveSettings(['carried_rounding' => 'one'], $this->principal);

    // Report Card XI MATHS.pdf: Physical Education, Unit Test "Ab" → 0; HY 52 + 27 = 79 → 23.7.
    ($this->type)($xi['ut'], $xi['class'], $pe, $xi['arjun'], ['Test paper' => 'A']);
    ($this->type)($xi['hy'], $xi['class'], $pe, $xi['arjun'], ['Theory' => 52, 'Practical' => 27]);

    expect($this->engine->settings()['absent_tests'])->toBe('zero');

    $sheet = $this->engine->sheet($xi['term'], $xi['class'], null);
    $arjun = $sheet['students'][0];

    expect(($this->line)($sheet, $xi['term'])['PE'])->toBe([['Unit Test' => '0', 'Half Yearly' => '23.7'], 23.7])
        // The term is still worked out: 27.5 + 27 + 32.9 + 23.7 + 24.9.
        ->and($arjun['exams'][$xi['term']->id]['total'])->toBe(136.0)
        ->and($arjun['percent'])->toBe(54.4);

    // The marks register shows the same beside the test.
    $partId = collect($sheet['parts'][$xi['term']->id])->firstWhere('title', 'Unit Test')['id'];
    $detail = $this->entry->broughtIn($xi['term'], $xi['class'], $pe, $partId, collect([$xi['arjun']->id]));

    expect($detail['rows'][$xi['arjun']->id]['value'])->toBe(0.0)
        ->and($detail['rows'][$xi['arjun']->id]['scores'])->toBe([$xi['ut']->id => 0.0]);

    // Left out: the only test is gone, so the part stays empty - and the
    // subject, and the student's percentage, are incomplete.
    $this->engine->saveSettings(['absent_tests' => 'skip'], $this->principal);

    $sheet = $this->engine->sheet($xi['term'], $xi['class'], null);
    $pe = $sheet['students'][0]['exams'][$xi['term']->id]['subjects'][$pe->id];

    expect($pe['parts'][$partId])->toBe('')
        ->and($pe['total'])->toBeNull()
        ->and($pe['blank'])->toBe('incomplete')
        ->and($sheet['students'][0]['percent'])->toBeNull()
        ->and($sheet['students'][0]['exams'][$xi['term']->id]['percent'])->toBeNull()
        ->and($this->entry->broughtIn($xi['term'], $xi['class'], $xi['subjects']['PE'], $partId, collect([$xi['arjun']->id]))['rows'][$xi['arjun']->id])
        ->toBe(['scores' => [], 'counted' => [], 'value' => null, 'exact' => null]);
});

it('takes the best of the rest when a test the student missed is left out', function () {
    $class = ($this->klass)('VIII');
    $s = ($this->subjects)($class, ['ENG' => 'English']);
    $papers = [[$s['ENG'], null]];
    $test = fn (string $name, string $from) => ($this->exam)($name, $class, [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '40']], $papers, $from, 'PERIODIC_TEST');

    $pt1 = $test('PT 1', '2026-07-13');
    $pt2 = $test('PT 2', '2026-08-17');
    $hy = ($this->exam)('Half Yearly', $class, [
        ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '10', 'from' => [$pt1->id, $pt2->id], 'best_of' => ''],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '90'],
    ], $papers, '2026-09-14');

    $bela = ($this->enrol)('Bela', $class);
    ($this->type)($pt1, $class, $s['ENG'], $bela, ['Test paper' => 'A']);
    ($this->type)($pt2, $class, $s['ENG'], $bela, ['Test paper' => '20']);
    ($this->type)($hy, $class, $s['ENG'], $bela, ['Term exam' => '60']);

    $pt = fn () => ($this->line)($this->engine->sheet($hy, $class, null), $hy, 'Bela')['ENG'];
    $this->engine->saveSettings(['carried_rounding' => 'none'], $this->principal);

    // Counted as 0: (0 + 0.5) / 2 of 10 = 2.5. Left out: 0.5 of 10 = 5.
    expect($pt())->toBe([['Periodic test' => '2.5', 'Term exam' => '60'], 62.5]);

    $this->engine->saveSettings(['absent_tests' => 'skip'], $this->principal);

    expect($pt())->toBe([['Periodic test' => '5', 'Term exam' => '60'], 65.0]);

    // Marks register: the missed test's scaled box is empty and not counted.
    $register = app(MarkRegisterService::class)->grid($hy, $class, $this->section, collect($this->marks->components($hy, $class))->firstWhere('title', 'Periodic test')->id, $this->principal);
    $cells = array_values($register['rows']->first()['cells']);

    expect($cells)->toBe(['AB', '', '20', '5', '5', '5']);
});

// ============================================= each exam's percentage, grade

it('gives each exam its own percentage and grade - Nursery 110/110, 259/260, 369/370', function () {
    $class = ($this->klass)('VIII');
    $this->grades->createFromTemplate('cbse-scholastic-8');
    $s = ($this->subjects)($class, ['ENG' => 'English', 'HIN' => 'Hindi', 'MAT' => 'Mathematics', 'GK' => 'General Knowledge']);

    $pt = ($this->exam)('Periodic Test I', $class, [
        ['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '20'],
        ['title' => 'Oral', 'source' => 'INTERNAL', 'marks' => '10'],
    ], [[$s['ENG'], null], [$s['HIN'], null], [$s['MAT'], null], [$s['GK'], ['Written' => 20, 'Oral' => 0]]], '2026-07-13', 'PERIODIC_TEST');
    $hy = ($this->exam)('Half Yearly', $class, [
        ['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '50'],
        ['title' => 'Oral', 'source' => 'INTERNAL', 'marks' => '20'],
    ], [[$s['ENG'], null], [$s['HIN'], null], [$s['MAT'], null], [$s['GK'], ['Written' => 50, 'Oral' => 0]]], '2026-09-14');

    // Report Card NURSERY.pdf, Afsheen.
    $afsheen = ($this->enrol)('Afsheen', $class);

    foreach (['ENG' => [[20, 10], [50, 20]], 'HIN' => [[20, 10], [50, 20]], 'MAT' => [[20, 10], [49, 20]]] as $code => [$p, $h]) {
        ($this->type)($pt, $class, $s[$code], $afsheen, ['Written' => $p[0], 'Oral' => $p[1]]);
        ($this->type)($hy, $class, $s[$code], $afsheen, ['Written' => $h[0], 'Oral' => $h[1]]);
    }
    ($this->type)($pt, $class, $s['GK'], $afsheen, ['Written' => 20]);
    ($this->type)($hy, $class, $s['GK'], $afsheen, ['Written' => 50]);

    $row = $this->engine->sheet([$pt, $hy], $class, null)['students'][0];

    expect([$row['exams'][$pt->id]['total'], $row['exams'][$pt->id]['max'], $row['exams'][$pt->id]['percent'], $row['exams'][$pt->id]['grade']])
        ->toBe([110.0, 110, 100.0, 'A1'])
        ->and([$row['exams'][$hy->id]['total'], $row['exams'][$hy->id]['max'], $row['exams'][$hy->id]['percent'], $row['exams'][$hy->id]['grade']])
        ->toBe([259.0, 260, 99.62, 'A1'])
        ->and([$row['grand'], $row['max'], $row['percent'], $row['grade']])->toBe([369.0, 370, 99.73, 'A1']);
});

it('leaves an exam’s percentage out for an AB or a missing mark in that exam alone', function () {
    $class = ($this->klass)('VIII');
    $this->grades->createFromTemplate('cbse-scholastic-8');
    $s = ($this->subjects)($class, ['ENG' => 'English', 'HIN' => 'Hindi']);
    $parts = [['title' => 'Paper', 'source' => 'WRITTEN', 'marks' => '100']];
    $papers = [[$s['ENG'], null], [$s['HIN'], null]];

    $one = ($this->exam)('Periodic Test I', $class, $parts, $papers, '2026-07-13', 'PERIODIC_TEST');
    $two = ($this->exam)('Half Yearly', $class, $parts, $papers, '2026-09-14');

    $chirag = ($this->enrol)('Chirag', $class);
    ($this->type)($one, $class, $s['ENG'], $chirag, ['Paper' => '80']);
    ($this->type)($one, $class, $s['HIN'], $chirag, ['Paper' => '70']);
    ($this->type)($two, $class, $s['ENG'], $chirag, ['Paper' => 'A']);
    ($this->type)($two, $class, $s['HIN'], $chirag, ['Paper' => '90']);

    $row = $this->engine->sheet([$one, $two], $class, null)['students'][0];

    expect([$row['exams'][$one->id]['percent'], $row['exams'][$one->id]['grade']])->toBe([75.0, 'B1'])
        ->and([$row['exams'][$two->id]['percent'], $row['exams'][$two->id]['grade']])->toBe([null, null])
        ->and([$row['percent'], $row['grade']])->toBe([null, null]);
});

// ============================================ rounding before grading

it('reads 90.6 % as A1 and 80.71 % as A2 only when the percentage is rounded first', function () {
    $seventh = ($this->klass)('VII');
    $second = ($this->klass)('IX');
    $this->grades->createFromTemplate('cbse-scholastic-8');

    // [class, student, subject code => mark]; one exam of one 100-mark paper.
    $cards = [
        // Report Card II.pdf: 453 of 500, Grand Total A1.
        'Sudhanshu' => [$second, ['ENG2' => 85, 'HIN2' => 82, 'MAT2' => 96, 'EVS2' => 94, 'COM2' => 96]],
        // Report Card VII.pdf: 565 of 700, Grand Total A2.
        'Vihaan' => [$seventh, ['ENG7' => 91, 'HIN7' => 81, 'MAT7' => 73, 'SCI7' => 68, 'SST7' => 74, 'SAN7' => 93, 'COM7' => 85]],
    ];
    $read = [];

    foreach ($cards as $first => [$class, $marks]) {
        $s = ($this->subjects)($class, array_combine(array_keys($marks), array_keys($marks)));
        $exam = ($this->exam)("Term I {$first}", $class, [['title' => 'Paper', 'source' => 'WRITTEN', 'marks' => '100']],
            array_map(fn ($subject) => [$subject, null], array_values($s)), '2026-09-14');
        $student = ($this->enrol)($first, $class);

        foreach ($marks as $code => $mark) {
            ($this->type)($exam, $class, $s[$code], $student, ['Paper' => $mark]);
        }

        $read[$first] = function () use ($exam, $class) {
            $row = $this->engine->sheet($exam, $class)['students'][0];

            return [$row['percent'], $row['grade'], $row['exams'][$exam->id]['grade']];
        };
        $cards[$first][] = [$exam, $s];
    }

    expect($this->engine->settings()['round_before_grade'])->toBeFalse()
        ->and($read['Sudhanshu']())->toBe([90.6, 'A2', 'A2'])
        ->and($read['Vihaan']())->toBe([80.71, 'B1', 'B1']);

    $this->engine->saveSettings(['round_before_grade' => 'yes'], $this->principal);

    expect($read['Sudhanshu']())->toBe([90.6, 'A1', 'A1'])
        ->and($read['Vihaan']())->toBe([80.71, 'A2', 'A2']);

    $scale = $this->engine->sheet($cards['Vihaan'][2][0], $seventh)['scale'];

    // Half up to a whole number: 90.5 → 91, 90.49 → 90.
    expect(ExamSheetService::gradeOn($scale, 90.5, $this->engine->settings()))->toBe('A1')
        ->and(ExamSheetService::gradeOn($scale, 90.49, $this->engine->settings()))->toBe('A2')
        ->and(ExamSheetService::gradeOn($scale, 90.6, ['round_before_grade' => false]))->toBe('A2')
        ->and(ExamSheetService::gradeOn($scale, null, $this->engine->settings()))->toBeNull()
        ->and(ExamSheetService::gradeOn(null, 90.6, $this->engine->settings()))->toBeNull();

    // A subject's grade follows the same rule: 90.5 of 100.
    [$exam, $s] = $cards['Vihaan'][2];
    ($this->type)($exam, $seventh, $s['ENG7'], Student::query()->where('first_name', 'Vihaan')->sole(), ['Paper' => '90.5']);
    $eng = fn () => $this->engine->sheet($exam, $seventh)['students'][0]['exams'][$exam->id]['subjects'][$s['ENG7']->id]['grade'];

    expect($eng())->toBe('A1');
    $this->engine->saveSettings(['round_before_grade' => 'no'], $this->principal);
    expect($eng())->toBe('A2');
});

// ============================================================== the screen

it('saves the new rules from the Report rules screen and checks them', function () {
    $this->actingAs($this->principal);

    expect($this->engine->settings())->toMatchArray(['carried_rounding' => 'up', 'absent_tests' => 'zero', 'round_before_grade' => false]);

    Livewire::test(ExamReports::class, ['page' => 'rules'])
        ->assertSee('A test the student was absent for')
        ->assertSee('Counted as 0')
        ->assertSee('Left out (best of the rest)')
        ->assertSee('One decimal')
        ->assertSee('Round the percentage before grading')
        ->assertSet('rules.absent_tests', 'zero')
        ->assertSet('rules.round_before_grade', 'no')
        ->set('rules.carried_rounding', 'one')
        ->set('rules.absent_tests', 'skip')
        ->set('rules.round_before_grade', 'yes')
        ->call('saveRules')
        ->assertHasNoErrors();

    expect($this->engine->settings())->toMatchArray(['carried_rounding' => 'one', 'absent_tests' => 'skip', 'round_before_grade' => true])
        ->and(ExamSheetService::absentTests())->toBe('skip');

    // A value not on the list falls back to the old way.
    $saved = $this->engine->saveSettings(['absent_tests' => 'maybe', 'carried_rounding' => 'three'], $this->principal);

    expect($saved['absent_tests'])->toBe('zero')
        ->and($saved['carried_rounding'])->toBe('up')
        ->and($saved['round_before_grade'])->toBeTrue();
});
