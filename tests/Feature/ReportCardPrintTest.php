<?php

use App\Http\Controllers\ExamCardController;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ReportLayout;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\ExamSheetService;
use App\Services\GradeScaleService;
use App\Services\LookupService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\ReportLayoutPrinter;
use App\Services\ReportLayoutService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/*
| Report cards printed from a report layout (ReportLayoutPrinter, the
| ExamCardController): each value in the box the layout puts it in.
|
| Session 2026-27, printed 30 September 2026.
|   VI-A: Term I and Term II - parts Periodic Test, Subject Enrich, Notebook,
|         Term paper; Art Education typed out of 50 and shown as A/B; Life
|         skills and Attitude graded in Term II. Aadhya is AB in Term II
|         English, so she has no rank; Chirag tops, Bela is second.
|   XI-Science: Half Yearly and Annual, Theory 70 + Practical/IA 30.
*/

afterEach(function () {
    File::deleteDirectory($this->diskRoot);
});

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-30 10:00'));
    // A private fake disk of its own: another suite's Storage::fake('local')
    // empties the shared one, even mid-test when suites run side by side.
    $this->diskRoot = storage_path('framework/testing/disks/report-layouts-'.uniqid());
    Storage::set('local', Storage::build(['driver' => 'local', 'root' => $this->diskRoot]));

    $this->school = School::create(['name' => 'Sophia Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $this->dist = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);
    $lookups = app(LookupService::class);

    $class = fn (string $code, int $seq) => SchoolClass::create(['school_id' => $this->school->id, 'code' => $code, 'name' => 'Class '.$code, 'sequence' => $seq]);
    $this->six = $class('VI', 90);
    $this->eleven = $class('XI', 140);
    $this->seven = $class('VII', 100);

    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->science = Section::create(['school_id' => $this->school->id, 'name' => 'Science']);
    $structure->assignSection($this->six, $this->a);
    $structure->assignSection($this->seven, $this->a);
    $structure->assignSection($this->eleven, $this->science);

    $this->lifeSkills = $lookups->addSchoolValue('subject_kind', 'Life Skills', 'GRADE')->code;
    $attitude = $lookups->addSchoolValue('subject_kind', 'Attitude Towards', 'GRADE')->code;

    $subject = function (string $code, string $name, string $kind = 'SCHOLASTIC', ?string $result = null) use ($structure) {
        $s = $structure->saveSubject(['code' => $code, 'name' => $name, 'type' => 'THEORY', 'source' => 'BOARD', 'category' => $kind, 'pass_percent' => $kind === 'SCHOLASTIC' ? 33 : null]);

        return $result ? $structure->setResultAs($s, $result) : $s;
    };

    $s = [
        'eng' => $subject('ENG', 'English'),
        'math' => $subject('MATH', 'Mathematics'),
        'phy' => $subject('PHY', 'Physics'),
        'art' => $subject('ART', 'Art Education', 'CO_SCHOLASTIC', 'MARKS_TO_GRADE'),
        'pe' => $subject('PE', 'Physical & Health Education', 'CO_SCHOLASTIC', 'GRADE'),
        'think' => $subject('THINK', 'Thinking Skills', $this->lifeSkills, 'GRADE'),
        'social' => $subject('SOC', 'Social Sensitivity', $this->lifeSkills, 'GRADE'),
        'teachers' => $subject('TCH', 'Teachers', $attitude, 'GRADE'),
    ];

    foreach ([
        [$this->six, ['eng', 'math', 'art', 'think', 'social', 'teachers']],
        [$this->eleven, ['eng', 'phy', 'pe']],
    ] as [$c, $codes]) {
        foreach ($codes as $code) {
            $structure->assignSubject($c, $s[$code]);
        }
    }

    $grades = app(GradeScaleService::class);
    $grades->setUses($grades->createFromTemplate('cbse-scholastic-8'), [app(LookupCatalogue::class)->find('subject_kind', 'SCHOLASTIC')], []);
    $grades->createFromTemplate('coscholastic-marks-3');
    $grades->setUses($grades->createFromTemplate('cbse-coscholastic-3'), [], []);

    $enrol = function (SchoolClass $c, Section $sec, string $first, string $last, int $roll, array $extra = []) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => $last] + $extra);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $c->id, 'section_id' => $sec->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aadhya = $enrol($this->six, $this->a, 'AADHYA', 'SUMAN', 1, ['dob' => '2014-04-08', 'aadhaar' => '835545688151', 'admission_no' => '8272']);
    $this->bela = $enrol($this->six, $this->a, 'Bela', 'Jain', 2);
    $this->chirag = $enrol($this->six, $this->a, 'Chirag', 'Rao', 3);
    $this->yoshita = $enrol($this->eleven, $this->science, 'Yoshita', 'Khatri', 40);
    $this->farah = $enrol($this->eleven, $this->science, 'Farah', 'Ansari', 12);

    // ---- exams ----------------------------------------------------------
    $exam = fn (string $name, int $term, array $classes) => $exams->saveExam([
        'name' => $name, 'kind' => 'TERM', 'term' => $term,
        'starts_on' => $term === 1 ? '2026-09-10' : '2026-09-20', 'ends_on' => $term === 1 ? '2026-09-15' : '2026-09-25',
        'classes' => array_map(fn ($c) => $c->id, $classes),
    ]);

    $this->term1 = $exam('Term I', 1, [$this->six, $this->seven]);
    $this->term2 = $exam('Term II', 2, [$this->six]);
    $this->hy = $exam('Half Yearly Examination', 1, [$this->eleven]);
    $this->annual = $exam('Annual Examination', 2, [$this->eleven]);

    foreach ([[$this->term1, '1'], [$this->term2, '2']] as [$e, $n]) {
        // VII sits Term I too, with no layout of its own.
        $this->dist->save($e, $n === '1' ? [$this->six->id, $this->seven->id] : [$this->six->id], [
            ['title' => "Periodic Test {$n}", 'source' => 'INTERNAL', 'marks' => '10'],
            ['title' => "Subject Enrich {$n}", 'source' => 'INTERNAL', 'marks' => '5'],
            ['title' => $n === '1' ? 'Notebook' : 'Notebook 2', 'source' => 'INTERNAL', 'marks' => '5'],
            ['title' => "Term {$n}", 'source' => 'WRITTEN', 'marks' => '80'],
        ], null, '33');
    }

    foreach ([$this->hy, $this->annual] as $e) {
        $this->dist->save($e, [$this->eleven->id], [
            ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '70'],
            ['title' => 'Practical/IA', 'source' => 'PRACTICAL', 'marks' => '30'],
        ], null, '33');
    }

    $this->p = fn (Exam $e, SchoolClass $c, string $title) => $this->dist->components($e, $c)->firstWhere('title', $title)->id;
    $p = $this->p;

    $paper = fn (Exam $e, SchoolClass $c, Subject $sub, array $marks = []) => $exams->savePaper($e, $c, $sub, ['marks' => $marks]);

    foreach ([[$this->term1, '1'], [$this->term2, '2']] as [$e, $n]) {
        $paper($e, $this->six, $s['eng']);
        $paper($e, $this->six, $s['math']);
        // Out of 50 in the term paper only.
        $paper($e, $this->six, $s['art'], [
            $p($e, $this->six, "Periodic Test {$n}") => '0', $p($e, $this->six, "Subject Enrich {$n}") => '0',
            $p($e, $this->six, $n === '1' ? 'Notebook' : 'Notebook 2') => '0', $p($e, $this->six, "Term {$n}") => '50',
        ]);
    }

    foreach (['think', 'social', 'teachers'] as $code) {
        $paper($this->term2, $this->six, $s[$code]);
    }

    foreach ([$this->hy, $this->annual] as $e) {
        $paper($e, $this->eleven, $s['eng']);
        $paper($e, $this->eleven, $s['phy']);
    }
    $paper($this->annual, $this->eleven, $s['pe']);

    foreach ([$this->term1, $this->term2, $this->hy, $this->annual] as $e) {
        $exams->publish($e);
    }

    // ---- marks ----------------------------------------------------------
    $mark = function (Exam $e, SchoolClass $c, Section $sec, Subject $sub, array $rows) {
        $out = $this->entry->saveRows($e, $c, $sec, $sub, $rows, $this->admin);
        expect($out['errors'] ?? [])->toBe([]);
    };

    // VI-A: [PT, SE, NB, Term] as typed in the register.
    $six = function (Exam $e, string $n, Subject $sub, array $byStudent) use ($p, $mark) {
        $ids = [$p($e, $this->six, "Periodic Test {$n}"), $p($e, $this->six, "Subject Enrich {$n}"), $p($e, $this->six, $n === '1' ? 'Notebook' : 'Notebook 2'), $p($e, $this->six, "Term {$n}")];
        $mark($e, $this->six, $this->a, $sub, collect($byStudent)->map(fn ($v) => array_combine($ids, $v))->all());
    };
    $all3 = fn (array $v) => [$this->aadhya->id => $v, $this->bela->id => [8, 4, 4, 60], $this->chirag->id => [9, 5, 5, 70]];

    $six($this->term1, '1', $s['eng'], $all3([7, 5, 5, 46]));      // 63 B2
    $six($this->term1, '1', $s['math'], $all3([10, 5, 2, 36]));    // 53 C1
    $six($this->term2, '2', $s['eng'], $all3(['AB', 5, 5, 60]));   // AB blanks: - -
    $six($this->term2, '2', $s['math'], $all3([9, 5, 5, 63]));     // 82 A2

    $artTerm = fn (Exam $e, string $n) => $p($e, $this->six, "Term {$n}");
    $mark($this->term1, $this->six, $this->a, $s['art'], [$this->aadhya->id => [$artTerm($this->term1, '1') => 30], $this->bela->id => [$artTerm($this->term1, '1') => 40], $this->chirag->id => [$artTerm($this->term1, '1') => 20]]);
    $mark($this->term2, $this->six, $this->a, $s['art'], [$this->aadhya->id => [$artTerm($this->term2, '2') => 31], $this->bela->id => [$artTerm($this->term2, '2') => 40], $this->chirag->id => [$artTerm($this->term2, '2') => 20]]);

    $grade = fn (Exam $e, SchoolClass $c, Section $sec, Subject $sub, array $letters) => $mark($e, $c, $sec, $sub, collect($letters)->map(fn ($l) => ['grade' => $l])->all());
    $grade($this->term2, $this->six, $this->a, $s['think'], [$this->aadhya->id => 'B', $this->bela->id => 'A', $this->chirag->id => 'A']);
    $grade($this->term2, $this->six, $this->a, $s['social'], [$this->aadhya->id => 'A', $this->bela->id => 'A', $this->chirag->id => 'A']);
    $grade($this->term2, $this->six, $this->a, $s['teachers'], [$this->aadhya->id => 'C', $this->bela->id => 'A', $this->chirag->id => 'A']);

    // XI-Science: [theory, practical] per subject.
    $eleven = function (Exam $e, array $rows) use ($p, $mark, $s) {
        $t = $p($e, $this->eleven, 'Theory');
        $pr = $p($e, $this->eleven, 'Practical/IA');
        foreach (['eng' => 0, 'phy' => 1] as $code => $i) {
            $mark($e, $this->eleven, $this->science, $s[$code], collect($rows)->map(fn ($r) => [$t => $r[$i][0], $pr => $r[$i][1]])->all());
        }
    };
    $eleven($this->hy, [$this->yoshita->id => [[65, 28], [60, 29]], $this->farah->id => [[18, 20], [40, 20]]]);
    $eleven($this->annual, [$this->yoshita->id => [[66, 29], [62, 30]], $this->farah->id => [['AB', 20], [40, 20]]]);
    $grade($this->annual, $this->eleven, $this->science, $s['pe'], [$this->yoshita->id => 'A', $this->farah->id => 'A']);

    $engine = app(ExamSheetService::class);
    $engine->saveNote($this->aadhya, $this->session->id, ['promoted_to' => 'VII-A', 'remark' => 'Good Performance. Keeps her notebooks neat and takes part in every class activity.', 'height_cm' => 135, 'weight_kg' => 32], $this->admin);

    // Aadhya's photograph: 300 x 400.
    $img = imagecreatetruecolor(300, 400);
    imagefill($img, 0, 0, imagecolorallocate($img, 90, 120, 160));
    ob_start();
    imagepng($img);
    Storage::disk('local')->put('students/aadhya.png', (string) ob_get_clean());
    StudentDocument::create([
        'school_id' => $this->school->id, 'student_id' => $this->aadhya->id,
        'type_id' => app(LookupCatalogue::class)->idsMappedTo('student_document_type', 'PHOTO')[0],
        'disk' => 'local', 'path' => 'students/aadhya.png', 'original_name' => 'aadhya.png',
        'mime' => 'image/png', 'extension' => 'png', 'bytes' => 1, 'original_bytes' => 1, 'original_mime' => 'image/png',
    ]);

    // ---- layouts ----------------------------------------------------------
    $this->layouts = app(ReportLayoutService::class);

    // A mock of the school's card: boxes and captions where the values go.
    $this->cardPage = function (array $boxes, int $wPx = 1240, int $hPx = 1754, float $wMm = 210): UploadedFile {
        $img = imagecreatetruecolor($wPx, $hPx);
        $white = imagecolorallocate($img, 255, 255, 255);
        $ink = imagecolorallocate($img, 120, 70, 40);
        imagefill($img, 0, 0, $white);
        $k = $wPx / $wMm;
        imagerectangle($img, (int) (8 * $k), (int) (8 * $k), (int) ($wPx - 8 * $k), (int) ($hPx - 8 * $k), $ink);

        foreach ($boxes as [$caption, $x, $y, $w, $h, $rows]) {
            imagerectangle($img, (int) ($x * $k), (int) ($y * $k), (int) (($x + $w) * $k), (int) (($y + $h) * $k), $ink);
            imagestring($img, 3, (int) ($x * $k), (int) ($y * $k) - 16, $caption, $ink);

            for ($r = 1; $r < $rows; $r++) {
                $ry = (int) (($y + $h / $rows * $r) * $k);
                imageline($img, (int) ($x * $k), $ry, (int) (($x + $w) * $k), $ry, $ink);
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'card').'.png';
        imagepng($img, $path);

        return new UploadedFile($path, 'card.png', 'image/png', null, true);
    };

    $f = fn (string $key, int $page, float $x, float $y, float $w, float $h, array $extra = []) => array_replace([
        'key' => $key, 'page' => $page, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h,
        'size' => 11, 'align' => 'left', 'bold' => false, 'exam' => null, 'options' => [],
    ], $extra);
    $table = fn (array $columns, float $rowHeight = 7, bool $header = true, array $more = []) => ['columns' => $columns, 'row_height' => $rowHeight, 'header' => $header] + $more;

    $layout = $this->layouts->create(['name' => 'Classes VI to VIII', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => [$this->six->id]], $this->admin);
    $layout = $this->layouts->addPage($layout, ($this->cardPage)([
        ['Name', 20, 60, 110, 8, 1], ['Roll', 140, 60, 25, 8, 1], ['Class', 20, 80, 40, 8, 1], ['DOB', 70, 80, 60, 8, 1],
        ['Father', 20, 100, 110, 8, 1], ['Attendance', 140, 80, 40, 8, 1], ['Photo', 150, 20, 30, 36, 1], ['Session', 20, 30, 50, 8, 1],
    ]), $this->admin);
    $layout = $this->layouts->addPage($layout, ($this->cardPage)([
        ['Term I', 15, 20, 180, 38, 5], ['Term II', 15, 75, 180, 38, 5], ['Co-scholastic Term I', 15, 130, 85, 24, 3],
        ['Life skills', 110, 130, 85, 24, 3], ['Rank', 15, 175, 25, 8, 1], ['Percent', 50, 175, 25, 8, 1], ['Promoted to', 85, 175, 40, 8, 1],
        ['Remark', 15, 200, 180, 16, 1], ['Result date', 15, 235, 70, 8, 1], ['Reopens', 100, 235, 50, 8, 1],
    ]), $this->admin);

    $this->sixLayout = $this->layouts->saveFields($layout, [
        $f('card.session', 0, 20, 30, 50, 8),
        $f('student.name', 0, 20, 60, 110, 8, ['bold' => true, 'size' => 13]),
        $f('student.roll', 0, 140, 60, 25, 8, ['align' => 'center']),
        $f('student.class_section', 0, 20, 80, 40, 8),
        $f('student.dob', 0, 70, 80, 60, 8, ['options' => ['format' => 'long']]),
        $f('student.father', 0, 20, 100, 110, 8),
        $f('student.attendance', 0, 140, 80, 40, 8),
        $f('student.photo', 0, 150, 20, 30, 36),
        $f('exam.name', 1, 15, 13, 60, 6, ['exam' => 1, 'bold' => true]),
        $f('exam.marks', 1, 15, 20, 180, 38, ['exam' => 1, 'size' => 9, 'align' => 'center', 'options' => $table(['subject', 'parts', 'total', 'grade'], 7.6)]),
        $f('exam.name', 1, 15, 68, 60, 6, ['exam' => 2, 'bold' => true]),
        $f('exam.marks', 1, 15, 75, 180, 38, ['exam' => 2, 'size' => 9, 'align' => 'center', 'options' => $table(['subject', 'parts', 'total', 'grade'], 7.6)]),
        $f('exam.coscholastic', 1, 15, 130, 85, 24, ['exam' => 1, 'size' => 9, 'align' => 'center', 'options' => $table(['subject', 'grade'], 8, false)]),
        $f('exam.category', 1, 110, 130, 85, 24, ['exam' => 2, 'size' => 9, 'align' => 'center', 'options' => $table(['subject', 'grade'], 8, false, ['kind' => $this->lifeSkills])]),
        // A third exam's name: nothing when two are printed.
        $f('exam.name', 1, 130, 13, 60, 6, ['exam' => 3]),
        $f('result.rank', 1, 15, 175, 25, 8, ['align' => 'center']),
        $f('result.percent', 1, 50, 175, 25, 8, ['align' => 'center']),
        $f('card.promoted_to', 1, 85, 175, 40, 8),
        $f('card.remark', 1, 15, 200, 180, 16),
        $f('card.result_date', 1, 15, 235, 70, 8, ['options' => ['format' => 'long']]),
        $f('card.reopen_date', 1, 100, 235, 50, 8, ['options' => ['format' => 'd/m/Y']]),
        $f('card.text', 1, 150, 260, 45, 7, ['options' => ['text' => 'Principal'], 'align' => 'center']),
    ], $this->admin);

    $layout = $this->layouts->create(['name' => 'Classes XI and XII', 'paper' => 'A4', 'orientation' => 'landscape', 'class_ids' => [$this->eleven->id], 'print_background' => true], $this->admin);
    $layout = $this->layouts->addPage($layout, ($this->cardPage)([['Grand total', 20, 40, 200, 30, 4], ['Co-scholastic', 230, 40, 50, 21, 3], ['Total', 20, 80, 25, 7, 1], ['Out of', 50, 80, 25, 7, 1], ['Percent', 80, 80, 25, 7, 1], ['Division', 110, 80, 25, 7, 1], ['Rank', 140, 80, 25, 7, 1]], 1754, 1240, 297), $this->admin);
    $this->elevenLayout = $this->layouts->saveFields($layout, [
        $f('student.name', 0, 20, 20, 100, 8),
        $f('result.combined', 0, 20, 40, 200, 30, ['size' => 10, 'align' => 'center', 'options' => $table(['subject', 'theory', 'practical', 'total', 'grade'], 7.5)]),
        $f('exam.coscholastic', 0, 230, 40, 50, 21, ['exam' => 2, 'size' => 8, 'options' => $table(['subject', 'grade'], 7, false)]),
        $f('result.grand_total', 0, 20, 80, 25, 7),
        $f('result.max', 0, 50, 80, 25, 7),
        $f('result.percent', 0, 80, 80, 25, 7),
        $f('result.division', 0, 110, 80, 25, 7),
        $f('result.rank', 0, 140, 80, 25, 7),
    ], $this->admin);

    $this->url = fn (array $exams, SchoolClass $c, ?Section $sec, array $extra = []) => route('exams.reports.card', [
        'exams' => array_map(fn (Exam $e) => $e->id, $exams),
        'class' => $c->id,
        'section' => $sec?->id ?? 0,
    ] + $extra + ['pdf' => 1]);

    // The cards as the view gets them.
    $this->cards = fn (string $url) => $this->get($url.'&html=1')->assertOk()->viewData('cards');

    // One card's items on one page, by key (and exam slot for exam fields).
    $this->items = fn (array $card, int $page) => collect($card['pages'][$page]['items'])
        ->keyBy(fn ($i) => $i['field']['key'].($i['field']['exam'] ? '#'.$i['field']['exam'] : ''));
});

