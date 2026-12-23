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
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\ToolsheetExportService;
use App\Services\UdiseReportService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\SheetLetterhead;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/*
| Exam reports as files: UDISE (PDF + xlsx) and the toolsheets (xlsx).
|
| Class VI, sections A and B. English and Mathematics are marked:
| Periodic test 10 (brought in from Periodic Test 1, out of 40) + Notebook 10
| + Term exam 80. Art is graded. Everybody scored 20/40 in Periodic Test 1, so
| the periodic test works out to 5.
|
|   A  Aarav   M GEN  90 + 90          passed, 90%
|   A  Bela    F SC   55 + 60          passed, 57.5%
|   A  Chirag  M OBC  61 + 20          not passed (Maths term 10 < 26)
|   A  Diya    F GEN  AB everywhere    not appeared
|   A  Esha    F OBC  73 + Maths term empty   incomplete
|   B  Farhan  M SC   70 + 65          passed, 67.5%
|   B  Gauri   O EWS  38 + 38          passed, 38%
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'udise_code' => '09123456789']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $marks = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
    $this->maths = $subject(['code' => 'MATH', 'name' => 'Mathematics', 'type' => 'THEORY']);
    $this->art = $subject(['code' => 'ART', 'name' => 'Art Education', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);

    foreach ([$this->english, $this->maths, $this->art] as $s) {
        $structure->assignSubject($this->six, $s);
    }

    $enrol = function (string $name, Section $section, int $roll, string $gender, string $category) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Test',
            'gender' => $gender, 'category_code' => $category,
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->six->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol('Aarav', $this->a, 1, 'M', 'GEN');
    $this->bela = $enrol('Bela', $this->a, 2, 'F', 'SC');
    $this->chirag = $enrol('Chirag', $this->a, 3, 'M', 'OBC');
    $this->diya = $enrol('Diya', $this->a, 4, 'F', 'GEN');
    $this->esha = $enrol('Esha', $this->a, 5, 'F', 'OBC');
    $this->farhan = $enrol('Farhan', $this->b, 1, 'M', 'SC');
    $this->gauri = $enrol('Gauri', $this->b, 2, 'O', 'EWS');

    $this->principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);
    $this->teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);

    $this->pt1 = $exams->saveExam(['name' => 'Periodic Test 1', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-07-20', 'ends_on' => '2026-07-25', 'classes' => [$this->six->id]]);
    $marks->save($this->pt1, [$this->six->id], [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '40']], null, '14');
    $exams->savePaper($this->pt1, $this->six, $this->english, ['exam_on' => '2026-07-20']);
    $exams->savePaper($this->pt1, $this->six, $this->maths, ['exam_on' => '2026-07-21']);
    $exams->publish($this->pt1);

    $this->exam = $exams->saveExam(['name' => 'Term I', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->six->id]]);
    $marks->save($this->exam, [$this->six->id], [
        ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '10', 'from' => [$this->pt1->id]],
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');

    foreach ([[$this->english, '2026-09-14'], [$this->maths, '2026-09-15'], [$this->art, '2026-09-16']] as [$s, $on]) {
        $exams->savePaper($this->exam, $this->six, $s, ['exam_on' => $on]);
    }

    $exams->publish($this->exam);

    $part = fn (Exam $exam, string $title) => $marks->components($exam, $this->six)->firstWhere('title', $title)->id;
    $paper = $part($this->pt1, 'Test paper');
    $nb = $part($this->exam, 'Notebook');
    $term = $part($this->exam, 'Term exam');

    $everyone = [$this->aarav, $this->bela, $this->chirag, $this->diya, $this->esha, $this->farhan, $this->gauri];

    foreach ([$this->english, $this->maths] as $s) {
        foreach ([$this->a, $this->b] as $section) {
            $this->entry->saveRows($this->pt1, $this->six, $section, $s, collect($everyone)->mapWithKeys(fn ($st) => [$st->id => [$paper => '20']])->all(), $this->principal);
        }
    }

    $save = fn (Section $section, $subject, array $rows) => $this->entry->saveRows($this->exam, $this->six, $section, $subject,
        collect($rows)->mapWithKeys(fn ($r) => [$r[0]->id => [$nb => $r[1], $term => $r[2]]])->all(), $this->principal);

    $save($this->a, $this->english, [[$this->aarav, '10', '75'], [$this->bela, '5', '45'], [$this->chirag, '6', '50'], [$this->diya, 'AB', 'AB'], [$this->esha, '8', '60']]);
    $save($this->a, $this->maths, [[$this->aarav, '9', '76'], [$this->bela, '5', '50'], [$this->chirag, '5', '10'], [$this->diya, 'AB', 'AB'], [$this->esha, '8', '']]);
    $save($this->b, $this->english, [[$this->farhan, '7', '58'], [$this->gauri, '5', '28']]);
    $save($this->b, $this->maths, [[$this->farhan, '7', '53'], [$this->gauri, '5', '28']]);

    $scale = app(GradeScaleService::class)->createFromTemplate('cbse-coscholastic-3');
    app(GradeScaleService::class)->setUses($scale, [], []);
    $this->entry->saveRows($this->exam, $this->six, $this->a, $this->art, [
        $this->aarav->id => ['grade' => 'A'],
        $this->bela->id => ['grade' => 'B'],
        $this->diya->id => ['grade' => 'AB'],
    ], $this->principal);

    $this->udise = fn (array $params = []) => route('exams.reports.udise', $params + ['exams' => [$this->exam->id], 'class' => $this->six->id, 'section' => 0]);
    $this->toolsheet = fn (string $kind, array $params = []) => route('exams.reports.toolsheet', ['kind' => $kind] + $params + ['excel' => 1, 'exams' => [$this->exam->id], 'class' => $this->six->id, 'section' => $this->a->id]);
});

/**
 * The workbook in a response, read back: sheet name => rows (lists of cell values).
 *
 * @return array<string, list<list<mixed>>>
 */
