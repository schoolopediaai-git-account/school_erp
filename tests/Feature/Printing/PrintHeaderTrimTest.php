<?php

use App\Support\Printing\PrintImage;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;

/*
| The print header prints without its blank margin: the white round it, or
| the see-through part of a PNG (owner, 2026-12-06).
*/

/** A 400 × 200 picture, blank all round, with a black 100 × 40 block in the middle. */
function headerWithMargin(bool $clear): string
{
    $gd = imagecreatetruecolor(400, 200);
    imagesavealpha($gd, true);
    imagealphablending($gd, false);
    imagefill($gd, 0, 0, $clear ? imagecolorallocatealpha($gd, 0, 0, 0, 127) : imagecolorallocate($gd, 255, 255, 255));
    imagefilledrectangle($gd, 150, 80, 249, 119, imagecolorallocate($gd, 0, 0, 0));
    ob_start();
    imagepng($gd);

    return (string) ob_get_clean();
}

beforeEach(function () {
    Storage::fake('local');
});

it('cuts the see-through margin off a PNG, keeping its black lettering', function () {
    Storage::disk('local')->put('h/clear.png', headerWithMargin(true));

    $image = PrintImage::pngBytes('local', 'h/clear.png', 2400, trim: true);

    expect([$image['width'], $image['height']])->toBe([100, 40]);
});

it('cuts the white margin off', function () {
    Storage::disk('local')->put('h/white.png', headerWithMargin(false));

    expect(PrintImage::png('local', 'h/white.png', 2400, trim: true))->toStartWith('data:image/png;base64,')
        ->and(PrintImage::pngBytes('local', 'h/white.png', 2400, trim: true))->toMatchArray(['width' => 100, 'height' => 40]);
});

it('leaves other pictures as they are, and keeps one that is nothing but margin', function () {
    Storage::disk('local')->put('h/white.png', headerWithMargin(false));
    expect(PrintImage::pngBytes('local', 'h/white.png', 2400))->toMatchArray(['width' => 400, 'height' => 200]);

    $blank = app(ImageManager::class)->create(300, 50)->fill('ffffff');
    $kept = PrintImage::prepare($blank, 2400, true);
    expect([$kept->width(), $kept->height()])->toBe([300, 50]);
});