/** Keep the PDF where a person can open it. */
function keepLayoutPdf(string $name, string $content): void
{
    $dir = getenv('LAYOUT_PDF_DIR');

    if ($dir) {
        @file_put_contents(rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$name, $content);
    }
}

it('puts each value in its box: particulars, marks by part, AB blanks, co-scholastic letters, life skills, rank, promotion', function () {
    $cards = ($this->cards)(($this->url)([$this->term1, $this->term2], $this->six, $this->a, ['student' => $this->aadhya->id, 'result_date' => '30-09-2026', 'reopen_date' => '05-10-2026']));

    expect($cards)->toHaveCount(1)
        ->and($cards[0]['pages'])->toHaveCount(2);

    $front = ($this->items)($cards[0], 0);

    expect($front['card.session']['text'])->toBe('2026-2027')
        ->and($front['student.name']['text'])->toBe('Aadhya Suman')
        ->and($front['student.roll']['text'])->toBe('1')
        ->and($front['student.class_section']['text'])->toBe('VI - A')
        ->and($front['student.dob']['text'])->toBe('8th April, 2014')
        // Fitted in 30 x 36 mm, its shape kept, centred: 27 x 36.
        ->and(array_diff_key($front['student.photo']['image'], ['src' => 1]))->toBe(['left' => 1.5, 'top' => 0.0, 'width' => 27.0, 'height' => 36.0])
        ->and($front['student.photo']['image']['src'])->toStartWith('data:image/png;base64,');

    $inside = ($this->items)($cards[0], 1);

    expect($inside['exam.name#1']['text'])->toBe('Term I')
        ->and($inside['exam.name#2']['text'])->toBe('Term II')
        // The third slot is not printed.
        ->and($inside['exam.name#3']['kind'])->toBe('none');

    $t1 = $inside['exam.marks#1']['table'];
    expect($t1['header'])->toBe(['Subject', 'Periodic Test 1 (10)', 'Subject Enrich 1 (5)', 'Notebook (5)', 'Term 1 (80)', 'Total', 'Grade'])
        ->and($t1['rows'])->toBe([
            ['English', '7', '5', '5', '46', '63', 'B2'],
            ['Mathematics', '10', '5', '2', '36', '53', 'C1'],
        ])
        ->and($t1['aligns'])->toBe(['left', 'center', 'center', 'center', 'center', 'center', 'center'])
        // The subject three shares, the rest one each.
        ->and($t1['widths'][0])->toBe(round(3 / 9 * 100, 3));

    // AB in a part: the part says AB, the total and grade "-".
    expect($inside['exam.marks#2']['table']['rows'])->toBe([
        ['English', 'AB', '5', '5', '60', '-', '-'],
        ['Mathematics', '9', '5', '5', '63', '82', 'A2'],
    ]);

    // Art out of 50 read as a letter (30 -> B); no header row.
    expect($inside['exam.coscholastic#1']['table']['rows'])->toBe([['Art Education', 'B']])
        ->and($inside['exam.coscholastic#1']['table']['header'])->toBeNull()
        ->and($inside['exam.category#2']['table']['rows'])->toBe([['Thinking Skills', 'B'], ['Social Sensitivity', 'A']])
        // AB in English: no percentage, no rank.
        ->and($inside['result.rank']['text'])->toBe('--')
        ->and($inside['result.percent']['text'])->toBe('--')
        ->and($inside['card.promoted_to']['text'])->toBe('VII-A')
        ->and($inside['card.remark']['wrap'])->toBeTrue()
        ->and($inside['card.result_date']['text'])->toBe('30th September, 2026')
        ->and($inside['card.reopen_date']['text'])->toBe('05/10/2026')
        ->and($inside['card.text']['text'])->toBe('Principal');

    // The HTML puts them at the layout's mm.
    $html = $this->get(($this->url)([$this->term1, $this->term2], $this->six, $this->a, ['student' => $this->aadhya->id, 'html' => 1]))->assertOk()->getContent();

    // One line centred down its box: an em-high line, the box padded above it (dompdf sets TTF text low in a tall line).
    expect($html)->toContain('data-key="student.name" style="left: 20.8mm; top: 61.11mm; width: 108.4mm; height: 6.89mm; font-size: 13pt; font-weight: bold; text-align: left; line-height: 1;">Aadhya Suman</div>')
        // A table is a grid of placed cells: Term II's box at 15, 75 mm, 180 mm
        // wide, rows of 7.6 mm; the subject three ninths, every other column one.
        ->toContain('data-key="exam.marks" style="left: 15.8mm; top: 84.21mm; width: 58.4mm; height: 5.99mm; line-height: 1; font-size: 9pt; font-weight: normal; text-align: left;">English</div>')
        ->toContain('data-key="exam.marks" style="left: 75.8mm; top: 84.21mm; width: 18.4mm; height: 5.99mm; line-height: 1; font-size: 9pt; font-weight: normal; text-align: center;">AB</div>')
        // The header a little smaller.
        // The header a little smaller, and a long one smaller still to fit its cell.
        ->toMatch('/font-size: [5-7]\.\dpt; font-weight: normal; text-align: center;">Periodic Test 2 \(10\)<\/div>/')
        ->toContain('font-size: 7.7pt; font-weight: normal; text-align: center;">Total</div>')
        ->not->toContain('class="guide"')
        // Stationery: no picture under the values.
        ->not->toContain('class="bg"');
});