function readWorkbook($response): array
{
    $file = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
    file_put_contents($file, $response->streamedContent());

    $options = new XlsxOptions;
    // Row numbers as on the sheet: the blank spacer rows are kept.
    $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
    $reader = new XlsxReader($options);
    $reader->open($file);
    $out = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        $rows = [];

        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }

        $out[$sheet->getName()] = $rows;
    }

    $reader->close();
    @unlink($file);

    return $out;
}

/** The rows under the heading row, keyed by the Name column. */
function toolsheetRows(array $rows): array
{
    $headings = $rows[ToolsheetExportService::HEADING_ROW - 1];
    $name = array_search('Name', $headings, true);
    $out = [];

    foreach (array_slice($rows, ToolsheetExportService::HEADING_ROW) as $row) {
        if (isset($row[$name]) && $row[$name] !== '' && $row[$name] !== null) {
            $out[$row[$name]] = array_combine($headings, array_slice(array_pad($row, count($headings), null), 0, count($headings)));
        }
    }

    return $out;
}

// ================================================================= UDISE

it('counts appeared and passed by gender and social category, and passes by band', function () {
    $report = app(UdiseReportService::class)->report(collect([$this->exam]), $this->six, null);

    expect($report['summary'])->toBe(['students' => 7, 'appeared' => 6, 'passed' => 4, 'failed' => 1, 'incomplete' => 1, 'not_appeared' => 1]);

    // Appeared: everybody but Diya (AB in every part she sat).
    expect($report['appeared']['BOYS'])->toBe(['GEN' => 1, 'SC' => 1, 'ST' => 0, 'OBC' => 1, 'NOT_SET' => 0, 'TOTAL' => 3])
        ->and($report['appeared']['GIRLS'])->toBe(['GEN' => 0, 'SC' => 1, 'ST' => 0, 'OBC' => 1, 'NOT_SET' => 0, 'TOTAL' => 2])
        // Gauri: the third gender, and EWS counted as General.
        ->and($report['appeared']['TRANSGENDER'])->toBe(['GEN' => 1, 'SC' => 0, 'ST' => 0, 'OBC' => 0, 'NOT_SET' => 0, 'TOTAL' => 1])
        ->and($report['appeared']['TOTAL'])->toBe(['GEN' => 2, 'SC' => 2, 'ST' => 0, 'OBC' => 2, 'NOT_SET' => 0, 'TOTAL' => 6]);

    // Passed: not Chirag (Maths theory 10 < 26), not Esha (a mark missing).
    expect($report['passed']['BOYS'])->toBe(['GEN' => 1, 'SC' => 1, 'ST' => 0, 'OBC' => 0, 'NOT_SET' => 0, 'TOTAL' => 2])
        ->and($report['passed']['GIRLS'])->toBe(['GEN' => 0, 'SC' => 1, 'ST' => 0, 'OBC' => 0, 'NOT_SET' => 0, 'TOTAL' => 1])
        ->and($report['passed']['TOTAL'])->toBe(['GEN' => 2, 'SC' => 2, 'ST' => 0, 'OBC' => 0, 'NOT_SET' => 0, 'TOTAL' => 4]);

    // 90 (Aarav), 57.5 (Bela), 67.5 (Farhan), 38 (Gauri).
    expect($report['bands'])->toBe([
        'UPTO_40' => ['BOYS' => 0, 'GIRLS' => 0, 'TRANSGENDER' => 1, 'NOT_SET' => 0, 'TOTAL' => 1],
        'B41_60' => ['BOYS' => 0, 'GIRLS' => 1, 'TRANSGENDER' => 0, 'NOT_SET' => 0, 'TOTAL' => 1],
        'B61_80' => ['BOYS' => 1, 'GIRLS' => 0, 'TRANSGENDER' => 0, 'NOT_SET' => 0, 'TOTAL' => 1],
        'ABOVE_80' => ['BOYS' => 1, 'GIRLS' => 0, 'TRANSGENDER' => 0, 'NOT_SET' => 0, 'TOTAL' => 1],
        'TOTAL' => ['BOYS' => 2, 'GIRLS' => 1, 'TRANSGENDER' => 1, 'NOT_SET' => 0, 'TOTAL' => 4],
    ]);
});

