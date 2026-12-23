<?php

namespace App\Support\Progress;

use Closure;

/**
 * Where a long action has got to, in steps, and when it is worth telling the
 * browser (owner, 2026-11-12: "progress bar sahi se sync karo").
 *
 * Knows nothing about Livewire: it builds the message and hands it to $send.
 * ReportsProgress on a component sends it down the running request with
 * Livewire's stream(); a test hands it a closure that records.
 *
 * Throttled so a 5,000-row file does not send 5,000 messages: a message goes
 * when the step changes, when the step's count reaches its total, when the
 * whole-number percent moves, or when 250 ms have gone by since the last one
 * and the count or the note has changed. Nothing else is sent.
 *
 * The message (JSON, read by resources/js/busy-overlay.js):
 *   steps    list of the step labels, in order
 *   step     the running step, 1-based
 *   count    "120 of 450 rows" / "1,200 rows", or null
 *   note     a line about the current item, or null
 *   percent  0-100 for the whole action: the steps before this one, plus
 *            the part of this one done (steps weighted by `weight`)
 *   finished true once progressDone() said the work is over
 */
final class ProgressTracker
{
    /** Seconds between two messages that change nothing but the count. */
    public const EVERY = 0.25;

    /** @var list<array{label: string, unit: ?string, weight: float}> */
    private array $steps = [];

    private int $step = 0;

    private ?int $done = null;

    private ?int $total = null;

    private ?string $note = null;

    private ?float $sentAt = null;

    private ?int $sentStep = null;

    private ?int $sentPercent = null;

    private ?string $sentCount = null;

    private ?string $sentNote = null;

    /** @var array<string, mixed>|null */
    private ?array $sent = null;

    /**
     * @param  Closure(array<string, mixed>): void  $send
     * @param  (Closure(): float)|null  $clock  seconds; tests pass their own
     */
    public function __construct(
        private readonly Closure $send,
        private readonly ?Closure $clock = null,
    ) {}

    /**
     * The steps of the action about to run. Each is a label, or
     * ['label' => …, 'unit' => 'rows', 'weight' => 3] - unit is what the
     * count counts, weight how long the step takes beside the others (1).
     * Starts at step 1 and says so.
     *
     * @param  list<string|array{label: string, unit?: ?string, weight?: int|float}>  $steps
     */
    public function steps(array $steps): void
    {
        $this->steps = [];

        foreach ($steps as $step) {
            $step = is_array($step) ? $step : ['label' => $step];
            $this->steps[] = [
                'label' => (string) $step['label'],
                'unit' => isset($step['unit']) ? (string) $step['unit'] : null,
                'weight' => max(0.01, (float) ($step['weight'] ?? 1)),
            ];
        }

        $this->sentStep = null;
        $this->step = 0;
        $this->move(1);
    }

    /** Step $step (1-based) is running; $done of $total of it is done. */
    public function move(int $step, ?int $done = null, ?int $total = null, ?string $note = null): void
    {
        if ($this->steps === []) {
            return;
        }

        $step = max(1, min(count($this->steps), $step));

        if ($step !== $this->step) {
            $this->done = null;
            $this->total = null;
            $this->note = null;
        }

        $this->step = $step;
        $this->done = $done ?? $this->done;
        $this->total = $total ?? $this->total;
        $this->note = $note;

        $message = $this->message(false);
        $now = $this->now();
        $last = $this->total !== null && $this->done !== null && $this->done >= $this->total;

        $worth = $this->sentStep !== $step
            || $last
            || $this->sentPercent !== $message['percent']
            || (($this->sentAt === null || $now - $this->sentAt >= self::EVERY)
                && ($this->sentCount !== $message['count'] || $this->sentNote !== $message['note']));

        // The same message twice says nothing new.
        if ($worth && $message !== $this->sent) {
            $this->send($message, $now);
        }
    }

    /** Every step done: the bar full, every step ticked. Always sent. */
    public function finish(): void
    {
        if ($this->steps === []) {
            return;
        }

        $this->step = count($this->steps);
        $this->send($this->message(true), $this->now());
    }

    /** The running step, 1-based; 0 before steps(). */
    public function current(): int
    {
        return $this->step;
    }

    /** @return array{steps: list<string>, step: int, count: ?string, note: ?string, percent: int, finished: bool} */
    public function message(bool $finished = false): array
    {
        $weights = array_column($this->steps, 'weight');
        $all = array_sum($weights) ?: 1.0;
        $before = array_sum(array_slice($weights, 0, max(0, $this->step - 1)));
        $part = $this->total !== null && $this->total > 0 && $this->done !== null
            ? min(1.0, max(0.0, $this->done / $this->total))
            : 0.0;
        $weight = $weights[$this->step - 1] ?? 0.0;
        $percent = $finished ? 100 : (int) floor(min(99.0, ($before + $weight * $part) / $all * 100));

        return [
            'steps' => array_column($this->steps, 'label'),
            'step' => $this->step,
            'count' => $finished ? null : $this->count(),
            'note' => $finished ? null : $this->note,
            'percent' => $percent,
            'finished' => $finished,
        ];
    }

    private function count(): ?string
    {
        // A step with nothing to count (total 0) shows no count.
        if ($this->done === null || $this->total === 0) {
            return null;
        }

        $unit = $this->steps[$this->step - 1]['unit'] ?? null;

        $text = $this->total === null
            ? __(':done :unit', ['done' => number_format($this->done), 'unit' => $unit ?? ''])
            : __(':done of :total :unit', ['done' => number_format(min($this->done, $this->total)), 'total' => number_format($this->total), 'unit' => $unit ?? '']);

        return trim($text);
    }

    /** @param  array<string, mixed>  $message */
    private function send(array $message, float $now): void
    {
        $this->sentAt = $now;
        $this->sentStep = $message['step'];
        $this->sentPercent = $message['percent'];
        $this->sentCount = $message['count'];
        $this->sentNote = $message['note'];
        $this->sent = $message;

        ($this->send)($message);
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : microtime(true);
    }
}
