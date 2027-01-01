<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamReportNote;
use App\Models\GradeScale;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\ExamSheetService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| ExamSheetService - the one engine under every exam report - checked against
| the old ERP's own printed figures (docs/reference/sophia-exam-reports.md).
|
| Every fixture below is real 2025-26 data from the old ERP's Marks Register
| (E:/others/sbm/reference/sophia-exam-reports/marks-register-raw/*.tsv), and
| every expected figure is what the old ERP printed for it:
|
|   - VI-A Term I      r_84_27_31_396..399.tsv  → con-all-class_2025-26_VI-A_TermI_active.html
|   - IX-A All         r_87_27_36_408..412.tsv  → con-all-class_2025-26_IX-A_All.html,
|                                                 con-9-10_2025-26_IX-A_All.html,
|                                                 report-card-9-12_2025-26_IX-A_Aadhya-Soni_All.html
|   - XI Science HY+AN r_89_32_33_420/421.tsv,  → con-combine-11-12_2025-26_XI-Science_HY+Annual_print.html
|                      r_89_32_34_452/453.tsv
|
| Where the study could not verify the old behaviour, the test says what we
| assume (look for "UNVERIFIED").
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-03-20 10:00'));

    $this->school = School::create(['name' => 'Sophia School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->structure = $structure = app(AcademicStructureService::class);
    $this->exams = $exams = app(ExamService::class);
    $this->marks = $marks = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);
    $this->grades = app(GradeScaleService::class);
    $this->choices = app(StudentSubjectService::class);
    $this->engine = app(ExamSheetService::class);

    $this->principal = User::factory()->create([
        'name' => 'Meera Iyer',
        'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id,
    ]);

    $this->klass = fn (string $code, int $sequence) => SchoolClass::create([
        'school_id' => $this->school->id, 'code' => $code, 'name' => "Class {$code}", 'sequence' => $sequence,
    ]);
    $this->section = fn (string $name) => Section::firstOrCreate(['school_id' => $this->school->id, 'name' => $name]);

    // code => [name, extra attributes]; assigned to the class in this order.
    $this->subjects = function (SchoolClass $class, array $list) use ($structure): array {
        $out = [];

        foreach ($list as $code => [$name, $extra]) {
            $subject = $structure->saveSubject($extra + [
                'code' => $code, 'name' => $name, 'type' => 'THEORY', 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33,
            ]);
            $structure->assignSubject($class, $subject);
            $out[$code] = $subject;
        }

        return $out;
    };

    $this->enrol = function (string $first, string $last, SchoolClass $class, ?Section $section, int $roll, array $extra = []): Student {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => $last]);
        Enrollment::create($extra + [
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $section?->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    // An exam for some classes: its parts, and its papers [class, subject,
    // [part title => marks for this paper]] dated on weekdays from $from.
    $this->exam = function (string $name, array $classes, array $parts, array $papers, string $from, string $kind = 'TERM') use ($exams, $marks): Exam {
        $exam = $exams->saveExam(['name' => $name, 'kind' => $kind, 'term' => 1, 'classes' => collect($classes)->pluck('id')->all()]);
        $marks->save($exam, collect($classes)->pluck('id')->all(), $parts, null, '');

        foreach (array_values($papers) as $i => [$class, $subject, $override]) {
            $titles = $marks->components($exam, $class)->pluck('id', 'title');
            $data = ['exam_on' => Carbon::parse($from)->addWeekdays($i)->toDateString()];

            if ($override) {
                $data['marks'] = collect($override)->mapWithKeys(fn ($v, $title) => [$titles[$title] => (string) $v])->all();
            }

            $exams->savePaper($exam, $class, $subject, $data);
        }

        return $exams->publish($exam)->fresh();
    };

    // Type one subject list on Marks entry: student id => [part title | "grade" => value].
    $this->type = function (Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, array $rows) use ($marks): void {
        $titles = $marks->components($exam, $class)->pluck('id', 'title');
        $cells = [];

        foreach ($rows as $studentId => $row) {
            foreach ($row as $title => $value) {
                $cells[$studentId][$title === 'grade' ? 'grade' : $titles[$title]] = (string) $value;
            }
        }

        $result = $this->entry->saveRows($exam, $class, $section, $subject, $cells, $this->principal);

        expect($result['errors'])->toBe([]);
    };

    // Type a whole part across subjects: [student id => [value per subject, in $subjects order, null = skip]].
    $this->typePart = function (Exam $exam, SchoolClass $class, ?Section $section, array $subjects, string $title, array $grid): void {
        foreach (array_values($subjects) as $i => $subject) {
            $rows = [];

            foreach ($grid as $studentId => $values) {
                if (($values[$i] ?? null) !== null) {
                    $rows[$studentId] = [$title => $values[$i]];
                }
            }

            if ($rows) {
                ($this->type)($exam, $class, $section, $subject, $rows);
            }
        }
    };

    // A sheet's student, found by first name.
    $this->who = fn (array $sheet, string $first) => collect($sheet['students'])->first(fn ($s) => $s['student']->first_name === $first);

    // subject code => [total, grade] for one student in one exam.
    $this->line = function (array $sheet, array $student, Exam $exam): array {
        $codes = collect($sheet['subjects'])->pluck('code', 'id');

        return collect($student['exams'][$exam->id]['subjects'])
            ->mapWithKeys(fn ($r, $id) => [$codes[$id] => [$r['total'] === null ? null : ExamSheetService::number($r['total']), $r['grade']]])
            ->all();
    };

    // ------------------------------------------------------------- VI-A Term I
    // Periodic Test 1 (10) + Subject Enrich 1 (5) + Notebook (5) + Term 1 (80),
    // all typed. Co-scholastic subjects typed out of 50 on Term 1 only, shown
    // as a letter (MARKS_TO_GRADE on the coscholastic-marks-3 scale).
    $this->sixth = function (): array {
        $six = ($this->klass)('VI', 60);
        $a = ($this->section)('A');
        $co = ['category' => 'CO_SCHOLASTIC', 'result_as' => 'MARKS_TO_GRADE', 'decides_pass' => false];

        $s = ($this->subjects)($six, [
            'ENG6' => ['English', []], 'HIN6' => ['Hindi', []], 'MAT6' => ['Mathematics', []], 'SCI6' => ['Science', []],
            'SST6' => ['Social Science', []], 'SAN6' => ['Sanskrit', []], 'COM6' => ['Computer', []],
            'ART6' => ['Art Education', $co], 'PHE6' => ['Physical & Health Education', $co], 'VAL6' => ['Value Education', $co],
            'GK6' => ['General Knowledge', $co], 'VOC6' => ['Vocational Education/Craft', $co],
        ]);

        $this->grades->createFromTemplate('cbse-scholastic-8');
        $this->grades->createFromTemplate('coscholastic-marks-3');

        $scholastic = array_slice($s, 0, 7);
        $coScholastic = array_slice($s, 7);
        $onlyTerm = ['Periodic Test 1' => 0, 'Subject Enrich 1' => 0, 'Notebook' => 0, 'Term 1' => 50];

        $exam = ($this->exam)('Term I', [$six], [
            ['title' => 'Periodic Test 1', 'source' => 'INTERNAL', 'marks' => '10'],
            ['title' => 'Subject Enrich 1', 'source' => 'INTERNAL', 'marks' => '5'],
            ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '5'],
            ['title' => 'Term 1', 'source' => 'WRITTEN', 'marks' => '80'],
        ], array_merge(
            array_map(fn ($subject) => [$six, $subject, null], array_values($scholastic)),
            array_map(fn ($subject) => [$six, $subject, $onlyTerm], array_values($coScholastic)),
        ), '2025-09-15');

        $st = [
            'Aadhya' => ($this->enrol)('Aadhya', 'Suman', $six, $a, 1),
            'Aadrika' => ($this->enrol)('Aadrika', 'Jain', $six, $a, 2),
            'Chahak' => ($this->enrol)('CHAHAK', 'SHARMA', $six, $a, 3),
            'Gracy' => ($this->enrol)('Gracy', 'Singh', $six, $a, 4),
        ];

        // r_84_27_31_396..399.tsv, as typed.
        $pt = ['Aadhya' => [7, 10, 8, 10, 8, 7, 10], 'Aadrika' => [9, 10, 8, 10, 10, 8, 10], 'Chahak' => [10, 10, 10, 10, 10, 10, 10], 'Gracy' => [7, 8, 10, 10, 9, 9, 7]];
        $se = array_fill_keys(array_keys($st), array_fill(0, 7, 5));
        $nb = ['Aadhya' => [5, 5, 5, 5, 5, 5, 2]] + array_fill_keys(array_keys($st), array_fill(0, 7, 5));
        $term = [
            'Aadhya' => [46, 55, 65, 57, 64, 45, 36, 29, 40, 36, 46, 31],
            'Aadrika' => [64, 73, 40, 63, 72, 46, 54, 29, 45, 25, 43, 31],
            'Chahak' => [52, 69, 41, 64, 69, 52, 46, 28, 38, 35, 47, 33],
            'Gracy' => [34, 42, 44, 62, 58, 43, 40, 31, 39, 24, 35, 32],
        ];

        $byId = fn (array $grid) => collect($grid)->mapWithKeys(fn ($v, $name) => [$st[$name]->id => $v])->all();

        ($this->typePart)($exam, $six, $a, $scholastic, 'Periodic Test 1', $byId($pt));
        ($this->typePart)($exam, $six, $a, $scholastic, 'Subject Enrich 1', $byId($se));
        ($this->typePart)($exam, $six, $a, $scholastic, 'Notebook', $byId($nb));
        ($this->typePart)($exam, $six, $a, $s, 'Term 1', $byId($term));

        return ['class' => $six, 'a' => $a, 'exam' => $exam, 'subjects' => $s, 'students' => $st];
    };

    // ---------------------------------------------------------------- IX-A All
    // PT (5) worked out from three periodic tests, best two; MA, Port., SE (5
    // each); Annual Exam (80).
    $this->ninth = function (): array {
        $nine = ($this->klass)('IX', 90);
        $a = ($this->section)('A');
        $s = ($this->subjects)($nine, [
            'ENG9' => ['English Lang. & Lit.', []], 'HIN9' => ['Hindi Course-B', []], 'MAT9' => ['Mathematics', []],
            'SCI9' => ['Science', []], 'SST9' => ['Social Science', []],
        ]);

        $this->grades->createFromTemplate('cbse-scholastic-8');

        $papers = fn () => array_map(fn ($subject) => [$nine, $subject, null], array_values($s));
        $test = fn (string $name, int $outOf, string $from) => ($this->exam)($name, [$nine], [
            ['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => (string) $outOf],
        ], $papers(), $from, 'PERIODIC_TEST');

        $pt1 = $test('PT-1', 10, '2025-07-14');
        $pt2 = $test('PT-2', 80, '2025-09-15');
        $pt3 = $test('PT-3', 10, '2025-12-08');

        $all = ($this->exam)('All', [$nine], [
            ['title' => 'PT', 'source' => 'CARRIED', 'marks' => '5', 'from' => [$pt1->id, $pt2->id, $pt3->id], 'best_of' => '2'],
            ['title' => 'MA', 'source' => 'INTERNAL', 'marks' => '5'],
            ['title' => 'Port.', 'source' => 'INTERNAL', 'marks' => '5'],
            ['title' => 'SE', 'source' => 'INTERNAL', 'marks' => '5'],
            ['title' => 'Annual Exam', 'source' => 'WRITTEN', 'marks' => '80'],
        ], $papers(), '2026-02-16');

        $st = [
            'Aadhya' => ($this->enrol)('Aadhya', 'Soni', $nine, $a, 1),
            'Aarna' => ($this->enrol)('Aarna', 'Agarwal', $nine, $a, 2),
        ];
        $byId = fn (array $grid) => collect($grid)->mapWithKeys(fn ($v, $name) => [$st[$name]->id => $v])->all();

        // r_87_27_36_408.tsv (PT-1, PT-2, PT-3 per subject) and 409..412.
        ($this->typePart)($pt1, $nine, $a, $s, 'Test paper', $byId(['Aadhya' => [8, 4, 3, 7, 8], 'Aarna' => [10, 9, 10, 9, 9]]));
        ($this->typePart)($pt2, $nine, $a, $s, 'Test paper', $byId(['Aadhya' => [61, 52, 21, 25, 37], 'Aarna' => [74, 71, 47, 68, 76]]));
        ($this->typePart)($pt3, $nine, $a, $s, 'Test paper', $byId(['Aadhya' => [8, 7, 3, 6, 9], 'Aarna' => [10, 10, 10, 10, 10]]));
        ($this->typePart)($all, $nine, $a, $s, 'MA', $byId(['Aadhya' => [5, 5, 5, 4, 4], 'Aarna' => [5, 5, 5, 5, 5]]));
        ($this->typePart)($all, $nine, $a, $s, 'Port.', $byId(['Aadhya' => [5, 4, 5, 5, 5], 'Aarna' => [5, 5, 5, 5, 5]]));
        ($this->typePart)($all, $nine, $a, $s, 'SE', $byId(['Aadhya' => [5, 4, 4, 5, 4], 'Aarna' => [5, 5, 5, 5, 5]]));
        ($this->typePart)($all, $nine, $a, $s, 'Annual Exam', $byId(['Aadhya' => [53, 51, 27, 37, 52], 'Aarna' => [63, 74, 72, 69, 64]]));

        return ['class' => $nine, 'a' => $a, 'exam' => $all, 'tests' => [$pt1, $pt2, $pt3], 'subjects' => $s, 'students' => $st];
    };

    // ------------------------------------------------- XI Science, HY + Annual
    // Theory (WRITTEN) + Practical/IA (PRACTICAL); each subject's own split.
    // Work Experience, PE and General Studies graded, in the Annual only.
    $this->eleventh = function (): array {
        $eleven = ($this->klass)('XI', 110);
        $science = ($this->section)('Science');
        $graded = ['category' => 'CO_SCHOLASTIC', 'result_as' => 'GRADE'];

        $s = ($this->subjects)($eleven, [
            'ENGC' => ['English Core', []], 'HINC' => ['Hindi Core', []], 'PHY' => ['Physics', ['type' => 'BOTH']],
            'CHE' => ['Chemistry', ['type' => 'BOTH']], 'BIO' => ['Biology', ['type' => 'BOTH']], 'MATX' => ['Mathematics', []],
            'IP' => ['Informatics Practices', ['type' => 'BOTH']],
            'WE' => ['Work Experience', $graded], 'PHEX' => ['Physical & Health Education', $graded], 'GS' => ['General Studies', $graded],
        ]);

        foreach (['HINC', 'BIO', 'MATX', 'IP'] as $code) {
            // Each its own choice: one group would let a student keep only one.
            $this->choices->setOptional($eleven, $s[$code], true, $s[$code]->name);
        }

        // The senior co-scholastic letters (A1, A2 ...), given directly.
        $letters = $this->grades->create('Senior co-scholastic', 'DIRECT');
        $this->grades->saveBands($letters->versions()->first(), [['grade' => 'A1'], ['grade' => 'A2'], ['grade' => 'B1'], ['grade' => 'B2']]);
        $this->grades->setUses($letters, [app(LookupCatalogue::class)->find('subject_kind', 'CO_SCHOLASTIC')], [$eleven->id]);

        $split = ['ENGC' => [80, 20], 'HINC' => [80, 20], 'PHY' => [70, 30], 'CHE' => [70, 30], 'BIO' => [70, 30], 'MATX' => [80, 20], 'IP' => [70, 30]];
        $marked = array_intersect_key($s, $split);
        $parts = [
            ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '80'],
            ['title' => 'Practical/IA', 'source' => 'PRACTICAL', 'marks' => '20'],
        ];
        $papers = array_map(fn ($code) => [$eleven, $s[$code], ['Theory' => $split[$code][0], 'Practical/IA' => $split[$code][1]]], array_keys($split));

        $hy = ($this->exam)('Half Yearly Examination', [$eleven], $parts, $papers, '2025-09-15');
        $annual = ($this->exam)('Annual Examination', [$eleven], $parts, array_merge($papers, [
            [$eleven, $s['WE'], null], [$eleven, $s['PHEX'], null], [$eleven, $s['GS'], null],
        ]), '2026-02-16');

        // r_89_32_33_420/421 (HY) and r_89_32_34_452/453 (Annual): English,
        // Hindi, Physics, Chemistry, Biology, Mathematics, IP; null = not taken.
        $rows = [
            'Aanya' => ['Rathi', 'SCI', [50, null, 48, 58, null, 65, 58], [19, null, 28, 28, null, 19, 30], [63, null, 50, 45, null, 55, 54], [18, null, 29, 22, null, 19, 30]],
            'Yoshita' => ['Khatri', 'SCI', [74, null, 63, 65, null, 78, 68], [20, null, 30, 28, null, 20, 30], [66, null, 69, 67, null, 79, 65], [19, null, 30, 28, null, 20, 30]],
            'Maitreye' => ['Gupta', 'SCI', [73, 75, 65, 62, null, 78, null], [20, 20, 30, 27, null, 20, null], [76, 73, 65, 61, null, 77, null], [20, 20, 30, 25, null, 20, null]],
            'Poorvi' => ['Khatri', 'SCI', [70, 76, 64, 59, null, 71, null], [20, 20, 30, 29, null, 20, null], [67, 75, 62, 60, null, 76, null], [20, 20, 30, 28, null, 20, null]],
            'Prisha' => ['Fatehpuria', 'SCI', [68, null, 63, 54, null, 73, 68], [20, null, 30, 27, null, 20, 30], [66, null, 63, 59, null, 76, 57], [20, null, 30, 26, null, 20, 30]],
            'Srishti' => ['Sharma', 'COM', [28, 48, 23, 24, 52, null, null], [17, 17, 28, 28, 25, null, null], [27, 33, 23, 27, 26, null, null], [19, 16, 26, 26, 26, null, null]],
            'Fraziya' => ['Ansari', 'SCI', [27, null, 23, 23, null, 18, 32], [18, null, 28, 25, null, 16, 29], [31, null, 23, 23, null, 36, 34], [18, null, 23, 22, null, 16, 29]],
            'Suhasini' => ['Sharma', 'COM', [47, null, 32, 42, 40, null, 29], [18, null, 28, 'AB', 22, null, 29], [56, null, 30, 30, 36, null, 42], [18, null, 25, 23, 28, null, 'AB']],
        ];

        $st = [];
        $roll = 0;

        foreach ($rows as $first => [$last, $stream, $hyT, $hyP, $anT, $anP]) {
            $st[$first] = ($this->enrol)($first, $last, $eleven, $science, ++$roll, ['stream_code' => $stream]);

            foreach (array_keys($split) as $i => $code) {
                if ($hyT[$i] !== null && in_array($code, ['HINC', 'BIO', 'MATX', 'IP'], true)) {
                    $this->choices->pick($st[$first], $s[$code]);
                }
            }
        }

        $byId = fn (int $at) => collect($rows)->mapWithKeys(fn ($r, $first) => [$st[$first]->id => $r[$at]])->all();

        ($this->typePart)($hy, $eleven, $science, $marked, 'Theory', $byId(2));
        ($this->typePart)($hy, $eleven, $science, $marked, 'Practical/IA', $byId(3));
        ($this->typePart)($annual, $eleven, $science, $marked, 'Theory', $byId(4));
        ($this->typePart)($annual, $eleven, $science, $marked, 'Practical/IA', $byId(5));

        foreach (['WE', 'PHEX', 'GS'] as $code) {
            ($this->type)($annual, $eleven, $science, $s[$code], collect($st)->mapWithKeys(fn ($student) => [$student->id => ['grade' => 'A1']])->all());
        }

        return ['class' => $eleven, 'section' => $science, 'hy' => $hy, 'annual' => $annual, 'subjects' => $s, 'students' => $st];
    };
});

// ============================================================ VI-A Term I

it('gives VI-A Term I the old sheet’s subject totals and nine-point grades', function () {
    $six = ($this->sixth)();
    $sheet = $this->engine->sheet($six['exam'], $six['class'], $six['a']);

    // Marked subjects first, then the co-scholastic ones - the old sheet's order.
    expect(collect($sheet['subjects'])->pluck('code')->all())->toBe(['ENG6', 'HIN6', 'MAT6', 'SCI6', 'SST6', 'SAN6', 'COM6', 'ART6', 'PHE6', 'VAL6', 'GK6', 'VOC6'])
        ->and(collect($sheet['subjects'])->pluck('shows_grade', 'code')->filter()->keys()->all())->toBe(['ART6', 'PHE6', 'VAL6', 'GK6', 'VOC6'])
        ->and(collect($sheet['parts'][$six['exam']->id])->map(fn ($p) => [$p['title'], $p['max'], $p['main']])->all())->toBe([
            ['Periodic Test 1', 10, false], ['Subject Enrich 1', 5, false], ['Notebook', 5, false], ['Term 1', 80, true],
        ]);

    // con-all-class_2025-26_VI-A_TermI_active.html, "Term I Total(100)" and "Term I Grade".
    $old = [
        'Aadhya' => [[63, 75, 83, 77, 82, 62, 53, 29, 40, 36, 46, 31], ['B2', 'B1', 'A2', 'B1', 'A2', 'B2', 'C1', 'B', 'A', 'A', 'A', 'A']],
        'Aadrika' => [[83, 93, 58, 83, 92, 64, 74, 29, 45, 25, 43, 31], ['A2', 'A1', 'C1', 'A2', 'A1', 'B2', 'B1', 'B', 'A', 'B', 'A', 'A']],
        'CHAHAK' => [[72, 89, 61, 84, 89, 72, 66, 28, 38, 35, 47, 33], ['B1', 'A2', 'B2', 'A2', 'A2', 'B1', 'B2', 'B', 'A', 'A', 'A', 'A']],
        'Gracy' => [[51, 60, 64, 82, 77, 62, 57, 31, 39, 24, 35, 32], ['C1', 'C1', 'B2', 'A2', 'B1', 'B2', 'C1', 'A', 'A', 'B', 'A', 'A']],
    ];

    foreach ($old as $first => [$totals, $grades]) {
        $line = ($this->line)($sheet, ($this->who)($sheet, $first), $six['exam']);

        expect(array_column(array_values($line), 0))->toBe(array_map('strval', $totals), "{$first}'s totals")
            ->and(array_column(array_values($line), 1))->toBe($grades, "{$first}'s grades");
    }

    // The parts as typed - Aadhya's Computer: PT 10, SE 5, NB 2, Term 36 = 53.
    $aadhya = ($this->who)($sheet, 'Aadhya');
    $computer = $aadhya['exams'][$six['exam']->id]['subjects'][$six['subjects']['COM6']->id];
    $art = $aadhya['exams'][$six['exam']->id]['subjects'][$six['subjects']['ART6']->id];

    expect(array_values($computer['parts']))->toBe(['10', '5', '2', '36'])
        ->and($computer['max'])->toBe(100)
        ->and($computer['blank'])->toBeNull()
        // A co-scholastic subject is marked in its main part only, out of 50.
        ->and($art['parts'])->toHaveCount(1)
        ->and($art['max'])->toBe(50)
        ->and($art['total'])->toBe(29.0)
        // Names print in title case, even when typed in capitals.
        ->and(($this->who)($sheet, 'CHAHAK')['display_name'])->toBe('Chahak Sharma')
        ->and(($this->who)($sheet, 'CHAHAK')['name'])->toBe('CHAHAK SHARMA');

    // Not on the old sheet (it has no grand total for I-X): ours adds only the
    // seven marked subjects - the co-scholastic ones print as a letter and
    // are not added, as graded subjects never are (§3.6).
    expect($aadhya['grand'])->toBe(495.0)
        ->and($aadhya['max'])->toBe(700)
        ->and($aadhya['percent'])->toBe(70.71)
        ->and($aadhya['division'])->toBe('I');
});

it('turns a co-scholastic mark out of 50 into A from 31 and B up to 30', function () {
    $six = ($this->sixth)();
    $edge = ($this->enrol)('Edge', 'Case', $six['class'], $six['a'], 9);
    $s = $six['subjects'];

    // 30 B / 31 A is the edge the study saw; 19 is the lowest mark in the data.
    // UNVERIFIED: where C starts (no mark below 19 in the data) - the
    // template has no C band, so everything below 31 is B.
    foreach (['ART6' => 30, 'PHE6' => 31, 'VAL6' => 50, 'GK6' => 19, 'VOC6' => 0] as $code => $mark) {
        ($this->type)($six['exam'], $six['class'], $six['a'], $s[$code], [$edge->id => ['Term 1' => $mark]]);
    }

    $sheet = $this->engine->sheet($six['exam'], $six['class'], $six['a'], ['student' => $edge->id]);
    $line = ($this->line)($sheet, $sheet['students'][0], $six['exam']);

    expect($sheet['students'])->toHaveCount(1)
        ->and(array_intersect_key($line, array_flip(['ART6', 'PHE6', 'VAL6', 'GK6', 'VOC6'])))->toBe([
            'ART6' => ['30', 'B'], 'PHE6' => ['31', 'A'], 'VAL6' => ['50', 'A'], 'GK6' => ['19', 'B'], 'VOC6' => ['0', 'B'],
        ])
        // No scholastic marks yet: incomplete - but the co-scholastic ones,
        // not added, do not decide that.
        ->and($sheet['students'][0]['incomplete'])->toBeTrue();
});

// ================================================================ AB and blank

it('blanks a subject with an AB part, counts it 0 in total_zero, and fails the student', function () {
    $six = ($this->sixth)();
    $aadhya = $six['students']['Aadhya'];

    // Aadhya's English PT absent (the old sheets print "--" for the total and grade).
    ($this->type)($six['exam'], $six['class'], $six['a'], $six['subjects']['ENG6'], [$aadhya->id => ['Periodic Test 1' => 'A']]);

    // The old ERP also blanks on "ML", "20/ML", "18/20 ML" (§3.1 rule 2).
    // Ours cannot hold those: Marks entry takes a number or A/AB only, and
    // refuses ML - so medical leave is typed as AB and blanks the same way.
    $refused = $this->entry->saveRows($six['exam'], $six['class'], $six['a'], $six['subjects']['HIN6'], [
        $aadhya->id => [$this->marks->components($six['exam'], $six['class'])->firstWhere('title', 'Term 1')->id => 'ML'],
    ], $this->principal);
    expect($refused['errors'])->toHaveKey($aadhya->id);

    $sheet = $this->engine->sheet($six['exam'], $six['class'], $six['a']);
    $row = ($this->who)($sheet, 'Aadhya');
    $english = $row['exams'][$six['exam']->id]['subjects'][$six['subjects']['ENG6']->id];

    expect($english['parts'])->toBe(array_combine(array_keys($english['parts']), ['AB', '5', '5', '46']))
        ->and($english['raw'])->toBe(array_combine(array_keys($english['parts']), [null, 5.0, 5.0, 46.0]))
        ->and($english['total'])->toBeNull()
        ->and($english['blank'])->toBe('absent')
        ->and($english['grade'])->toBeNull()
        ->and($english['percent'])->toBeNull()
        ->and($english['theory'])->toBeNull()
        ->and($english['practical'])->toBeNull()
        ->and($english['total_zero'])->toBe(56.0)
        ->and($row['failed'])->toBeTrue()
        ->and($row['absent'])->toBeTrue()
        ->and($row['incomplete'])->toBeFalse()
        ->and($row['failed_subjects'])->toBe(['English'])
        ->and($row['percent'])->toBeNull()
        ->and($row['division'])->toBeNull()
        ->and($row['rank'])->toBeNull()
        ->and($row['rank_label'])->toBeNull()
        // AB as 0 in the grand total (Combine 11-12's rule): 495 - 7.
        ->and($row['grand'])->toBe(488.0)
        // The other subjects are untouched.
        ->and(($this->line)($sheet, $row, $six['exam'])['HIN6'])->toBe(['75', 'B1']);
});

it('marks a subject with an empty box incomplete, and the student with it', function () {
    $six = ($this->sixth)();
    $aadrika = $six['students']['Aadrika'];

    // UNVERIFIED: the old ERP never had a blank box beside filled ones in
    // 2025-26 (§3.1 rule 3). We blank the subject as "incomplete" and give
    // the student no percentage - never a total that silently skips a part.
    ($this->type)($six['exam'], $six['class'], $six['a'], $six['subjects']['MAT6'], [$aadrika->id => ['Term 1' => '']]);

    $row = ($this->who)($this->engine->sheet($six['exam'], $six['class'], $six['a']), 'Aadrika');
    $maths = $row['exams'][$six['exam']->id]['subjects'][$six['subjects']['MAT6']->id];

    expect($maths['total'])->toBeNull()
        ->and($maths['blank'])->toBe('incomplete')
        ->and($maths['grade'])->toBeNull()
        ->and($maths['total_zero'])->toBe(18.0)
        ->and($maths['below_theory'])->toBeFalse()
        ->and($row['incomplete'])->toBeTrue()
        ->and($row['failed'])->toBeFalse()
        ->and($row['percent'])->toBeNull()
        ->and($row['rank'])->toBeNull();
});

// ================================================================ IX-A All

it('works out IX-A’s PT from three tests, best two, rounded up - and keeps the raw figure for CON. 9-10', function () {
    $nine = ($this->ninth)();
    $sheet = $this->engine->sheet($nine['exam'], $nine['class'], $nine['a']);
    $parts = collect($sheet['parts'][$nine['exam']->id]);
    $pt = $parts->firstWhere('title', 'PT')['id'];
    $annual = $parts->firstWhere('title', 'Annual Exam')['id'];

    expect($sheet['settings']['carried_rounding'])->toBe('up')
        ->and($parts->map(fn ($p) => [$p['title'], $p['max'], $p['carried'], $p['written'], $p['main']])->all())->toBe([
            ['PT', 5, true, false, false], ['MA', 5, false, false, false], ['Port.', 5, false, false, false],
            ['SE', 5, false, false, false], ['Annual Exam', 80, false, true, true],
        ]);

    // report-card-9-12_…_IX-A_Aadhya-Soni_All.html and con-all-class_…_IX-A_All.html
    // (PT, total, grade); con-9-10_2025-26_IX-A_All.html (IA of 20 beside the 80).
    $old = [
        'Aadhya' => ['pt' => [4, 4, 2, 4, 5], 'total' => [72, 68, 43, 55, 70], 'grade' => ['B1', 'B2', 'C2', 'C1', 'B2'], 'ia' => [19, 16, 16, 17, 17], 'paper' => [53, 51, 27, 37, 52]],
        'Aarna' => ['pt' => [5, 5, 5, 5, 5], 'total' => [83, 94, 92, 89, 84], 'grade' => ['A2', 'A1', 'A1', 'A2', 'A2'], 'ia' => [20, 20, 20, 20, 20], 'paper' => [63, 74, 72, 69, 64]],
    ];

    foreach ($old as $first => $want) {
        $row = ($this->who)($sheet, $first);
        $subjects = array_values($row['exams'][$nine['exam']->id]['subjects']);

        // CON. 9-10's IA: the unrounded PT plus MA, Port. and SE, rounded half
        // up once at the end (§3.3) - a report's sum over `raw`.
        $ia = array_map(fn ($r) => (int) floor(array_sum(array_diff_key($r['raw'], [$annual => 0])) + 0.5), $subjects);

        expect(array_map(fn ($r) => $r['parts'][$pt], $subjects))->toBe(array_map('strval', $want['pt']), "{$first}'s PT")
            ->and(array_map(fn ($r) => $r['total'], $subjects))->toBe(array_map('floatval', $want['total']), "{$first}'s totals")
            ->and(array_map(fn ($r) => $r['grade'], $subjects))->toBe($want['grade'], "{$first}'s grades")
            ->and($ia)->toBe($want['ia'], "{$first}'s IA (20)")
            // Theory is the Annual Exam, practical the IA beside it (with the rounded PT).
            ->and(array_map(fn ($r) => $r['theory'], $subjects))->toBe(array_map('floatval', $want['paper']))
            ->and(array_map(fn ($r) => [$r['theory_max'], $r['practical_max']], $subjects))->toBe(array_fill(0, 5, [80, 20]));
    }

    // Aadhya's Hindi: 4/10, 52/80, 7/10 → best two 0.7 and 0.65 of 5 = 3.375.
    // The old register scaled each test to one decimal first (2, 3.3, 3.5 →
    // 6.8 / 2 = 3.4); both round up to 4, and 3.38 + 13 and 3.4 + 13 both
    // round to 16. Checked over every PT of IX-A and X-A (375 cells): PT and
    // IA agree everywhere. They could differ only on a half mark in the 80-
    // mark test whose one-decimal rounding crosses a whole number - none in
    // the data.
    $hindi = ($this->who)($sheet, 'Aadhya')['exams'][$nine['exam']->id]['subjects'][$nine['subjects']['HIN9']->id];

    expect($hindi['raw'][$pt])->toBe(3.38)
        ->and($hindi['practical'])->toBe(17.0)
        ->and($hindi['total'])->toBe(68.0);
});

it('rounds a carried part half up, or not at all, when the school says so', function () {
    $nine = ($this->ninth)();
    $pt = fn (array $sheet) => collect($sheet['parts'][$nine['exam']->id])->firstWhere('title', 'PT')['id'];
    $cell = fn (string $rounding, string $code) => (function () use ($rounding, $code, $nine, $pt) {
        $this->engine->saveSettings(['carried_rounding' => $rounding], $this->principal);
        $sheet = $this->engine->sheet($nine['exam'], $nine['class'], $nine['a']);
        $r = ($this->who)($sheet, 'Aadhya')['exams'][$nine['exam']->id]['subjects'][$nine['subjects'][$code]->id];

        return [$r['parts'][$pt($sheet)], $r['total']];
    })();

    // Mathematics: 3/10, 21/80, 3/10 → 1.5.
    expect($cell('half', 'MAT9'))->toBe(['2', 43.0])
        ->and($cell('none', 'MAT9'))->toBe(['1.5', 42.5])
        ->and($cell('half', 'HIN9'))->toBe(['3', 67.0])
        ->and($cell('none', 'HIN9'))->toBe(['3.38', 67.38])
        ->and($cell('up', 'HIN9'))->toBe(['4', 68.0]);
});

// ================================================== XI Science: Combine 11-12

it('gives XI Science the old Combine 11-12 grand total, percentage, division and rank', function () {
    $xi = ($this->eleventh)();
    $sheet = $this->engine->sheet([$xi['hy'], $xi['annual']], $xi['class'], $xi['section']);

    // con-combine-11-12_2025-26_XI-Science_HY+Annual_print.html
    $old = [
        'Aanya' => [788.0, 78.8, 'Dist.', 5, null],
        'Yoshita' => [949.0, 94.9, 'Dist.', 1, 'I'],
        'Maitreye' => [937.0, 93.7, 'Dist.', 2, 'II'],
        'Poorvi' => [917.0, 91.7, 'Dist.', 3, 'III'],
        'Prisha' => [900.0, 90.0, 'Dist.', 4, null],
        'Srishti' => [539.0, 53.9, 'II', 6, null],
        'Fraziya' => [494.0, null, null, null, null],
        'Suhasini' => [575.0, null, null, null, null],
    ];

    foreach ($old as $first => [$grand, $percent, $division, $rank, $label]) {
        $row = ($this->who)($sheet, $first);

        expect([$row['grand'], $row['max'], $row['percent'], $row['division'], $row['rank'], $row['rank_label']])
            ->toBe([$grand, 1000, $percent, $division, $rank, $label], $first);
    }

    // Aanya's lines: Theory / Practical per exam, graded subjects apart.
    $aanya = ($this->who)($sheet, 'Aanya');
    $s = $xi['subjects'];
    $read = fn (Exam $exam, string $code) => ($r = $aanya['exams'][$exam->id]['subjects'][$s[$code]->id] ?? null)
        ? [$r['theory'], $r['practical'], $r['theory_max'], $r['practical_max']]
        : null;

    expect($read($xi['hy'], 'ENGC'))->toBe([50.0, 19.0, 80, 20])
        ->and($read($xi['annual'], 'ENGC'))->toBe([63.0, 18.0, 80, 20])
        ->and($read($xi['hy'], 'PHY'))->toBe([48.0, 28.0, 70, 30])
        ->and($read($xi['annual'], 'IP'))->toBe([54.0, 30.0, 70, 30])
        // Not chosen: no entry at all.
        ->and($read($xi['hy'], 'HINC'))->toBeNull()
        ->and($read($xi['annual'], 'BIO'))->toBeNull()
        ->and($aanya['exams'][$xi['hy']->id]['total'])->toBe(403.0)
        ->and($aanya['exams'][$xi['hy']->id]['max'])->toBe(500)
        ->and($aanya['exams'][$xi['annual']->id]['total'])->toBe(385.0)
        // Work Experience, PE, General Studies: the letter, not added.
        ->and($aanya['exams'][$xi['annual']->id]['subjects'][$s['WE']->id]['letter'])->toBe('A1')
        ->and($aanya['exams'][$xi['annual']->id]['subjects'][$s['WE']->id]['graded'])->toBeTrue()
        ->and(collect($sheet['subjects'])->pluck('graded', 'code')->filter()->keys()->all())->toBe(['WE', 'PHEX', 'GS']);

    // Fraziya: HY Mathematics theory 18 of 80, below 26 (33 % of 80 rounded
    // down) - failed on it, though her Annual alone passes.
    $fraziya = ($this->who)($sheet, 'Fraziya');
    $maths = $fraziya['exams'][$xi['hy']->id]['subjects'][$s['MATX']->id];

    expect($maths['below_theory'])->toBeTrue()
        ->and($maths['total'])->toBe(34.0)
        ->and($fraziya['failed'])->toBeTrue()
        ->and($fraziya['absent'])->toBeFalse()
        ->and($fraziya['failed_subjects'])->toBe(['Mathematics'])
        // 23 of 70 (32.9 %) passes: 33 % of 70 is 23.1, rounded down to 23.
        ->and($fraziya['exams'][$xi['hy']->id]['subjects'][$s['PHY']->id]['below_theory'])->toBeFalse();

    // Suhasini: AB in HY Chemistry and Annual IP practicals - 0 in the grand
    // total (575), no percentage (§3.6).
    $suhasini = ($this->who)($sheet, 'Suhasini');
    $ip = $suhasini['exams'][$xi['annual']->id]['subjects'][$s['IP']->id];

    expect($ip['blank'])->toBe('absent')
        ->and($ip['total_zero'])->toBe(42.0)
        ->and($suhasini['absent'])->toBeTrue()
        ->and($suhasini['failed'])->toBeTrue()
        ->and($suhasini['failed_subjects'])->toBe(['Chemistry', 'Informatics Practices']);
});

it('works out one exam alone - Aanya’s Half Yearly 403 of 500, 80.6', function () {
    $xi = ($this->eleventh)();
    $sheet = $this->engine->sheet($xi['hy'], $xi['class'], $xi['section']);
    $aanya = ($this->who)($sheet, 'Aanya');
    $yoshita = ($this->who)($sheet, 'Yoshita');

    // report-card-9-12_…_Aanya-Rathi_HY-only.html: Total 403, Percentage 80.6;
    // …_Yoshita-Khatri_HY-only.html: 476, 95.2.
    expect([$aanya['grand'], $aanya['max'], $aanya['percent'], $aanya['division']])->toBe([403.0, 500, 80.6, 'Dist.'])
        ->and([$yoshita['grand'], $yoshita['percent']])->toBe([476.0, 95.2])
        // The old sheet printed "--" for Yoshita's rank with one exam (a bug,
        // §3.6 - "do not copy"): ours ranks the section as with both exams.
        ->and([$yoshita['rank'], $yoshita['rank_label']])->toBe([1, 'I']);
});

it('passes a theory at 33 % of its maximum rounded down: 23 of 70 and 26 of 80 pass, 22 and 25 fail', function () {
    $xi = ($this->eleventh)();
    $s = $xi['subjects'];
    $marked = array_intersect_key($s, array_flip(['ENGC', 'PHY', 'CHE', 'MATX', 'IP']));
    $edge = fn (string $first, int $roll, array $theory) => (function () use ($xi, $s, $marked, $first, $roll, $theory) {
        $student = ($this->enrol)($first, 'Edge', $xi['class'], $xi['section'], $roll);
        $this->choices->pick($student, $s['MATX']);
        $this->choices->pick($student, $s['IP']);
        ($this->typePart)($xi['hy'], $xi['class'], $xi['section'], $marked, 'Theory', [$student->id => $theory]);
        ($this->typePart)($xi['hy'], $xi['class'], $xi['section'], $marked, 'Practical/IA', [$student->id => [20, 30, 30, 20, 30]]);

        return $student;
    })();

    $edge('Passes', 20, [26, 23, 23, 26, 23]);
    $edge('Fails', 21, [25, 22, 23, 26, 23]);

    $sheet = $this->engine->sheet($xi['hy'], $xi['class'], $xi['section']);
    $passes = ($this->who)($sheet, 'Passes');
    $fails = ($this->who)($sheet, 'Fails');

    expect($passes['failed'])->toBeFalse()
        ->and($passes['grand'])->toBe(251.0)
        ->and($passes['percent'])->toBe(50.2)
        ->and($passes['division'])->toBe('II')
        ->and($fails['failed'])->toBeTrue()
        ->and($fails['failed_subjects'])->toBe(['English Core', 'Physics'])
        ->and($fails['percent'])->toBeNull();

    // UNVERIFIED: whether a practical below 33 % fails anybody - the study
    // never saw it (§3.6). We apply the cut-off to theory only.
    $this->engine->saveSettings(['theory_pass_percent' => ''], $this->principal);
    $none = ($this->who)($this->engine->sheet($xi['hy'], $xi['class'], $xi['section']), 'Fails');

    expect($none['failed'])->toBeFalse()
        ->and($none['percent'])->toBe(49.8);
});

it('ranks ties together - 1, 1, 3 - and labels them I, I, III', function () {
    $xi = ($this->eleventh)();
    $s = $xi['subjects'];
    $marked = array_intersect_key($s, array_flip(['ENGC', 'PHY', 'CHE']));

    // Three students level on 95 % in one small exam of their own.
    $unit = ($this->exam)('Unit Test', [$xi['class']], [
        ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '80'],
        ['title' => 'Practical/IA', 'source' => 'PRACTICAL', 'marks' => '20'],
    ], array_map(fn ($subject) => [$xi['class'], $subject, null], array_values($marked)), '2025-11-03');

    $grid = [];
    foreach (['Aanya' => [76, 76, 76], 'Yoshita' => [76, 76, 76], 'Maitreye' => [70, 70, 70], 'Poorvi' => [76, 76, 76], 'Prisha' => [60, 60, 60]] as $first => $theory) {
        $grid[$xi['students'][$first]->id] = $theory;
    }
    ($this->typePart)($unit, $xi['class'], $xi['section'], $marked, 'Theory', $grid);
    ($this->typePart)($unit, $xi['class'], $xi['section'], $marked, 'Practical/IA', array_map(fn () => [19, 19, 19], $grid));

    $read = fn (array $sheet) => collect(['Aanya', 'Yoshita', 'Poorvi', 'Maitreye', 'Prisha'])
        ->map(fn ($first) => [($this->who)($sheet, $first)['rank'], ($this->who)($sheet, $first)['rank_label']])->all();

    $sheet = $this->engine->sheet($unit, $xi['class'], $xi['section'], ['student' => null]);

    // UNVERIFIED: the old ERP had no ties in the data (§3.6); the study
    // recommends the competition rule we already use (§8).
    expect($read($sheet))->toBe([[1, 'I'], [1, 'I'], [1, 'I'], [4, null], [5, null]]);

    // Everybody labelled, in figures.
    $this->engine->saveSettings(['ranked' => '0', 'rank_style' => 'number'], $this->principal);

    expect($read($this->engine->sheet($unit, $xi['class'], $xi['section'])))->toBe([[1, '1'], [1, '1'], [1, '1'], [4, '4'], [5, '5']]);
});

it('shifts the division bands as the school sets them', function () {
    $xi = ($this->eleventh)();

    $saved = $this->engine->saveSettings(['divisions' => [
        ['label' => 'III', 'min' => '33'], ['label' => 'Dist.', 'min' => '80'], ['label' => '', 'min' => ''], ['label' => 'I', 'min' => '60'],
    ]], $this->principal);

    expect($saved['divisions'])->toBe([['label' => 'Dist.', 'min' => 80], ['label' => 'I', 'min' => 60], ['label' => 'III', 'min' => 33]])
        ->and($this->engine->settings()['divisions'])->toBe($saved['divisions']);

    $sheet = $this->engine->sheet([$xi['hy'], $xi['annual']], $xi['class'], $xi['section']);

    expect(($this->who)($sheet, 'Aanya')['division'])->toBe('I')
        ->and(($this->who)($sheet, 'Srishti')['division'])->toBe('III')
        ->and(($this->who)($sheet, 'Yoshita')['division'])->toBe('Dist.');
});

// ========================================================= who is on a sheet

it('leaves out an optional subject a student did not choose, and its marks from their maximum', function () {
    $xi = ($this->eleventh)();
    $sheet = $this->engine->sheet([$xi['hy'], $xi['annual']], $xi['class'], $xi['section']);
    $s = $xi['subjects'];

    $taken = fn (string $first) => collect(($this->who)($sheet, $first)['exams'][$xi['hy']->id]['subjects'])->keys()
        ->map(fn ($id) => collect($s)->search(fn ($subject) => $subject->id === $id))->values()->all();

    expect($taken('Aanya'))->toBe(['ENGC', 'PHY', 'CHE', 'MATX', 'IP'])
        ->and($taken('Maitreye'))->toBe(['ENGC', 'HINC', 'PHY', 'CHE', 'MATX'])
        ->and($taken('Srishti'))->toBe(['ENGC', 'HINC', 'PHY', 'CHE', 'BIO'])
        ->and(collect($sheet['subjects'])->pluck('optional', 'code')->filter()->keys()->all())->toBe(['HINC', 'BIO', 'MATX', 'IP'])
        ->and(($this->who)($sheet, 'Maitreye')['max'])->toBe(1000);
});

it('leaves out a normal subject one student does not take, for that student only', function () {
    $xi = ($this->eleventh)();
    $physics = $xi['subjects']['PHY'];
    $this->choices->setNormal($xi['students']['Srishti'], $physics, false);
    $sheet = $this->engine->sheet([$xi['hy'], $xi['annual']], $xi['class'], $xi['section']);
    $has = fn (string $first) => isset(($this->who)($sheet, $first)['exams'][$xi['hy']->id]['subjects'][$physics->id]);

    expect($has('Srishti'))->toBeFalse()
        ->and($has('Maitreye'))->toBeTrue()
        ->and(($this->who)($sheet, 'Srishti')['max'])->toBe(800);
});

it('narrows to one stream, one student, or those who left with a TC', function () {
    $xi = ($this->eleventh)();
    $firsts = fn (array $sheet) => collect($sheet['students'])->map(fn ($s) => $s['student']->first_name)->all();
    $exams = [$xi['hy'], $xi['annual']];

    $stream = Enrollment::query()->where('student_id', $xi['students']['Srishti']->id)->value('stream_id');

    expect($firsts($this->engine->sheet($exams, $xi['class'], $xi['section'], ['stream' => $stream])))->toBe(['Srishti', 'Suhasini'])
        ->and($firsts($this->engine->sheet($exams, $xi['class'], $xi['section'], ['student' => $xi['students']['Poorvi']->id])))->toBe(['Poorvi']);

    // Yoshita leaves with a TC.
    Enrollment::query()->where('student_id', $xi['students']['Yoshita']->id)->update(['status' => 'LEFT']);

    $active = $this->engine->sheet($exams, $xi['class'], $xi['section']);
    $left = $this->engine->sheet($exams, $xi['class'], $xi['section'], ['students' => 'left']);
    $all = $this->engine->sheet($exams, $xi['class'], $xi['section'], ['students' => 'all']);

    expect($firsts($active))->not->toContain('Yoshita')
        ->and($firsts($left))->toBe(['Yoshita'])
        ->and($left['students'][0]['left'])->toBeTrue()
        // Her marks are still hers.
        ->and($left['students'][0]['grand'])->toBe(949.0)
        ->and($firsts($all))->toHaveCount(8)
        ->and(($this->who)($all, 'Yoshita')['left'])->toBeTrue()
        // With her gone the active sheet's first is Maitreye.
        ->and(($this->who)($active, 'Maitreye')['rank_label'])->toBe('I')
        // Something that is not a choice is the active students.
        ->and($firsts($this->engine->sheet($exams, $xi['class'], $xi['section'], ['students' => 'nonsense'])))->toBe($firsts($active));
});

it('reads every section of the class when no section is given', function () {
    $six = ($this->sixth)();
    $b = ($this->section)('B');
    $bina = ($this->enrol)('Bina', 'Rao', $six['class'], $b, 1);
    ($this->type)($six['exam'], $six['class'], $b, $six['subjects']['ENG6'], [$bina->id => ['Periodic Test 1' => 9, 'Subject Enrich 1' => 5, 'Notebook' => 5, 'Term 1' => 70]]);

    $whole = $this->engine->sheet($six['exam'], $six['class']);
    $onlyB = $this->engine->sheet($six['exam'], $six['class'], $b);

    expect(collect($whole['students'])->map(fn ($s) => $s['section']->name.' '.$s['roll'])->all())->toBe(['A 1', 'A 2', 'A 3', 'A 4', 'B 1'])
        ->and($whole['section'])->toBeNull()
        ->and(collect($onlyB['students'])->map(fn ($s) => $s['student']->first_name)->all())->toBe(['Bina'])
        ->and(($this->line)($onlyB, $onlyB['students'][0], $six['exam'])['ENG6'])->toBe(['89', 'A2'])
        ->and(($this->line)($onlyB, $onlyB['students'][0], $six['exam'])['HIN6'])->toBe([null, null]);
});

it('refuses a sheet with no exam', function () {
    $six = ($this->sixth)();

    expect(fn () => $this->engine->sheet([], $six['class']))->toThrow(DomainRefusal::class, 'Pick at least one exam.');
});

// ============================================================== attendance

it('gives attendance from the daily register up to the last exam’s last day', function () {
    $six = ($this->sixth)();
    $mark = function (Student $student, string $day, string $status) use ($six): void {
        StudentAttendance::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $six['class']->id, 'section_id' => $six['a']->id, 'date' => $day, 'status' => $status,
        ]);
    };

    foreach (['2025-07-01' => 'P', '2025-07-02' => 'P', '2025-07-03' => 'A', '2025-09-01' => 'P'] as $day => $status) {
        $mark($six['students']['Aadhya'], $day, $status);
    }

    // After the Term I papers (the last is 2025-09-15 + 11 weekdays): not counted.
    $mark($six['students']['Aadhya'], '2025-12-01', 'P');

    $sheet = $this->engine->sheet($six['exam'], $six['class'], $six['a']);

    expect($six['exam']->ends_on->toDateString())->toBe('2025-09-30')
        ->and(($this->who)($sheet, 'Aadhya')['attendance'])->toBe(['attended' => 3.0, 'marked' => 4, 'text' => '3/4'])
        ->and(($this->who)($sheet, 'Aadrika')['attendance'])->toBeNull();
});

// =================================================================== notes

it('saves a student’s card note, checks it, and puts it on the sheet', function () {
    $six = ($this->sixth)();
    $aadhya = $six['students']['Aadhya'];

    $this->engine->saveNote($aadhya, $this->session->id, [
        'promoted_to' => ' VII-A ', 'remark' => 'Good Performance', 'height_cm' => '135', 'weight_kg' => '32.25',
    ], $this->principal);

    $note = ($this->who)($this->engine->sheet($six['exam'], $six['class'], $six['a']), 'Aadhya')['note'];

    expect($note)->toBe(['promoted_to' => 'VII-A', 'remark' => 'Good Performance', 'height_cm' => 135.0, 'weight_kg' => 32.3])
        ->and(($this->who)($this->engine->sheet($six['exam'], $six['class'], $six['a']), 'Aadrika')['note'])
        ->toBe(['promoted_to' => null, 'remark' => null, 'height_cm' => null, 'weight_kg' => null]);

    $refuse = fn (array $data, string $message) => expect(fn () => $this->engine->saveNote($aadhya, $this->session->id, $data, $this->principal))
        ->toThrow(DomainRefusal::class, $message);

    $refuse(['promoted_to' => str_repeat('x', 61)], 'Keep it to 60 letters.');
    $refuse(['remark' => str_repeat('x', 501)], 'Keep it to 500 letters.');
    $refuse(['height_cm' => '29'], 'Height is in centimetres, 30 to 250.');
    $refuse(['height_cm' => '251'], 'Height is in centimetres, 30 to 250.');
    $refuse(['height_cm' => 'tall'], 'Height is in centimetres, 30 to 250.');
    $refuse(['weight_kg' => '4.9'], 'Weight is in kilograms, 5 to 200.');
    $refuse(['weight_kg' => '201'], 'Weight is in kilograms, 5 to 200.');

    // The edges are in; blank clears a field; a field not sent is kept.
    $this->engine->saveNote($aadhya, $this->session->id, ['height_cm' => '250', 'weight_kg' => '5', 'remark' => '  '], $this->principal);

    expect(ExamReportNote::query()->where('student_id', $aadhya->id)->count())->toBe(1);

    $note = ($this->who)($this->engine->sheet($six['exam'], $six['class'], $six['a']), 'Aadhya')['note'];

    expect($note)->toBe(['promoted_to' => 'VII-A', 'remark' => null, 'height_cm' => 250.0, 'weight_kg' => 5.0]);
});

// ================================================================ settings

it('starts from the old ERP’s rules and checks every change', function () {
    expect($this->engine->settings())->toBe(ExamSheetService::DEFAULTS);

    $refuse = fn (array $rules, string $message) => expect(fn () => $this->engine->saveSettings($rules, $this->principal))
        ->toThrow(DomainRefusal::class, $message);

    $refuse(['divisions' => [['label' => '', 'min' => '50']]], 'Every division needs a name');
    $refuse(['divisions' => [['label' => str_repeat('D', 21), 'min' => '50']]], 'Every division needs a name');
    $refuse(['divisions' => [['label' => 'I', 'min' => '101']]], 'I needs a percentage from 0 to 100.');
    $refuse(['divisions' => [['label' => 'I', 'min' => 'sixty']]], 'I needs a percentage from 0 to 100.');
    $refuse(['divisions' => [['label' => 'I', 'min' => '60'], ['label' => 'First', 'min' => '60']]], 'Two divisions start at the same percentage.');
    $refuse(['theory_pass_percent' => '120'], 'The theory pass mark is a percentage from 0 to 100');
    $refuse(['ranked' => '-1'], 'How many get a rank is a whole number');
    $refuse(['ranked' => '2.5'], 'How many get a rank is a whole number');

    // Nothing was saved by a refusal.
    expect($this->engine->settings())->toBe(ExamSheetService::DEFAULTS);

    expect($this->engine->saveSettings(['theory_pass_percent' => '32.5'], $this->principal)['theory_pass_percent'])->toBe(32.5)
        ->and($this->engine->settings()['theory_pass_percent'])->toBe(32.5);

    $saved = $this->engine->saveSettings(['ranked' => '5', 'theory_pass_percent' => '40', 'rank_style' => 'wrong', 'carried_rounding' => 'none'], $this->principal);

    expect($saved['ranked'])->toBe(5)
        ->and($saved['theory_pass_percent'])->toBe(40)
        ->and($saved['rank_style'])->toBe('roman')
        ->and($saved['carried_rounding'])->toBe('none')
        ->and($this->engine->settings())->toBe($saved)
        // Keys not sent keep their value.
        ->and($this->engine->saveSettings(['ranked' => '3'], $this->principal)['carried_rounding'])->toBe('none');
});

// ================================================================ grading

it('grades each exam on the scale version in force on that exam’s first day', function () {
    $nine = ($this->ninth)();
    $scale = GradeScale::query()->where('pattern', 'cbse-scholastic-8')->first();

    // From 2026-01-01 a stricter scale: A1 from 95. The All exam (Feb 2026)
    // is graded on it; PT-1 (Jul 2025) on the first.
    $version = $this->grades->newVersion($scale, '2026-01-01');
    $this->grades->saveBands($version, [
        ['grade' => 'A1', 'min' => 95], ['grade' => 'A2', 'min' => 81], ['grade' => 'B1', 'min' => 71], ['grade' => 'B2', 'min' => 61],
        ['grade' => 'C1', 'min' => 51], ['grade' => 'C2', 'min' => 41], ['grade' => 'D', 'min' => 33], ['grade' => 'E', 'min' => 0],
    ]);

    [$pt1] = $nine['tests'];
    $sheet = $this->engine->sheet([$pt1, $nine['exam']], $nine['class'], $nine['a']);
    $aarna = ($this->who)($sheet, 'Aarna');

    // PT-1 English 10 of 10 = 100 % → A1 on either; Hindi 9 of 10 = 90 % → A2.
    // All, Hindi 94 → A1 before, A2 on the new version.
    expect($aarna['exams'][$pt1->id]['subjects'][$nine['subjects']['ENG9']->id]['grade'])->toBe('A1')
        ->and($aarna['exams'][$nine['exam']->id]['subjects'][$nine['subjects']['HIN9']->id]['grade'])->toBe('A2')
        ->and($aarna['exams'][$nine['exam']->id]['subjects'][$nine['subjects']['MAT9']->id]['grade'])->toBe('A2');
});

// ============================================================ query budget

it('works out a section of forty in the same number of queries as a section of five', function () {
    $eight = ($this->klass)('VIII', 80);
    $a = ($this->section)('A');
    $b = ($this->section)('B');

    $s = ($this->subjects)($eight, [
        'ENG8' => ['English', []], 'HIN8' => ['Hindi', []], 'MAT8' => ['Mathematics', []], 'SCI8' => ['Science', []],
        'SST8' => ['Social Science', []], 'SAN8' => ['Sanskrit', []], 'FRE8' => ['French', []],
        'ART8' => ['Art Education', ['category' => 'CO_SCHOLASTIC']],
    ]);
    $this->choices->setOptional($eight, $s['SAN8'], true, 'Third language');
    $this->choices->setOptional($eight, $s['FRE8'], true, 'Third language');
    $this->grades->createFromTemplate('cbse-scholastic-8');
    $this->grades->createFromTemplate('cbse-coscholastic-3');

    $papers = array_map(fn ($subject) => [$eight, $subject, null], array_values($s));
    $parts = [['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '20'], ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80']];
    $term1 = ($this->exam)('Term I', [$eight], $parts, $papers, '2025-09-15');
    $term2 = ($this->exam)('Term II', [$eight], $parts, $papers, '2026-02-16');

    $students = ['A' => [], 'B' => []];

    foreach ([[$a, 40], [$b, 5]] as [$section, $count]) {
        for ($i = 1; $i <= $count; $i++) {
            $student = ($this->enrol)("Pupil{$section->name}{$i}", 'Test', $eight, $section, $i, ['stream_code' => 'SCI']);
            $this->choices->pick($student, $i % 2 ? $s['SAN8'] : $s['FRE8']);
            $students[$section->name][] = $student;

            StudentAttendance::create([
                'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
                'school_class_id' => $eight->id, 'section_id' => $section->id, 'date' => '2025-07-01', 'status' => 'P',
            ]);
            $this->engine->saveNote($student, $this->session->id, ['remark' => 'Well done', 'height_cm' => '140'], $this->principal);
        }

        foreach ([$term1, $term2] as $exam) {
            foreach ($s as $code => $subject) {
                $rows = collect($students[$section->name])
                    ->filter(fn ($st, $i) => ! in_array($code, ['SAN8', 'FRE8'], true) || ($code === 'SAN8') === (bool) (($i + 1) % 2))
                    ->mapWithKeys(fn ($st, $i) => [$st->id => $subject->isGraded() ? ['grade' => 'B'] : ['Notebook' => 15, 'Term exam' => 40 + $i % 30]])
                    ->all();
                ($this->type)($exam, $eight, $section, $subject, $rows);
            }
        }
    }

    $measure = function (callable $work): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $work();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return [count($log), $result, collect($log)->map(fn ($q) => preg_replace('/[0-9]+/', '?', $q['query']))->countBy()->sortDesc()->take(3)->all()];
    };

    [$forty, $sheet, $top] = $measure(fn () => $this->engine->sheet([$term1, $term2], $eight, $a));
    [$five, $small] = $measure(fn () => $this->engine->sheet([$term1, $term2], $eight, $b));

    expect($sheet['students'])->toHaveCount(40)
        ->and($small['students'])->toHaveCount(5)
        ->and($sheet['students'][0]['percent'])->not->toBeNull()
        ->and($sheet['students'][0]['attendance']['text'])->toBe('1/1')
        ->and($sheet['students'][0]['note']['remark'])->toBe('Well done')
        // Forty students cost what five do.
        ->and($forty)->toBe($five, 'queries for 40 vs 5: '.json_encode($top));
});
