<?php

namespace App\Support\Admissions\Reading;

/**
 * What a reader found on a scanned form: per field, the value as written, how
 * sure it is (high / medium / low) and a short note when it could not read
 * something - plus what the call cost and the raw answer, kept for audit.
 */
final readonly class ReadResult
{
    /**
     * @param  array<string, array{value: string, confidence: string, note: string}>  $fields
     */
    public function __construct(
        public array $fields,
        public string $raw,
        public ?string $model = null,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
        public ?string $formCode = null,
    ) {}
}
