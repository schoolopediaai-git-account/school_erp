<?php

namespace App\Support\Schedule;

use App\Jobs\RunDailyTask;
use App\Models\ScheduledRun;
use App\Support\Queue\WebQueueRunner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * The daily tasks, started from web requests (docs/design/web-scheduler-plan.md).
 *
 * The live host has FTP and nothing else - no cron to run `schedule:run`. So
 * after a page or an API answer has gone out (RunDailyTasksAfterResponse),
 * this looks for a task whose time has passed today and that has not run
 * today, claims the day's row in scheduled_runs, and puts a RunDailyTask on
 * the queue - where WebQueueRunner, a moment later in the same request, works
 * it inside its own time limits.
 *
 * Cheap on purpose: a 5-minute cache flag means at most one look at the
 * database per five minutes, and a cache lock means two requests at the same
 * moment never both go through the list. The unique (name, ran_on) is the
 * real guard - cron's schedule:run claims the same row - so a task runs once
 * a day whoever gets there first. Days nobody opened a page are not made up:
 * the next request runs each task once, for today.
 */
class WebScheduleRunner
{
    /** Set while the list was looked at recently; nothing is looked at again until it expires. */
    public const CHECKED = 'web-schedule:checked';

    public const CHECK_EVERY_SECONDS = 300;

    public const LOCK = 'web-schedule:dispatch';

    /**
     * A task that started (or was queued) this long ago and never finished
     * counts as finished for the task waiting on it - its request was cut off
     * by the host's time limit - so fees:accrue is not held up all day.
     */
    public const STALE_MINUTES = 60;

    public function __construct(private DailyTasks $tasks) {}

    /**
     * After a request: look at the list at most once per CHECK_EVERY_SECONDS.
     * Returns how many tasks were queued.
     */
    public function tick(): int
    {
        if (! Cache::add(self::CHECKED, true, self::CHECK_EVERY_SECONDS)) {
            return 0;
        }

        // The live server before its update SQL, or a fresh install part way
        // through migrating: nothing to claim against.
        if (! Schema::hasTable('scheduled_runs')) {
            return 0;
        }

        return $this->dispatchDue();
    }

    /** Queue every task that is due now. Returns how many were queued. */
    public function dispatchDue(): int
    {
        $lock = Cache::lock(self::LOCK, 30);

        if (! $lock->get()) {
            return 0;
        }

        $queued = 0;

        try {
            foreach ($this->tasks->all() as $task) {
                if ($this->dispatchIfDue($task)) {
                    $queued++;
                }
            }
        } finally {
            $lock->release();
        }

        return $queued;
    }

    /**
     * Claim today's run of this task and queue it - if its time has passed,
     * it has not been claimed today, and the task it follows has finished.
     * Cron's Schedule entries call this too (routes/console.php).
     */
    public function dispatchIfDue(DailyTask $task): bool
    {
        $now = CarbonImmutable::now(DailyTasks::TIMEZONE);

        if ($now->format('H:i') < $task->time) {
            return false;
        }

        $today = $now->toDateString();

        if ($task->after !== null && ! $this->hasFinished($task->after, $today)) {
            return false;
        }

        $claimed = ScheduledRun::query()->insertOrIgnore([
            'name' => $task->name,
            'ran_on' => $today,
            'status' => ScheduledRun::QUEUED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($claimed !== 1) {
            return false;
        }

        try {
            RunDailyTask::dispatch($task->name, $today)->onQueue($task->queue)->onConnection(WebQueueRunner::connection());
        } catch (Throwable $e) {
            report($e);
            ScheduledRun::query()
                ->where('name', $task->name)
                ->where('ran_on', $today)
                ->where('status', ScheduledRun::QUEUED)
                ->whereNull('started_at')
                ->update([
                    'status' => ScheduledRun::FAILED,
                    'finished_at' => now(),
                    'message' => Str::limit(__('Could not be queued: :reason', ['reason' => $e->getMessage()]), 990),
                    'updated_at' => now(),
                ]);
        }

        return true;
    }

    /** Whether today's run of the named task is over (done, failed, or cut off). */
    public function hasFinished(string $name, string $day): bool
    {
        $run = ScheduledRun::query()->where('name', $name)->where('ran_on', $day)->first();

        if ($run === null) {
            return false;
        }

        if ($run->isFinished()) {
            return true;
        }

        $since = $run->started_at ?? $run->created_at;

        return $since !== null && $since->lt(now()->subMinutes(self::STALE_MINUTES));
    }
}
