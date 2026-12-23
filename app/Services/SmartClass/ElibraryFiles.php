<?php

namespace App\Services\SmartClass;

use App\Exceptions\DomainRefusal;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentPage;
use App\Services\Chat\ChatFiles;
use App\Support\SmartClass\ElibrarySettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * E-library files (docs/design/smart-class-elibrary-plan.md 7): checking and
 * keeping the PDFs and their cover pictures, and finding them again.
 *
 * Rules:
 *   - PDF only, checked by what the bytes are, not by the name: the file must
 *     start with "%PDF-" and read as application/pdf. A program renamed to
 *     ".pdf" is refused;
 *   - at most the E-library settings' size (default 20 MB), capped by the
 *     server's own upload limit;
 *   - kept on the private disk at smartclass/elibrary/<year>/<month>/<random>.pdf,
 *     never in public/. The same bytes uploaded again (sha256 and size) share
 *     the copy already on disk;
 *   - the page count is read from the PDF when it can be (null when not);
 *   - a cover is a JPG, PNG or WebP photo, checked by its bytes, made smaller
 *     and kept as WebP at smartclass/elibrary/covers/<year>/<month>/<random>.webp.
 *     Re-drawing it also drops anything hidden inside the picture;
 *   - a flip book's pages (elibrary-flipbook-plan.md 4) are WebP, checked by
 *     their bytes (isWebp), kept at smartclass/elibrary/books/<document id>/
 *     <0001>.webp - written by ElibraryBooks, found again by pagePath().
 *
 * Nothing here knows about a screen; the Manage page, the read screen, the
 * file route and the API all come here.
 */
class ElibraryFiles
{
    /** The private disk (storage/app/private). */
    public const DISK = 'local';

    public const FOLDER = 'smartclass/elibrary';

    /** A cover's biggest upload, before it is made smaller. */
    public const COVER_MAX_BYTES = 2 * 1024 * 1024;

    /** A kept cover's longest side, in pixels. */
    public const COVER_EDGE = 800;

