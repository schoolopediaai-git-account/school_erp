<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ElibrarySetting;
use App\Models\School;
use App\Models\SmartClass\Document;
use App\Services\SmartClass\ElibraryFiles;
use App\Support\Context\SchoolContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| E-library files (docs/design/smart-class-elibrary-plan.md 7; E5.1, E5.11):
| a PDF is checked by its bytes - a renamed program is refused - and by the
| size in E-library settings; it is kept on the private disk under
| smartclass/elibrary/<y>/<m>/; the same bytes twice share one copy; the
| page count is read; a cover is a real photo, kept as WebP.
*/

/** A small, real PDF with this many pages; $pad adds bytes, $tag makes the bytes differ. */
function elibraryPdf(int $pages = 2, int $pad = 0, string $tag = ''): string
{
    $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Count {$pages} >> endobj\n";

    for ($i = 0; $i < $pages; $i++) {
        $pdf .= (3 + $i)." 0 obj << /Type /Page /Parent 2 0 R >> endobj\n";
    }

    return $pdf.'%'.$tag.str_repeat('x', $pad)."\n%%EOF\n";
}

function elibraryPdfUpload(string $name = 'Fractions.pdf', int $pages = 2, int $pad = 0, string $tag = ''): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, elibraryPdf($pages, $pad, $tag));
}

function elibraryPng(): UploadedFile
{
    $image = imagecreatetruecolor(40, 60);
    ob_start();
    imagepng($image);

    return UploadedFile::fake()->createWithContent('cover.png', (string) ob_get_clean());
}

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();

    $this->files = app(ElibraryFiles::class);
});

it('keeps a PDF on the private disk under smartclass/elibrary/<year>/<month>/ with its size, sha256 and page count', function () {
    $this->travelTo(now()->setDate(2026, 11, 14));
    $upload = elibraryPdfUpload('Ch 3 Fractions.pdf', pages: 3);

    $stored = $this->files->store($upload);

    expect($stored['file_path'])->toStartWith('smartclass/elibrary/2026/11/')->toEndWith('.pdf')
        ->and($stored['file_size'])->toBe(strlen(elibraryPdf(3)))
        ->and($stored['sha256'])->toBe(hash('sha256', elibraryPdf(3)))
        ->and($stored['page_count'])->toBe(3)
        ->and($stored['original_name'])->toBe('Ch 3 Fractions.pdf');
    Storage::disk('local')->assertExists($stored['file_path']);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('refuses a file that is not a PDF, and a program renamed to .pdf', function (string $name, string $bytes) {
    expect(fn () => $this->files->store(UploadedFile::fake()->createWithContent($name, $bytes)))
        ->toThrow(DomainRefusal::class, 'is not a PDF');

    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'a Word file' => ['notes.docx', "PK\x03\x04".str_repeat('a', 200)],
    'a text file' => ['notes.pdf', 'just some words, not a PDF at all'],
    'a renamed .exe' => ['setup.pdf', "MZ\x90\x00\x03\x00\x00\x00".str_repeat("\x00", 300).'This program cannot be run in DOS mode'],
    'a photo' => ['photo.pdf', "\xFF\xD8\xFF\xE0".str_repeat("\x00", 200)],
]);

it('refuses a PDF above the size in E-library settings', function () {
    ElibrarySetting::current()->forceFill(['max_upload_mb' => 1])->save();

    $big = elibraryPdfUpload('big.pdf', pad: 1024 * 1024 + 10);

    expect(fn () => $this->files->store($big))->toThrow(DomainRefusal::class, 'A PDF can be at most 1 MB');
    expect(Storage::disk('local')->allFiles())->toBe([]);

    // Just under it goes in.
    expect($this->files->store(elibraryPdfUpload('small.pdf', pad: 1000))['file_size'])->toBeLessThan(1024 * 1024);
});

it('refuses an empty file', function () {
    expect(fn () => $this->files->store(UploadedFile::fake()->createWithContent('empty.pdf', '')))
        ->toThrow(DomainRefusal::class);
});

it('keeps the same file uploaded twice only once on disk', function () {
    $first = $this->files->store(elibraryPdfUpload('one.pdf', tag: 'same'));
    Document::factory()->create(['file_path' => $first['file_path'], 'sha256' => $first['sha256'], 'file_size' => $first['file_size']]);

    $second = $this->files->store(elibraryPdfUpload('again.pdf', tag: 'same'));

    expect($second['file_path'])->toBe($first['file_path'])
        ->and($second['original_name'])->toBe('again.pdf')
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1);

    // Different bytes: a copy of their own.
    $other = $this->files->store(elibraryPdfUpload('other.pdf', tag: 'other'));
    expect($other['file_path'])->not->toBe($first['file_path']);
});

it('shares the copy of a removed PDF too, since its file stays on disk', function () {
    $first = $this->files->store(elibraryPdfUpload(tag: 'kept'));
    $doc = Document::factory()->create(['file_path' => $first['file_path'], 'sha256' => $first['sha256'], 'file_size' => $first['file_size']]);
    $doc->delete();

    expect($this->files->store(elibraryPdfUpload(tag: 'kept'))['file_path'])->toBe($first['file_path']);
});

it('reads the page count from the page tree when the pages cannot be counted one by one', function () {
    $path = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($path, "%PDF-1.5\n1 0 obj << /Type /Pages /Count 12 /Kids [] >> endobj\n%%EOF\n");

    expect(ElibraryFiles::pageCount($path))->toBe(12);

    file_put_contents($path, "%PDF-1.5\nno page objects here\n%%EOF\n");
    expect(ElibraryFiles::pageCount($path))->toBeNull();

    unlink($path);
});

it('keeps a cover photo as WebP, and refuses one that is not a photo', function () {
    $path = $this->files->storeCover(elibraryPng());

    expect($path)->toStartWith('smartclass/elibrary/covers/')->toEndWith('.webp');
    Storage::disk('local')->assertExists($path);

    expect(fn () => $this->files->storeCover(UploadedFile::fake()->createWithContent('cover.jpg', 'not a photo')))
        ->toThrow(DomainRefusal::class, 'is not a JPG, PNG or WebP photo');
});

it('finds a PDF and its cover on disk', function () {
    $stored = $this->files->store(elibraryPdfUpload());
    $cover = $this->files->storeCover(elibraryPng());
    $doc = Document::factory()->create([...$stored, 'cover_path' => $cover]);

    expect($this->files->absolutePath($doc))->toBe(Storage::disk('local')->path($stored['file_path']))
        ->and($this->files->coverPath($doc))->toBe(Storage::disk('local')->path($cover));

    $doc->cover_path = null;
    expect($this->files->coverPath($doc))->toBeNull();

    $doc->cover_path = 'smartclass/elibrary/covers/gone.webp';
    expect($this->files->coverPath($doc))->toBeNull();
});