it('lists every student by name with the grand total and a percentage even for a failure', function () {
    $report = app(UdiseReportService::class)->report(collect([$this->exam]), $this->six, null);
    $rows = collect($report['rows'])->keyBy('name');

    expect($rows->keys()->all())->toBe(['Aarav Test', 'Bela Test', 'Chirag Test', 'Diya Test', 'Esha Test', 'Farhan Test', 'Gauri Test'])
        ->and($rows['Aarav Test']['total'])->toBe(180.0)
        ->and($rows['Aarav Test']['percent'])->toBe(90.0)
        ->and($rows['Aarav Test']['class_section'])->toBe('VI / A')
        ->and($rows['Farhan Test']['class_section'])->toBe('VI / B')
        // Chirag failed: 61 + 20 of 200, shown all the same.
        ->and($rows['Chirag Test']['total'])->toBe(81.0)
        ->and($rows['Chirag Test']['percent'])->toBe(40.5)
        ->and($rows['Chirag Test']['result'])->toBe('failed')
        // Diya: only the periodic tests brought in, AB as 0.
        ->and($rows['Diya Test']['total'])->toBe(10.0)
        ->and($rows['Diya Test']['result'])->toBe('not_appeared')
        ->and($rows['Esha Test']['result'])->toBe('incomplete');

    expect(UdiseReportService::band(40.0))->toBe('UPTO_40')
        ->and(UdiseReportService::band(40.01))->toBe('B41_60')
        ->and(UdiseReportService::band(80.0))->toBe('B61_80')
        ->and(UdiseReportService::band(80.5))->toBe('ABOVE_80');
});