it('ranks within the section and prints the rank label', function () {
    $cards = ($this->cards)(($this->url)([$this->term1, $this->term2], $this->six, $this->a));

    expect($cards)->toHaveCount(3)
        ->and(collect($cards)->map(fn ($c) => [$c['name'], ($this->items)($c, 1)['result.rank']['text'], ($this->items)($c, 1)['result.percent']['text']])->all())
        ->toBe([['Aadhya Suman', '--', '--'], ['Bela Jain', 'II', '76'], ['Chirag Rao', 'I', '89']]);

    // One student's card still carries the section's rank.
    $one = ($this->cards)(($this->url)([$this->term1, $this->term2], $this->six, null, ['student' => $this->bela->id]));
    expect($one)->toHaveCount(1)
        ->and(($this->items)($one[0], 1)['result.rank']['text'])->toBe('II');
});

it('adds the exams up subject by subject, with the grand total, division and rank', function () {
    $cards = ($this->cards)(($this->url)([$this->hy, $this->annual], $this->eleven, $this->science));
    $by = collect($cards)->keyBy('name');

    $yoshita = ($this->items)($by['Yoshita Khatri'], 0);
    expect($yoshita['result.combined']['table']['header'])->toBe(['Subject', 'Theory', 'Practical', 'Total', 'Grade'])
        ->and($yoshita['result.combined']['table']['rows'])->toBe([
            ['English', '131', '57', '188', 'A1'],
            ['Physics', '122', '59', '181', 'A2'], // 90.5 %: A2 is 81-90.x
        ])
        ->and($yoshita['exam.coscholastic#2']['table']['rows'])->toBe([['Physical & Health Education', 'A']])
        ->and($yoshita['result.grand_total']['text'])->toBe('369')
        ->and($yoshita['result.max']['text'])->toBe('400')
        ->and($yoshita['result.percent']['text'])->toBe('92.25')
        ->and($yoshita['result.division']['text'])->toBe('Dist.')
        ->and($yoshita['result.rank']['text'])->toBe('I');

    // AB counts 0 in the added total; no percentage, division or rank.
    $farah = ($this->items)($by['Farah Ansari'], 0);
    expect($farah['result.combined']['table']['rows'][0])->toBe(['English', '18', '40', '58', 'E'])
        ->and($farah['result.percent']['text'])->toBe('--')
        ->and($farah['result.division']['text'])->toBe('--')
        ->and($farah['result.rank']['text'])->toBe('--');
});

