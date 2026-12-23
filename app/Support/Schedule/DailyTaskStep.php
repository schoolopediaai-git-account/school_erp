<?php

namespace App\Support\Schedule;

/**
 * What a daily task's run closure returns when it has done one step and
 * there is more: RunDailyTask queues the next step with this cursor, and
 * shows the note on the Daily tasks table meanwhile.
 *
 * Owner, 2026-11-26: a task that takes minutes cannot be one job on a host
 * that cuts every request at 30 seconds.
 */
final readonly class DailyTaskStep
{
    /** @param  array<string, mixed>  $cursor  Handed back to the run closure on the next step. */
    public function __construct(
        public array $cursor,
        public ?string $note = null,
    ) {}
}