it('narrows UDISE to a section', function () {
    $report = app(UdiseReportService::class)->report(collect([$this->exam]), $this->six, $this->b);

    expect($report['summary']['students'])->toBe(2)
        ->and($report['passed']['TOTAL']['TOTAL'])->toBe(2)
        ->and($report['title'])->toBe('UDISE+ examination results — Class VI-B — 2026-27');
});

it('prints the UDISE PDF', function () {
    $response = $this->actingAs($this->principal)->get(($this->udise)(['format' => 'pdf', 'pdf' => 1]));

    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr($response->getContent() ?: $response->streamedContent(), 0, 4))->toBe('%PDF');

    // Kept for a look at the layout.
    if ($dir = getenv('UDISE_PDF_OUT')) {
        file_put_contents($dir.'/udise.pdf', $response->getContent() ?: $response->streamedContent());
    }
});

it('downloads the UDISE workbook with a Students and a Counts sheet', function () {
    $response = $this->actingAs($this->principal)->get(($this->udise)(['format' => 'xlsx']));

    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))->toContain('UDISE VI 2026-27.xlsx');

    $book = readWorkbook($response);
    expect(array_keys($book))->toBe(['Students', 'Counts']);

    $students = $book['Students'];
    expect($students[0][0])->toBe('UDISE+ examination results — Class VI — 2026-27')
        ->and(array_slice($students[3], 0, 7))->toBe(['Admission Id', 'Class / Section', 'Name', 'Attendance', 'House', 'Exam Total', 'Percentage'])
        ->and($students[4][2])->toBe('Aarav Test')
        ->and($students[4][1])->toBe('VI / A')
        ->and((float) $students[4][5])->toBe(180.0)
        ->and((float) $students[4][6])->toBe(90.0)
        ->and($students[4][10])->toBe('Passed')
        ->and($students[6][2])->toBe('Chirag Test')
        ->and((float) $students[6][6])->toBe(40.5)
        ->and($students[6][10])->toBe('Not passed');

    $counts = collect($book['Counts']);
    $at = fn (string $label, int $nth = 0) => $counts->filter(fn ($r) => ($r[0] ?? null) === $label)->values()[$nth];

    expect($counts[2][0])->toBe('Appeared')
        ->and($counts[3])->toBe(['Gender', 'General', 'SC', 'ST', 'OBC', 'Other / not set', 'Total'])
        ->and($at('Boys'))->toBe(['Boys', 1, 1, 0, 1, 0, 3])
        ->and($at('Total'))->toBe(['Total', 2, 2, 0, 2, 0, 6])
        // The second table is Passed.
        ->and($at('Total', 1))->toBe(['Total', 2, 2, 0, 0, 0, 4])
        ->and($at('Up to 40%'))->toBe(['Up to 40%', 0, 0, 1, 0, 1])
        ->and($at('Incomplete'))->toBe(['Incomplete', 1]);
});

// ============================================================ toolsheets

it('downloads a blank subject toolsheet without the part worked out from earlier tests', function () {
    $response = $this->actingAs($this->principal)->get(($this->toolsheet)('subject', ['subject' => $this->english->id, 'filled' => 0]));

    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))->toContain('Toolsheet VI-A Term I English.xlsx');

    $book = readWorkbook($response);
    expect(array_keys($book))->toBe(['English']);

    $rows = $book['English'];
    expect($rows[0][0])->toBe('Test School')
        ->and($rows[3][0])->toBe('Subject: English')
        ->and($rows[ToolsheetExportService::HEADING_ROW - 1])->toBe(['Roll No', 'Admission No', 'Name', 'Notebook (10)', 'Term exam (80)', 'Total (100)']);

    $students = toolsheetRows($rows);
    expect(array_keys($students))->toBe(['Aarav Test', 'Bela Test', 'Chirag Test', 'Diya Test', 'Esha Test'])
        ->and($students['Aarav Test']['Roll No'])->toBe(1)
        ->and($students['Aarav Test']['Notebook (10)'] ?? '')->toBe('')
        ->and($students['Aarav Test']['Total (100)'] ?? '')->toBe('');

    expect(collect($rows)->flatten()->contains(fn ($c) => is_string($c) && str_contains($c, 'Periodic test (10) is worked out from earlier tests')))->toBeTrue();
});