it('prints the picture under the values when asked, and guides for lining up', function () {
    $url = ($this->url)([$this->term1], $this->six, $this->a, ['student' => $this->aadhya->id]);

    // The six layout prints on stationery by default; background=1 turns the picture on.
    $cards = ($this->cards)($url.'&background=1');
    $bg = $cards[0]['pages'][0]['background'];
    expect($bg)->toBe(Storage::disk('local')->path($this->sixLayout->pages[0]['path']))
        ->and(is_file($bg))->toBeTrue();

    // The XI layout prints its picture by default; background=0 turns it off.
    $eleven = ($this->url)([$this->hy], $this->eleven, $this->science);
    expect(($this->cards)($eleven)[0]['pages'][0]['background'])->not->toBeNull()
        ->and(($this->cards)($eleven.'&background=0')[0]['pages'][0]['background'])->toBeNull();

    $html = $this->get($url.'&guides=1&html=1')->assertOk()->getContent();
    // Guides are for the screen: marked so the PDF and the browser's Print leave them out.
    expect($html)->toContain('class="guide pv-screen-only"')
        ->toContain('<span>Student name</span>')
        ->toContain('<span>Marks table · exam 1</span>')
        // The second exam's slot is outlined even with one exam printed - nothing in it.
        ->toContain('<span>Exam name · exam 2</span>');

    // The PDF with guides asked for is still a PDF; PrintablePdf::SCREEN_ONLY hides them there.
    expect($this->get($url.'&guides=1')->assertOk()->getContent())->toStartWith('%PDF');

});

