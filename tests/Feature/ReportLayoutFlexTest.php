<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\ReportLayouts;
use App\Models\AcademicSession;
use App\Models\Exam;
use App\Models\GradeBand;
use App\Models\GradeScaleVersion;
use App\Models\ReportLayout;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\ExamSheetService;
use App\Services\ReportLayoutPrinter;
use App\Services\ReportLayoutService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Exams\LayoutFields;
use App\Support\Exams\LayoutPreviewData;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Report layouts that print any of the school's four kinds of card (owner,
| 2026-11-10; the 2026-27 Half Yearly samples):
|   A Nursery-HKG: two exams side by side, each subject's parts on rows of
|     their own, both exams added, per-exam and overall percentages;
|   B/C I-X: one exam's marks table (PT carried in as part 1), Grand Total
|     and an overall grade;
|   D XI-XII: three exams in one "Your own table" - Unit Test, Half Yearly's
|     theory and practical with their M.M, and Term I's converted parts.
| The figures are the ones printed on the samples. The sheets are built by
| hand in ExamSheetService::sheet()'s shape, so only the printer is tested.
*/

afterEach(function () {
    File::deleteDirectory($this->diskRoot);
});

beforeEach(function () {
    $this->diskRoot = storage_path('framework/testing/disks/layout-flex-'.uniqid());
    Storage::set('local', Storage::build(['driver' => 'local', 'root' => $this->diskRoot]));

    $this->school = School::create(['name' => 'Flex Layout School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);
    $this->svc = app(ReportLayoutService::class);
    $this->printer = app(ReportLayoutPrinter::class);

    // A field placed on page 0; override what the case is about.
    $this->field = fn (string $key, array $options = [], ?int $exam = null, array $over = []) => array_replace([
        'id' => 'f'.substr(md5($key.json_encode($options).$exam), 0, 8), 'key' => $key, 'page' => 0,
        'x' => 10, 'y' => 10, 'w' => 190, 'h' => 80, 'size' => 9, 'align' => 'center', 'bold' => false,
        'exam' => $exam, 'options' => $options,
    ], $over);

    // The printed items of a one-page, unsaved layout, for one student.
    $this->print = function (array $fields, array $sheet) {
        $layout = new ReportLayout(['name' => 'Flex', 'paper' => 'A4', 'orientation' => 'portrait', 'pages' => [['path' => '']], 'fields' => $fields]);
        $cards = $this->printer->cards($layout, $sheet, $sheet['students'], ['background' => false]);

        return collect($cards[0]['pages'][0]['items'])->keyBy(fn ($item) => $item['field']['id'])->all();
    };

    /*
    | A sheet by hand. $exams: list of [name, parts: list<[id, title, max, source]>].
    | $marks: subject name => exam index => part id => typed cell (only the
    | parts the subject is marked in; the max a part id carries per subject
    | can differ: $maxes subject => part id => max).
    */
    $this->sheet = function (array $exams, array $marks, array $maxes = [], array $extra = []) {
        $examModels = collect($exams)->map(function (array $e, int $i) {
            $exam = new Exam(['name' => $e[0]]);
            $exam->id = 700001 + $i;

            return $exam;
        });

        $parts = [];

        foreach ($exams as $i => $e) {
            $parts[700001 + $i] = array_map(fn (array $p) => [
                'id' => $p[0], 'title' => $p[1], 'max' => $p[2], 'source' => $p[3],
                'carried' => $p[3] === 'CARRIED', 'written' => $p[3] === 'WRITTEN', 'main' => false,
            ], $e[1]);
        }

        $subjects = [];
        $id = 800000;

        foreach (array_keys($marks) as $name) {
            $subjects[] = ['id' => ++$id, 'subject' => null, 'name' => $name, 'code' => null, 'kind' => 'SCHOLASTIC', 'kind_label' => null,
                'graded' => false, 'shows_grade' => false, 'optional' => false, 'decides_pass' => true];
        }

        $examRows = [];
        $grand = 0.0;
        $outOfAll = 0;

        foreach ($examModels as $e => $exam) {
            $own = [];
            $total = 0.0;
            $outOf = 0;

            foreach ($subjects as $s) {
                $cells = $marks[$s['name']][$e] ?? null;

                if ($cells === null) {
                    continue;
                }

                $partMax = [];
                $theory = 0.0;
                $theoryMax = 0;
                $sum = 0.0;

                foreach ($cells as $partId => $cell) {
                    $part = collect($parts[$exam->id])->firstWhere('id', $partId);
                    $partMax[$partId] = $maxes[$s['name']][$partId] ?? $part['max'];
                    $sum += (float) $cell;

                    if ($part['written']) {
                        $theory += (float) $cell;
                        $theoryMax += $partMax[$partId];
                    }
                }

                $max = array_sum($partMax);
                $sum = round($sum, 2);
                $percent = round($sum / $max * 100, 2);
                $own[$s['id']] = [
                    'graded' => false, 'letter' => null, 'parts' => array_map('strval', $cells), 'raw' => array_map('floatval', $cells),
                    'max' => $max, 'max_parts' => $partMax, 'total' => $sum, 'total_zero' => $sum, 'blank' => null,
                    'theory' => round($theory, 2), 'theory_max' => $theoryMax, 'practical' => round($sum - $theory, 2), 'practical_max' => $max - $theoryMax,
                    'percent' => $percent, 'grade' => LayoutPreviewData::nineGrade($percent), 'below_theory' => false,
                ];
                $total += $sum;
                $outOf += $max;
            }

            $examRows[$exam->id] = array_replace(['subjects' => $own, 'total' => round($total, 2), 'max' => $outOf], $extra['exams'][$e] ?? []);
            $grand += $total;
            $outOfAll += $outOf;
        }

        $student = array_replace([
            'display_name' => 'Aarav Soni', 'exams' => $examRows,
            'grand' => round($grand, 2), 'max' => $outOfAll, 'percent' => round($grand / $outOfAll * 100, 2),
        ], $extra['student'] ?? []);

        return [
            'class' => new SchoolClass(['code' => 'X', 'name' => 'Class X']),
            'section' => new Section(['name' => 'A']),
            'exams' => $examModels,
            'subjects' => $subjects,
            'parts' => $parts,
            'students' => [$student],
            // The made-up subjects have no grade scale: "All exams added" grades nine-point.
            'preview' => true,
        ];
    };

    // ---- format A: LKG, Periodic Test I and Half Yearly, Written and Oral
    $this->formatA = fn () => ($this->sheet)(
        [
            ['Periodic Test I', [[31, 'Written', 20, 'WRITTEN'], [32, 'Oral', 10, 'INTERNAL']]],
            ['Half Yearly', [[41, 'Written', 50, 'WRITTEN'], [42, 'Oral', 20, 'INTERNAL']]],
        ],
        [
            'English' => [[31 => '18', 32 => '10'], [41 => '50', 42 => '20']],
            'Hindi' => [[31 => '20', 32 => '9'], [41 => '50', 42 => '20']],
            'Mathematics' => [[31 => '19', 32 => '9'], [41 => '49', 42 => '20']],
            'General Knowledge' => [[31 => '20'], [41 => '50']],
        ],
    );

    // ---- format D: XI Bio, Unit Test I, Half Yearly (theory + practical), Term I (50) carried
    $this->formatD = fn (array $extra = []) => ($this->sheet)(
        [
            ['Unit Test I', [[51, 'Unit Test', 30, 'WRITTEN']]],
            ['Half Yearly', [[61, 'Theory', 80, 'WRITTEN'], [62, 'Practical', 20, 'PRACTICAL']]],
            ['Term I', [[71, 'Unit Test I', 20, 'CARRIED'], [72, 'Half Yearly', 30, 'CARRIED']]],
        ],
        [
            'English' => [[51 => '15'], [61 => '50', 62 => '17'], [71 => '10', 72 => '20.1']],
            'Physical Education' => [[51 => '25'], [61 => '53', 62 => '29'], [71 => '16.7', 72 => '24.6']],
            'Physics' => [[51 => '22'], [61 => '53', 62 => '30'], [71 => '14.7', 72 => '24.9']],
        ],
        // M.M differs by subject: English 80 + 20, the rest 70 + 30.
        ['Physical Education' => [61 => 70, 62 => 30], 'Physics' => [61 => 70, 62 => 30]],
        $extra,
    );
});

// ============================================================ the catalogue

it('offers the new single values, number options and the custom table', function () {
    $all = LayoutFields::all();

    expect($all['exam.percent'])->toMatchArray(['type' => LayoutFields::TEXT, 'exam' => true])
        ->and($all['exam.grade'])->toMatchArray(['type' => LayoutFields::TEXT, 'exam' => true])
        ->and($all['result.grade'])->toMatchArray(['type' => LayoutFields::TEXT, 'exam' => false])
        ->and($all[LayoutFields::CUSTOM])->toMatchArray(['type' => LayoutFields::TABLE, 'exam' => false, 'custom' => true])
        ->and($all['exam.marks']['columns'])->toContain('theory_max', 'practical_max', 'percent', 'part_max:1', 'part_max:5');

    foreach (LayoutFields::NUMBER_KEYS as $key) {
        expect($all)->toHaveKey($key);
    }

    $palette = ReportLayouts::palette();
    expect($palette['fields']['exam.percent'])->toMatchArray(['number' => true, 'percent' => true])
        ->and($palette['fields']['exam.total'])->toMatchArray(['number' => true, 'percent' => false])
        ->and($palette['fields']['student.name']['number'])->toBeFalse()
        ->and($palette['fields']['exam.marks']['partRows'])->toBeTrue()
        ->and($palette['fields'][LayoutFields::CUSTOM])->toMatchArray(['custom' => true, 'partRows' => true])
        ->and(array_map('strval', array_keys($palette['sources'])))->toBe(LayoutFields::CUSTOM_SOURCES)
        ->and($palette['slotValues'])->toBe(LayoutFields::CUSTOM_SLOT_VALUES)
        ->and($palette['allValues'])->toBe(LayoutFields::CUSTOM_ALL_VALUES)
        ->and(array_keys($palette['values']))->toEqualCanonicalizing(LayoutFields::CUSTOM_SLOT_VALUES)
        ->and(array_keys($palette['decimals']))->toBe(['', 0, 1, 2]);
});

// ============================================================ saving

it('saves number options, marks-table row options and a custom table, cleaned', function () {
    $layout = $this->svc->create(['name' => 'Flex', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => []], $this->admin);
    $layout = $this->svc->addPage($layout, UploadedFile::fake()->image('page.png', 1240, 1754), $this->admin);
    $f = $this->field;

    $saved = $this->svc->saveFields($layout, [
        $f('exam.percent', ['decimals' => '2', 'percent_sign' => true], 1, ['w' => 25, 'h' => 7]),
        $f('result.grand_total', ['decimals' => ''], null, ['w' => 25, 'h' => 7, 'y' => 20]),
        $f('result.grade', [], null, ['w' => 25, 'h' => 7, 'y' => 30]),
        $f('exam.marks', ['columns' => ['subject', 'max', 'total', 'percent', 'theory_max'], 'row_height' => 6, 'header' => true, 'parts_as_rows' => true, 'empty' => ''], 1, ['y' => 40]),
        $f(LayoutFields::CUSTOM, [
            'columns' => [
                ['source' => 'subject', 'header' => '', 'width' => 3, 'decimals' => ''],
                ['source' => '3', 'value' => 'total', 'header' => 'Total (50)', 'width' => '1.5', 'decimals' => '1'],
                ['source' => 'all', 'value' => 'grade', 'header' => '', 'width' => 1, 'decimals' => ''],
            ],
            'row_height' => 7, 'header' => '0', 'parts_as_rows' => '1', 'empty' => '-',
        ], null, ['y' => 130]),
    ], $this->admin)->fields;

    expect($saved[0]['options'])->toBe(['decimals' => 2, 'percent_sign' => true])
        ->and($saved[1]['options'])->toBe([])
        ->and($saved[2]['options'])->toBe([])
        ->and($saved[3]['options'])->toMatchArray(['parts_as_rows' => true, 'empty' => ''])
        // Stored as JSON: 3.0 comes back 3.
        ->and($saved[4]['options'])->toEqual([
            'columns' => [
                ['source' => 'subject', 'width' => 3.0],
                ['source' => '3', 'value' => 'total', 'decimals' => 1, 'header' => 'Total (50)', 'width' => 1.5],
                ['source' => 'all', 'value' => 'grade', 'width' => 1.0],
            ],
            'row_height' => 7.0, 'header' => false, 'parts_as_rows' => true, 'empty' => '-',
        ]);

    // A marks table saved before the options reads as it did: none stored.
    $plain = $this->svc->cleanFields($layout, [$f('exam.marks', ['columns' => ['subject', 'total'], 'row_height' => 6, 'header' => true], 1)]);
    expect($plain[0]['options'])->toBe(['columns' => ['subject', 'total'], 'row_height' => 6.0, 'header' => true]);
});

it('refuses a wrong option, naming the field', function (string $key, array $options, ?int $exam, string $why) {
    $layout = $this->svc->create(['name' => 'Flex', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => []], $this->admin);
    $layout = $this->svc->addPage($layout, UploadedFile::fake()->image('page.png', 1240, 1754), $this->admin);

    expect(fn () => $this->svc->cleanFields($layout, [($this->field)($key, $options, $exam)]))
        ->toThrow(DomainRefusal::class, $why);
})->with([
    'decimals 3' => ['result.percent', ['decimals' => 3], null, 'decimals are as entered, 0, 1 or 2.'],
    'decimals text' => ['exam.total', ['decimals' => 'two'], 1, 'decimals are as entered, 0, 1 or 2.'],
    'sign not yes/no' => ['result.percent', ['percent_sign' => 'maybe'], null, 'the % sign is yes or no.'],
    'empty cell' => ['exam.marks', ['columns' => ['subject'], 'empty' => 'x'], 1, 'an empty cell prints "-" or nothing.'],
    'no columns' => [LayoutFields::CUSTOM, ['columns' => []], null, 'Your own table: add at least one column.'],
    'bad source' => [LayoutFields::CUSTOM, ['columns' => [['source' => '4', 'value' => 'total']]], null, 'column 1: pick what it shows'],
    'slot value on all' => [LayoutFields::CUSTOM, ['columns' => [['source' => 'subject'], ['source' => 'all', 'value' => 'part:1']]], null, 'column 2: pick which value of it it shows.'],
    'no value' => [LayoutFields::CUSTOM, ['columns' => [['source' => '1']]], null, 'column 1: pick which value'],
    'long heading' => [LayoutFields::CUSTOM, ['columns' => [['source' => 'subject', 'header' => str_repeat('x', 61)]]], null, 'its heading is up to 60 letters.'],
    'bad width' => [LayoutFields::CUSTOM, ['columns' => [['source' => 'subject', 'width' => 0]]], null, 'a column width is a share from 0.1 to 100.'],
    'too many columns' => [LayoutFields::CUSTOM, ['columns' => array_fill(0, 21, ['source' => 'subject'])], null, 'it has at most 20 columns.'],
    'custom with exam slot' => [LayoutFields::CUSTOM, ['columns' => [['source' => 'subject']]], 1, 'it does not belong to an exam.'],
]);

it('saves the custom table from the designer, and hands it back for the designer to reopen', function () {
    $layout = $this->svc->create(['name' => 'XI-XII', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => []], $this->admin);
    $layout = $this->svc->addPage($layout, UploadedFile::fake()->image('page.png', 1240, 1754), $this->admin);

    // As the designer sends it: every key of every column, strings from the selects.
    $columns = [
        ['source' => 'subject', 'value' => '', 'header' => '', 'width' => 3, 'decimals' => ''],
        ['source' => '1', 'value' => 'total', 'header' => '', 'width' => 1, 'decimals' => ''],
        ['source' => '2', 'value' => 'theory_max', 'header' => 'M.M', 'width' => 1, 'decimals' => ''],
        ['source' => '3', 'value' => 'total', 'header' => '', 'width' => 1, 'decimals' => '1'],
    ];
    $field = ($this->field)(LayoutFields::CUSTOM, ['columns' => $columns, 'row_height' => 6, 'header' => true, 'parts_as_rows' => false, 'empty' => '-']);

    Livewire::actingAs($this->admin)->withQueryParams(['layout' => $layout->id])->test(ReportLayouts::class)
        ->call('saveFields', [$field])
        ->assertHasNoErrors()
        ->assertReturned(fn ($r) => ($r['fields'][0]['options']['columns'][2] ?? null) == ['source' => '2', 'value' => 'theory_max', 'header' => 'M.M', 'width' => 1]);

    $saved = $layout->fresh()->fields[0]['options'];
    expect($saved['columns'][0])->toEqual(['source' => 'subject', 'width' => 3])
        ->and($saved['columns'][3])->toEqual(['source' => '3', 'value' => 'total', 'decimals' => 1, 'width' => 1])
        ->and($saved['parts_as_rows'])->toBeFalse();

    // A refused column comes back as the reason, nothing saved.
    $columns[1]['value'] = 'nonsense';
    Livewire::actingAs($this->admin)->withQueryParams(['layout' => $layout->id])->test(ReportLayouts::class)
        ->call('saveFields', [($this->field)(LayoutFields::CUSTOM, ['columns' => $columns])])
        ->assertHasErrors('fields')
        ->assertReturned(fn ($r) => str_contains($r['error'] ?? '', 'Your own table: column 2: pick which value of it it shows.'));
    expect($layout->fresh()->fields[0]['options']['columns'][1]['value'])->toBe('total');
});

// ============================================================ printing: numbers

it('prints a number to the places picked, a percentage with or without its sign', function () {
    $sheet = ($this->formatA)();
    $f = $this->field;
    $box = ['w' => 25, 'h' => 7];

    $items = ($this->print)([
        $f('exam.total', [], 1, $box + ['id' => 't1']),
        $f('exam.max', [], 1, $box + ['id' => 'm1']),
        $f('exam.percent', ['decimals' => 2, 'percent_sign' => true], 1, $box + ['id' => 'p1']),
        $f('exam.percent', ['decimals' => 2, 'percent_sign' => true], 2, $box + ['id' => 'p2']),
        $f('exam.percent', [], 2, $box + ['id' => 'p2raw']),
        $f('result.grand_total', [], null, $box + ['id' => 'gt']),
        $f('result.grand_total', ['decimals' => 1], null, $box + ['id' => 'gt1']),
        $f('result.max', [], null, $box + ['id' => 'mx']),
        $f('result.percent', ['decimals' => 2, 'percent_sign' => true], null, $box + ['id' => 'pc']),
        $f('result.percent', ['decimals' => 0, 'percent_sign' => true], null, $box + ['id' => 'pc0']),
        $f('result.percent', [], null, $box + ['id' => 'pcraw']),
    ], $sheet);

    // 105 / 110 and 259 / 260 on the LKG card; here 77 + 29 + 28 + 20 of 30 + 30 + 30 + 20.
    expect($items['t1']['text'])->toBe('105')
        ->and($items['m1']['text'])->toBe('110')
        ->and($items['p1']['text'])->toBe('95.45 %')
        ->and($items['p2']['text'])->toBe('99.62 %')
        ->and($items['p2raw']['text'])->toBe('99.62')
        ->and($items['gt']['text'])->toBe('364')
        ->and($items['gt1']['text'])->toBe('364.0')
        ->and($items['mx']['text'])->toBe('370')
        ->and($items['pc']['text'])->toBe('98.38 %')
        ->and($items['pc0']['text'])->toBe('98 %')
        ->and($items['pcraw']['text'])->toBe('98.38');
});

it('prints the engine’s exam percentage and grades when it gives them, "--" for none', function () {
    $f = $this->field;
    $box = ['w' => 25, 'h' => 7];
    $fields = [
        $f('exam.percent', [], 1, $box + ['id' => 'p1']),
        $f('exam.grade', [], 1, $box + ['id' => 'g1']),
        $f('exam.grade', [], 2, $box + ['id' => 'g2']),
        $f('result.grade', [], null, $box + ['id' => 'g']),
        $f('result.percent', ['percent_sign' => true], null, $box + ['id' => 'pc']),
    ];

    // Before the engine gives them: the exam's percentage worked out here, grades blank.
    $items = ($this->print)($fields, ($this->formatA)());
    expect($items['p1']['text'])->toBe('95.45')
        ->and($items['g1']['text'])->toBeNull()
        ->and($items['g']['text'])->toBeNull();

    // The engine's figures, whatever they are; null prints "--".
    $sheet = ($this->sheet)(
        [['Half Yearly', [[1, 'Paper', 100, 'WRITTEN']]], ['Annual', [[2, 'Paper', 100, 'WRITTEN']]]],
        ['English' => [[1 => '40'], [2 => '50']]],
        [],
        ['exams' => [['percent' => null, 'grade' => null], ['percent' => 50.0, 'grade' => 'C1']], 'student' => ['grade' => 'B2', 'percent' => null]],
    );
    $items = ($this->print)($fields, $sheet);
    expect($items['p1']['text'])->toBe('--')
        ->and($items['g1']['text'])->toBe('--')
        ->and($items['g2']['text'])->toBe('C1')
        ->and($items['g']['text'])->toBe('B2')
        ->and($items['pc']['text'])->toBe('--');
});

// ============================================================ printing: format B

it('prints format B: one exam’s parts, total and grade, the grand total and the overall grade', function () {
    // Class VI, Half Yearly: Periodic Test I (30) carried in, the paper (70).
    $sheet = ($this->sheet)(
        [['Half Yearly', [[81, 'Periodic Test I', 30, 'CARRIED'], [82, 'Half Yearly', 70, 'WRITTEN']]]],
        [
            'ENGLISH' => [[81 => '25', 82 => '70']],
            'HINDI' => [[81 => '26', 82 => '59']],
            'MATHS' => [[81 => '24', 82 => '59']],
        ],
        [],
        ['student' => ['grade' => 'A2']],
    );
    $f = $this->field;

    $items = ($this->print)([
        $f('exam.marks', ['columns' => ['subject', 'part:1', 'part:2', 'total', 'grade'], 'row_height' => 6, 'header' => false], 1, ['id' => 'marks']),
        $f('result.grand_total', [], null, ['id' => 'gt', 'w' => 25, 'h' => 7]),
        $f('result.grade', [], null, ['id' => 'grade', 'w' => 25, 'h' => 7]),
    ], $sheet);

    expect($items['marks']['table']['header'])->toBeNull()
        ->and($items['marks']['table']['rows'])->toBe([
            ['ENGLISH', '25', '70', '95', 'A1'],
            ['HINDI', '26', '59', '85', 'A2'],
            ['MATHS', '24', '59', '83', 'A2'],
        ])
        ->and($items['gt']['text'])->toBe('263')
        ->and($items['grade']['text'])->toBe('A2');
});

it('prints the marks table’s new columns, and each part as a row of its own', function () {
    $sheet = ($this->formatD)();
    $f = $this->field;

    $items = ($this->print)([
        $f('exam.marks', ['columns' => ['subject', 'theory_max', 'theory', 'practical_max', 'practical', 'percent', 'part_max:1', 'max', 'total'], 'row_height' => 6, 'header' => true], 2, ['id' => 'cols']),
        $f('exam.marks', ['columns' => ['subject', 'max', 'total', 'grade'], 'row_height' => 6, 'header' => false, 'parts_as_rows' => true], 2, ['id' => 'rows']),
        $f('exam.marks', ['columns' => ['subject', 'max', 'total', 'grade'], 'row_height' => 6, 'header' => false, 'parts_as_rows' => true, 'empty' => ''], 2, ['id' => 'blank']),
        // A subject marked in one part has no part rows.
        $f('exam.marks', ['columns' => ['subject', 'total'], 'row_height' => 6, 'header' => false, 'parts_as_rows' => true], 1, ['id' => 'one']),
    ], $sheet);

    expect($items['cols']['table']['header'])->toBe(['Subject', 'Theory M.M', 'Theory', 'Practical M.M', 'Practical', '%', 'Theory M.M', 'Max', 'Total'])
        ->and($items['cols']['table']['rows'][0])->toBe(['English', '80', '50', '20', '17', '67', '80', '100', '67'])
        ->and($items['cols']['table']['rows'][1])->toBe(['Physical Education', '70', '53', '30', '29', '82', '70', '100', '82'])
        ->and(array_slice($items['rows']['table']['rows'], 0, 3))->toBe([
            ['English', '100', '67', 'B2'],
            ['Theory', '80', '50', '-'],
            ['Practical', '20', '17', '-'],
        ])
        ->and($items['rows']['table']['rows'])->toHaveCount(9)
        ->and($items['blank']['table']['rows'][1])->toBe(['Theory', '80', '50', ''])
        ->and($items['one']['table']['rows'])->toBe([['English', '15'], ['Physical Education', '25'], ['Physics', '22']]);
});

// ============================================================ printing: "Your own table"

it('prints format A: two exams side by side, parts as rows, both exams added', function () {
    $col = fn (string $source, string $value = '', array $more = []) => ['source' => $source] + ($value !== '' ? ['value' => $value] : []) + $more;

    $items = ($this->print)([($this->field)(LayoutFields::CUSTOM, [
        'columns' => [
            $col('subject'),
            $col('1', 'max'), $col('1', 'total'),
            $col('2', 'max'), $col('2', 'total'),
            $col('all', 'total'), $col('all', 'grade'),
        ],
        'row_height' => 6, 'header' => true, 'parts_as_rows' => true, 'empty' => '-',
    ], null, ['id' => 'a'])], ($this->formatA)());

    $table = $items['a']['table'];

    expect($table['header'])->toBe(['Subject', 'Max', 'Total', 'Max', 'Total', 'Total', 'Grade'])
        ->and($table['rows'])->toBe([
            ['English', '30', '28', '70', '70', '98', 'A1'],
            ['Written', '20', '18', '50', '50', '-', '-'],
            ['Oral', '10', '10', '20', '20', '-', '-'],
            ['Hindi', '30', '29', '70', '70', '99', 'A1'],
            ['Written', '20', '20', '50', '50', '-', '-'],
            ['Oral', '10', '9', '20', '20', '-', '-'],
            ['Mathematics', '30', '28', '70', '69', '97', 'A1'],
            ['Written', '20', '19', '50', '49', '-', '-'],
            ['Oral', '10', '9', '20', '20', '-', '-'],
            // Marked in one part: no part rows.
            ['General Knowledge', '20', '20', '50', '50', '70', 'A1'],
        ])
        // The subject column three shares, the rest one each.
        ->and($table['widths'][0])->toBe(round(3 / 9 * 100, 3))
        ->and($table['aligns'][0])->toBe('left');
});

it('prints format D: three exams in one table, converted marks to one place', function () {
    $col = fn (string $source, string $value = '', array $more = []) => ['source' => $source] + ($value !== '' ? ['value' => $value] : []) + $more;
    $f = $this->field;

    $items = ($this->print)([
        $f(LayoutFields::CUSTOM, [
            'columns' => [
                $col('subject'),
                $col('1', 'total'),
                $col('3', 'part:1'),
                $col('2', 'theory_max'), $col('2', 'theory'),
                $col('2', 'practical_max'), $col('2', 'practical'),
                $col('2', 'total'),
                $col('3', 'part:2'),
                $col('3', 'total', ['decimals' => 1, 'header' => 'Total (50)']),
            ],
            'row_height' => 6, 'header' => true, 'parts_as_rows' => false, 'empty' => '-',
        ], null, ['id' => 'd']),
        $f('exam.total', ['decimals' => 1], 3, ['id' => 'tot', 'w' => 25, 'h' => 7]),
        $f('exam.percent', ['decimals' => 0, 'percent_sign' => true], 3, ['id' => 'pct', 'w' => 25, 'h' => 7]),
    ], ($this->formatD)());

    expect($items['d']['table']['header'])->toBe(['Subject', 'Total', 'Unit Test I (20)', 'Theory M.M', 'Theory', 'Practical M.M', 'Practical', 'Total', 'Half Yearly (30)', 'Total (50)'])
        ->and($items['d']['table']['rows'])->toBe([
            ['English', '15', '10', '80', '50', '20', '17', '67', '20.1', '30.1'],
            ['Physical Education', '25', '16.7', '70', '53', '30', '29', '82', '24.6', '41.3'],
            ['Physics', '22', '14.7', '70', '53', '30', '30', '83', '24.9', '39.6'],
        ])
        // 30.1 + 41.3 + 39.6 of 150.
        ->and($items['tot']['text'])->toBe('111.0')
        ->and($items['pct']['text'])->toBe('74 %');
});

it('fills what a subject lacks with the empty mark, and skips a subject in none of the columns’ exams', function () {
    $sheet = ($this->sheet)(
        [['Half Yearly', [[1, 'Theory', 80, 'WRITTEN'], [2, 'Practical', 20, 'PRACTICAL']]], ['Annual', [[3, 'Paper', 100, 'WRITTEN']]]],
        [
            'Physics' => [[1 => '60', 2 => '18'], [3 => 'AB']],
            // In the second exam only.
            'Music' => [null, [3 => '75']],
            // In the first exam only, and in theory alone.
            'English' => [[1 => '70'], null],
        ],
    );
    // AB blanks the total, as the engine does.
    $sheet['students'][0]['exams'][700002]['subjects'][800001] = array_replace($sheet['students'][0]['exams'][700002]['subjects'][800001], [
        'total' => null, 'blank' => 'absent', 'percent' => null, 'grade' => null, 'theory' => null, 'practical' => null, 'raw' => [3 => null], 'total_zero' => 0.0,
    ]);
    $col = fn (string $source, string $value = '') => ['source' => $source] + ($value !== '' ? ['value' => $value] : []);

    $only1 = ($this->print)([($this->field)(LayoutFields::CUSTOM, ['columns' => [$col('subject'), $col('1', 'practical'), $col('1', 'practical_max'), $col('1', 'percent')], 'empty' => ''], null, ['id' => 't'])], $sheet);
    expect($only1['t']['table']['rows'])->toBe([
        ['Physics', '18', '20', '78'],
        ['English', '', '', '87.5'],
    ]);

    $both = ($this->print)([($this->field)(LayoutFields::CUSTOM, ['columns' => [$col('subject'), $col('1', 'total'), $col('2', 'part:1'), $col('2', 'total'), $col('2', 'grade'), $col('all', 'total'), $col('all', 'max'), $col('all', 'theory')]], null, ['id' => 't'])], $sheet);
    expect($both['t']['table']['rows'])->toBe([
        ['Physics', '78', 'AB', '-', '-', '78', '200', '60'],
        ['Music', '-', '75', '75', 'B1', '75', '100', '75'],
        ['English', '70', '-', '-', '-', '70', '80', '70'],
    ]);

    // A slot beyond the exams picked: its cells empty, the table still prints.
    $three = ($this->print)([($this->field)(LayoutFields::CUSTOM, ['columns' => [$col('subject'), $col('3', 'total'), $col('1', 'total')]], null, ['id' => 't'])], $sheet);
    expect($three['t']['table']['rows'][0])->toBe(['Physics', '-', '78']);
});

it('renders a custom table onto the card', function () {
    $layout = new ReportLayout(['name' => 'Flex', 'paper' => 'A4', 'orientation' => 'portrait', 'pages' => [['path' => '']], 'fields' => [
        ($this->field)(LayoutFields::CUSTOM, ['columns' => [['source' => 'subject'], ['source' => '1', 'value' => 'total'], ['source' => 'all', 'value' => 'total', 'header' => 'Grand Total']], 'row_height' => 6, 'header' => true, 'parts_as_rows' => true]),
    ]]);
    $sheet = ($this->formatA)();
    $cards = $this->printer->cards($layout, $sheet, $sheet['students'], ['background' => false]);
    $html = view('pdf.report-layout.card', $this->printer->viewData($layout, $cards, []))->render();

    expect($html)->toContain('Grand Total')->toContain('General Knowledge')->toContain('>98<')->toContain('>Oral<');
});

// ============================================================ the preview

it('previews a Nursery-HKG card with marks, in Written and Oral parts', function () {
    $nur = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'NUR', 'name' => 'Nursery', 'sequence' => 10]);
    $layout = $this->svc->create(['name' => 'Nursery', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => [$nur->id]], $this->admin);
    $layout = $this->svc->addPage($layout, UploadedFile::fake()->image('page.png', 1240, 1754), $this->admin);
    $layout = $this->svc->saveFields($layout, [
        ($this->field)(LayoutFields::CUSTOM, ['columns' => [
            ['source' => 'subject'], ['source' => '1', 'value' => 'max'], ['source' => '1', 'value' => 'total'],
            ['source' => 'all', 'value' => 'total'], ['source' => 'all', 'value' => 'grade'],
        ], 'parts_as_rows' => true], null, ['h' => 120]),
        ($this->field)('exam.percent', ['decimals' => 2, 'percent_sign' => true], 1, ['y' => 140, 'w' => 25, 'h' => 7]),
        ($this->field)('exam.grade', [], 1, ['y' => 150, 'w' => 25, 'h' => 7]),
        ($this->field)('result.grade', [], null, ['y' => 160, 'w' => 25, 'h' => 7]),
    ], $this->admin);

    [$sheet, $students] = LayoutPreviewData::for($layout);
    $items = collect($this->printer->cards($layout, $sheet, $students, ['background' => false])[0]['pages'][0]['items']);
    $rows = $items->first()['table']['rows'];

    expect(array_column($rows, 0))->toBe(['English', 'Written', 'Oral', 'Hindi', 'Written', 'Oral', 'Mathematics', 'Written', 'Oral', 'General Knowledge'])
        ->and($rows[1][3])->toBe('-')
        ->and($items[1]['text'])->toMatch('/^\d+\.\d\d %$/')
        ->and($items[2]['text'])->toMatch('/^[A-E]\d?$/')
        ->and($items[3]['text'])->toMatch('/^[A-E]\d?$/');

    // The preview screen prints it.
    $html = $this->get(route('exams.report.layouts.preview', $layout->id).'?html=1')->assertOk()->getContent();
    expect($html)->toContain('General Knowledge')->toContain('Written');
});

