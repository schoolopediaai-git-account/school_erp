<?php

namespace App\Support\Admissions\Reading;

/**
 * A reader that answers from a script instead of calling Claude - for tests,
 * which must never reach the real API, and for trying the scan flow on a
 * machine with no key.
 *
 *     app()->instance(AdmissionFormReader::class, new FakeAdmissionFormReader(fields: [...]));
 *
 * `fail` makes it throw instead: ScanReadFailed with the given retryable flag.
 */
class FakeAdmissionFormReader implements AdmissionFormReader
{
    /** @var list<list<ScanFile>> every call's pages, for a test to inspect */
    public array $calls = [];

    /**
     * @param  array<string, array{value: string, confidence: string, note?: string}>  $fields
     */
    public function __construct(
        private array $fields = [],
        private ?string $fail = null,
        private bool $retryable = true,
        private bool $configured = true,
    ) {}

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function read(array $pages): ReadResult
    {
        $this->calls[] = $pages;

        if ($this->fail !== null) {
            throw new ScanReadFailed($this->fail, $this->retryable);
        }

        $fields = array_map(fn (array $f) => $f + ['note' => ''], $this->fields);

        return new ReadResult(
            fields: $fields,
            raw: (string) json_encode(['form_code' => 'ADM-F1', 'fields' => $fields]),
            model: 'fake',
            inputTokens: 1000,
            outputTokens: 200,
            formCode: 'ADM-F1',
        );
    }

    /** Succeed from now on - a test's second attempt. */
    public function recover(): void
    {
        $this->fail = null;
    }
}