    /** @var list<string> */
    public const COVER_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly ElibrarySettings $settings,
        private readonly ImageManager $images,
    ) {}

    /** The biggest PDF that can be uploaded now, in bytes. */
    public function maxBytes(): int
    {
        return $this->settings->maxUploadBytes();
    }

    /** "20 MB": the biggest PDF, for the upload box's words. */
    public function maxLabel(): string
    {
        return ChatFiles::sizeLabel($this->maxBytes());
    }

    /**
     * Whether one file may be kept as an E-library PDF. Says why not, naming
     * the file.
     *
     * @throws DomainRefusal
     */
    public function check(UploadedFile $pdf, string $field = 'files'): void
    {
        $name = $pdf->getClientOriginalName();

        if (! $pdf->isValid()) {
            throw DomainRefusal::forField($field, __('“:name” did not upload. It may be too big for this website. Try again or choose a smaller file.', ['name' => $name]));
        }

        $size = (int) ($pdf->getSize() ?: 0);

        if ($size <= 0) {
            throw DomainRefusal::forField($field, __('“:name” is empty.', ['name' => $name]));
        }

        if (! self::isPdf((string) $pdf->getRealPath())) {
            throw DomainRefusal::forField($field, __('“:name” is not a PDF. Only PDF files can be uploaded.', ['name' => $name]));
        }

        $max = $this->maxBytes();

        if ($size > $max) {
            throw DomainRefusal::forField($field, __('“:name” is :size. A PDF can be at most :max.', [
                'name' => $name, 'size' => ChatFiles::sizeLabel($size), 'max' => ChatFiles::sizeLabel($max),
            ]));
        }
    }

    /**
     * Check and keep one PDF. The same bytes kept before (by any PDF row,
     * removed ones too) are not written again: the new row points at that copy.
     *
     * @return array{file_path: string, file_size: int, sha256: string, page_count: ?int, original_name: string}
     *
     * @throws DomainRefusal
     */
    public function store(UploadedFile $pdf): array
    {
        $this->check($pdf);

        $real = (string) $pdf->getRealPath();
        $size = (int) $pdf->getSize();
        $sha = (string) hash_file('sha256', $real);
        $name = Str::limit(str_replace(['/', '\\', "\0"], '_', $pdf->getClientOriginalName()), 200, '');

        $same = Document::withTrashed()
            ->where('sha256', $sha)
            ->where('file_size', $size)
            ->orderBy('id')
            ->first();

        if ($same !== null && Storage::disk(self::DISK)->exists($same->file_path)) {
            return [
                'file_path' => $same->file_path,
                'file_size' => $size,
                'sha256' => $sha,
                'page_count' => $same->page_count ?? self::pageCount($real),
                'original_name' => $name,
            ];
        }

        $path = self::FOLDER.'/'.now()->format('Y/m').'/'.Str::random(40).'.pdf';

        $stream = fopen($real, 'rb');
        Storage::disk(self::DISK)->writeStream($path, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        return [
            'file_path' => $path,
            'file_size' => $size,
            'sha256' => $sha,
            'page_count' => self::pageCount($real),
            'original_name' => $name,
        ];
    }

    /**
     * Check a cover photo (JPG, PNG or WebP, by its bytes, at most 2 MB),
     * make it smaller and keep it as WebP. Returns the disk path.
     *
     * @throws DomainRefusal
     */
    public function storeCover(UploadedFile $cover, string $field = 'cover'): string
    {
        $name = $cover->getClientOriginalName();
        // What the bytes are, read here - not what the browser or the name says.
        $real = (string) $cover->getRealPath();
        $mime = $real !== '' && is_file($real) ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file($real) : '';

        if (! $cover->isValid() || ! in_array($mime, self::COVER_MIMES, true)) {
            throw DomainRefusal::forField($field, __('“:name” is not a JPG, PNG or WebP photo.', ['name' => $name]));
        }

        if ((int) $cover->getSize() > self::COVER_MAX_BYTES) {
            throw DomainRefusal::forField($field, __('“:name” is :size. A cover photo can be at most :max.', [
                'name' => $name, 'size' => ChatFiles::sizeLabel((int) $cover->getSize()), 'max' => ChatFiles::sizeLabel(self::COVER_MAX_BYTES),
            ]));
        }

        try {
            $image = $this->images->read($real);
            $image->scaleDown(width: self::COVER_EDGE, height: self::COVER_EDGE);
            $bytes = (string) $image->toWebp(80);
        } catch (Throwable) {
            throw DomainRefusal::forField($field, __('“:name” could not be read as a photo. Try another one.', ['name' => $name]));
        }

        $path = self::FOLDER.'/covers/'.now()->format('Y/m').'/'.Str::random(40).'.webp';
        Storage::disk(self::DISK)->put($path, $bytes);

        return $path;
    }

    /** Where the PDF is on this server, for streaming it. */
    public function absolutePath(Document $document): string
    {
        return Storage::disk(self::DISK)->path((string) $document->file_path);
    }

    /** Where a flip book's page is kept on the private disk: smartclass/elibrary/books/12/0001.webp. */
    public static function bookPagePath(int $documentId, int $pageNo): string
    {
        return self::FOLDER.'/books/'.$documentId.'/'.sprintf('%04d', $pageNo).'.webp';
    }

    /** Where a received book page is on this server; null when not received, or gone from disk. */
    public function pagePath(DocumentPage $page): ?string
    {
        if ($page->path === null || $page->path === '') {
            return null;
        }

        $disk = Storage::disk(self::DISK);

        return $disk->exists($page->path) ? $disk->path($page->path) : null;
    }

    /** Where the cover is on this server; null without one, or when it is gone from disk. */
    public function coverPath(Document $document): ?string
    {
        if ($document->cover_path === null || $document->cover_path === '') {
            return null;
        }

        $disk = Storage::disk(self::DISK);

        return $disk->exists($document->cover_path) ? $disk->path($document->cover_path) : null;
    }

    /**
     * Take a PDF or cover off the disk once no row - removed ones included -
     * points at it any more (after a file or cover was replaced).
     */
    public function forgetIfUnused(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $used = Document::withTrashed()
            ->where(fn ($q) => $q->where('file_path', $path)->orWhere('cover_path', $path))
            ->exists();

        if (! $used) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    /** Whether the bytes are a PDF: the "%PDF-" mark at the start and finfo agreeing. */
    public static function isPdf(string $path): bool
    {
        if ($path === '' || ! is_file($path)) {
            return false;
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        // The mark may follow a few junk bytes; the PDF reference allows 1024.
        $head = (string) fread($handle, 1024);
        fclose($handle);

        if (! str_contains($head, '%PDF-')) {
            return false;
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return in_array($mime, ['application/pdf', 'application/x-pdf'], true);
    }

    /**
     * Whether the bytes are a WebP picture: "RIFF", four size bytes, "WEBP" at
     * the start, and finfo agreeing. A PDF or a photo renamed to ".webp" is not.
     */
    public static function isWebp(string $path): bool
    {
        if ($path === '' || ! is_file($path)) {
            return false;
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $head = (string) fread($handle, 12);
        fclose($handle);

        if (strlen($head) < 12 || substr($head, 0, 4) !== 'RIFF' || substr($head, 8, 4) !== 'WEBP') {
            return false;
        }

        return (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path) === 'image/webp';
    }

    /**
     * The number of pages, read from the PDF's own page objects - or the
     * page tree's /Count when the pages sit in compressed object streams.
     * Null when neither can be read; the PDF still uploads.
     */
    public static function pageCount(string $path): ?int
    {
        $bytes = @file_get_contents($path);

        if ($bytes === false || $bytes === '') {
            return null;
        }

        $pages = preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $bytes);

        if (is_int($pages) && $pages > 0) {
            return $pages;
        }

        if (preg_match_all('#/Count\s+(\d+)#', $bytes, $m) && $m[1] !== []) {
            $count = max(array_map('intval', $m[1]));

            return $count > 0 ? $count : null;
        }

        return null;
    }
}
