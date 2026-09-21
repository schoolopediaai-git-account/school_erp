<?php

namespace App\Support\Printing;

use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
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
    public static function png(?string $disk, ?string $path, int $edge): ?string
    {
        if (! $path) {
            return null;
        }

        $storage = Storage::disk($disk ?: 'local');

        if (! $storage->exists($path)) {
            return null;
        }

        try {
            $png = app(ImageManager::class)->read($storage->get($path))->scaleDown($edge, $edge)->toPng();

            return 'data:image/png;base64,'.base64_encode((string) $png);
        } catch (Throwable) {
            return null;
        }
    }
}