it('puts the school print header above a toolsheet, the titles and headings below it', function () {
    Storage::fake('local');
    Storage::disk('local')->put('print-headers/lh.png', UploadedFile::fake()->image('lh.png', 2000, 300)->getContent());
    $this->school->update(['print_header_disk' => 'local', 'print_header_path' => 'print-headers/lh.png']);
    app(SchoolContext::class)->forget();

    $response = $this->actingAs($this->principal)->get(($this->toolsheet)('subject', ['subject' => $this->english->id, 'filled' => 0]));
    $response->assertOk();

    $file = tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($file, $response->streamedContent());
    $zip = new ZipArchive;
    $zip->open($file);
    expect($zip->locateName('xl/media/letterhead.png'))->not->toBeFalse()
        ->and($zip->locateName('xl/drawings/letterhead1.xml'))->not->toBeFalse()
        ->and($zip->getFromName('xl/worksheets/sheet1.xml'))->toContain('<drawing r:id=');
    $zip->close();
    @unlink($file);

    $rows = readWorkbook($response)['English'];
    $top = SheetLetterhead::ROWS;
    expect($rows[$top][0])->toBe('Test School')
        ->and($rows[ToolsheetExportService::HEADING_ROW - 1 + $top])->toBe(['Roll No', 'Admission No', 'Name', 'Notebook (10)', 'Term exam (80)', 'Total (100)']);
});

it('fills a subject toolsheet with the parts as typed, AB, and -- for a blanked total', function () {
    $book = readWorkbook($this->actingAs($this->principal)->get(($this->toolsheet)('subject', ['subject' => $this->maths->id, 'filled' => 1])));
    $rows = $book['Mathematics'];

    expect($rows[ToolsheetExportService::HEADING_ROW - 1])->toBe(['Roll No', 'Admission No', 'Name', 'Periodic test (10) (auto)', 'Notebook (10)', 'Term exam (80)', 'Total (100)']);

    $students = toolsheetRows($rows);
    expect(array_slice($students['Aarav Test'], 3))->toBe(['Periodic test (10) (auto)' => 5, 'Notebook (10)' => 9, 'Term exam (80)' => 76, 'Total (100)' => 90])
        ->and(array_slice($students['Diya Test'], 3))->toBe(['Periodic test (10) (auto)' => 5, 'Notebook (10)' => 'AB', 'Term exam (80)' => 'AB', 'Total (100)' => '--'])
        ->and($students['Esha Test']['Term exam (80)'] ?? '')->toBe('')
        ->and($students['Esha Test']['Total (100)'])->toBe('--');
});

it('puts every marked subject on its own worksheet when no subject is picked', function () {
    $response = $this->actingAs($this->principal)->get(($this->toolsheet)('subject', ['filled' => 1]));

    expect(array_keys(readWorkbook($response)))->toBe(['English', 'Mathematics'])
        ->and($response->headers->get('Content-Disposition'))->toContain('Toolsheet VI-A Term I filled.xlsx');
});

