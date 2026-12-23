<?php

namespace App\Support\Files;

use App\Exceptions\DomainRefusal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One file attached to a record - a homework's worksheet, a notice's circular.
 *
 * Kept in one place because every record that carries a file carries the same
 * five columns (attachment_disk, _path, _name, _mime, _bytes) and asks the
 * same three things of them: store an upload after sniffing what it really
 * is, say what it is in a short label, and stream it back under the name it
 * was uploaded with. Two copies of the sniffing would be two answers to "is
 * this a Word file", and the second one written would be the one that lets a
 * renamed .exe through.
 *
 * The file is stored as it came - no conversion - on the private uploads
 * disk. It is only ever reached through a short-lived signed address that the
 * owning service hands out; this class never builds a public path.
 */
final class Attachment
{
    /** A PDF or a Word file. */
    public const DOCUMENTS = [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    ];

    /** A photograph - a circular is often a photo of the printed sheet. */
    public const PHOTOS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** A photo or a PDF - a doctor's note, a leave slip. */
    public const PHOTOS_AND_PDF = [...self::PHOTOS, 'application/pdf' => 'pdf'];

    /**
     * The per-type limits (owner, 2026-11-12), the same numbers the browser
     * holds in resources/js/upload-size-guard.js: a photo at most 2 MB, a PDF
     * at most 3 MB. Used by the records that take them - leave notes and
     * leave applications - through storeWithTypeLimits(); other records keep
     * the one limit they pass to store().
     */
    public const PHOTO_MAX_KB = 2048;

    public const PDF_MAX_KB = 3072;

    /** The five columns a record with an attachment carries. */
    public const COLUMNS = ['attachment_disk', 'attachment_path', 'attachment_name', 'attachment_mime', 'attachment_bytes'];

    /**
     * Sniff, check and store an upload.
     *
     * Sniffed, never trusted by its extension. An old .doc sniffs as
     * application/msword, sometimes as a CDF container; a .docx as the OOXML
     * type, sometimes as a plain zip - both accepted only with the matching
     * extension, and only where Word files are allowed at all.
     *
     * @param  array<string, string>  $allowed  mime => extension it is stored under
     * @param  string  $refusal  what to say when the kind is wrong: "Attach a PDF or a Word file."
     * @return array<string, mixed> the attachment_* columns, ready to write
     */
    public function store(UploadedFile $file, string $directory, array $allowed, int $maxKb, string $refusal, string $field = 'attachment'): array
    {
        $mime = $this->sniff($file, $allowed);

        if ($mime === null) {
            throw DomainRefusal::forField($field, $refusal);
        }

        if (($file->getSize() ?: 0) > $maxKb * 1024) {
            throw DomainRefusal::forField($field, self::tooLarge($maxKb));
        }

        $disk = (string) config('uploads.disk', 'local');
        $path = trim($directory, '/').'/'.Str::ulid()->toBase32().'.'.$allowed[$mime];
        Storage::disk($disk)->put($path, (string) file_get_contents($file->getRealPath()));

        return [
            'attachment_disk' => $disk,
            'attachment_path' => $path,
            'attachment_name' => Str::limit($file->getClientOriginalName(), 250, ''),
            'attachment_mime' => $mime,
            'attachment_bytes' => (int) $file->getSize(),
        ];
    }

    /**
     * store(), with the limit decided by what the file is: a photo up to
     * PHOTO_MAX_KB, a PDF up to PDF_MAX_KB. A file over its limit is refused
     * with tooLargeFor()'s sentence, on $field.
     *
     * @param  array<string, string>  $allowed  mime => extension; photos and/or a PDF
     * @return array<string, mixed>
     */
    public function storeWithTypeLimits(UploadedFile $file, string $directory, array $allowed, string $refusal, string $field = 'attachment'): array
    {
        $mime = $this->sniff($file, $allowed);

        if ($mime === null) {
            throw DomainRefusal::forField($field, $refusal);
        }

        $bytes = (int) ($file->getSize() ?: 0);

        if ($bytes > self::maxKbFor($mime) * 1024) {
            throw DomainRefusal::forField($field, self::tooLargeFor($mime, $bytes));
        }

        return $this->store($file, $directory, $allowed, self::maxKbFor($mime), $refusal, $field);
    }

    /** The largest a file of this kind may be, in KB: a photo's limit, else a PDF's. */
    public static function maxKbFor(?string $mime): int
    {
        return self::isPhoto($mime) ? self::PHOTO_MAX_KB : self::PDF_MAX_KB;
    }

