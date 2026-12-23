<?php

namespace App\Services\SmartClass;

use App\Exceptions\DomainRefusal;
use App\Models\SmartClass\Game;
use App\Services\Chat\ChatFiles;
use App\Support\SmartClass\GameSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Throwable;
use ZipArchive;

/**
 * Smart class game files (docs/design/smart-class-games-plan.md 9): keeping
 * a checked game zip and its cover picture, and finding them again.
 *
 *  - Each game has its own folder on the private disk:
 *    smartclass/games/<random 40>/game.zip - the zip as uploaded, what the
 *    app downloads - and .../files/... - the zip unpacked once at upload,
 *    for the web Preview only. Never in public/.
 *  - The folder is named at random, not by the game's id: the files are
 *    written before the row exists (a disk write cannot roll back). The
 *    folder is the game's file_path's own folder.
 *  - A cover follows the same rules as an E-library cover, kept here so
 *    Games needs nothing of the E-library (JPG, PNG or WebP by its bytes, at
 *    most 2 MB, made smaller and kept as WebP) at
 *    smartclass/games/covers/<year>/<month>/<random>.webp.
 *  - filePath() joins a path asked for by the Preview onto files/ safely:
 *    nothing outside the game's own folder is ever given back.
 *
 * The rules of what a zip may hold are GameZip's.
 */
class GameFiles
{
    /** The private disk (storage/app/private). */
    public const DISK = 'local';

    public const FOLDER = 'smartclass/games';

    public const ZIP_NAME = 'game.zip';

    public const FILES_FOLDER = 'files';

    /** A cover's biggest upload, before it is made smaller (the same as an E-library cover). */
    public const COVER_MAX_BYTES = 2 * 1024 * 1024;

    /** A kept cover's longest side, in pixels. */
    public const COVER_EDGE = 800;

    /** @var list<string> */
    public const COVER_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * The one MIME list a game's files are ever streamed with (plan 9.2a):
     * by extension, never sniffed. A file whose kind is not here is not served.
     *
     * @var array<string, string>
     */
    public const MIMES = [
        'html' => 'text/html; charset=utf-8',
        'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'json' => 'application/json',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
    ];

    public function __construct(
        private readonly GameSettings $settings,
        private readonly GameZip $zip,
        private readonly ImageManager $images,
    ) {}

    /** The biggest game zip that can be uploaded now, in bytes. */
    public function maxBytes(): int
    {
        return $this->settings->maxGameBytes();
    }

    /** "2 MB": the biggest game zip, for the upload box's words. */
    public function maxLabel(): string
    {
        return ChatFiles::sizeLabel($this->maxBytes());
    }

    /**
     * Check an uploaded game zip without keeping it.
     *
     * @return array{entry: string, files: int, bytes: int}
     *
     * @throws DomainRefusal
     */
    public function check(UploadedFile $zip): array
    {
        $name = $zip->getClientOriginalName();

        if (! $zip->isValid()) {
            throw DomainRefusal::forField('files', __('“:name” did not upload. It may be too big for this website. Try again or choose a smaller file.', ['name' => $name]));
        }

        return $this->zip->check((string) $zip->getRealPath(), $name);
    }

    /**
     * The <title> of the zip's start page, or null.
     */
    public function title(UploadedFile $zip, string $entry): ?string
    {
        return $this->zip->title((string) $zip->getRealPath(), $entry);
    }