it('prints a PDF for one student and for a section', function () {
    $one = $this->get(($this->url)([$this->term1, $this->term2], $this->six, $this->a, ['student' => $this->aadhya->id, 'result_date' => '30-09-2026', 'reopen_date' => '05-10-2026', 'background' => 1]));
    $one->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($one->getContent())->toStartWith('%PDF');
    keepLayoutPdf('layout-vi-aadhya.pdf', $one->getContent());

    $guides = $this->get(($this->url)([$this->term1, $this->term2], $this->six, $this->a, ['student' => $this->aadhya->id, 'guides' => 1]));
    $guides->assertOk();
    keepLayoutPdf('layout-vi-aadhya-guides.pdf', $guides->getContent());

    $start = microtime(true);
    $section = $this->get(($this->url)([$this->term1, $this->term2], $this->six, $this->a));
    $section->assertOk()->assertHeader('Content-Type', 'application/pdf');
    // Three students, two pages each.
    expect(preg_match_all('/\/Type\s*\/Page[^s]/', $section->getContent()))->toBe(6);
    keepLayoutPdf('layout-vi-a.pdf', $section->getContent());
    fwrite(STDERR, sprintf("\n  section of 3 (2 pages each): %.2fs\n", microtime(true) - $start));

    $xi = $this->get(($this->url)([$this->hy, $this->annual], $this->eleven, $this->science));
    $xi->assertOk();
    keepLayoutPdf('layout-xi-science.pdf', $xi->getContent());

    // The printer on its own gives the same kind of file.
    $sheet = app(ExamSheetService::class)->sheet([$this->term1], $this->six, $this->a);
    expect(app(ReportLayoutPrinter::class)->pdf($this->sixLayout, $sheet, $sheet['students'], ['background' => true]))->toStartWith('%PDF');
});

