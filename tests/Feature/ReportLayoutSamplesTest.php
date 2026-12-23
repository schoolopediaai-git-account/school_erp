<?php

use App\Models\AcademicSession;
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
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\ReportLayoutPrinter;
use App\Services\ReportLayoutService;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Exams\LayoutFields;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/*
| The three built-in report card samples (database/data/report-layouts.php
| and the page pictures beside it, both written by
| database/data/report-layouts/generate.php): every placement is one the
| layout designer and the printer accept, and every sample installs.
*/

$samples = fn (): array => require database_path('data/report-layouts.php');

/**
 * The private disk in a folder of this run's own: Storage::fake() uses one
 * shared folder, which a test running alongside in another process empties.
 */
function privateDisk(): string
{
    // Under the app's own folder: dompdf reads the page pictures only from inside it.
    $root = storage_path('framework/testing/disks/report-layout-samples-'.getmypid().'-'.uniqid());
    Storage::set(ReportLayout::DISK, Storage::build(['driver' => 'local', 'root' => $root, 'throw' => false]));

    return $root;
}

it('ships the three samples, from Nursery up', function () use ($samples) {
    $all = $samples();

    expect(array_keys($all))->toBe(['pre-primary', 'primary-middle', 'senior'])
        ->and($all['pre-primary']['classes'])->toBe(['NUR', 'LKG', 'UKG'])
        ->and($all['primary-middle']['classes'])->toBe(['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII'])
        ->and($all['senior']['classes'])->toBe(['IX', 'X', 'XI', 'XII']);

    // No class in two samples.
    $codes = collect($all)->pluck('classes')->flatten();
    expect($codes->duplicates()->all())->toBe([]);
});

it('has every page picture, at 150 dpi of its paper', function () use ($samples) {
    foreach ($samples() as $key => $sample) {
        expect($sample['paper'])->toBeIn(ReportLayout::PAPERS)
            ->and($sample['orientation'])->toBeIn(ReportLayout::ORIENTATIONS)
            ->and($sample['pages'])->not->toBeEmpty()
            ->and(count($sample['pages']))->toBeLessThanOrEqual(ReportLayoutService::MAX_PAGES);

        $layout = new ReportLayout(['paper' => $sample['paper'], 'orientation' => $sample['orientation']]);
        [$wMm, $hMm] = $layout->paperMm();

        foreach ($sample['pages'] as $file) {
            $path = database_path('data/report-layouts/'.$file);
            expect(is_file($path))->toBeTrue("{$key}: {$file} is missing");

            $size = getimagesize($path);
            expect($size[2])->toBe(IMAGETYPE_PNG, "{$key}: {$file} is not a PNG")
                ->and($size[0])->toBe((int) round($wMm / 25.4 * 150), "{$key}: {$file} width")
                ->and($size[1])->toBe((int) round($hMm / 25.4 * 150), "{$key}: {$file} height");
        }
    }
});

