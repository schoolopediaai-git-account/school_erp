<?php

namespace App\Support\Gallery;

use Illuminate\Http\UploadedFile;

/**
 * The MP4 of a Gallery video post, as the form gives it: an uploaded file,
 * or a link to one on another site. The poster (a frame of the video) and
 * the size are read by the browser; the server has no tool for either.
 */
final readonly class Mp4Source
{
    private function __construct(
        public ?UploadedFile $file,
        public ?string $link,
        public ?UploadedFile $poster,
        public ?int $width,
        public ?int $height,
    ) {}

    public static function upload(UploadedFile $file, ?UploadedFile $poster = null, ?int $width = null, ?int $height = null): self
    {
        return new self($file, null, $poster, $width, $height);
    }

    public static function link(string $link, ?UploadedFile $poster = null, ?int $width = null, ?int $height = null): self
    {
        return new self(null, trim($link), $poster, $width, $height);
    }

    /** An https link straight to an .mp4 file, the only kind that plays in a page and in the app. */
    public static function isLink(string $url): bool
    {
        $url = trim($url);
        $parts = parse_url($url);

        return strlen($url) <= 500
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['user'])
            && str_ends_with(strtolower($parts['path'] ?? ''), '.mp4');
    }
}