it('prints a class with no layout, or a layout with no page, on the standard card; refuses bad criteria in plain words', function () {
    // Class VII has no students: past the layout, there is nobody to print.
    $this->get(($this->url)([$this->term1], $this->seven, $this->a))->assertNotFound()->assertSee('no students to print');

    // Class VI without its layout: the built-in card for its stage, as the old ERP printed it.
    $this->sixLayout->classes()->detach($this->six->id);
    $this->get(($this->url)([$this->term1], $this->six, $this->a))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(($this->cards)(($this->url)([$this->term1], $this->six, $this->a)))->not->toBeEmpty();

    // A layout with no page yet prints on the standard card too.
    $empty = $this->layouts->create(['name' => 'Sixth', 'class_ids' => [$this->six->id]], $this->admin);
    $this->get(($this->url)([$this->term1], $this->six, $this->a))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->layouts->delete($empty);

    $this->get(route('exams.reports.card', ['class' => $this->six->id]))->assertStatus(422)->assertSee('Pick an exam');
    $this->get(($this->url)([$this->term1, $this->term2, $this->hy, $this->annual], $this->six, $this->a))->assertStatus(422)->assertSee('at most three exams');
    $this->get(route('exams.reports.card', ['exams' => [999999], 'class' => $this->six->id]))->assertNotFound();
    $this->get(route('exams.reports.card', ['exams' => [$this->term1->id], 'class' => 999999]))->assertNotFound()->assertSee('That class was not found.');
    $this->get(($this->url)([$this->hy], $this->six, $this->a))->assertStatus(422)->assertSee('does not sit');
    $this->get(($this->url)([$this->term1], $this->six, $this->science))->assertNotFound()->assertSee('not a section of Class VI');
    $this->get(($this->url)([$this->term1], $this->six, $this->a, ['students' => 'everyone']))->assertStatus(422);
    $this->get(($this->url)([$this->term1], $this->six, $this->a, ['result_date' => '2026-09-30']))->assertStatus(422)->assertSee('dd-mm-yyyy');
    $this->get(($this->url)([$this->term1], $this->six, $this->a, ['background' => 'yes']))->assertStatus(422);
    $this->get(($this->url)([$this->term1], $this->six, $this->a, ['students' => 'left']))->assertNotFound()->assertSee('no students to print');

    // Too many cards for one request.
    ExamCardController::$maxCards = 2;
    try {
        $this->get(($this->url)([$this->term1], $this->six, $this->a))->assertStatus(422)->assertSee('That is 3 report cards in one go - print Class VI section by section.');
    } finally {
        ExamCardController::$maxCards = 100;
    }
});

