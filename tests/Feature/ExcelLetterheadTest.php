<?php

use App\Livewire\FrontDesk\VisitorReport;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| The school's uploaded print header (Settings → School details) at the top of
| every Excel report - the picture itself, as a drawing over a blank first
| row, with the heading row and its frozen pane moved down below it. Without
| a print header a report is exactly as before.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Sunrise Academy', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->withHeader = function (int $width = 2000, int $height = 300): void {
        $path = 'print-headers/letterhead-'.$width.'x'.$height.'.png';
        Storage::disk('local')->put($path, UploadedFile::fake()->image('letterhead.png', $width, $height)->getContent());
        $this->school->update(['print_header_disk' => 'local', 'print_header_path' => $path]);
        app(SchoolContext::class)->forget();
    };

    $this->book = function (string $file, bool $letterhead): void {
        Sheet::writeBook($file, [
            ['name' => 'Dues', 'headings' => ['Student', 'Class', 'Balance'], 'rows' => [['Riya Sharma', 'V - A', 1500.5], ['Aman Gupta', 'V - B', 0]], 'widths' => [1 => 30]],
            ['name' => 'Summary', 'headings' => ['Item', 'Amount'], 'rows' => [['Total', 1500.5]]],
        ], letterhead: $letterhead);
    };
});

/** Every entry of an .xlsx: name => contents. @return array<string, string> */
function xlsxParts(string $file): array
{
    $zip = new ZipArchive;
    expect($zip->open($file))->toBeTrue();
    $parts = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        $parts[$name] = (string) $zip->getFromName($name);
    }
    $zip->close();

    return $parts;
}

/** Every xml part of the workbook parses - what Excel checks before it calls a file corrupt. */
function expectWellFormed(array $parts): void
{
    foreach ($parts as $name => $xml) {
        if (preg_match('/\.(xml|rels)$/', $name)) {
            $doc = new DOMDocument;
            expect(@$doc->loadXML($xml))->toBeTrue("{$name} is not well-formed");
        }
    }
}

it('puts the uploaded print header above every sheet, the heading row below it', function () {
    ($this->withHeader)();
    $file = tempnam(sys_get_temp_dir(), 'lh').'.xlsx';
    ($this->book)($file, true);
    $parts = xlsxParts($file);

    expectWellFormed($parts);

    // The picture, once, as a PNG.
    expect($parts)->toHaveKey('xl/media/letterhead.png')
        ->and(substr($parts['xl/media/letterhead.png'], 0, 8))->toBe("\x89PNG\r\n\x1a\n")
        ->and($parts['[Content_Types].xml'])->toContain('Extension="png"')->toContain('/xl/drawings/letterhead1.xml')->toContain('/xl/drawings/letterhead2.xml');

    foreach ([1, 2] as $id) {
        $sheet = $parts["xl/worksheets/sheet{$id}.xml"];
        $drawing = $parts["xl/drawings/letterhead{$id}.xml"];

        // Linked from the sheet, in the place the schema wants it (before the comments' drawing).
        expect($parts["xl/worksheets/_rels/sheet{$id}.xml.rels"])->toContain('Id="rIdLetterhead"')->toContain('../drawings/letterhead'.$id.'.xml')
            ->and($parts["xl/drawings/_rels/letterhead{$id}.xml.rels"])->toContain('../media/letterhead.png')
            ->and(strpos($sheet, '<drawing r:id="rIdLetterhead"/>'))->toBeLessThan(strpos($sheet, '<legacyDrawing'))
            ->and(strpos($sheet, '<drawing r:id="rIdLetterhead"/>'))->toBeGreaterThan(strpos($sheet, '</sheetData>'));

        // A tall first row for the picture; the bold heading on row 2, frozen with it.
        expect($sheet)->toMatch('/<sheetData><row r="1" ht="[\d.]+" customHeight="1"\/><row r="2"/')
            ->and($sheet)->toContain('topLeftCell="A3"');

        // Anchored at the top left, its shape kept (2000 x 300).
        preg_match('/<xdr:ext cx="(\d+)" cy="(\d+)"\/>/', $drawing, $ext);
        expect($drawing)->toContain('<xdr:row>0</xdr:row>')
            ->and(round((int) $ext[1] / (int) $ext[2], 1))->toBe(6.7);
    }

    // Read back: a blank line where the picture is, then the heading row and the rows.
    $rows = iterator_to_array(Sheet::rows($file), false);
    expect(Sheet::isBlankRow($rows[0]))->toBeTrue()
        ->and($rows[1])->toBe(['Student', 'Class', 'Balance'])
        ->and($rows[2])->toBe(['Riya Sharma', 'V - A', 1500.5]);

    @unlink($file);
});

it('leaves a report exactly as it was when the school has no print header', function () {
    $plain = tempnam(sys_get_temp_dir(), 'lh').'.xlsx';
    $report = tempnam(sys_get_temp_dir(), 'lh').'.xlsx';
    ($this->book)($plain, false);
    ($this->book)($report, true);

    $a = xlsxParts($plain);
    $b = xlsxParts($report);
    unset($a['docProps/core.xml'], $b['docProps/core.xml']); // the time it was made

    expect($b)->toBe($a)
        ->and(array_keys($b))->not->toContain('xl/media/letterhead.png')
        ->and(iterator_to_array(Sheet::rows($report), false)[0])->toBe(['Student', 'Class', 'Balance']);

    @unlink($plain);
    @unlink($report);
});

it('never puts the picture on a sheet that is not a report', function () {
    ($this->withHeader)();
    $file = tempnam(sys_get_temp_dir(), 'lh').'.xlsx';
    Sheet::write($file, 'Students', ['Name', 'Class'], [['Riya', 'V']], [0]);

    expect(xlsxParts($file))->not->toHaveKey('xl/media/letterhead.png')
        ->and(iterator_to_array(Sheet::rows($file), false)[0])->toBe(['Name *', 'Class']);

    @unlink($file);
});

it('keeps a tall upload from swallowing the sheet', function () {
    ($this->withHeader)(800, 800);
    $file = tempnam(sys_get_temp_dir(), 'lh').'.xlsx';
    ($this->book)($file, true);

    preg_match('/<xdr:ext cx="(\d+)" cy="(\d+)"\/>/', xlsxParts($file)['xl/drawings/letterhead1.xml'], $ext);
    // At most 200 pixels high, still square.
    expect((int) $ext[2])->toBe(200 * 9525)->and((int) $ext[1])->toBe(200 * 9525);

    @unlink($file);
});

it('carries the print header on a real report download', function () {
    ($this->withHeader)();
    $this->actingAs(User::factory()->create(['role_id' => Role::query()->where('code', 'receptionist')->value('id')]));

    $download = Livewire::test(VisitorReport::class)->call('export');
    $file = downloadedWorkbook($download);
    $parts = xlsxParts($file);

    expectWellFormed($parts);
    expect($parts)->toHaveKey('xl/media/letterhead.png')->toHaveKey('xl/drawings/letterhead1.xml')->toHaveKey('xl/drawings/letterhead2.xml');

    $rows = iterator_to_array(Sheet::rows($file), false);
    expect(Sheet::isBlankRow($rows[0]))->toBeTrue()
        ->and($rows[1][0])->toBe('Date');

    @unlink($file);
});
