<?php

namespace App\Support\Files;

use Illuminate\Contracts\Support\Arrayable;

/**
 * What UploadHandler stored, and what it started from. The "before" numbers are
 * kept so the saving is auditable rather than asserted.
 *
 * @implements Arrayable<string, mixed>
 */
final readonly class StoredFile implements Arrayable
{
    public function __construct(
        public string $disk,
        public string $path,
        public string $mime,
        public string $extension,
        public int $bytes,
        public string $originalName,
        public int $originalBytes,
        public string $originalMime,
        public ?int $width = null,
        public ?int $height = null,
    ) {}

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }

    /** Fraction saved against the upload, 0.0 - 1.0. */
    public function reduction(): float
    {
        if ($this->originalBytes <= 0) {
            return 0.0;
        }

        return max(0.0, 1 - ($this->bytes / $this->originalBytes));
    }

    public function reductionPercent(): int
    {
        return (int) round($this->reduction() * 100);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'disk' => $this->disk,
            'path' => $this->path,
            'mime' => $this->mime,
            'extension' => $this->extension,
            'bytes' => $this->bytes,
            'original_name' => $this->originalName,
            'original_bytes' => $this->originalBytes,
            'original_mime' => $this->originalMime,
            'width' => $this->width,
            'height' => $this->height,
        ];
    }
}
