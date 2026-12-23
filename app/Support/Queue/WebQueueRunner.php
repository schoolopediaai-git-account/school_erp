<?php

namespace App\Support\Queue;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The queue, worked from web requests.
 *
 * The school's hosting has no SSH and no worker process - often no cron
 * either. So the application drives its own queue: after a page has been sent
 * to the browser (DrainQueueAfterResponse), and from a page that is waiting on
 * a job (Students -> Import polls), this runs `queue:work` in the same PHP
 * process for a few seconds and stops as soon as nothing is waiting.
 *
 * One at a time: a cache lock means a second request finds the first already
 * working and returns at once. The cron entry in routes/console.php still
 * works where the host has cron; the two share the database queue and never
 * run the same job twice (the queue reserves each job before running it).
 */
class WebQueueRunner
{
    /** The queues worked here, most urgent first. */
    public const QUEUES = ['imports', 'reports', 'default'];

    public const LOCK = 'web-queue-runner';

    /**
     * The connection the background work goes on: always the database queue
     * this runner works, whatever QUEUE_CONNECTION says (owner, 2026-11-25:
     * a live .env with QUEUE_CONNECTION=sync ran a whole 5,436-row import
     * inside the Import click until the host cut it off, and nothing was
     * ever on the queue for the page or the ERP's own cron to carry on).
     * Tests keep their own (sync) connection.
     */
    public static function connection(): ?string
    {
        return app()->runningUnitTests() ? null : 'database';
    }

    /** Seconds kept free for the last job started to finish inside the request's limit. */
    public const JOB_ROOM = 15;

    /**
     * How long the worker may go on starting jobs: $seconds, or less where
     * the request's time limit is fixed and close - the time already used
     * and room for one job (JOB_ROOM) come off it.
     */
    private function secondsLeft(int $seconds): int
    {
        $limit = (int) ini_get('max_execution_time');

        // No limit (command line), or one raised above what is needed.
        if ($limit <= 0 || $limit >= $seconds + 60) {
            return $seconds;
        }

        $used = defined('LARAVEL_START') ? (int) ceil(microtime(true) - LARAVEL_START) : 0;

        return min($seconds, $limit - $used - self::JOB_ROOM);
    }

    /** Whether any job on these queues is ready to run now. */
    public function hasWork(): bool
    {
        $table = (string) config('queue.connections.database.table', 'jobs');
        $now = now()->getTimestamp();
        // A job reserved by a run that died is free again after this long.
        $stale = $now - (int) config('queue.connections.database.retry_after', 90);

        try {
            return DB::table($table)
                ->whereIn('queue', self::QUEUES)
                ->where('available_at', '<=', $now)
                ->where(fn ($q) => $q->whereNull('reserved_at')->orWhere('reserved_at', '<=', $stale))
                ->exists();
        } catch (Throwable) {
            // No jobs table (a fresh install part way through migrating).
            return false;
        }
    }

    /**
     * Work the queue for up to $seconds, if there is work and nobody else is
     * already doing it. True when this call ran the worker.
     */
    public function drain(int $seconds): bool
    {
        if (! $this->hasWork()) {
            return false;
        }

        $lock = Cache::lock(self::LOCK, $seconds + 30);

        if (! $lock->get()) {
            return false;
        }

        try {
            // A job that starts just before the time is up still finishes.
            // Only where there is a limit to stretch (a web request): the
            // command line has none, and setting one there would stop the
            // rest of the process - a test run, a long artisan command -
            // this many seconds later.
            if (function_exists('set_time_limit') && (int) ini_get('max_execution_time') > 0) {
                @set_time_limit($seconds + 60);
            }

            // A host that will not let the limit be raised (owner, 2026-11-25:
            // "Maximum execution time of 30 seconds exceeded" on the live
            // server - its limit is locked): no new job starts unless there is
            // still room for one to finish before the request is cut off.
            $seconds = $this->secondsLeft($seconds);

            if ($seconds < 1) {
                return false;
            }

            Artisan::call('queue:work', [
                'connection' => 'database',
                '--queue' => implode(',', self::QUEUES),
                '--stop-when-empty' => true,
                '--max-time' => $seconds,
                '--tries' => 1,
                // No alarm signal inside a web process.
                '--timeout' => 0,
                '--sleep' => 0,
                // The worker stops once the process passes --memory (128 MB
                // by default) - a guard for a worker that lives for days. This
                // one lives for seconds inside a request that may already hold
                // a good deal, so the allowance counts from what is in use now,
                // or it would stop after a single job.
                '--memory' => (int) ceil(memory_get_usage(true) / 1048576) + 128,
            ]);
        } catch (Throwable $e) {
            report($e);
        } finally {
            $lock->release();
        }

        return true;
    }
}