it('lays the graded subjects out on a grade toolsheet, blank and filled', function () {
    // Mathematics shown as a grade: its mark is on the grade sheet, out of 100.
    app(GradeScaleService::class)->createFromTemplate('percentage-five');
    app(AcademicStructureService::class)->setResultAs($this->maths, 'MARKS_TO_GRADE');

    $blank = readWorkbook($this->actingAs($this->principal)->get(($this->toolsheet)('grade', ['filled' => 0])));
    $rows = reset($blank);
    expect($rows[ToolsheetExportService::HEADING_ROW - 1])->toBe(['Roll No', 'Admission No', 'Name', 'Mathematics (out of 100)', 'Art Education (Grade)'])
        ->and(toolsheetRows($rows)['Aarav Test']['Art Education (Grade)'] ?? '')->toBe('');

    $book = readWorkbook($this->actingAs($this->principal)->get(($this->toolsheet)('grade', ['filled' => 1])));
    $filled = toolsheetRows(reset($book));
    expect($filled['Aarav Test']['Art Education (Grade)'])->toBe('A')
        ->and($filled['Aarav Test']['Mathematics (out of 100)'])->toBe(90)
        ->and($filled['Diya Test']['Art Education (Grade)'])->toBe('AB')
        ->and($filled['Esha Test']['Mathematics (out of 100)'])->toBe('--')
        ->and($filled['Chirag Test']['Art Education (Grade)'] ?? '')->toBe('');
});

it('makes a domain toolsheet of one subject category', function () {
    $response = $this->actingAs($this->principal)->get(($this->toolsheet)('domain', ['kind_id' => $this->art->kind_id, 'filled' => 1]));
    $book = readWorkbook($response->assertOk());
    $rows = reset($book);

    expect($rows[ToolsheetExportService::HEADING_ROW - 1])->toBe(['Roll No', 'Admission No', 'Name', 'Art Education (Grade)'])
        ->and(toolsheetRows($rows)['Bela Test']['Art Education (Grade)'])->toBe('B');

    // A category with no graded subject in the class has nothing to print.
    $this->actingAs($this->principal)->get(($this->toolsheet)('domain', ['kind_id' => $this->english->kind_id]))->assertNotFound();
});

// ======================================================== refusals, access

it('refuses bad requests plainly', function () {
    $this->actingAs($this->principal);

    $this->get(route('exams.reports.udise', ['class' => $this->six->id]))->assertStatus(422);
    $this->get(route('exams.reports.udise', ['exams' => ['x'], 'class' => $this->six->id]))->assertStatus(422);
    $this->get(route('exams.reports.udise', ['exams' => [999999], 'class' => $this->six->id]))->assertNotFound();
    $this->get(route('exams.reports.udise', ['exams' => [$this->exam->id]]))->assertStatus(422);
    $this->get(route('exams.reports.udise', ['exams' => [$this->exam->id], 'class' => 999999]))->assertNotFound();
    $this->get(route('exams.reports.udise', ['exams' => [$this->exam->id], 'class' => $this->six->id, 'section' => 999999]))->assertNotFound();
    $this->get(($this->udise)(['format' => 'doc']))->assertStatus(422);
    $this->get(($this->udise)(['students' => 'some']))->assertStatus(422);

    $this->get(($this->toolsheet)('subject', ['exams' => [$this->exam->id, $this->pt1->id]]))->assertStatus(422);
    $this->get(($this->toolsheet)('subject', ['filled' => 'yes']))->assertStatus(422);
    $this->get(($this->toolsheet)('subject', ['subject' => $this->art->id]))->assertNotFound();
    $this->get(($this->toolsheet)('domain'))->assertStatus(422);
    $this->get(($this->toolsheet)('domain', ['kind_id' => 999999]))->assertNotFound();
    $this->get('/exams/reports/toolsheet/other?exams[]='.$this->exam->id.'&class='.$this->six->id)->assertNotFound();
});

it('needs exams.reports for both files', function () {
    $this->actingAs($this->teacher)->get(($this->udise)())->assertForbidden();
    $this->actingAs($this->teacher)->get(($this->toolsheet)('subject'))->assertForbidden();
    auth()->logout();
    $this->get(($this->udise)())->assertRedirect();
});

// ======================================= old sheets: year toolsheets, tabulation

/** An old print sheet's address (ExamPrintSheetService). */
function printSheet(string $kind, array $params = []): string
{
    return route('exams.reports.print', ['kind' => $kind] + $params + ['exams' => [test()->pt1->id, test()->exam->id], 'class' => test()->six->id, 'section' => test()->a->id]);
}

