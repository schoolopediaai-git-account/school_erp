<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ReportLayout;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\LookupService;
use App\Services\ReportLayoutService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/*
| ReportLayoutService - the one writer of report layouts: the layout, its
| classes (a class in one layout at most), its uploaded pages and the fields
| placed on them.
*/

afterEach(function () {
    File::deleteDirectory($this->diskRoot);
});

beforeEach(function () {
    // A private fake disk of its own: another suite's Storage::fake('local')
    // empties the shared one, even mid-test when suites run side by side.
    $this->diskRoot = storage_path('framework/testing/disks/report-layouts-'.uniqid());
    Storage::set('local', Storage::build(['driver' => 'local', 'root' => $this->diskRoot]));

    $this->school = School::create(['name' => 'Sophia Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);

    $class = fn (string $code, int $seq) => SchoolClass::create(['school_id' => $this->school->id, 'code' => $code, 'name' => 'Class '.$code, 'sequence' => $seq]);
    $this->one = $class('I', 40);
    $this->five = $class('V', 80);
    $this->six = $class('VI', 90);
    $this->nine = $class('IX', 120);

    $this->svc = app(ReportLayoutService::class);
    $this->png = fn (int $w = 1240, int $h = 1754) => UploadedFile::fake()->image('page.png', $w, $h);

    // A layout with $pages A4 pages.
    $this->layout = function (int $pages = 1, array $classes = []) {
        $layout = $this->svc->create(['name' => 'Classes I to V', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => $classes], $this->admin);

        for ($i = 0; $i < $pages; $i++) {
            $layout = $this->svc->addPage($layout, ($this->png)(), $this->admin);
        }

        return $layout;
    };

    // A valid field; override what the case is about.
    $this->field = fn (array $over = []) => array_replace([
        'key' => 'student.name', 'page' => 0, 'x' => 20, 'y' => 40, 'w' => 80, 'h' => 7,
        'size' => 11, 'align' => 'left', 'bold' => false, 'exam' => null, 'options' => [],
    ], $over);
});

// ============================================================ the layout

it('creates a layout for some classes and lists layouts by their lowest class', function () {
    $senior = $this->svc->create(['name' => 'Classes VI to IX', 'paper' => 'A3', 'orientation' => 'landscape', 'class_ids' => [$this->nine->id, $this->six->id], 'print_background' => true], $this->admin);
    $junior = $this->svc->create(['name' => 'Classes I to V', 'class_ids' => [$this->five->id, $this->one->id]], $this->admin);
    $empty = $this->svc->create(['name' => 'Draft'], $this->admin);

    expect($senior->paper)->toBe('A3')
        ->and($senior->orientation)->toBe('landscape')
        ->and($senior->print_background)->toBeTrue()
        ->and($senior->paperMm())->toBe([420, 297])
        ->and($senior->classes->pluck('code')->sort()->values()->all())->toBe(['IX', 'VI'])
        ->and($junior->paper)->toBe('A4')
        ->and($junior->print_background)->toBeFalse()
        ->and($junior->updated_by)->toBe($this->admin->id);

    expect($this->svc->layouts()->pluck('name')->all())->toBe(['Classes I to V', 'Classes VI to IX', 'Draft'])
        ->and($this->svc->layoutFor($this->six)?->id)->toBe($senior->id)
        ->and($this->svc->layoutFor($this->one)?->id)->toBe($junior->id);
});

it('moves a class from the layout that had it, and says so', function () {
    $junior = $this->svc->create(['name' => 'Junior', 'class_ids' => [$this->one->id, $this->five->id]], $this->admin);
    $senior = $this->svc->create(['name' => 'Senior', 'class_ids' => [$this->six->id]], $this->admin);

    expect($this->svc->moved)->toBe([]);

    // Asked before saving - what the screen confirms.
    expect($this->svc->classesElsewhere([$this->five->id, $this->six->id], $senior))
        ->toBe([['class_id' => $this->five->id, 'class' => 'Class V', 'from_id' => $junior->id, 'from' => 'Junior']]);

    $senior = $this->svc->update($senior, ['class_ids' => [$this->five->id, $this->six->id]], $this->admin);

    expect($this->svc->moved)->toBe([['class_id' => $this->five->id, 'class' => 'Class V', 'from_id' => $junior->id, 'from' => 'Junior']])
        ->and($senior->classes->pluck('id')->sort()->values()->all())->toBe([$this->five->id, $this->six->id])
        ->and($junior->fresh()->classes->pluck('id')->all())->toBe([$this->one->id])
        ->and($this->svc->layoutFor($this->five)?->id)->toBe($senior->id);

    // Not sending class_ids keeps them; the name changes.
    $senior = $this->svc->update($senior, ['name' => 'Senior card'], $this->admin);
    expect($senior->name)->toBe('Senior card')
        ->and($senior->classes)->toHaveCount(2)
        ->and($this->svc->moved)->toBe([]);

    // A new layout takes a class too.
    $this->svc->create(['name' => 'Class I only', 'class_ids' => [$this->one->id]], $this->admin);
    expect($this->svc->moved[0]['from'])->toBe('Junior')
        ->and($junior->fresh()->classes)->toHaveCount(0);
});

it('refuses a bad name, paper, orientation or class', function () {
    expect(fn () => $this->svc->create(['name' => '  '], $this->admin))->toThrow(DomainRefusal::class, 'Name the layout')
        ->and(fn () => $this->svc->create(['name' => str_repeat('x', 81)], $this->admin))->toThrow(DomainRefusal::class, 'Name the layout')
        ->and(fn () => $this->svc->create(['name' => 'X', 'paper' => 'A5'], $this->admin))->toThrow(DomainRefusal::class, 'A4, A3 or Letter')
        ->and(fn () => $this->svc->create(['name' => 'X', 'orientation' => 'sideways'], $this->admin))->toThrow(DomainRefusal::class, 'portrait or landscape')
        ->and(fn () => $this->svc->create(['name' => 'X', 'class_ids' => [999999]], $this->admin))->toThrow(DomainRefusal::class, 'classes was not found');

    // Another school's class is not found either.
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $theirs = SchoolClass::query()->withoutGlobalScopes()->create(['school_id' => $other->id, 'code' => 'X', 'name' => 'Class X', 'sequence' => 1]); // scope-exempt: another school's row, on purpose

    expect(fn () => $this->svc->create(['name' => 'X', 'class_ids' => [$theirs->id]], $this->admin))->toThrow(DomainRefusal::class, 'classes was not found')
        ->and(ReportLayout::count())->toBe(0);
});

it('refuses a paper change that would leave a field off the paper', function () {
    $layout = $this->svc->update(($this->layout)(), ['orientation' => 'landscape'], $this->admin);
    // 200 + 60 mm: fits 297 mm across, not 210.
    $layout = $this->svc->saveFields($layout, [($this->field)(['x' => 200, 'w' => 60])], $this->admin);

    expect(fn () => $this->svc->update($layout, ['orientation' => 'portrait'], $this->admin))->toThrow(DomainRefusal::class, 'Student name does not fit on A4 portrait paper')
        ->and($layout->fresh()->orientation)->toBe('landscape')
        // A3 portrait is 297 mm across.
        ->and($this->svc->update($layout->fresh(), ['paper' => 'A3', 'orientation' => 'portrait'], $this->admin)->paperMm())->toBe([297, 420]);
});

it('deletes a layout with its classes and page files', function () {
    $layout = ($this->layout)(2, [$this->six->id]);
    $paths = collect($layout->pages)->pluck('path')->all();

    Storage::disk('local')->assertExists($paths);

    $this->svc->delete($layout);

    Storage::disk('local')->assertMissing($paths);
    expect(ReportLayout::count())->toBe(0)
        ->and($this->svc->layoutFor($this->six))->toBeNull()
        ->and(DB::table('report_layout_classes')->count())->toBe(0);
});

// ================================================================ pages

it('adds pages as PNG on the private disk, with their size, up to four', function () {
    $layout = ($this->layout)(0);
    $layout = $this->svc->addPage($layout, UploadedFile::fake()->image('front.jpg', 1654, 2339), $this->admin);

    $page = $layout->pages[0];
    expect($page['width_px'])->toBe(1654)
        ->and($page['height_px'])->toBe(2339)
        ->and($page['path'])->toStartWith("report-layouts/{$layout->id}/")
        ->and($page['path'])->toEndWith('.png')
        ->and($this->svc->pagePath($layout, 0))->toBe($page['path']);

    // Stored as a PNG, whatever came in.
    expect(getimagesizefromstring(Storage::disk('local')->get($page['path']))[2])->toBe(IMAGETYPE_PNG);

    // A very large scan is brought down to A4 at 300 dpi.
    $layout = $this->svc->addPage($layout, UploadedFile::fake()->image('big.png', 5000, 7000), $this->admin);
    expect($layout->pages[1]['height_px'])->toBe(3508)
        ->and($layout->pages[1]['width_px'])->toBe(2506);

    $layout = $this->svc->addPage($layout, ($this->png)(), $this->admin);
    $layout = $this->svc->addPage($layout, ($this->png)(), $this->admin);

    expect(fn () => $this->svc->addPage($layout, ($this->png)(), $this->admin))->toThrow(DomainRefusal::class, 'at most 4 pages');
});

it('takes a PNG or JPG of at most 10 MB, nothing else', function () {
    $layout = ($this->layout)(0);

    expect(fn () => $this->svc->addPage($layout, UploadedFile::fake()->create('card.pdf', 200, 'application/pdf'), $this->admin))
        ->toThrow(DomainRefusal::class, 'PNG or JPG')
        ->and(fn () => $this->svc->addPage($layout, UploadedFile::fake()->image('card.gif'), $this->admin))
        ->toThrow(DomainRefusal::class, 'PNG or JPG')
        ->and(fn () => $this->svc->addPage($layout, UploadedFile::fake()->image('card.png', 100, 100)->size(10 * 1024 + 1), $this->admin))
        ->toThrow(DomainRefusal::class, 'at most 10 MB')
        ->and(fn () => $this->svc->addPage($layout, UploadedFile::fake()->createWithContent('card.png', "\x89PNG\r\n\x1a\nnot really"), $this->admin))
        ->toThrow(DomainRefusal::class);

    expect($layout->fresh()->pages)->toBe([])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('replaces a page, keeping its fields; removes one, dropping its fields and shifting the rest', function () {
    $layout = ($this->layout)(3);
    [$p0, $p1, $p2] = collect($layout->pages)->pluck('path')->all();

    $layout = $this->svc->saveFields($layout, [
        ($this->field)(['page' => 0]),
        ($this->field)(['key' => 'student.roll', 'page' => 1, 'w' => 20]),
        ($this->field)(['key' => 'student.dob', 'page' => 2, 'w' => 30]),
    ], $this->admin);

    $layout = $this->svc->replacePage($layout, 1, UploadedFile::fake()->image('new.png', 800, 1131), $this->admin);

    expect($layout->pages[1]['width_px'])->toBe(800)
        ->and($layout->pages[1]['path'])->not->toBe($p1)
        ->and(collect($layout->fields)->pluck('key', 'page')->all())->toBe([0 => 'student.name', 1 => 'student.roll', 2 => 'student.dob']);
    Storage::disk('local')->assertMissing($p1);

    $layout = $this->svc->removePage($layout, 1, $this->admin);

    expect(collect($layout->pages)->pluck('path')->all())->toBe([$p0, $p2])
        ->and(collect($layout->fields)->map(fn ($f) => [$f['key'], $f['page']])->all())->toBe([['student.name', 0], ['student.dob', 1]]);

    expect(fn () => $this->svc->removePage($layout, 5))->toThrow(DomainRefusal::class, 'no page 6')
        ->and(fn () => $this->svc->replacePage($layout, 2, ($this->png)(), $this->admin))->toThrow(DomainRefusal::class, 'no page 3');
});

it('moves a page, and its fields with it', function () {
    $layout = ($this->layout)(3);
    [$p0, $p1, $p2] = collect($layout->pages)->pluck('path')->all();

    $layout = $this->svc->saveFields($layout, [
        ($this->field)(['page' => 0]),
        ($this->field)(['key' => 'student.roll', 'page' => 1, 'w' => 20]),
        ($this->field)(['key' => 'student.dob', 'page' => 2, 'w' => 30]),
    ], $this->admin);

    // The last page to the front.
    $layout = $this->svc->movePage($layout, 2, 0);

    expect(collect($layout->pages)->pluck('path')->all())->toBe([$p2, $p0, $p1])
        ->and(collect($layout->fields)->pluck('page', 'key')->all())->toBe(['student.name' => 1, 'student.roll' => 2, 'student.dob' => 0]);

    // And the front one to the end.
    $layout = $this->svc->movePage($layout, 0, 2);
    expect(collect($layout->pages)->pluck('path')->all())->toBe([$p0, $p1, $p2])
        ->and(collect($layout->fields)->pluck('page', 'key')->all())->toBe(['student.name' => 0, 'student.roll' => 1, 'student.dob' => 2]);

    expect(fn () => $this->svc->movePage($layout, 0, 3))->toThrow(DomainRefusal::class, 'no page 4')
        ->and(fn () => $this->svc->movePage($layout, 7, 0))->toThrow(DomainRefusal::class, 'no page 8');
});

// =============================================================== fields

it('saves fields as the contract stores them, giving each an id', function () {
    $kind = app(LookupService::class)->addSchoolValue('subject_kind', 'Life Skills', 'GRADE')->code;
    $layout = ($this->layout)(2);

    $layout = $this->svc->saveFields($layout, [
        ($this->field)(['id' => 'keep-me', 'x' => '20.456', 'bold' => '1', 'align' => 'center']),
        ($this->field)(['key' => 'card.result_date', 'w' => 40, 'options' => ['format' => 'long', 'junk' => 1]]),
        ($this->field)(['key' => 'student.dob', 'w' => 40]),
        ($this->field)(['key' => 'card.text', 'page' => 1, 'options' => ['text' => '  Signature of Principal ']]),
        ($this->field)(['key' => 'exam.marks', 'page' => 1, 'exam' => 2, 'x' => 10, 'w' => 190, 'h' => 80,
            'options' => ['columns' => ['subject', 'parts', 'total', 'grade'], 'row_height' => 7, 'header' => false]]),
        ($this->field)(['key' => 'exam.category', 'page' => 1, 'exam' => '1', 'y' => 130, 'h' => 40, 'options' => ['kind' => $kind, 'columns' => ['subject', 'grade']]]),
        ($this->field)(['key' => 'student.photo', 'x' => 150, 'w' => 30, 'h' => 36]),
        ($this->field)(['key' => 'result.combined', 'page' => 1, 'y' => 200, 'w' => 150, 'h' => 40, 'options' => ['columns' => ['subject', 'theory', 'total'], 'widths' => ['2.5', 1, 1]]]),
    ], $this->admin);

    $f = $layout->fields;

    expect($f)->toHaveCount(8)
        ->and($f[0])->toBe([
            'id' => 'keep-me', 'key' => 'student.name', 'page' => 0, 'x' => 20.46, 'y' => 40, 'w' => 80, 'h' => 7,
            'size' => 11, 'align' => 'center', 'bold' => true, 'exam' => null, 'options' => [],
        ])
        ->and($f[1]['options'])->toBe(['format' => 'long'])
        ->and($f[2]['options'])->toBe(['format' => 'd-m-Y'])
        ->and($f[3]['options'])->toBe(['text' => 'Signature of Principal'])
        ->and($f[4]['exam'])->toBe(2)
        ->and($f[4]['options'])->toBe(['columns' => ['subject', 'parts', 'total', 'grade'], 'row_height' => 7, 'header' => false])
        ->and($f[5]['exam'])->toBe(1)
        ->and($f[5]['options'])->toBe(['columns' => ['subject', 'grade'], 'row_height' => 6, 'header' => true, 'kind' => $kind])
        ->and($f[6]['options'])->toBe([])
        // Optional column widths, one share a column.
        ->and($f[7]['options']['widths'])->toEqual([2.5, 1, 1]);

    foreach (array_slice($f, 1) as $field) {
        expect($field['id'])->toMatch('/^[0-9a-f-]{36}$/');
    }

    // Saving again keeps the ids; an empty list clears the layout.
    $again = $this->svc->saveFields($layout, $layout->fields, $this->admin);
    expect(collect($again->fields)->pluck('id')->all())->toBe(collect($f)->pluck('id')->all())
        ->and($this->svc->saveFields($layout, [], $this->admin)->fields)->toBe([]);
});

it('refuses each wrong field, naming it', function (array $over, string $message) {
    app(LookupService::class)->addSchoolValue('subject_kind', 'Life Skills', 'GRADE');
    $layout = ($this->layout)(1);
    $layout = $this->svc->saveFields($layout, [($this->field)()], $this->admin);

    expect(fn () => $this->svc->saveFields($layout, [($this->field)(['key' => 'student.roll', 'w' => 20]), ($this->field)($over)], $this->admin))
        ->toThrow(DomainRefusal::class, $message);

    // Nothing was saved.
    expect(collect($layout->fresh()->fields)->pluck('key')->all())->toBe(['student.name']);
})->with([
    'unknown key' => [['key' => 'student.shoe_size'], 'Field 2: this is not a value'],
    'no such page' => [['page' => 1], 'Student name: it is on a page the layout does not have.'],
    'negative page' => [['page' => -1], 'on a page the layout does not have'],
    'x below 0' => [['x' => -0.5], 'Student name: it runs off the paper.'],
    'y below 0' => [['y' => -1], 'runs off the paper'],
    'past the right edge' => [['x' => 150, 'w' => 61], 'runs off the paper'],
    'past the bottom' => [['y' => 295, 'h' => 3], 'runs off the paper'],
    'not a number' => [['x' => 'ten'], 'numbers of mm'],
    'too narrow' => [['w' => 2.9], 'at least 3 mm wide'],
    'too low' => [['h' => 2], 'at least 3 mm wide'],
    'size too small' => [['size' => 5.9], '6 to 36 pt'],
    'size too big' => [['size' => 37], '6 to 36 pt'],
    'bad align' => [['align' => 'justify'], 'left, center or right'],
    'bad bold' => [['bold' => 'yes'], 'bold is yes or no'],
    'exam on a non-exam field' => [['exam' => 1], 'Student name: it does not belong to an exam.'],
    'exam field without a slot' => [['key' => 'exam.name', 'exam' => null], 'Exam name: pick which exam'],
    'exam slot 4' => [['key' => 'exam.name', 'exam' => 4], 'pick which exam'],
    'exam slot 0' => [['key' => 'exam.name', 'exam' => 0], 'pick which exam'],
    'label without text' => [['key' => 'card.text', 'options' => ['text' => ' ']], 'Your own text: type its text'],
    'label too long' => [['key' => 'card.text', 'options' => ['text' => str_repeat('a', 201)]], 'up to 200 letters'],
    'table without columns' => [['key' => 'exam.marks', 'exam' => 1, 'h' => 40, 'options' => ['columns' => []]], 'Marks table: pick at least one column.'],
    'column not allowed' => [['key' => 'exam.coscholastic', 'exam' => 1, 'h' => 40, 'options' => ['columns' => ['subject', 'total']]], 'total is not a column'],
    'column twice' => [['key' => 'exam.marks', 'exam' => 1, 'h' => 40, 'options' => ['columns' => ['subject', 'subject']]], 'a column is there twice'],
    'row too short' => [['key' => 'exam.marks', 'exam' => 1, 'h' => 40, 'options' => ['columns' => ['subject'], 'row_height' => 3.9]], '4 to 20 mm'],
    'row too tall' => [['key' => 'exam.marks', 'exam' => 1, 'h' => 40, 'options' => ['columns' => ['subject'], 'row_height' => 21]], '4 to 20 mm'],
    'bad header' => [['key' => 'exam.marks', 'exam' => 1, 'h' => 40, 'options' => ['columns' => ['subject'], 'header' => 'maybe']], 'header row is yes or no'],
    'category without kind' => [['key' => 'exam.category', 'exam' => 1, 'h' => 40, 'options' => ['columns' => ['subject', 'grade']]], 'pick the subject category'],
    'category of no kind' => [['key' => 'exam.category', 'exam' => 1, 'h' => 40, 'options' => ['columns' => ['subject', 'grade'], 'kind' => 'NOPE']], 'pick the subject category'],
    'date format' => [['key' => 'student.dob', 'options' => ['format' => 'Y-m-d']], 'Date of birth: a date prints as'],
    'widths not one a column' => [['key' => 'exam.marks', 'exam' => 1, 'h' => 40, 'options' => ['columns' => ['subject', 'total'], 'widths' => [3]]], 'one width for each column'],
    'width of 0' => [['key' => 'exam.marks', 'exam' => 1, 'h' => 40, 'options' => ['columns' => ['subject', 'total'], 'widths' => [3, 0]]], 'share from 0.1 to 100'],
    'width not a number' => [['key' => 'exam.marks', 'exam' => 1, 'h' => 40, 'options' => ['columns' => ['subject', 'total'], 'widths' => [3, 'wide']]], 'share from 0.1 to 100'],
]);

it('refuses more than 300 fields', function () {
    $layout = ($this->layout)(1);

    expect(fn () => $this->svc->saveFields($layout, array_fill(0, 301, ($this->field)()), $this->admin))
        ->toThrow(DomainRefusal::class, 'at most 300 fields');
});

// ============================================================== samples

it('lists and installs a sample: pages copied, fields kept, sample_key set', function () {
    $dir = storage_path('framework/testing/layout-samples-'.uniqid());
    mkdir($dir.'/report-layouts', 0777, true);

    $img = imagecreatetruecolor(210, 297);
    imagepng($img, $dir.'/report-layouts/tiny-front.png');
    imagejpeg($img, $dir.'/report-layouts/tiny-back.jpg');

    $fields = [
        ['key' => 'student.name', 'page' => 0, 'x' => 20, 'y' => 30, 'w' => 80, 'h' => 7, 'size' => 11, 'align' => 'left', 'bold' => true, 'exam' => null, 'options' => []],
        ['key' => 'exam.marks', 'page' => 1, 'x' => 10, 'y' => 30, 'w' => 190, 'h' => 80, 'size' => 9, 'align' => 'center', 'bold' => false, 'exam' => 1, 'options' => ['columns' => ['subject', 'parts', 'total', 'grade'], 'row_height' => 7, 'header' => true]],
        // A category this school does not have: left out.
        ['key' => 'exam.category', 'page' => 1, 'x' => 10, 'y' => 120, 'w' => 80, 'h' => 30, 'size' => 9, 'align' => 'center', 'bold' => false, 'exam' => 1, 'options' => ['columns' => ['subject', 'grade'], 'kind' => 'NO_SUCH_KIND']],
    ];
    file_put_contents($dir.'/report-layouts.php', '<?php return '.var_export([
        'tiny' => ['name' => 'Tiny card', 'classes' => ['I', 'V', 'XX'], 'paper' => 'A4', 'orientation' => 'portrait', 'pages' => ['tiny-front.png', 'tiny-back.jpg'], 'fields' => $fields],
        'broken' => ['name' => 'Broken', 'classes' => [], 'paper' => 'A4', 'orientation' => 'portrait', 'pages' => ['missing.png'], 'fields' => []],
    ], true).';');

    $svc = $this->svc->samplesFrom($dir.'/report-layouts.php');

    expect(array_keys($svc->samples()))->toBe(['tiny', 'broken'])
        // Class codes resolved to this school's classes; XX is not one.
        ->and($svc->samples()['tiny']['class_ids'])->toBe([$this->one->id, $this->five->id]);

    $layout = $svc->installSample('tiny', [$this->one->id, $this->five->id], $this->admin);

    expect($layout->name)->toBe('Tiny card')
        ->and($layout->sample_key)->toBe('tiny')
        ->and($layout->classes->pluck('id')->sort()->values()->all())->toBe([$this->one->id, $this->five->id])
        ->and($layout->pages)->toHaveCount(2)
        ->and($layout->pages[1]['width_px'])->toBe(210)
        ->and(collect($layout->fields)->pluck('key')->all())->toBe(['student.name', 'exam.marks'])
        ->and($layout->fields[0]['id'])->toMatch('/^[0-9a-f-]{36}$/');

    foreach ($layout->pages as $page) {
        expect(getimagesizefromstring(Storage::disk('local')->get($page['path']))[2])->toBe(IMAGETYPE_PNG);
    }

    // A sample whose page file is missing leaves nothing behind.
    expect(fn () => $svc->installSample('broken', [], $this->admin))->toThrow(DomainRefusal::class, 'missing its page')
        ->and(fn () => $svc->installSample('nope', [], $this->admin))->toThrow(DomainRefusal::class, 'no sample layout')
        ->and(ReportLayout::count())->toBe(1);

    // No samples file: no samples.
    expect($this->svc->samplesFrom($dir.'/none.php')->samples())->toBe([]);

    foreach (['report-layouts/tiny-front.png', 'report-layouts/tiny-back.jpg', 'report-layouts.php'] as $f) {
        unlink($dir.'/'.$f);
    }
    rmdir($dir.'/report-layouts');
    rmdir($dir);
});