it('grades "All exams added" on the engine’s scale, through its rounding rule', function () {
    // 90.6 % over two exams: A2 as it stands, A1 when the school rounds before grading.
    $sheet = ($this->sheet)(
        [['Half Yearly', [[1, 'Paper', 100, 'WRITTEN']]], ['Annual', [[2, 'Paper', 100, 'WRITTEN']]]],
        ['English' => [[1 => '90.6'], [2 => '90.6']]],
    );
    $scale = new GradeScaleVersion;
    $scale->setRelation('bands', collect([91 => 'A1', 81 => 'A2', 0 => 'B'])->map(fn ($g, $min) => new GradeBand(['grade' => $g, 'min_percent' => $min]))->values());
    $sheet = array_replace($sheet, ['preview' => false, 'scale' => $scale, 'settings' => ExamSheetService::DEFAULTS]);
    $field = [($this->field)(LayoutFields::CUSTOM, ['columns' => [['source' => 'subject'], ['source' => 'all', 'value' => 'total'], ['source' => 'all', 'value' => 'grade']]], null, ['id' => 't'])];

    expect(($this->print)($field, $sheet)['t']['table']['rows'])->toBe([['English', '181.2', 'A2']]);

    $sheet['settings']['round_before_grade'] = true;
    expect(($this->print)($field, $sheet)['t']['table']['rows'])->toBe([['English', '181.2', 'A1']]);
});