it('prints the whole-year marks toolsheet: a page a marked subject, every exam’s parts under it, blank boxes', function () {
    $html = $this->actingAs($this->principal)->get(printSheet('year-marks', ['html' => 1]))->assertOk()->getContent();

    expect($html)->toContain('Subject : English')->toContain('Subject : Mathematics')
        ->not->toContain('Subject : Art Education')
        ->toContain('Periodic Test 1')->toContain('Term I')
        ->toContain('Test paper (40)')->toContain('Notebook (10)')->toContain('Term exam (80)')
        ->toContain('Roll No')->toContain('Reg No')
        ->toContain('Aarav Test')->not->toContain('Farhan Test')
        ->toContain('Total On Roll')->toContain('Total Failed')->toContain('Re-Checker&#039;s Sign')
        // Blank: no marks on it.
        ->not->toContain('>75<');
});

it('prints the whole-year grades toolsheet for the graded subjects only', function () {
    $html = $this->actingAs($this->principal)->get(printSheet('year-grades', ['exams' => [$this->exam->id], 'html' => 1]))->assertOk()->getContent();

    expect($html)->toContain('Subject : Art Education')->not->toContain('Subject : English');
});

it('prints the theory and practical sheet for the subjects ticked, a page an exam', function () {
    $html = $this->actingAs($this->principal)->get(printSheet('theory-practical', ['subjects' => [$this->maths->id], 'html' => 1]))->assertOk()->getContent();

    expect($html)->toContain('Theory (50)')->toContain('Practical (50)')->toContain('Grand Total (100)')
        ->toContain('Exam Title : Periodic Test 1')->toContain('Exam Title : Term I')
        ->toContain('Subject : Mathematics')->not->toContain('Subject : English');
});

it('lists each student’s marks in one part and the subjects they are weak in', function () {
    $term = app(MarkDistributionService::class)->components($this->exam, $this->six)->firstWhere('title', 'Term exam')->id;

    $book = readWorkbook($this->actingAs($this->principal)->get(printSheet('tabulation', ['exams' => [$this->exam->id], 'part' => $term, 'format' => 'xlsx'])));
    $rows = collect(reset($book))->filter(fn ($r) => isset($r[3]) && str_ends_with((string) $r[3], 'Test'))->keyBy(fn ($r) => $r[3]);

    // Roll, admission, class / section, name, English, Mathematics, weak.
    expect($rows['Aarav Test'][4])->toBe('75')->and($rows['Aarav Test'][6])->toBe('None')
        // 10 out of 80 is at or below a third: weak.
        ->and($rows['Chirag Test'][5])->toBe('10')->and($rows['Chirag Test'][6])->toBe('Mathematics')
        ->and($rows['Diya Test'][4])->toBe('AB')
        ->and($rows['Esha Test'][5])->toBe('NA')
        ->and($rows['Bela Test'][2])->toBe('Class VI / A');

    $html = $this->actingAs($this->principal)->get(printSheet('tabulation', ['exams' => [$this->exam->id], 'part' => $term, 'html' => 1]))->assertOk()->getContent();
    expect($html)->toContain('Weak Subject(s)')->toContain('Subject Wise Weak Marks')->toContain('Chirag Test: 10');
});

it('fills the tests sheet: each test’s mark and its share, the part, the other parts, the total', function () {
    $book = readWorkbook($this->actingAs($this->principal)->get(printSheet('filled-pt', ['exams' => [$this->exam->id], 'format' => 'xlsx'])));

    expect(array_keys($book))->toBe(['English', 'Mathematics']);

    $rows = toolsheetRows($book['English']);

    // 20 of 40 in Periodic Test 1 is half: 5 of the part's 10.
    expect($rows['Aarav Test']['Periodic Test 1 (40)'])->toBe('20')
        ->and($rows['Aarav Test']['Periodic Test 1 (10)'])->toBe('5')
        ->and($rows['Aarav Test']['Periodic test (10)'])->toBe('5')
        ->and($rows['Aarav Test']['Notebook (10)'])->toBe('10')
        ->and($rows['Aarav Test']['Term exam (80)'])->toBe('75')
        ->and($rows['Aarav Test']['Grand Total (100)'])->toBe('90')
        ->and($rows)->not->toHaveKey('Farhan Test');

    // Maths for Esha: no term exam yet - what is in is still added up.
    expect(toolsheetRows($book['Mathematics'])['Esha Test']['Grand Total (100)'])->toBe('13');

    $html = $this->actingAs($this->principal)->get(printSheet('filled-pt', ['exams' => [$this->exam->id], 'html' => 1]))->assertOk()->getContent();
    expect($html)->toContain('Exam Title : Term I')->toContain('Subject : English')->toContain('Grand Total')->toContain('Total On Roll');
});