it('places only fields the printer knows, inside the paper, on a page it has', function () use ($samples) {
    $catalogue = LayoutFields::all();

    foreach ($samples() as $key => $sample) {
        [$wMm, $hMm] = (new ReportLayout(['paper' => $sample['paper'], 'orientation' => $sample['orientation']]))->paperMm();
        $ids = [];

        foreach ($sample['fields'] as $field) {
            $where = "{$key} {$field['id']} ({$field['key']})";
            $def = $catalogue[$field['key']] ?? null;

            expect($def)->not->toBeNull("{$where}: not in LayoutFields")
                ->and(array_keys($field))->toBe(['id', 'key', 'page', 'x', 'y', 'w', 'h', 'size', 'align', 'bold', 'exam', 'options'], $where)
                ->and($field['id'])->toMatch('/^[A-Za-z0-9-]{1,40}$/')
                ->and($ids)->not->toHaveKey($field['id'], "{$where}: id used twice");
            $ids[$field['id']] = true;

            // Pages are 0-based.
            expect($field['page'])->toBeInt()->toBeGreaterThanOrEqual(0)->toBeLessThan(count($sample['pages']), $where);

            // Inside the paper - and inside a 5 mm printable margin.
            expect($field['x'])->toBeGreaterThanOrEqual(5, $where)
                ->and($field['y'])->toBeGreaterThanOrEqual(5, $where)
                ->and($field['x'] + $field['w'])->toBeLessThanOrEqual($wMm - 5, $where)
                ->and($field['y'] + $field['h'])->toBeLessThanOrEqual($hMm - 5, $where)
                ->and($field['w'])->toBeGreaterThanOrEqual(3, $where)
                ->and($field['h'])->toBeGreaterThanOrEqual(3, $where)
                ->and($field['size'])->toBeGreaterThanOrEqual(6)->toBeLessThanOrEqual(36)
                ->and($field['align'])->toBeIn(ReportLayoutService::ALIGNS)
                ->and($field['bold'])->toBeBool();

            // An exam's field says which exam; nothing else does.
            if ($def['exam']) {
                expect($field['exam'])->toBeIn([1, 2, 3], $where);
            } else {
                expect($field['exam'])->toBeNull($where);
            }

            if ($def['type'] === LayoutFields::TABLE) {
                $o = $field['options'];
                expect($o['columns'])->not->toBeEmpty($where)
                    ->and(array_diff($o['columns'], $def['columns']))->toBe([], $where)
                    ->and($o['row_height'])->toBeGreaterThanOrEqual(4)->toBeLessThanOrEqual(20)
                    ->and($o['header'])->toBeBool();

                // The box holds whole rows: the header and the ruled rows drawn under it.
                $rows = $field['h'] / $o['row_height'];
                expect(abs($rows - round($rows)))->toBeLessThan(0.01, "{$where}: box is not whole rows");
            } elseif (in_array($field['key'], ReportLayoutService::DATE_KEYS, true)) {
                expect($field['options'])->toHaveKey('format')
                    ->and($field['options']['format'])->toBeIn(ReportLayoutService::DATE_FORMATS);
            } elseif ($def['type'] === LayoutFields::LABEL) {
                expect($field['options']['text'] ?? '')->not->toBe('', $where);
            } else {
                expect($field['options'])->toBe([], $where);
            }
        }
    }
});

it('does not place two fields on top of each other', function () use ($samples) {
    foreach ($samples() as $key => $sample) {
        $fields = $sample['fields'];

        foreach ($fields as $i => $a) {
            foreach (array_slice($fields, $i + 1) as $b) {
                if ($a['page'] !== $b['page']) {
                    continue;
                }

                $overlap = $a['x'] < $b['x'] + $b['w'] && $b['x'] < $a['x'] + $a['w']
                    && $a['y'] < $b['y'] + $b['h'] && $b['y'] < $a['y'] + $a['h'];

                expect($overlap)->toBeFalse("{$key}: {$a['id']} ({$a['key']}) overlaps {$b['id']} ({$b['key']})");
            }
        }
    }
});

it('shows each term of I - VIII side by side, and two terms on the pre-primary card', function () use ($samples) {
    $all = $samples();
    $slots = fn (string $sample, string $key) => collect($all[$sample]['fields'])->where('key', $key)->pluck('exam')->sort()->values()->all();

    expect($slots('primary-middle', 'exam.marks'))->toBe([1, 2])
        ->and($slots('primary-middle', 'exam.coscholastic'))->toBe([1, 2])
        ->and($slots('pre-primary', 'exam.coscholastic'))->toBe([1, 2])
        ->and($slots('senior', 'exam.marks'))->toBe([1])
        ->and(collect($all['senior']['fields'])->pluck('key')->all())
        ->toContain('result.combined', 'result.grand_total', 'result.percent', 'result.division', 'result.rank');

    // IX - XII leaves the top 35 mm for the school's letterhead.
    expect(collect($all['senior']['fields'])->min('y'))->toBeGreaterThanOrEqual(35);
});

