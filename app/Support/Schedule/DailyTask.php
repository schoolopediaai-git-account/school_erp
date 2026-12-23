<?php

namespace App\Support\Schedule;

use Closure;

/**
 * One job the school's server does once a day (DailyTasks).
 *
 * The run closure does the work and may return a one-line note for the
 * Daily tasks table; it throws when the work failed. It is never serialised:
 * the queued RunDailyTask carries only the name and finds the task again.
 *
 * A long task works in steps: its closure takes the cursor of the step
 * before (null the first time) and returns a DailyTaskStep while there is
 * more to do; RunDailyTask queues the next step with it.
 */
final readonly class DailyTask
{
    /**
     * @param  string  $name  Unique key, also the scheduled_runs.name (e.g. "fees:assign").
     * @param  string  $time  "HH:MM", Asia/Kolkata: the task is due from this time each day.
     * @param  string  $label  What the task does, already through __(), for the status table.
     * @param  Closure(?array<string, mixed>): (string|DailyTaskStep|null)  $run  Does the work (or one step of it); returns a note, null, or the next step; throws on failure.
     * @param  string|null  $after  The task that has to have finished today before this one starts.
     * @param  string  $queue  The queue RunDailyTask goes on (one of WebQueueRunner::QUEUES).
     * @param  bool  $waitsForFeeImport  Held back while an old fees import is going on: both write the same students' fee rows.
     */
    public function __construct(
        public string $name,
        public string $time,
        public string $label,
        public Closure $run,
        public ?string $after = null,
        public string $queue = 'default',
        public bool $waitsForFeeImport = false,
    ) {}
}