    /**
     * "This photo is 3.4 MB. A photo can be at most 2 MB." - the size is
     * rounded up, so a file just over the limit never reads as the limit.
     */
    public static function tooLargeFor(?string $mime, int $bytes): string
    {
        $size = number_format(ceil($bytes / 1048576 * 10) / 10, 1);

        return self::isPhoto($mime)
            ? __('This photo is :size MB. A photo can be at most :max MB.', ['size' => $size, 'max' => self::PHOTO_MAX_KB / 1024])
            : __('This PDF is :size MB. A PDF can be at most :max MB.', ['size' => $size, 'max' => self::PDF_MAX_KB / 1024]);
    }

    /**
     * What a client needs to check a file before sending it, one entry per
     * kind the record takes - the shape the mobile app reads:
     * [{kind: "photo", label: "Photo", types: ["jpg", ...], max_kb: 2048, max_label: "2 MB"}, ...].
     *
     * @param  array<string, string>  $allowed
     * @return list<array{kind: string, label: string, types: list<string>, max_kb: int, max_label: string}>
     */
    public static function limits(array $allowed): array
    {
        $limits = [];
        $types = [];

        foreach (array_intersect_key(self::PHOTOS, $allowed) as $extension) {
            $types[] = $extension;

            // A .jpeg is the same photo as a .jpg; a picker filtering by name needs both.
            if ($extension === 'jpg') {
                $types[] = 'jpeg';
            }
        }

        if ($types !== []) {
            $limits[] = ['kind' => 'photo', 'label' => __('Photo'), 'types' => $types, 'max_kb' => self::PHOTO_MAX_KB, 'max_label' => (self::PHOTO_MAX_KB / 1024).' MB'];
        }

        if (isset($allowed['application/pdf'])) {
            $limits[] = ['kind' => 'pdf', 'label' => __('PDF'), 'types' => ['pdf'], 'max_kb' => self::PDF_MAX_KB, 'max_label' => (self::PDF_MAX_KB / 1024).' MB'];
        }

        return $limits;
    }

    /**
     * The mime an upload is taken as, or null when it is not one allowed.
     *
     * @param  array<string, string>  $allowed
     */
    public function sniff(UploadedFile $file, array $allowed): ?string
    {
        $mime = $file->getMimeType() ?: 'application/octet-stream';
        $extension = Str::lower($file->getClientOriginalExtension());
        $docx = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

        return match (true) {
            isset($allowed[$mime]) => $mime,
            isset($allowed[$docx]) && $extension === 'docx' && $mime === 'application/zip' => $docx,
            isset($allowed['application/msword']) && $extension === 'doc'
                && in_array($mime, ['application/CDFV2', 'application/x-ole-storage', 'application/vnd.ms-office'], true) => 'application/msword',
            default => null,
        };
    }

    /** The five columns emptied - what "Remove file" writes. */
    public static function cleared(): array
    {
        return array_fill_keys(self::COLUMNS, null);
    }

    /** "The file is larger than 10 MB." - the one wording for a file too big. */
    public static function tooLarge(int $maxKb): string
    {
        return __('The file is larger than :size MB.', ['size' => $maxKb / 1024]);
    }

    /**
     * "PDF · 240 KB", "JPG · 1.2 MB". The kind comes from the stored mime,
     * falling back to the name's extension for a mime nobody lists.
     */
    public static function label(?string $mime, ?string $name, int $bytes): string
    {
        $known = self::DOCUMENTS + self::PHOTOS;
        $kind = strtoupper($known[(string) $mime] ?? pathinfo((string) $name, PATHINFO_EXTENSION));
        $size = $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';

        return trim($kind.' · '.$size, ' ·');
    }

    public static function isPhoto(?string $mime): bool
    {
        return isset(self::PHOTOS[(string) $mime]);
    }

    /**
     * Stream the file under the name it was uploaded with; 404 when the row
     * has no file or the file has gone from the disk.
     *
     * $fallback names the download when the original name was lost: "notice"
     * gives "notice.pdf".
     */
    public function download(?string $disk, ?string $path, ?string $name, ?string $mime, string $fallback): StreamedResponse
    {
        abort_unless($disk !== null && $path !== null && Storage::disk($disk)->exists($path), 404);

        return Storage::disk($disk)->download(
            $path,
            $name ?: $fallback.'.'.pathinfo($path, PATHINFO_EXTENSION),
            ['Content-Type' => $mime ?: 'application/octet-stream'],
        );
    }

    /** Delete a file a replace or a remove has left behind - after the row is committed. */
    public function forget(?string $disk, ?string $path): void
    {
        if ($disk !== null && $path !== null) {
            Storage::disk($disk)->delete($path);
        }
    }
}