it('shows a test’s share to one decimal and grades a total still being filled', function () {
    $paper = app(MarkDistributionService::class)->components($this->pt1, $this->six)->firstWhere('title', 'Test paper')->id;
    $this->entry->saveRows($this->pt1, $this->six, $this->a, $this->english, [$this->aarav->id => [$paper => '27']], $this->principal);
    app(GradeScaleService::class)->createFromTemplate('cbse-scholastic-8');

    $book = readWorkbook($this->actingAs($this->principal)->get(printSheet('filled-pt', ['exams' => [$this->exam->id], 'format' => 'xlsx'])));

    // 27 of 40 in a part of 10 is 6.75: one decimal, 6.8.
    expect(toolsheetRows($book['English'])['Aarav Test']['Periodic Test 1 (10)'])->toBe('6.8');

    // Esha has no term exam in Mathematics yet: 13 of 100 is still graded.
    expect(toolsheetRows($book['Mathematics'])['Esha Test']['Grade'])->toBe('E');
});

it('refuses the tests sheet for an exam with nothing brought in from tests', function () {
    $this->actingAs($this->principal)->get(printSheet('filled-pt', ['exams' => [$this->pt1->id]]))
        ->assertStatus(422)->assertSee('no part brought in from earlier tests');
});

it('offers the tests sheet on Toolsheets only for exams that bring a part in', function () {
    $page = Livewire\Livewire::actingAs($this->principal)->test(ExamReports::class, ['page' => 'toolsheets'])
        ->call('pick', 'ts-filled-pt')
        ->set('classId', $this->six->id);

    expect(array_keys($page->viewData('examOptions')))->toBe([$this->exam->id]);
});

it('refuses a tabulation without a part, in words', function () {
    $this->actingAs($this->principal)->get(printSheet('tabulation', ['exams' => [$this->exam->id]]))
        ->assertStatus(422)->assertSee('Pick which marks');
});

it('opens the whole-year toolsheet with every exam ticked, and links to it', function () {
    $page = Livewire\Livewire::actingAs($this->principal)->test(ExamReports::class, ['page' => 'toolsheets'])
        ->call('pick', 'ts-year-marks')
        // Class first; then every exam of the class is ticked.
        ->set('classId', $this->six->id)
        ->assertSet('examIds', [$this->pt1->id, $this->exam->id])
        // The class's sections are not set up here: the whole class.
        ->set('sectionId', 0);

    expect($page->viewData('missing'))->toBe([]);
    expect($page->viewData('open'))->toContain('/exams/reports/print/year-marks')->not->toContain('format=');

    Livewire\Livewire::actingAs($this->principal)->test(ExamReports::class, ['page' => 'tabulation'])
        ->assertSee('Students tabulation')
        // The previous software's name for it is never shown (owner, 2026-12-09).
        ->assertDontSee('Old ERP');
});

it('shows a toolsheet first, its own Excel file on the bar', function () {
    $html = $this->actingAs($this->principal)->get(str_replace('excel=1&', '', ($this->toolsheet)('subject', ['subject' => $this->english->id, 'filled' => 0])))
        ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();

    expect($html)->toContain('id="pv-bar"')->toContain('Download Excel')->toContain('Download PDF');
});
