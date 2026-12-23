<?php

namespace App\Services\SmartClass;

use App\Exceptions\DomainRefusal;
use App\Models\SmartClass\Subject;
use App\Services\Chat\ChatFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use RuntimeException;
use Throwable;

/**
 * Subject logos (docs/design/smart-class-elibrary-plan.md 3.3, E14.1).
 *
 * A subject may have its own logo; without one, it is shown as a flat
 * closed book in the subject's colour (the theme copper when it has none).
 * The book is our own drawing - a few flat rectangles, SHAPES below - used
 * by the web (<x-elibrary.subject-icon>, inline SVG) and drawn by the
 * server as a PNG for the app, so both look the same.
 *
 * Logo rules:
 *   - JPG, PNG or WebP only, checked by what the bytes are (never SVG: an
 *     SVG can carry script); at most 1 MB;
 *   - redrawn to a 256 x 256 WebP, the whole picture kept (contain) on a
 *     see-through background - redrawing also drops anything hidden in it;
 *   - kept on the private disk at smartclass/elibrary/subject-icons/<y>/<m>/.
 *
 * The app's default book is drawn once per colour and kept at
 * smartclass/elibrary/subject-icons/default/.
 */
class SubjectIcons
{
    public const DISK = ElibraryFiles::DISK;

    public const FOLDER = ElibraryFiles::FOLDER.'/subject-icons';

    public const MAX_BYTES = 1024 * 1024;

    /** A kept logo's side, in pixels (square). */
    public const EDGE = 256;

    /** @var list<string> */
    public const MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /** The theme copper and its deep shade (resources/css/app.css), for a subject with no colour. */
    public const COPPER = '#9f6104';

    public const COPPER_DEEP = '#7d4e03';

    /** The book's pages. */
    public const PAPER = '#fff8ec';

    /** The drawing's grid: 64 x 64. */
    public const GRID = 64;

    /**
     * The flat book, on a 64 x 64 grid: [x, y, width, height, paint].
     * Paint: "main" = the subject's colour, "deep" = a darker shade of it,
     * "paper" = the pages. Drawn in this order. Changing it? Bump VERSION so
     * the app's kept PNGs are drawn again.
     *
     * @var list<array{0: int, 1: int, 2: int, 3: int, 4: string}>
     */
    public const SHAPES = [
        [16, 8, 36, 40, 'main'],   // front cover
        [21, 51, 31, 5, 'deep'],   // back board, under the pages
        [21, 46, 29, 5, 'paper'],  // the pages' edge
        [12, 8, 9, 48, 'deep'],    // spine
        [27, 16, 19, 7, 'paper'],  // label on the cover
        [40, 46, 5, 13, 'main'],   // ribbon bookmark
    ];

    /** Bump when SHAPES or the paints change. */
    public const VERSION = 1;

    public function __construct(private readonly ImageManager $images) {}

    /**
     * Check a logo, redraw it as a square WebP and keep it. Returns the disk path.
     *
     * @throws DomainRefusal
     */
    public function store(UploadedFile $logo, string $field = 'logo'): string
    {
        $name = $logo->getClientOriginalName();
        $real = (string) $logo->getRealPath();
        // What the bytes are, read here - not what the browser or the name says.
        $mime = $real !== '' && is_file($real) ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file($real) : '';

        if (! $logo->isValid() || ! in_array($mime, self::MIMES, true)) {
            throw DomainRefusal::forField($field, __('“:name” is not a JPG, PNG or WebP picture.', ['name' => $name]));
        }

        $size = (int) $logo->getSize();

        if ($size > self::MAX_BYTES) {
            throw DomainRefusal::forField($field, __('“:name” is :size. A book logo can be at most :max.', [
                'name' => $name, 'size' => ChatFiles::sizeLabel($size), 'max' => ChatFiles::sizeLabel(self::MAX_BYTES),
            ]));
        }

        try {
            $image = $this->images->read($real);
            $image->contain(self::EDGE, self::EDGE, 'rgba(0, 0, 0, 0)');
            $bytes = (string) $image->toWebp(85);
        } catch (Throwable) {
            throw DomainRefusal::forField($field, __('“:name” could not be read as a picture. Try another one.', ['name' => $name]));
        }

        $path = self::FOLDER.'/'.now()->format('Y/m').'/'.Str::random(40).'.webp';
        Storage::disk(self::DISK)->put($path, $bytes);

        return $path;
    }

