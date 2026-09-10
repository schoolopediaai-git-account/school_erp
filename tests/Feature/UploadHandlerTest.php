<?php

use App\Support\Files\UploadHandler;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
});

/** A JPEG with real detail, so it is not trivially compressible. */
function noisyJpeg(int $w = 1200, int $h = 900, int $quality = 95): UploadedFile
{
    $image = imagecreatetruecolor($w, $h);

    for ($x = 0; $x < $w; $x += 2) {
        for ($y = 0; $y < $h; $y += 2) {
            $colour = imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255));
            imagefilledrectangle($image, $x, $y, $x + 1, $y + 1, $colour);
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'up').'.jpg';
    imagejpeg($image, $path, $quality);
    imagedestroy($image);

    return new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true);
}

it('converts any image to webp', function () {
    $stored = UploadHandler::make()->store(noisyJpeg(), 'students/1/photo');

    expect($stored->mime)->toBe('image/webp')
        ->and($stored->extension)->toBe('webp')
        ->and($stored->path)->toEndWith('.webp');

    Storage::disk('local')->assertExists($stored->path);
});

it('stores an image at least 25% smaller than the upload', function () {
    $upload = noisyJpeg();
    $before = $upload->getSize();

    $stored = UploadHandler::make()->store($upload, 'students/1/photo');

    expect($stored->bytes)->toBeLessThanOrEqual((int) floor($before * 0.75))
        ->and($stored->reduction())->toBeGreaterThanOrEqual(0.25)
        ->and(Storage::disk('local')->size($stored->path))->toBe($stored->bytes);
});

it('keeps a png as webp too', function () {
    $stored = UploadHandler::make()->store(
        UploadedFile::fake()->image('scan.png', 1600, 1200),
        'students/1/documents',
    );

    expect($stored->mime)->toBe('image/webp')
        ->and($stored->originalMime)->toBe('image/png');
});

it('stores a pdf through the same handler, untouched', function () {
    $bytes = "%PDF-1.4\n".str_repeat('payload ', 500)."\n%%EOF";
    $path = tempnam(sys_get_temp_dir(), 'up').'.pdf';
    file_put_contents($path, $bytes);

    $stored = UploadHandler::make()->store(
        new UploadedFile($path, 'tc.pdf', 'application/pdf', null, true),
        'students/1/documents',
    );

    expect($stored->mime)->toBe('application/pdf')
        ->and($stored->extension)->toBe('pdf')
        ->and(Storage::disk('local')->get($stored->path))->toBe($bytes);
});

it('refuses a file type it does not handle', function () {
    $path = tempnam(sys_get_temp_dir(), 'up').'.txt';
    file_put_contents($path, 'not a document');

    UploadHandler::make()->store(
        new UploadedFile($path, 'notes.txt', 'text/plain', null, true),
        'students/1/documents',
    );
})->throws(RuntimeException::class, 'Unsupported file type');

it('never trusts the extension', function () {
    // A JPEG wearing a .pdf name still goes down the image path.
    $upload = noisyJpeg();
    $renamed = new UploadedFile($upload->getRealPath(), 'birth-certificate.pdf', null, null, true);

    $stored = UploadHandler::make()->store($renamed, 'students/1/documents');

    expect($stored->mime)->toBe('image/webp');
});

it('gives every file a random path, not the uploaded name', function () {
    $stored = UploadHandler::make()->store(
        UploadedFile::fake()->image('../../etc/passwd.png', 400, 400),
        'students/1/documents',
    );

    expect($stored->path)->toStartWith('students/1/documents/')
        ->and($stored->path)->not->toContain('passwd')
        ->and($stored->path)->not->toContain('..')
        ->and($stored->originalName)->toContain('passwd.png');
});

it('deletes what it stored', function () {
    $handler = UploadHandler::make();
    $stored = $handler->store(UploadedFile::fake()->image('x.png', 300, 300), 'tmp');

    $handler->delete($stored);

    Storage::disk('local')->assertMissing($stored->path);
});

it('keeps transparency when converting a logo to webp', function () {
    // School crests are usually transparent PNGs, and they sit on the dark
    // sign-in panel. A conversion that flattened alpha would put a white box
    // behind every logo.
    $image = imagecreatetruecolor(400, 400);
    imagesavealpha($image, true);
    imagealphablending($image, false);
    imagefilledrectangle($image, 0, 0, 400, 400, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagefilledellipse($image, 200, 200, 240, 240, imagecolorallocate($image, 159, 97, 4));

    $path = tempnam(sys_get_temp_dir(), 'logo').'.png';
    imagepng($image, $path);
    imagedestroy($image);

    $stored = UploadHandler::make()->store(
        new UploadedFile($path, 'crest.png', 'image/png', null, true),
        'school/logo',
    );

    $decoded = imagecreatefromstring(Storage::disk('local')->get($stored->path));
    $corner = imagecolorat($decoded, 2, 2);
    $alpha = ($corner & 0x7F000000) >> 24;

    expect($stored->mime)->toBe('image/webp')
        // 127 is fully transparent in GD's scale.
        ->and($alpha)->toBeGreaterThan(100);
});
