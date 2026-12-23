<?php

namespace App\Support\Progress;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * The busy cover for work that runs on the queue after the button press
 * (owner, 2026-11-13): a sheet import saving its rows, a book file being
 * checked, a scanned form being read. The page polls while it runs and each
 * poll renders this message into <x-busy-overlay :background="…">, so the
 * card shows the same steps, count and bar as an action that streams its
 * progress - only built from the database instead of a running request.
 *
 * The message has the shape ProgressTracker sends (steps, step, count,
 * note, percent, finished), with one addition: percent null means the step
 * has nothing to count (the AI reading a form), and the bar moves without a
 * number.
 *
 * A run whose row has not changed for STALE_AFTER_MINUTES is not shown: a
 * job lost from the queue must not cover the page for ever. The page's own
 * list still shows it as waiting.
 */
final class BackgroundProgress
{
    public const STALE_AFTER_MINUTES = 10;

    /**
     * @param  list<string|array{label: string, unit?: ?string, weight?: int|float}>  $steps
     * @return array{steps: list<string>, step: int, count: ?string, note: ?string, percent: ?int, finished: bool}
     */
    public static function at(
        array $steps,
        int $step,
        ?int $done = null,
        ?int $total = null,
        ?string $note = null,
        ?string $count = null,
        bool $counted = true,
    ): array {
        $tracker = new ProgressTracker(static function (array $message): void {});
        $tracker->steps($steps);
        $tracker->move($step, $done, $total, $note);

        $message = $tracker->message();

        if ($count !== null) {
            $message['count'] = $count;
        }

        if (! $counted) {
            $message['percent'] = null;
        }

        return $message;
    }

    /** The row has not moved for so long that its job is taken as lost. */
    public static function isStale(Model $record): bool
    {
        $changed = $record->getAttribute('updated_at') ?? $record->getAttribute('created_at');

        return $changed instanceof CarbonInterface
            && $changed->lt(now()->subMinutes(self::STALE_AFTER_MINUTES));
    }
}
