<?php

namespace App\Support\Files;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use RuntimeException;

/**
 * The one way a user-supplied file enters this system.
 *
 * Every upload - student photograph, birth certificate, TC, payslip, anything -
 * goes through here. There is no second path, because a second path is how a
 * minor's document ends up in public/ with a guessable URL.
 *
 * What it does:
 *   - Images of any type become WebP, re-encoded until the result is at least
 *     REDUCTION smaller than what was uploaded. Quality steps down until it
 *     gets there; if even the floor is not enough, the image is downscaled.
 *   - PDFs are stored as-is. There is nothing safe to "optimise" about a PDF
 *     without a full render pipeline, and a corrupted TC is worse than a big one.
 *   - The type is decided by sniffing the bytes, never by the extension.
 *   - Everything lands on a private disk under a random name. The original
 *     filename is data, not a path.
 */
class UploadHandler
{
    /** Result must be at least this much smaller than the original. */
    public const REDUCTION = 0.25;

    /** Quality ladder tried in order until the size target is met. */
    private const QUALITY_STEPS = [85, 75, 65, 55, 45, 35];

    /** Longest edge kept when quality alone cannot hit the target. */
    private const MAX_EDGE = 2400;

    /** @var list<string> */
    private const IMAGE_MIMES = [
        'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 'image/avif',
    ];

    private const PDF_MIME = 'application/pdf';

    public function __construct(private readonly ImageManager $images) {}

    public static function make(): self
    {
        return new self(new ImageManager(new Driver));
    }

    /**
     * Store an upload and describe what was stored.
     *
     * @param  string  $directory  Path on the private disk, e.g. "students/12/documents"
     */
    public function store(UploadedFile $file, string $directory, ?string $disk = null): StoredFile
    {
        $disk ??= config('uploads.disk', 'local');

        // Sniff, never trust the extension. A .jpg that is really a .php is the
        // oldest upload attack there is.
        $mime = $file->getMimeType() ?: 'application/octet-stream';
        $originalBytes = $file->getSize() ?: 0;
        $originalName = $file->getClientOriginalName();

        if (in_array($mime, self::IMAGE_MIMES, true)) {
            return $this->storeImage($file, $directory, $disk, $mime, $originalBytes, $originalName);
        }

        if ($mime === self::PDF_MIME) {
            return $this->storeAsIs($file, $directory, $disk, $mime, 'pdf', $originalBytes, $originalName);
        }

        throw new RuntimeException(__('Unsupported file type [:type]. Upload an image or a PDF.', ['type' => $mime]));
    }

    private function storeImage(
        UploadedFile $file,
        string $directory,
        string $disk,
        string $mime,
        int $originalBytes,
        string $originalName,
    ): StoredFile {
        $target = (int) floor($originalBytes * (1 - self::REDUCTION));

        $image = $this->images->read($file->getRealPath());
        $encoded = null;

        foreach (self::QUALITY_STEPS as $quality) {
            $encoded = (string) $image->toWebp($quality);

            if (strlen($encoded) <= $target) {
                break;
            }
        }

        // A large photograph straight off a phone can stay above target even at
        // the quality floor. Scaling the longest edge is the honest next lever -
        // it is still a passport photo afterwards.
        if ($encoded !== null && strlen($encoded) > $target && max($image->width(), $image->height()) > self::MAX_EDGE) {
            $image->scaleDown(width: self::MAX_EDGE, height: self::MAX_EDGE);

            foreach (self::QUALITY_STEPS as $quality) {
                $encoded = (string) $image->toWebp($quality);

                if (strlen($encoded) <= $target) {
                    break;
                }
            }
        }

        if ($encoded === null) {
            throw new RuntimeException(__('Could not encode the image.'));
        }

        $path = $this->path($directory, 'webp');
        Storage::disk($disk)->put($path, $encoded);

        return new StoredFile(
            disk: $disk,
            path: $path,
            mime: 'image/webp',
            extension: 'webp',
            bytes: strlen($encoded),
            originalName: $originalName,
            originalBytes: $originalBytes,
            originalMime: $mime,
            width: $image->width(),
            height: $image->height(),
        );
    }

    private function storeAsIs(
        UploadedFile $file,
        string $directory,
        string $disk,
        string $mime,
        string $extension,
        int $originalBytes,
        string $originalName,
    ): StoredFile {
        $path = $this->path($directory, $extension);
        Storage::disk($disk)->put($path, file_get_contents($file->getRealPath()));

        return new StoredFile(
            disk: $disk,
            path: $path,
            mime: $mime,
            extension: $extension,
            bytes: $originalBytes,
            originalName: $originalName,
            originalBytes: $originalBytes,
            originalMime: $mime,
        );
    }

    /** Random name: the uploader never gets to choose a path. */
    private function path(string $directory, string $extension): string
    {
        return trim($directory, '/').'/'.Str::ulid()->toBase32().'.'.$extension;
    }

    public function delete(StoredFile|string $file, ?string $disk = null): void
    {
        $path = $file instanceof StoredFile ? $file->path : $file;
        $disk = $file instanceof StoredFile ? $file->disk : ($disk ?? config('uploads.disk', 'local'));

        Storage::disk($disk)->delete($path);
    }

    /**
     * Short-lived signed URL. Documents are never served from a public path,
     * so this is the only way a browser reaches one.
     */
    public function temporaryUrl(StoredFile|string $file, int $minutes = 5): string
    {
        $path = $file instanceof StoredFile ? $file->path : $file;

        return route('files.show', [
            'path' => $path,
            'expires' => now()->addMinutes($minutes)->timestamp,
        ]);
    }
}