    /** The logo on this server; null without one, or when it is gone from disk. */
    public function logoPath(Subject $subject): ?string
    {
        if ($subject->icon_path === null || $subject->icon_path === '') {
            return null;
        }

        $disk = Storage::disk(self::DISK);

        return $disk->exists($subject->icon_path) ? $disk->path($subject->icon_path) : null;
    }

    /** Take a logo off the disk once no subject - removed ones included - points at it. */
    public function forgetIfUnused(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        if (! Subject::withTrashed()->where('icon_path', $path)->exists()) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    /**
     * The picture the app shows for a subject: its logo, or the flat book in
     * its colour (drawn once per colour and kept).
     *
     * @return array{path: string, type: string}
     */
    public function imageFor(Subject $subject): array
    {
        $logo = $this->logoPath($subject);

        if ($logo !== null) {
            return ['path' => $logo, 'type' => 'image/webp'];
        }

        return ['path' => $this->defaultBookPath($subject->colour), 'type' => 'image/png'];
    }

    /** The default book's PNG for a colour, drawn the first time it is asked for. */
    public function defaultBookPath(?string $colour): string
    {
        [$main, $deep] = self::paints($colour);
        $relative = self::FOLDER.'/default/book-v'.self::VERSION.'-'.ltrim($main, '#').'.png';
        $disk = Storage::disk(self::DISK);

        if (! $disk->exists($relative)) {
            $disk->put($relative, self::drawBook($main, $deep));
        }

        return $disk->path($relative);
    }

    /**
     * The main and deep paint for a colour, as #rrggbb: the subject's colour
     * and a darker shade of it, or the theme copper pair.
     *
     * @return array{0: string, 1: string}
     */
    public static function paints(?string $colour): array
    {
        $colour = strtolower(trim((string) $colour));

        if (preg_match('/^#[0-9a-f]{6}$/', $colour) !== 1) {
            return [self::COPPER, self::COPPER_DEEP];
        }

        return [$colour, self::darker($colour, 0.28)];
    }

    /** A colour with some black mixed in ($by 0..1). */
    public static function darker(string $hex, float $by): string
    {
        $rgb = sscanf(ltrim($hex, '#'), '%02x%02x%02x');

        return '#'.implode('', array_map(
            fn ($c) => str_pad(dechex((int) round(((int) $c) * (1 - $by))), 2, '0', STR_PAD_LEFT),
            is_array($rgb) ? $rgb : [0, 0, 0],
        ));
    }

    /** The flat book as PNG bytes, 256 x 256 on a see-through background. */
    public static function drawBook(string $main, string $deep): string
    {
        $edge = self::EDGE;
        $scale = intdiv($edge, self::GRID);
        $image = imagecreatetruecolor($edge, $edge);

        if ($image === false) {
            throw new RuntimeException('Could not start a picture for the subject icon.');
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));

        $paints = ['main' => $main, 'deep' => $deep, 'paper' => self::PAPER];

        foreach (self::SHAPES as [$x, $y, $w, $h, $paint]) {
            $rgb = sscanf(ltrim($paints[$paint], '#'), '%02x%02x%02x');
            [$r, $g, $b] = is_array($rgb) ? array_map('intval', $rgb) : [0, 0, 0];
            imagefilledrectangle($image, $x * $scale, $y * $scale, ($x + $w) * $scale - 1, ($y + $h) * $scale - 1, (int) imagecolorallocate($image, $r, $g, $b));
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