it('needs exams.reports - for the card and for a layout page', function () {
    $clerk = User::factory()->create(['role_id' => Role::create(['code' => 'layout_clerk', 'name' => 'Clerk'])->id]);

    $this->actingAs($clerk)->get(($this->url)([$this->term1], $this->six, $this->a))->assertForbidden();
    $this->actingAs($clerk)->get(route('exams.report.layouts.page', ['layout' => $this->sixLayout->id, 'page' => 0]))->assertForbidden();
});

it('streams a layout page privately, and 404s one it does not have', function () {
    $response = $this->get(route('exams.report.layouts.page', ['layout' => $this->sixLayout->id, 'page' => 1]));

    $response->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($response->headers->get('Cache-Control'))->toContain('private')
        ->and($response->getContent())->toBe(Storage::disk('local')->get($this->sixLayout->pages[1]['path']));

    $this->get(route('exams.report.layouts.page', ['layout' => $this->sixLayout->id, 'page' => 2]))->assertNotFound();

    // Another school's layout is not found.
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $theirs = ReportLayout::query()->withoutGlobalScopes()->create(['school_id' => $other->id, 'name' => 'Theirs', 'pages' => $this->sixLayout->pages, 'fields' => []]); // scope-exempt: another school's row, on purpose
    $this->get(route('exams.report.layouts.page', ['layout' => $theirs->id, 'page' => 0]))->assertNotFound();
});

