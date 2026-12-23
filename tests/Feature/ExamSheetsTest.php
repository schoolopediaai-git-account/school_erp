<?php

use App\Http\Controllers\ExamSheetController;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\ExamSheetService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
| The consolidated class sheets (ExamSheetController, docs/reference/
| sophia-exam-reports.md §3.2, §3.3, §3.5, §3.6), read back from their HTML.
|
| VI  - Term I: Periodic Test 1 (10) + Subject Enrich 1 (5) + Notebook (5) +
|       Term 1 (80). English and Mathematics marked; Art Education marked out
|       of 50 in Term 1 only and shown as a grade; Thinking Skills graded, in
|       its own kind (Life Skills). VI A: Aadhya 1, Bela 2, Chirag 3 (left
|       with a TC); VI B: Dev 1.
| IX  - All: PT (5, from Periodic Tests 1 and 2) + MA + Port. + SE (5 each) +
|       Annual Exam (80), and a Practical (50) only Information Technology is
|       marked in (with its Annual Exam out of 50). Art and Craft graded.
| XI  - Half Yearly and Annual: Theory (70) + Practical/IA (30); English
|       Core 80 / 20. Work Experience graded.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-25 10:00'));

    $this->school = School::create(['name' => 'Sophia Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    DB::table('lookups')->insert([
        'school_id' => 0, 'type' => 'subject_kind', 'code' => 'LIFE_SKILLS', 'name' => 'Life Skills',
        'maps_to' => 'GRADE', 'sort_order' => 30, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $marks = app(MarkDistributionService::class);
    $entry = app(MarkEntryService::class);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'VI', 'sequence' => 60]);
    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'IX', 'sequence' => 90]);
    $this->eleven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'XI', 'name' => 'XI', 'sequence' => 110]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->science = Section::create(['school_id' => $this->school->id, 'name' => 'Science']);
    $this->six->sections()->attach([$this->a->id => ['school_id' => $this->school->id], $this->b->id => ['school_id' => $this->school->id]]);
    $this->nine->sections()->attach([$this->a->id => ['school_id' => $this->school->id]]);
    $this->eleven->sections()->attach([$this->science->id => ['school_id' => $this->school->id]]);

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'type' => 'THEORY', 'pass_percent' => 33]);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English']);
    $this->maths = $subject(['code' => 'MATH', 'name' => 'Mathematics']);
    $this->it = $subject(['code' => 'IT', 'name' => 'Information Technology', 'type' => 'BOTH']);
    $this->physics = $subject(['code' => 'PHY', 'name' => 'Physics', 'type' => 'BOTH']);
    $this->art = $structure->setResultAs($subject(['code' => 'ART', 'name' => 'Art Education', 'category' => 'CO_SCHOLASTIC', 'type' => 'PRACTICAL']), 'MARKS_TO_GRADE');
    $this->craft = $subject(['code' => 'ACR', 'name' => 'Art and Craft', 'category' => 'CO_SCHOLASTIC', 'type' => 'PRACTICAL']);
    $this->work = $subject(['code' => 'WE', 'name' => 'Work Experience', 'category' => 'CO_SCHOLASTIC', 'type' => 'PRACTICAL']);
    $this->thinking = $subject(['code' => 'THINK', 'name' => 'Thinking Skills', 'category' => 'LIFE_SKILLS']);

    foreach ([[$this->six, [$this->english, $this->maths, $this->art, $this->thinking]], [$this->nine, [$this->english, $this->it, $this->craft]], [$this->eleven, [$this->english, $this->physics, $this->work]]] as [$class, $list]) {
        foreach ($list as $s) {
            $structure->assignSubject($class, $s);
        }
    }

    $grades = app(GradeScaleService::class);
    $grades->createFromTemplate('cbse-scholastic-8');
    $grades->createFromTemplate('coscholastic-marks-3');
    $grades->setUses($grades->createFromTemplate('cbse-coscholastic-3'), [], []);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $enrol = function (string $first, string $last, SchoolClass $class, Section $section, int $roll, array $extra = []) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => $last] + $extra);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    // ---- VI, Term I ------------------------------------------------------
    $this->aadhya = $enrol('AADHYA', 'SUMAN', $this->six, $this->a, 1, ['aadhaar' => '835545688151', 'pen' => '20591751950', 'dob' => '2014-04-08']);
    $this->bela = $enrol('Bela', 'Rao', $this->six, $this->a, 2);
    $this->chirag = $enrol('Chirag', 'Das', $this->six, $this->a, 3);
    $this->dev = $enrol('Dev', 'Jain', $this->six, $this->b, 1);

    $this->term1 = $exams->saveExam(['name' => 'Term I', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2026-09-18', 'classes' => [$this->six->id]]);
    $marks->save($this->term1, [$this->six->id], [
        ['title' => 'Periodic Test 1', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Subject Enrich 1', 'source' => 'INTERNAL', 'marks' => '5'],
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '5'],
        ['title' => 'Term 1', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');
    $part = fn (Exam $exam, SchoolClass $class, string $title) => $marks->components($exam, $class)->firstWhere('title', $title)->id;
    [$pt, $se, $nb, $t1] = array_map(fn ($t) => $part($this->term1, $this->six, $t), ['Periodic Test 1', 'Subject Enrich 1', 'Notebook', 'Term 1']);
    $this->t1Part = $t1;

    foreach ([$this->english, $this->maths, $this->thinking] as $s) {
        $exams->savePaper($this->term1, $this->six, $s, []);
    }
    $exams->savePaper($this->term1, $this->six, $this->art, ['marks' => [$pt => '0', $se => '0', $nb => '0', $t1 => '50']]);

    $save = fn (Exam $exam, SchoolClass $class, Section $section, $subject, array $rows) => $entry->saveRows($exam, $class, $section, $subject, $rows, $this->admin);

    $save($this->term1, $this->six, $this->a, $this->english, [
        $this->aadhya->id => [$pt => '7', $se => '5', $nb => '5', $t1 => '46'],
        $this->bela->id => [$pt => '10', $se => '5', $nb => '5', $t1 => '71'],
        $this->chirag->id => [$pt => '5', $se => '5', $nb => '5', $t1 => '20'],
    ]);
    $save($this->term1, $this->six, $this->a, $this->maths, [
        $this->aadhya->id => [$pt => 'AB', $se => '5', $nb => '5', $t1 => '60'],
        $this->bela->id => [$pt => '8', $se => '5', $nb => '5'],
    ]);
    $save($this->term1, $this->six, $this->a, $this->art, [$this->aadhya->id => [$t1 => '29'], $this->bela->id => [$t1 => '31']]);
    $save($this->term1, $this->six, $this->a, $this->thinking, [$this->aadhya->id => ['grade' => 'A'], $this->bela->id => ['grade' => 'B']]);
    $save($this->term1, $this->six, $this->b, $this->english, [$this->dev->id => [$pt => '9', $se => '5', $nb => '5', $t1 => '60']]);

    // Chirag left with a TC after his marks went in.
    Enrollment::query()->where('student_id', $this->chirag->id)->update(['status' => 'LEFT']);

    app(ExamSheetService::class)->saveNote($this->aadhya, $this->session->id, [
        'promoted_to' => 'VII-A', 'remark' => 'Good Performance', 'height_cm' => '135', 'weight_kg' => '32',
    ], $this->admin);

    // ---- IX, All ---------------------------------------------------------
    $this->soni = $enrol('Aadhya', 'Soni', $this->nine, $this->a, 1);
    $this->aarna = $enrol('Aarna', 'Agarwal', $this->nine, $this->a, 2);

    $test = function (string $name, string $on) use ($exams, $marks) {
        $exam = $exams->saveExam(['name' => $name, 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => $on, 'ends_on' => $on, 'classes' => [$this->nine->id]]);
        $marks->save($exam, [$this->nine->id], [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '40']], null, '14');
        $exams->savePaper($exam, $this->nine, $this->english, []);

        return $exam;
    };
    $pt1 = $test('Periodic Test 1', '2026-07-20');
    $pt2 = $test('Periodic Test 2', '2026-08-17');

    $this->all = $exams->saveExam(['name' => 'All', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2026-09-18', 'classes' => [$this->nine->id]]);
    $marks->save($this->all, [$this->nine->id], [
        ['title' => 'PT', 'source' => 'CARRIED', 'marks' => '5', 'from' => [$pt1->id, $pt2->id]],
        ['title' => 'MA', 'source' => 'INTERNAL', 'marks' => '5'],
        ['title' => 'Port.', 'source' => 'INTERNAL', 'marks' => '5'],
        ['title' => 'SE', 'source' => 'INTERNAL', 'marks' => '5'],
        ['title' => 'Annual Exam', 'source' => 'WRITTEN', 'marks' => '80'],
        ['title' => 'Practical', 'source' => 'PRACTICAL', 'marks' => '50'],
    ], null, '33');
    [$ptC, $ma, $port, $seI, $annual, $prac] = array_map(fn ($t) => $part($this->all, $this->nine, $t), ['PT', 'MA', 'Port.', 'SE', 'Annual Exam', 'Practical']);

    $exams->savePaper($this->all, $this->nine, $this->english, ['marks' => [$prac => '0']]);
    $exams->savePaper($this->all, $this->nine, $this->it, ['marks' => [$ptC => '0', $ma => '0', $port => '0', $seI => '0', $annual => '50']]);
    $exams->savePaper($this->all, $this->nine, $this->craft, []);

    $paper = fn (Exam $exam) => $marks->components($exam, $this->nine)->first()->id;
    // PT: 30 and 37 of 40 are 3.75 and 4.625 of 5 - 4.1875, printed rounded up to 5.
    $save($pt1, $this->nine, $this->a, $this->english, [$this->soni->id => [$paper($pt1) => '30'], $this->aarna->id => [$paper($pt1) => '40']]);
    $save($pt2, $this->nine, $this->a, $this->english, [$this->soni->id => [$paper($pt2) => '37'], $this->aarna->id => [$paper($pt2) => '40']]);
    $save($this->all, $this->nine, $this->a, $this->english, [
        $this->soni->id => [$ma => '5', $port => '4', $seI => '4', $annual => '53'],
        $this->aarna->id => [$ma => '5', $port => '5', $seI => '5', $annual => 'AB'],
    ]);
    $save($this->all, $this->nine, $this->a, $this->it, [$this->soni->id => [$annual => '35', $prac => '49']]);
    $save($this->all, $this->nine, $this->a, $this->craft, [$this->soni->id => ['grade' => 'C']]);

    // ---- XI, Half Yearly + Annual -----------------------------------------
    $this->yoshita = $enrol('Yoshita', 'Khatri', $this->eleven, $this->science, 1);
    $this->aanya = $enrol('Aanya', 'Rathi', $this->eleven, $this->science, 2);
    $this->fraziya = $enrol('Fraziya', 'Ansari', $this->eleven, $this->science, 3);
    $this->suhasini = $enrol('Suhasini', 'Sharma', $this->eleven, $this->science, 4);

    $senior = function (string $name, string $from, string $to) use ($exams, $marks, $part) {
        $exam = $exams->saveExam(['name' => $name, 'kind' => 'TERM', 'term' => 1, 'starts_on' => $from, 'ends_on' => $to, 'classes' => [$this->eleven->id]]);
        $marks->save($exam, [$this->eleven->id], [
            ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '70'],
            ['title' => 'Practical/IA', 'source' => 'PRACTICAL', 'marks' => '30'],
        ], null, '33');
        $th = $part($exam, $this->eleven, 'Theory');
        $pr = $part($exam, $this->eleven, 'Practical/IA');
        $exams->savePaper($exam, $this->eleven, $this->english, ['marks' => [$th => '80', $pr => '20']]);
        $exams->savePaper($exam, $this->eleven, $this->physics, []);
        $exams->savePaper($exam, $this->eleven, $this->work, []);

        return [$exam, $th, $pr];
    };

    [$this->hy, $th, $pr] = $senior('Half Yearly Examination', '2026-09-14', '2026-09-18');
    $save($this->hy, $this->eleven, $this->science, $this->english, [
        $this->yoshita->id => [$th => '75', $pr => '19'], $this->aanya->id => [$th => '50', $pr => '19'],
        $this->fraziya->id => [$th => '60', $pr => '18'], $this->suhasini->id => [$th => '55', $pr => '15'],
    ]);
    $save($this->hy, $this->eleven, $this->science, $this->physics, [
        // Fraziya: 18 of 70 is below 23 (33 %, rounded down).
        $this->yoshita->id => [$th => '66', $pr => '29'], $this->aanya->id => [$th => '48', $pr => '28'],
        $this->fraziya->id => [$th => '18', $pr => '25'], $this->suhasini->id => [$th => '45', $pr => '25'],
    ]);

    [$this->annual, $th, $pr] = $senior('Annual Examination', '2026-09-21', '2026-09-24');
    $save($this->annual, $this->eleven, $this->science, $this->english, [
        $this->yoshita->id => [$th => '78', $pr => '20'], $this->aanya->id => [$th => '63', $pr => '18'],
        $this->fraziya->id => [$th => '60', $pr => '18'], $this->suhasini->id => [$th => '55', $pr => '15'],
    ]);
    $save($this->annual, $this->eleven, $this->science, $this->physics, [
        $this->yoshita->id => [$th => '68', $pr => '30'], $this->aanya->id => [$th => '50', $pr => '29'],
        $this->fraziya->id => [$th => '40', $pr => '25'], $this->suhasini->id => [$th => '42', $pr => 'AB'],
    ]);
    $save($this->annual, $this->eleven, $this->science, $this->work, [$this->yoshita->id => ['grade' => 'A'], $this->aanya->id => ['grade' => 'B']]);
});

/**
 * The sheet's HTML as rows: each innermost table row's cells, trimmed and
 * joined with " | ".
 *
 * @return list<string>
 */
function sheetRows(string $html): array
{
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
    libxml_clear_errors();

    $rows = [];

    foreach ((new DOMXPath($dom))->query('//tr[not(.//tr)]') as $tr) {
        $cells = [];

        foreach ($tr->childNodes as $cell) {
            if ($cell instanceof DOMElement && in_array($cell->nodeName, ['td', 'th'], true)) {
                $cells[] = trim(preg_replace('/\s+/u', ' ', $cell->textContent));
            }
        }

        $rows[] = trim(preg_replace('/\s+/u', ' ', implode(' | ', $cells)));
    }

    return $rows;
}

function sheetHtml(object $test, string $kind, array $query): string
{
    $response = $test->actingAs($test->admin)->get(route('exams.reports.sheet', ['kind' => $kind] + $query + ['html' => 1]));
    $response->assertOk();

    return $response->getContent();
}

// ------------------------------------------------------------ CON. All Class

it('prints CON. All Class: every part, the total and grade, the particulars and the life skills block', function () {
    $html = sheetHtml($this, 'all-class', ['exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->a->id]);
    $rows = sheetRows($html);

    expect($rows)->toContain('Term I - VI - A | English | Mathematics | Art Education')
        // Aadhya, then Bela: PT, SE, NB, Term 1, total, grade.
        ->toContain('Periodic Test 1 (10) | 7 | AB |')
        ->toContain('Term 1 (80) | 46 | 60 | 29')
        ->toContain('Term I Total(100) | 63 | -- | 29')
        ->toContain('Term I Grade | B2 | -- | B')
        ->toContain('Term I Total(100) | 91 | | 31')
        ->toContain('Term I Grade | A1 | | A')
        // Thinking Skills is a kind of its own: a block under the grade row.
        ->toContain('Life Skills | Thinking Skills |')
        ->toContain('Grade | A')
        ->toContain('Grade | B');

    expect($html)->toContain('Aadhya Suman')          // title case
        ->toContain('XXXX XXXX 8151')                     // masked
        ->not->toContain('835545688151')
        ->toContain('20591751950')
        ->toContain('08/04/2014')
        ->toContain('135 (cm.)')
        ->toContain('32 (kg.)')
        ->toContain('VII-A')
        ->toContain('Good Performance')
        ->toContain('Consolidated Sheet for Session 2026-2027')
        ->not->toContain('Chirag')                        // left with a TC
        ->not->toContain('Dev Jain');                     // another section

    // Two students a page by default: one page.
    expect(substr_count($html, 'class="page '))->toBe(1);
});

it('puts per_page students on a page, and prints the whole class section by section', function () {
    $html = sheetHtml($this, 'all-class', ['exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => 0, 'per_page' => 1]);

    // A 2, B 1: three pages, and B heads its own.
    expect(substr_count($html, 'class="page '))->toBe(3)
        ->and(sheetRows($html))->toContain('Term I - VI - B | English | Mathematics | Art Education')
        ->toContain('Term I Total(100) | 79 | |');
});

it('prints only the students who left, or everybody', function () {
    $left = sheetHtml($this, 'all-class', ['exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->a->id, 'students' => 'left']);

    expect($left)->toContain('Chirag Das')->toContain('LEFT')->not->toContain('Aadhya Suman')
        ->and(sheetRows($left))->toContain('Term I Total(100) | 35 | |')
        ->toContain('Term I Grade | D | |');

    $all = sheetHtml($this, 'all-class', ['exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->a->id, 'students' => 'all']);

    expect($all)->toContain('Chirag Das')->toContain('Aadhya Suman')->toContain('Bela Rao');
});

it('prints IX in CON. All Class: the carried PT rounded up, IT as theory and practical, graded letters', function () {
    $rows = sheetRows(sheetHtml($this, 'all-class', ['exams' => [$this->all->id], 'class' => $this->nine->id, 'section' => $this->a->id]));

    expect($rows)->toContain('All - IX - A | English | Information Technology | Art and Craft')
        ->toContain('PT (5) | 5 | |')
        ->toContain('Annual Exam (80) | 53 | Theory(50): 35 Practical(50): 49 | C')
        ->toContain('All Total(100) | 71 | 84 |')
        ->toContain('All Grade | B1 | A2 | C')
        // Aarna was absent for English's paper.
        ->toContain('Annual Exam (80) | AB | |')
        ->toContain('All Total(100) | -- | |');

    // Only IT is marked in Practical: it is folded into the Annual row, no row of its own.
    expect(collect($rows)->contains(fn ($r) => str_starts_with($r, 'Practical (50)')))->toBeFalse();
});

it('prints XI in CON. All Class as Theory, Practical/IA and Total', function () {
    $rows = sheetRows(sheetHtml($this, 'all-class', ['exams' => [$this->annual->id], 'class' => $this->eleven->id, 'section' => $this->science->id]));

    expect($rows)->toContain('Annual Examination - XI - Science | English | Physics | Work Experience')
        ->toContain('Theory | 78 | 68 | A')
        ->toContain('Practical/IA | 20 | 30 |')
        ->toContain('Total | 98 | 98 |')
        ->toContain('Practical/IA | 15 | AB |')
        ->toContain('Total | 70 | -- |');
});

// ------------------------------------------------------------------ CON. 9-10

it('prints CON. 9-10: IA added from the unrounded parts and rounded once, beside the main paper', function () {
    $rows = sheetRows(sheetHtml($this, 'ia-9-10', ['exams' => [$this->all->id], 'class' => $this->nine->id, 'section' => $this->a->id]));

    // 4.1875 + 5 + 4 + 4 = 17.1875 -> 17 (the All Class sheet's rounded-up PT would make it 18).
    expect($rows)->toContain('IA(20) | Annual Exam(80) | T(50) | P(50)')
        ->toContain('1 | '.$this->soni->admission_no.' | Aadhya Soni | 17 | 53 | 35 | 49')
        ->toContain('2 | '.$this->aarna->admission_no.' | Aarna Agarwal | 20 | AB | |')
        ->not->toContain('Art and Craft');
});

// ------------------------------------------------------------ Combine 11-12

it('prints Combine 11-12: both exams, the sums, grand total, percentage, division and the top ranks', function () {
    $html = sheetHtml($this, 'combine', ['exams' => [$this->hy->id, $this->annual->id], 'class' => $this->eleven->id, 'section' => $this->science->id]);
    $rows = sheetRows($html);

    expect($rows)->toContain('XI - Science | English | Physics | Work Experience')
        ->toContain('Half Yearly Examination | Theory | 75 | 66 |')
        ->toContain('Annual Examination | Theory | 78 | 68 | A')
        ->toContain('Total | Theory Practical/IA | 153 39 | 134 59 |')
        // 385 of 400.
        ->toContain('Attendance : | Grand Total: 385 | Percentage: 96.3 | Division: Dist. | Rank: I')
        // 305 of 400.
        ->toContain('Attendance : | Grand Total: 305 | Percentage: 76.3 | Division: Dist. | Rank: II')
        // Fraziya's theory is below the cut-off: the total prints, the rest is dashes.
        ->toContain('Attendance : | Grand Total: 264 | Percentage: -- | Division: -- | Rank: --')
        // Suhasini's AB counts as 0.
        ->toContain('Total | Theory Practical/IA | 110 30 | 87 25 |')
        ->toContain('Attendance : | Grand Total: 252 | Percentage: -- | Division: -- | Rank: --');

    // Two students a page.
    expect(substr_count($html, 'class="page '))->toBe(2);
});

it('prints Combine 11-12 for one exam, ranking on that exam alone', function () {
    $rows = sheetRows(sheetHtml($this, 'combine', ['exams' => [$this->hy->id], 'class' => $this->eleven->id, 'section' => $this->science->id]));

    // HY alone: Yoshita 189/200, Aanya 145/200; Suhasini 140/200 now ranks III.
    expect($rows)->toContain('Attendance : | Grand Total: 189 | Percentage: 94.5 | Division: Dist. | Rank: I')
        ->toContain('Attendance : | Grand Total: 145 | Percentage: 72.5 | Division: I | Rank: II')
        ->toContain('Attendance : | Grand Total: 140 | Percentage: 70.0 | Division: I | Rank: III');
});

// ------------------------------------------------------------ All Marksheet

it('prints All Marksheet for one part, and blank for writing marks by hand', function () {
    $query = ['exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->a->id, 'part' => $this->t1Part];
    $rows = sheetRows(sheetHtml($this, 'marksheet', $query));

    expect($rows)->toContain('Admission Id | Class / Section | Name | Attendance | English (80) | Mathematics (80) | Art Education (50) | Thinking Skills (Grade)')
        ->toContain($this->aadhya->admission_no.' | VI / A | Aadhya Suman | | 46 | 60 | 29 | A');

    $blank = sheetRows(sheetHtml($this, 'marksheet', $query + ['blank' => 1]));
    expect($blank)->toContain($this->aadhya->admission_no.' | VI / A | Aadhya Suman | | | | |');

    // Periodic Test 1: Art is not marked in it, and the grades belong to the main paper.
    $pt = app(MarkDistributionService::class)->components($this->term1, $this->six)->firstWhere('title', 'Periodic Test 1')->id;
    expect(sheetRows(sheetHtml($this, 'marksheet', ['part' => $pt] + $query)))
        ->toContain('Admission Id | Class / Section | Name | Attendance | English (10) | Mathematics (10)')
        ->toContain($this->aadhya->admission_no.' | VI / A | Aadhya Suman | | 7 | AB');

    // No part: the graded subjects alone.
    expect(sheetRows(sheetHtml($this, 'marksheet', ['part' => 0] + $query)))
        ->toContain('Admission Id | Class / Section | Name | Attendance | Thinking Skills (Grade)');
});

it('prints All Marksheet with every part of each subject together, and the total', function () {
    $query = ['exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->a->id, 'part' => ExamSheetController::ALL_PARTS];
    $rows = sheetRows(sheetHtml($this, 'marksheet', $query));

    // The subject over its parts; the total last; a graded subject keeps its grade.
    expect($rows)->toContain('Admission Id | Class / Section | Name | Attendance | English | Mathematics | Art Education | Thinking Skills')
        ->toContain('Periodic Test 1 (10) | Subject Enrich 1 (5) | Notebook (5) | Term 1 (80) | Total (100) | Periodic Test 1 (10) | Subject Enrich 1 (5) | Notebook (5) | Term 1 (80) | Total (100) | Term 1 (50) | Grade')
        // Absent in a part: no total, AB.
        ->toContain($this->aadhya->admission_no.' | VI / A | Aadhya Suman | | 7 | 5 | 5 | 46 | 63 | AB | 5 | 5 | 60 | AB | 29 | A');
});

// ------------------------------------------------------------------ the PDF

it('renders each sheet as a PDF', function (string $kind, Closure $query) {
    $response = $this->actingAs($this->admin)->get(route('exams.reports.sheet', ['kind' => $kind, 'pdf' => 1] + $query->call($this)));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(substr($response->getContent(), 0, 5))->toBe('%PDF-');
})->with([
    'all-class' => ['all-class', fn () => ['exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->a->id]],
    'ia-9-10' => ['ia-9-10', fn () => ['exams' => [$this->all->id], 'class' => $this->nine->id, 'section' => $this->a->id]],
    'combine' => ['combine', fn () => ['exams' => [$this->hy->id, $this->annual->id], 'class' => $this->eleven->id, 'section' => $this->science->id]],
    'marksheet' => ['marksheet', fn () => ['exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->a->id, 'part' => $this->t1Part, 'blank' => 1]],
]);

// ------------------------------------------------------------ refusals

it('refuses a request that does not make sense, with a plain message', function (Closure $query, int $status, string $message) {
    $this->actingAs($this->admin)
        ->get(route('exams.reports.sheet', $query->call($this)))
        ->assertStatus($status)
        ->assertSee($message);
})->with([
    'no exam' => [fn () => ['kind' => 'all-class', 'class' => $this->six->id], 422, 'Pick an exam'],
    'two exams on a one-exam sheet' => [fn () => ['kind' => 'all-class', 'exams' => [$this->term1->id, $this->all->id], 'class' => $this->six->id], 422, 'one exam at a time'],
    'unknown exam' => [fn () => ['kind' => 'combine', 'exams' => [999999], 'class' => $this->six->id], 404, 'exam was not found'],
    'unknown class' => [fn () => ['kind' => 'all-class', 'exams' => [$this->term1->id], 'class' => 999999], 404, 'class was not found'],
    'class not in the exam' => [fn () => ['kind' => 'all-class', 'exams' => [$this->term1->id], 'class' => $this->nine->id], 422, 'IX does not sit Term I'],
    'section of another class' => [fn () => ['kind' => 'all-class', 'exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->science->id], 404, 'not a section of VI'],
    'per_page too big' => [fn () => ['kind' => 'all-class', 'exams' => [$this->term1->id], 'class' => $this->six->id, 'per_page' => 11], 422, '1 to 10'],
    'students unknown' => [fn () => ['kind' => 'all-class', 'exams' => [$this->term1->id], 'class' => $this->six->id, 'students' => 'tc'], 422, 'active, left or all'],
    'part of another exam' => [fn () => ['kind' => 'marksheet', 'exams' => [$this->term1->id], 'class' => $this->six->id, 'part' => 999999], 422, 'not a part of Term I'],
    'nobody on the sheet' => [fn () => ['kind' => 'all-class', 'exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->b->id, 'students' => 'left'], 404, 'no students'],
]);

it('refuses an exam of another session', function () {
    $old = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false]);
    DB::table('exams')->where('id', $this->term1->id)->update(['academic_session_id' => $old->id]);

    $this->actingAs($this->admin)
        ->get(route('exams.reports.sheet', ['kind' => 'all-class', 'exams' => [$this->term1->id], 'class' => $this->six->id]))
        ->assertStatus(422)
        ->assertSee('not an exam of the session you are viewing');
});

it('needs exams.reports', function () {
    $clerk = User::factory()->create(['role_id' => Role::create(['code' => 'sheet_clerk', 'name' => 'Clerk'])->id]);

    $this->actingAs($clerk)
        ->get(route('exams.reports.sheet', ['kind' => 'all-class', 'exams' => [$this->term1->id], 'class' => $this->six->id]))
        ->assertForbidden();
});

// TMPDUMP-START
it('tmp dumps the sheets', function () {
    $dir = getenv('SHEETS_DUMP');
    $get = fn ($name, $kind, $q) => file_put_contents($dir.'/'.$name.'.pdf', $this->actingAs($this->admin)->get(route('exams.reports.sheet', ['kind' => $kind, 'pdf' => 1] + $q))->getContent());
    $get('all-class', 'all-class', ['exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->a->id]);
    $get('all-class-ix', 'all-class', ['exams' => [$this->all->id], 'class' => $this->nine->id, 'section' => $this->a->id]);
    $get('all-class-xi', 'all-class', ['exams' => [$this->annual->id], 'class' => $this->eleven->id, 'section' => $this->science->id]);
    $get('ia-9-10', 'ia-9-10', ['exams' => [$this->all->id], 'class' => $this->nine->id, 'section' => $this->a->id]);
    $get('combine', 'combine', ['exams' => [$this->hy->id, $this->annual->id], 'class' => $this->eleven->id, 'section' => $this->science->id]);
    $get('marksheet', 'marksheet', ['exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->a->id, 'part' => $this->t1Part]);
    expect(true)->toBeTrue();
})->skip(fn () => ! getenv('SHEETS_DUMP'));

it('tmp times a big section', function () {
    Storage::fake('local');
    $img = imagecreatetruecolor(600, 800);
    ob_start();
    imagejpeg($img, null, 85);
    $jpg = ob_get_clean();
    $typeId = app(LookupCatalogue::class)->idsMappedTo('student_document_type', 'PHOTO')[0] ?? null;
    $entry = app(MarkEntryService::class);
    $parts = app(MarkDistributionService::class)->components($this->term1, $this->six);
    $rows = [];
    $grades = [];
    foreach (range(1, 60) as $i) {
        $st = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Big'.$i]);
        Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $st->id, 'school_class_id' => $this->six->id, 'section_id' => $this->b->id, 'roll_no' => $i + 1, 'status' => 'ACTIVE']);
        Storage::disk('local')->put("p/{$i}.jpg", $jpg);
        StudentDocument::query()->create(['school_id' => $this->school->id, 'student_id' => $st->id, 'type_id' => $typeId, 'disk' => 'local', 'path' => "p/{$i}.jpg", 'mime' => 'image/jpeg', 'extension' => 'jpg', 'bytes' => strlen($jpg), 'original_name' => 'a.jpg', 'original_bytes' => strlen($jpg), 'original_mime' => 'image/jpeg']);
        $rows[$st->id] = $parts->mapWithKeys(fn ($p) => [$p->id => (string) min($p->marks, 5)])->all();
        $grades[$st->id] = ['grade' => 'A'];
    }
    foreach ([$this->english, $this->maths] as $s) {
        $entry->saveRows($this->term1, $this->six, $this->b, $s, $rows, $this->admin);
    }
    $entry->saveRows($this->term1, $this->six, $this->b, $this->thinking, $grades, $this->admin);
    foreach ([['all-class', ['html' => 1]], ['all-class', ['pdf' => 1]], ['marksheet', ['part' => $this->t1Part, 'pdf' => 1]]] as [$kind, $extra]) {
        $t = microtime(true);
        $r = $this->actingAs($this->admin)->get(route('exams.reports.sheet', ['kind' => $kind, 'exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->b->id] + $extra));
        file_put_contents(getenv('SHEETS_DUMP').'/big-'.$kind.'.pdf', $r->getContent());
        fwrite(STDERR, "
{$kind} 61 students: ".round(microtime(true) - $t, 2).'s, '.strlen($r->getContent()).' bytes
');
    }
    StudentDocument::query()->delete();
    $t = microtime(true);
    $this->actingAs($this->admin)->get(route('exams.reports.sheet', ['kind' => 'all-class', 'exams' => [$this->term1->id], 'class' => $this->six->id, 'section' => $this->b->id]));
    fwrite(STDERR, '
no photos: '.round(microtime(true) - $t, 2).'s
');
    expect(true)->toBeTrue();
})->skip(fn () => ! getenv('SHEETS_DUMP'));
// TMPDUMP-END