    /**
     * Check and keep one game zip in a folder of its own, and unpack it into
     * files/ for the Preview.
     *
     * @return array{file_path: string, file_size: int, sha256: string, original_name: string, entry_path: string, file_count: int}
     *
     * @throws DomainRefusal
     */
    public function store(UploadedFile $zip): array
    {
        $checked = $this->check($zip);

        $real = (string) $zip->getRealPath();
        $folder = self::FOLDER.'/'.Str::random(40);
        $path = $folder.'/'.self::ZIP_NAME;
        $disk = Storage::disk(self::DISK);

        $stream = fopen($real, 'rb');
        $disk->writeStream($path, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        try {
            $this->unpack($real, $folder);
        } catch (Throwable $e) {
            $disk->deleteDirectory($folder);

            throw $e;
        }

        return [
            'file_path' => $path,
            'file_size' => (int) $zip->getSize(),
            'sha256' => (string) hash_file('sha256', $real),
            'original_name' => Str::limit(str_replace(['/', '\\', "\0"], '_', $zip->getClientOriginalName()), 200, ''),
            'entry_path' => $checked['entry'],
            'file_count' => $checked['files'],
        ];
    }

    /**
     * Check a cover photo (JPG, PNG or WebP by its bytes, at most 2 MB - the
     * E-library's rules), make it smaller and keep it as WebP.
     *
     * @throws DomainRefusal
     */
    public function storeCover(UploadedFile $cover, string $field = 'cover'): string
    {
        $name = $cover->getClientOriginalName();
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

    /** Where the game's zip is on this server; null when it is gone from disk. */
    public function zipPath(Game $game): ?string
    {
        $disk = Storage::disk(self::DISK);

        return $game->file_path !== '' && $disk->exists($game->file_path) ? $disk->path($game->file_path) : null;
    }

    /**
     * Where one unpacked file of the game is on this server - "index.html",
     * "img/scale.png" - or null when the name is not safe or the file is not
     * there. Never a path outside the game's own files/ folder.
     */
    public function filePath(Game $game, string $relative): ?string
    {
        $relative = ltrim(rawurldecode($relative), '/');

        if (! GameZip::isSafePath($relative) || str_ends_with($relative, '/') || GameZip::isJunk($relative)
            || GameZip::nameProblem($relative) !== null || self::mimeFor($relative) === null) {
            return null;
        }

        $path = self::folderOf($game).'/'.self::FILES_FOLDER.'/'.$relative;
        $disk = Storage::disk(self::DISK);

        if (! $disk->exists($path)) {
            return null;
        }

        $absolute = $disk->path($path);
        $root = realpath($disk->path(self::folderOf($game).'/'.self::FILES_FOLDER));
        $real = realpath($absolute);

        if ($root === false || $real === false || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR) || ! is_file($real)) {
            return null;
        }

        return $real;
    }

    /**
     * The MIME type to stream one of a game's files with - "img/a.png" ->
     * image/png - or null for any other kind (then it is not served). The
     * caller adds X-Content-Type-Options: nosniff.
     */
    public static function mimeFor(string $relative): ?string
    {
        return self::MIMES[strtolower(pathinfo($relative, PATHINFO_EXTENSION))] ?? null;
    }

    /** Where the cover is on this server; null without one, or when it is gone from disk. */
    public function coverPath(Game $game): ?string
    {
        if ($game->cover_path === null || $game->cover_path === '') {
            return null;
        }

        $disk = Storage::disk(self::DISK);

        return $disk->exists($game->cover_path) ? $disk->path($game->cover_path) : null;
    }

    /**
     * Take a stored game's folder (zip and unpacked files) off the disk -
     * only for a folder no row points at: an upload whose save failed, or
     * the old file after Replace file.
     */
    public function forgetStored(string $filePath): void
    {
        if ($filePath === '' || Game::withTrashed()->where('file_path', $filePath)->exists()) {
            return;
        }

        $folder = dirname($filePath);

        // Only ever one game's own folder: smartclass/games/<random>.
        if (preg_match('#^'.preg_quote(self::FOLDER, '#').'/[A-Za-z0-9]{40}$#', $folder) === 1) {
            Storage::disk(self::DISK)->deleteDirectory($folder);
        }
    }

    /** Take a cover off the disk once no game - removed ones included - points at it. */
    public function forgetCoverIfUnused(?string $path): void
    {
        if ($path === null || $path === '' || Game::withTrashed()->where('cover_path', $path)->exists()) {
            return;
        }

        Storage::disk(self::DISK)->delete($path);
    }

    /** The game's own folder: smartclass/games/<random>. */
    public static function folderOf(Game $game): string
    {
        return dirname($game->file_path);
    }

    /**
     * Unpack a checked zip into <folder>/files/, skipping folders and junk.
     * The sizes were checked from the headers (GameZip); here every byte is
     * counted again as it comes out, so a header that lies cannot fill the
     * disk: one file at most its stated size and the zip limit, all files
     * together at most UNPACK_FACTOR x the zip limit.
     */
    private function unpack(string $zipPath, string $folder): void
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw DomainRefusal::forField('files', __('The game zip could not be opened. Try again.'));
        }

        $disk = Storage::disk(self::DISK);
        $max = $this->maxBytes();
        $left = $max * GameZip::UNPACK_FACTOR;

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat === false ? '' : (string) $stat['name'];

                if ($name === '' || str_ends_with($name, '/') || GameZip::isJunk($name)
                    || ! GameZip::isSafePath($name) || GameZip::nameProblem($name) !== null || self::mimeFor($name) === null) {
                    continue;
                }

                $source = $zip->getStream($name);
                $copy = fopen('php://temp', 'w+b');

                if ($source === false || $copy === false) {
                    throw DomainRefusal::forField('files', __('The game zip could not be opened. Try again.'));
                }

                $cap = min((int) $stat['size'], $max, $left);
                $copied = (int) stream_copy_to_stream($source, $copy, $cap + 1);
                fclose($source);

                if ($copied > $cap) {
                    fclose($copy);

                    throw DomainRefusal::forField('files', __('The game zip grows far too big when unzipped. This zip is not safe.'));
                }

                $left -= $copied;
                rewind($copy);
                $disk->writeStream($folder.'/'.self::FILES_FOLDER.'/'.$name, $copy);

                if (is_resource($copy)) {
                    fclose($copy);
                }
            }
        } finally {
            $zip->close();
        }
    }
}