describe('installing', function () {
    afterEach(fn () => File::deleteDirectory($this->diskRoot));

    beforeEach(function () {
        $this->school = School::create(['name' => 'Sample School', 'board_code' => 'CBSE']);
        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();

        foreach (['NUR', 'LKG', 'UKG', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'] as $i => $code) {
            SchoolClass::create(['school_id' => $this->school->id, 'code' => $code, 'name' => "Class {$code}", 'sequence' => $i + 1]);
        }

        $this->user = User::factory()->create([
            'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id,
        ]);
        $this->diskRoot = privateDisk();
        $this->service = app(ReportLayoutService::class);
    });

    it('installs every sample for its classes, fields as drawn', function () {
        foreach (require database_path('data/report-layouts.php') as $key => $sample) {
            $offered = $this->service->samples()[$key];
            expect($offered['class_ids'])->toHaveCount(count($sample['classes']));

            $layout = $this->service->installSample($key, $offered['class_ids'], $this->user);

            expect($layout->classes->pluck('code')->all())->toBe($sample['classes'])
                ->and($layout->pages)->toHaveCount(count($sample['pages']))
                ->and($layout->sample_key)->toBe($key)
                ->and($layout->fields)->toHaveCount(count($sample['fields']));

            foreach ($layout->pages as $page) {
                Storage::disk(ReportLayout::DISK)->assertExists($page['path']);
            }

            // Stored as shipped: same ids, same boxes, same options.
            $stored = collect($layout->fields)->keyBy('id');
            foreach ($sample['fields'] as $field) {
                $got = $stored[$field['id']];
                expect([$got['key'], $got['page'], $got['x'], $got['y'], $got['w'], $got['h'], $got['exam'], $got['options']])
                    ->toEqual([$field['key'], $field['page'], $field['x'], $field['y'], $field['w'], $field['h'], $field['exam'], $field['options']]);
            }

            // And the designer saves them back unchanged.
            $again = $this->service->saveFields($layout, $layout->fields, $this->user);
            expect($again->fields)->toEqual($layout->fields);
        }

        expect(ReportLayout::count())->toBe(3);
    });
});

/*
| Each sample printed for a real student - Upper KG grades over two terms,
| VI's two terms side by side, XI's half yearly and annual with the
| theory/practical totals - so the boxes are known to take real values.
|
| With LAYOUT_SAMPLES_OUT=<folder> it also writes, for the owner to look at:
| <sample>-page-N.png (the blank picture), <sample>-filled.pdf (picture
| under the values) and <sample>-test-print.pdf (guides round every box).
*/
describe('printing', function () {
    afterEach(fn () => File::deleteDirectory($this->diskRoot));

    beforeEach(function () {
        $this->travelTo(Carbon::parse('2026-03-20 10:00'));
        $this->diskRoot = privateDisk();

        $this->school = School::create(['name' => 'Green Valley Public School', 'board_code' => 'CBSE']);
        $this->session = AcademicSession::create([
            'school_id' => $this->school->id, 'name' => '2025-26',
            'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => true,
        ]);
        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();

        $this->user = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);
        $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
        $this->classes = [];

        foreach (['NUR', 'LKG', 'UKG', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'] as $i => $code) {
            $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => $code, 'name' => "Class {$code}", 'sequence' => ($i + 1) * 10]);
            $class->sections()->attach($this->section->id, ['school_id' => $this->school->id, 'is_active' => true]);
            $this->classes[$code] = $class;
        }

        $this->structure = app(AcademicStructureService::class);
        $this->exams = app(ExamService::class);
        $this->marks = app(MarkDistributionService::class);
        $this->grades = app(GradeScaleService::class);
        $this->layouts = app(ReportLayoutService::class);

        // code => [name, extra]
        $this->subjects = function (SchoolClass $class, array $list): array {
            $out = [];
            foreach ($list as $code => [$name, $extra]) {
                $subject = $this->structure->saveSubject($extra + [
                    'code' => $code, 'name' => $name, 'type' => 'THEORY', 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33,
                ]);
                $this->structure->assignSubject($class, $subject);
                $out[$code] = $subject;
            }

            return $out;
        };

        $this->exam = function (string $name, SchoolClass $class, array $parts, array $papers, string $from): Exam {
            $exam = $this->exams->saveExam(['name' => $name, 'kind' => 'TERM', 'term' => 1, 'classes' => [$class->id]]);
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

        // One subject's values for one student: [part title | "grade" => value].
        $this->type = function (Exam $exam, SchoolClass $class, Subject $subject, Student $student, array $row): void {
            $titles = $this->marks->components($exam, $class)->pluck('id', 'title');
            $cells = [$student->id => collect($row)->mapWithKeys(fn ($v, $t) => [$t === 'grade' ? 'grade' : $titles[$t] => (string) $v])->all()];
            $result = app(MarkEntryService::class)->saveRows($exam, $class, $this->section, $subject, $cells, $this->user);
            expect($result['errors'])->toBe([]);
        };

        $this->admit = function (SchoolClass $class, array $who, int $roll): Student {
            $student = app(StudentService::class)->admit(array_merge([
                'admission_date' => '2024-04-02', 'admission_type_code' => 'NEW',
                'school_class_id' => $class->id, 'section_id' => $this->section->id, 'roll_no' => $roll,
                'gender' => 'F', 'category_code' => 'GEN', 'nationality' => 'IN', 'blood_group' => 'B+',
                'permanent_address' => '12, Civil Lines', 'permanent_city' => 'Jaipur', 'permanent_district' => 'Jaipur',
                'permanent_state_code' => 'RJ', 'permanent_pin' => '302006',
                'emergency_name' => $who['father_name'], 'emergency_relationship' => 'FATHER', 'emergency_mobile' => $who['father_mobile'],
                'status' => 'ACTIVE',
            ], $who), $this->user->id);

            // A photograph: a plain portrait drawn here.
            $im = imagecreatetruecolor(300, 360);
            imagefilledrectangle($im, 0, 0, 299, 359, (int) imagecolorallocate($im, 214, 226, 236));
            imagefilledellipse($im, 150, 360, 280, 200, (int) imagecolorallocate($im, 40, 70, 120));
            imagefilledellipse($im, 150, 150, 130, 150, (int) imagecolorallocate($im, 196, 148, 112));
            imagefilledellipse($im, 150, 98, 140, 70, (int) imagecolorallocate($im, 30, 22, 18));
            ob_start();
            imagepng($im);
            Storage::disk('local')->put("students/{$student->id}/photo.png", (string) ob_get_clean());
            StudentDocument::create([
                'school_id' => $student->school_id, 'student_id' => $student->id,
                'type_id' => app(LookupCatalogue::class)->idsMappedTo('student_document_type', 'PHOTO')[0],
                'disk' => 'local', 'path' => "students/{$student->id}/photo.png", 'original_name' => 'photo.png',
                'mime' => 'image/png', 'extension' => 'png', 'bytes' => 1, 'original_bytes' => 1, 'original_mime' => 'image/png',
            ]);

            return $student;
        };

        $this->note = fn (Student $s, array $data) => app(ExamSheetService::class)->saveNote($s, $this->session->id, $data, $this->user);

        // Install the sample, print one student, check it, and write the previews.
        $this->print = function (string $key, SchoolClass $class, array $exams, Student $student, array $expect): void {
            $layout = $this->layouts->installSample($key, $this->layouts->samples()[$key]['class_ids'], $this->user);
            $sheet = app(ExamSheetService::class)->sheet($exams, $class, $this->section);
            $row = collect($sheet['students'])->first(fn ($st) => $st['student']->id === $student->id);
            $printer = app(ReportLayoutPrinter::class);
            $options = ['result_date' => '31-03-2026', 'reopen_date' => '06-04-2026'];

            $cards = $printer->cards($layout, $sheet, [$row], $options + ['background' => true]);
            $html = view('pdf.report-layout.card', $printer->viewData($layout, $cards, []))->render();

            foreach ($expect as $text) {
                expect($html)->toContain(e($text));
            }

            // Every table's rows fit its box, and the photo is there.
            foreach ($cards[0]['pages'] as $page) {
                foreach ($page['items'] as $item) {
                    if ($item['kind'] === 'table' && $item['table']) {
                        $rows = count($item['table']['rows']) + ($item['table']['header'] ? 1 : 0);
                        expect($rows * $item['table']['row_height'])->toBeLessThanOrEqual($item['field']['h'] + 0.01, "{$key}: {$item['field']['key']} overflows");
                    }
                    if ($item['kind'] === 'image') {
                        expect($item['image'])->not->toBeNull("{$key}: no photo");
                    }
                }
            }

            $pdf = $printer->pdf($layout, $sheet, [$row], $options + ['background' => true]);
            expect(substr($pdf, 0, 5))->toBe('%PDF-');

            $out = getenv('LAYOUT_SAMPLES_OUT');
            if ($out) {
                @mkdir($out, 0777, true);
                foreach ($layout->pages as $i => $page) {
                    copy(Storage::disk(ReportLayout::DISK)->path($page['path']), $out.DIRECTORY_SEPARATOR."{$key}-page-".($i + 1).'.png');
                }
                file_put_contents($out.DIRECTORY_SEPARATOR."{$key}-filled.pdf", $pdf);
                file_put_contents($out.DIRECTORY_SEPARATOR."{$key}-test-print.pdf", $printer->pdf($layout, $sheet, [$row], $options + ['background' => false, 'guides' => true]));
            }
        };
    });

    it('prints the pre-primary card for an Upper KG child, both terms', function () {
        $ukg = $this->classes['UKG'];
        $graded = ['result_as' => 'GRADE', 'decides_pass' => false];
        $s = ($this->subjects)($ukg, [
            'ENGK' => ['English', $graded], 'HINK' => ['Hindi', $graded], 'MATK' => ['Number Work', $graded],
            'EVSK' => ['Environmental Awareness', $graded], 'RHYK' => ['Rhymes & Recitation', $graded],
            'DRWK' => ['Drawing & Colouring', $graded], 'MUSK' => ['Music & Dance', $graded],
            'GAMK' => ['Games', $graded], 'HABK' => ['Habits & Conduct', $graded],
        ]);
        $this->grades->createFromTemplate('primary-descriptive');

        $papers = array_map(fn ($subject) => [$subject, null], array_values($s));
        $t1 = ($this->exam)('Term I', $ukg, [['title' => 'Term I', 'source' => 'WRITTEN', 'marks' => '50']], $papers, '2025-09-15');
        $t2 = ($this->exam)('Term II', $ukg, [['title' => 'Term II', 'source' => 'WRITTEN', 'marks' => '50']], $papers, '2026-02-16');

        $kid = ($this->admit)($ukg, ['first_name' => 'Anvi', 'last_name' => 'Mathur', 'dob' => '2020-08-14',
            'father_name' => 'Rohit Mathur', 'father_mobile' => '9829012345', 'mother_name' => 'Pooja Mathur'], 7);

        foreach (array_values($s) as $i => $subject) {
            ($this->type)($t1, $ukg, $subject, $kid, ['grade' => ['A', 'A+', 'B', 'A', 'A+', 'A', 'B', 'A+', 'A'][$i]]);
            ($this->type)($t2, $ukg, $subject, $kid, ['grade' => ['A+', 'A+', 'A', 'A', 'A+', 'A+', 'A', 'A+', 'A+'][$i]]);
        }

        ($this->note)($kid, ['promoted_to' => 'Class I', 'remark' => 'Anvi is cheerful and curious. She recites rhymes with confidence and loves drawing.', 'height_cm' => '108', 'weight_kg' => '17.5']);

        ($this->print)('pre-primary', $ukg, [$t1, $t2], $kid, ['Anvi Mathur', 'Rohit Mathur', 'Environmental Awareness', 'A+', 'Class I', '108', '31/03/2026']);
    });

    it('prints the I - VIII card for a class VI student, Term I and Term II side by side', function () {
        $six = $this->classes['VI'];
        $co = ['category' => 'CO_SCHOLASTIC', 'result_as' => 'MARKS_TO_GRADE', 'decides_pass' => false];
        $s = ($this->subjects)($six, [
            'ENG6' => ['English', []], 'HIN6' => ['Hindi', []], 'MAT6' => ['Mathematics', []], 'SCI6' => ['Science', []],
            'SST6' => ['Social Science', []], 'SAN6' => ['Sanskrit', []], 'COM6' => ['Computer', []],
            'ART6' => ['Art Education', $co], 'PHE6' => ['Physical & Health Education', $co], 'VAL6' => ['Value Education', $co],
            'GK6' => ['General Knowledge', $co],
        ]);
        $this->grades->createFromTemplate('cbse-scholastic-8');
        $this->grades->createFromTemplate('coscholastic-marks-3');

        $scholastic = array_slice($s, 0, 7);
        $coScholastic = array_slice($s, 7);
        $term = fn (int $n) => [
            ['title' => "Periodic Test {$n}", 'source' => 'INTERNAL', 'marks' => '10'],
            ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '5'],
            ['title' => 'Subject Enrichment', 'source' => 'INTERNAL', 'marks' => '5'],
            ['title' => "Term {$n}", 'source' => 'WRITTEN', 'marks' => '80'],
        ];
        $papers = fn (int $n) => array_merge(
            array_map(fn ($subject) => [$subject, null], array_values($scholastic)),
            array_map(fn ($subject) => [$subject, ["Periodic Test {$n}" => 0, 'Notebook' => 0, 'Subject Enrichment' => 0, "Term {$n}" => 50]], array_values($coScholastic)),
        );
        $t1 = ($this->exam)('Term I', $six, $term(1), $papers(1), '2025-09-15');
        $t2 = ($this->exam)('Term II', $six, $term(2), $papers(2), '2026-02-16');

        $kid = ($this->admit)($six, ['first_name' => 'Aadrika', 'last_name' => 'Jain', 'dob' => '2014-05-21',
            'father_name' => 'Sanjay Jain', 'father_mobile' => '9829054321', 'mother_name' => 'Ritu Jain'], 2);

        $one = [[9, 5, 5, 64], [10, 5, 5, 73], [8, 5, 5, 40], [10, 5, 5, 63], [10, 5, 5, 72], [8, 5, 5, 46], [10, 5, 5, 54]];
        $two = [[10, 5, 5, 68], [9, 5, 5, 70], [9, 5, 4, 52], [10, 5, 5, 66], [8, 5, 5, 69], [9, 5, 5, 58], [10, 5, 5, 61]];
        foreach (array_values($scholastic) as $i => $subject) {
            ($this->type)($t1, $six, $subject, $kid, array_combine(['Periodic Test 1', 'Notebook', 'Subject Enrichment', 'Term 1'], $one[$i]));
            ($this->type)($t2, $six, $subject, $kid, array_combine(['Periodic Test 2', 'Notebook', 'Subject Enrichment', 'Term 2'], $two[$i]));
        }
        foreach (array_values($coScholastic) as $i => $subject) {
            ($this->type)($t1, $six, $subject, $kid, ['Term 1' => [29, 45, 25, 43][$i]]);
            ($this->type)($t2, $six, $subject, $kid, ['Term 2' => [38, 44, 36, 40][$i]]);
        }

        ($this->note)($kid, ['promoted_to' => 'VII - A', 'remark' => 'A sincere student. Should give more time to Mathematics.', 'height_cm' => '142', 'weight_kg' => '34']);

        ($this->print)('primary-middle', $six, [$t1, $t2], $kid, ['Aadrika Jain', 'Periodic Test 1 (10)', 'Periodic Test 2 (10)', 'Social Science', 'Art Education', 'VII - A', '31-03-2026']);
    });

    it('prints the IX - XII card for a class XI student, half yearly and annual added', function () {
        $eleven = $this->classes['XI'];
        $graded = ['category' => 'CO_SCHOLASTIC', 'result_as' => 'GRADE', 'decides_pass' => false];
        $s = ($this->subjects)($eleven, [
            'ENGC' => ['English Core', []], 'PHY' => ['Physics', ['type' => 'BOTH']], 'CHE' => ['Chemistry', ['type' => 'BOTH']],
            'MATX' => ['Mathematics', []], 'IP' => ['Informatics Practices', ['type' => 'BOTH']],
            'WE' => ['Work Experience', $graded], 'PHEX' => ['Physical & Health Education', $graded], 'GS' => ['General Studies', $graded],
        ]);
        $letters = $this->grades->create('Senior co-scholastic', 'DIRECT');
        $this->grades->saveBands($letters->versions()->first(), [['grade' => 'A1'], ['grade' => 'A2'], ['grade' => 'B1'], ['grade' => 'B2']]);
        $this->grades->setUses($letters, [app(LookupCatalogue::class)->find('subject_kind', 'CO_SCHOLASTIC')], [$eleven->id]);
        $nine = $this->grades->createFromTemplate('cbse-scholastic-8');
        $this->grades->setUses($nine, [app(LookupCatalogue::class)->find('subject_kind', 'SCHOLASTIC')], [$eleven->id]);

        $split = ['ENGC' => [80, 20], 'PHY' => [70, 30], 'CHE' => [70, 30], 'MATX' => [80, 20], 'IP' => [70, 30]];
        $parts = [['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '80'], ['title' => 'Practical/IA', 'source' => 'PRACTICAL', 'marks' => '20']];
        $papers = array_map(fn ($code) => [$s[$code], ['Theory' => $split[$code][0], 'Practical/IA' => $split[$code][1]]], array_keys($split));
        $hy = ($this->exam)('Half Yearly Examination', $eleven, $parts, $papers, '2025-09-15');
        $annual = ($this->exam)('Annual Examination', $eleven, $parts, array_merge($papers, [[$s['WE'], null], [$s['PHEX'], null], [$s['GS'], null]]), '2026-02-16');

        $kid = ($this->admit)($eleven, ['first_name' => 'Yoshita', 'last_name' => 'Khatri', 'dob' => '2009-11-03',
            'father_name' => 'Manoj Khatri', 'father_mobile' => '9829098765', 'mother_name' => 'Sunita Khatri'], 1);
        $other = ($this->admit)($eleven, ['first_name' => 'Aanya', 'last_name' => 'Rathi', 'dob' => '2009-07-19',
            'father_name' => 'Vivek Rathi', 'father_mobile' => '9829011111', 'mother_name' => 'Neha Rathi'], 2);

        $marks = [
            [$kid, [74, 63, 65, 78, 68], [20, 30, 28, 20, 30], [66, 69, 67, 79, 65], [19, 30, 28, 20, 30]],
            [$other, [50, 48, 58, 65, 58], [19, 28, 28, 19, 30], [63, 50, 45, 55, 54], [18, 29, 22, 19, 30]],
        ];
        foreach ($marks as [$who, $hyT, $hyP, $anT, $anP]) {
            foreach (array_keys($split) as $i => $code) {
                ($this->type)($hy, $eleven, $s[$code], $who, ['Theory' => $hyT[$i], 'Practical/IA' => $hyP[$i]]);
                ($this->type)($annual, $eleven, $s[$code], $who, ['Theory' => $anT[$i], 'Practical/IA' => $anP[$i]]);
            }
            foreach (['WE', 'PHEX', 'GS'] as $code) {
                ($this->type)($annual, $eleven, $s[$code], $who, ['grade' => 'A1']);
            }
        }

        ($this->note)($kid, ['promoted_to' => 'XII - A', 'remark' => 'Excellent work through the year. Keep it up.']);

        // The annual exam first: its marks and co-scholastic grades are the ones
        // shown (exam 1); the theory/practical table adds both.
        ($this->print)('senior', $eleven, [$annual, $hy], $kid, ['Yoshita Khatri', 'Manoj Khatri', 'Informatics Practices', 'Theory', 'Practical', 'XII - A', '31st March, 2026', 'Work Experience', 'A1']);
    });
});