it('prints a section of 60, two pages each with the picture underneath, in one request', function () {
    // 57 more in VI-A, marked in both terms.
    $s = Subject::query()->whereIn('code', ['ENG', 'MATH'])->get()->keyBy('code');
    $rows = [1 => [], 2 => []];

    for ($i = 4; $i <= 60; $i++) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Student', 'last_name' => (string) $i]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'roll_no' => $i, 'status' => 'ACTIVE',
        ]);

        foreach ([1 => $this->term1, 2 => $this->term2] as $n => $e) {
            $ids = [($this->p)($e, $this->six, "Periodic Test {$n}"), ($this->p)($e, $this->six, "Subject Enrich {$n}"), ($this->p)($e, $this->six, $n === 1 ? 'Notebook' : 'Notebook 2'), ($this->p)($e, $this->six, "Term {$n}")];
            $rows[$n][$student->id] = array_combine($ids, [8, 4, 4, 40 + $i % 40]);
        }
    }

    foreach ([1 => $this->term1, 2 => $this->term2] as $n => $e) {
        foreach ($s as $subject) {
            expect($this->entry->saveRows($e, $this->six, $this->a, $subject, $rows[$n], $this->admin)['errors'] ?? [])->toBe([]);
        }
    }

    $start = microtime(true);
    $response = $this->get(($this->url)([$this->term1, $this->term2], $this->six, $this->a, ['background' => 1]));
    $seconds = microtime(true) - $start;

    $response->assertOk();
    expect(preg_match_all('/\/Type\s*\/Page[^s]/', $response->getContent()))->toBe(120);
    fwrite(STDERR, sprintf("\n  section of 60 (120 pages, background on): %.2fs, %d KB\n", $seconds, strlen($response->getContent()) / 1024));
    keepLayoutPdf('layout-vi-a-60.pdf', $response->getContent());

    // Synchronous is fine while a section stays well inside a web request.
    expect($seconds)->toBeLessThan(30);
});

it('shares a table’s width as the layout says, `parts` split between its parts', function () {
    $fields = collect($this->sixLayout->fields)->map(function ($f) {
        if ($f['key'] === 'exam.marks' && $f['exam'] === 1) {
            // subject 4, parts 4 (one each), total 1, grade 1.
            $f['options']['widths'] = [4, 4, 1, 1];
        }

        return $f;
    })->all();
    $this->layouts->saveFields($this->sixLayout, $fields, $this->admin);

    $cards = ($this->cards)(($this->url)([$this->term1], $this->six, $this->a, ['student' => $this->aadhya->id]));
    $table = ($this->items)($cards[0], 1)['exam.marks#1']['table'];

    expect($table['widths'])->toBe([40.0, 10.0, 10.0, 10.0, 10.0, 10.0, 10.0]);
});

it('shrinks a value to fit its box, down to 60 %, and no further', function () {
    $printer = app(ReportLayoutPrinter::class);

    expect($printer->fit('Aadhya', 60, 11, false))->toBe(11.0)
        ->and($printer->fit('', 5, 11, false))->toBe(11.0);

    $shrunk = $printer->fit('Aadhya Suman Aggarwal Srivastava', 60, 11, true);
    expect($shrunk)->toBeLessThan(11.0)->toBeGreaterThanOrEqual(6.6);

    // A 30-letter name in 20 mm: as small as it goes, then cut.
    expect($printer->fit('Aadhya Suman Aggarwal Srivastava', 20, 11, false))->toBe(6.6);
});
