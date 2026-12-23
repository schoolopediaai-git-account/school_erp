<?php

namespace Tests\Fakes;

use App\Support\Progress\ProgressStream;
use Livewire\Component;

/**
 * Stands in for ProgressStream in a test: keeps every progress message a
 * component would have streamed to the busy cover, instead of sending it.
 *
 *     $progress = RecordingProgressStream::bind();
 *     Livewire::test(SomePage::class)->call('import');
 *     expect($progress->stepsSeen())->toBe([1, 2, 3]);
 */
class RecordingProgressStream extends ProgressStream
{
    /** @var list<array{target: string, message: array<string, mixed>}> */
    public array $sent = [];

    public static function bind(): self
    {
        $fake = new self;
        app()->instance(ProgressStream::class, $fake);

        return $fake;
    }

    public function send(Component $component, array $message): void
    {
        $this->sent[] = ['target' => self::TARGET.':'.$component->getId(), 'message' => $message];
    }

    /** @return list<array<string, mixed>> */
    public function messages(): array
    {
        return array_column($this->sent, 'message');
    }

    /** The step numbers in the order they were reported, each once. */
    public function stepsSeen(): array
    {
        return array_values(array_unique(array_column($this->messages(), 'step')));
    }

    /** Every count line sent, e.g. "2 of 3 rows". */
    public function counts(): array
    {
        return array_values(array_filter(array_column($this->messages(), 'count')));
    }

    public function forget(): void
    {
        $this->sent = [];
    }
}
