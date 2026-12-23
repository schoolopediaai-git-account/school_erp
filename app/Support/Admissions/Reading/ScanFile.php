<?php

namespace App\Support\Admissions\Reading;

/** One file of a scan as the reader receives it: its bytes and their type. */
final readonly class ScanFile
{
    public function __construct(
        public string $mime,
        public string $bytes,
    ) {}

    public function isPdf(): bool
    {
        return $this->mime === 'application/pdf';
    }
}
