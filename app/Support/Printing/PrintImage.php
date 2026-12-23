<?php

namespace App\Support\Printing;

use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Throwable;

/**
 * A stored image as something the PDF renderer can print: a PNG data URI.
 *
 * dompdf cannot read the WebP the app stores photos as, and it cannot fetch
 * a private file by URL - so every image on a printed page (the letterhead,
 * the logo, a student's photo, a scanned signature) comes through here.
 * Anything missing or unreadable is null, and the page prints without it.
 */
final class PrintImage
{
    /**
     * How near to the corners' colour a pixel may be and still be blank
     * margin when $trim is asked for (Intervention's trim tolerance).
     */
    private const TRIM_TOLERANCE = 15;

    /**
     * $trim: the blank margin round the picture - white, or the see-through
     * part of a PNG - is cut off, so only what is drawn prints (the print
     * header, owner 2026-12-06).
     */
    public static function png(?string $disk, ?string $path, int $edge, bool $trim = false): ?string
    {
        if (! $path) {
            return null;
        }

        $storage = Storage::disk($disk ?: 'local');

        if (! $storage->exists($path)) {
            return null;
        }

        try {
            $png = self::prepare(app(ImageManager::class)->read($storage->get($path)), $edge, $trim)->toPng();

            return 'data:image/png;base64,'.base64_encode((string) $png);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The same image as raw PNG bytes with its size in pixels - for a file
     * that embeds the picture itself (the letterhead on an Excel report).
     * Null when missing or unreadable.
     *
     * @return array{png: string, width: int, height: int}|null
     */
    public static function pngBytes(?string $disk, ?string $path, int $edge, bool $trim = false): ?array
    {
        if (! $path) {
            return null;
        }

        $storage = Storage::disk($disk ?: 'local');

        if (! $storage->exists($path)) {
            return null;
        }

        try {
            $image = self::prepare(app(ImageManager::class)->read($storage->get($path)), $edge, $trim);

            return ['png' => (string) $image->toPng(), 'width' => $image->width(), 'height' => $image->height()];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Scaled down to $edge; with $trim, the see-through part is laid on
     * white first (GD's trim reads colour only, so a clear PNG's "black"
     * blank would match its black lettering), then the even margin the
     * corners share is cut away. A picture that is nothing but margin is
     * kept as it was.
     */
    public static function prepare(ImageInterface $image, int $edge, bool $trim = false): ImageInterface
    {
        if ($trim) {
            $image = $image->blendTransparency('ffffff');
            $kept = clone $image;
            $image->trim(self::TRIM_TOLERANCE);
            if ($image->width() <= 1 || $image->height() <= 1) {
                $image = $kept;
            }
        }

        return $image->scaleDown($edge, $edge);
    }
}
