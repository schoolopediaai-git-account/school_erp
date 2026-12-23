<?php

namespace App\Support\Queue;

use App\Http\Controllers\QueueTickController;
use App\Models\School;
use Closure;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The ERP's own cron (owner, 2026-11-25: "corn wala erp main hi kardo"), on
 * or off on Settings -> School details - off by default (owner, 2026-12-04).
 *
 * Off: only an import keeps itself going. Once an import's job is queued the
 * site opens its own cron link, and visit after visit follows while an import
 * job waits; when the imports queue is empty the chain stops. Nothing to
 * start or stop by hand. Daily tasks and reports wait for a page or a cron
 * service.
 *
 * On:
 * instead of an online cron service opening the cron link every minute, the
 * server opens its own cron link (QueueTickController) - when a big import
 * starts or is carried on, and again at the end of every visit of the link
 * while the queue still has work. Each visit works the queue for up to 20
 * seconds and then hands on to the next, so the work goes on with every
 * browser closed, and stops by itself when the queue is empty.
 *
 * The request is not waited for: it is sent, and after TIMEOUT seconds this
 * side lets go; the link carries on (it ignores the caller leaving). Where
 * the host does not let the site open itself, nothing breaks - the import page
 * and the cron link still move the queue, as before.
 */
class SelfTick
{
    /** Seconds this side waits before letting go of the request. */
    public const TIMEOUT = 2;

    /** Cache key: a visit is on its way. */
    public const PENDING = 'self-tick:pending';

    /** A visit that never arrived (blocked, lost) stops holding the next one back after this. */
    public const PENDING_FOR = 60;

    /** Cache key: when the cron link last ran, and whether it worked the queue. */
    public const LAST = 'self-tick:last';

    /** The one queue that keeps itself going with the switch off. */
    public const IMPORTS = 'imports';

    /** A kick is already set for the end of this request. */
    private static bool $scheduled = false;

    /**
     * Any work put on the queue the web runner works - every import, every
     * report (owner, 2026-11-25: "har import main work kare"): once the
     * request is over, the site opens its own cron link, so the work starts
     * and goes on with nobody on the page. Once per request.
     */
    public function whenQueued(JobQueued $event): void
    {
        $queue = $event->queue ?? 'default';

        if ($event->connectionName !== 'database' || ! in_array($queue, WebQueueRunner::QUEUES, true)) {
            return;
        }

        // Switched off: an import still starts itself, nothing else does.
        if ($queue !== self::IMPORTS && ! $this->on()) {
            return;
        }

        if (self::$scheduled) {
            return;
        }

        self::$scheduled = true;

        app()->terminating(function () {
            self::$scheduled = false;
            $this->kick();
        });
    }

    /** The visit has arrived: the next kick may send another. */
    public function arrived(): void
    {
        Cache::forget(self::PENDING);
    }

    /** The cron link ran (by the site itself or a cron service), for the status card. */
    public function ran(bool $worked): void
    {
        Cache::put(self::LAST, ['at' => now()->toDateTimeString(), 'worked' => $worked], now()->addDays(7));
    }

    /**
     * The background work as the status card shows it: the switch, the jobs
     * waiting (and since when), the jobs that failed, and the cron link's
     * last run.
     *
     * @return array{on: bool, waiting: int, oldest: ?string, running: int, failed: int, last_at: ?string, last_worked: ?bool}
     */
    public function status(): array
    {
        $jobs = (string) config('queue.connections.database.table', 'jobs');
        $failed = (string) config('queue.failed.table', 'failed_jobs');
        $status = ['on' => $this->on(), 'waiting' => 0, 'oldest' => null, 'running' => 0, 'failed' => 0, 'last_at' => null, 'last_worked' => null];

        try {
            $status['waiting'] = DB::table($jobs)->whereIn('queue', WebQueueRunner::QUEUES)->whereNull('reserved_at')->count();
            $status['running'] = DB::table($jobs)->whereIn('queue', WebQueueRunner::QUEUES)->whereNotNull('reserved_at')->count();
            $oldest = DB::table($jobs)->whereIn('queue', WebQueueRunner::QUEUES)->min('created_at');
            $status['oldest'] = $oldest === null ? null : Carbon::createFromTimestamp((int) $oldest)->toDateTimeString();
            $status['failed'] = DB::table($failed)->count();
        } catch (Throwable) {
            // No queue tables yet: nothing to show.
        }

        $last = Cache::get(self::LAST);
        if (is_array($last)) {
            $status['last_at'] = (string) ($last['at'] ?? '') ?: null;
            $status['last_worked'] = (bool) ($last['worked'] ?? false);
        }

        return $status;
    }

    /**
     * Tests: how the link is opened. Null opens it for real, outside tests;
     * in tests nothing is opened unless a test sets this.
     *
     * @var (Closure(string): void)|null
     */
    public static ?Closure $openUsing = null;

    /**
     * The switch on Settings -> School details ("Background work"). Off until
     * a school turns it on (owner, 2026-12-04); off as well before the column
     * exists (a site updated without its SQL yet).
     */
    public function on(): bool
    {
        try {
            return School::query()->where('self_tick', true)->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Whether an import still has a job on the queue that will run: ready
     * now, held back for a moment (a busy run asks again in a minute), or
     * held by a run the host cut off. A job another request is working right
     * now is left out - when it ends it queues the next step, which kicks.
     */
    public function importWaiting(): bool
    {
        $table = (string) config('queue.connections.database.table', 'jobs');
        $stale = now()->getTimestamp() - (int) config('queue.connections.database.retry_after', 90);

        try {
            return DB::table($table)
                ->where('queue', self::IMPORTS)
                ->where(fn ($q) => $q->whereNull('reserved_at')->orWhere('reserved_at', '<=', $stale))
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Whether the cron link should send the next visit: with the switch on,
     * while any work waits; off, only while an import does.
     */
    public function keepGoing(WebQueueRunner $queue): bool
    {
        return $this->on() ? $queue->hasWork() : $this->importWaiting();
    }

    /**
     * Open the cron link once. Off, only when an import is waiting - or when
     * $force says so (Restart on School details).
     */
    public function kick(bool $force = false): void
    {
        if (! $force && ! $this->on() && ! $this->importWaiting()) {
            return;
        }

        // One visit on its way at a time: the visit clears it as it starts
        // (arrived()), so the chain stays one long, however often it is kicked.
        if (! Cache::add(self::PENDING, 1, self::PENDING_FOR)) {
            return;
        }

        $url = QueueTickController::url();

        if (self::$openUsing !== null) {
            (self::$openUsing)($url);

            return;
        }

        if (app()->runningUnitTests()) {
            return;
        }

        try {
            Http::withoutVerifying()
                ->connectTimeout(self::TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->withHeaders(['Cache-Control' => 'no-store'])
                ->get($url);
        } catch (Throwable) {
            // Timed out (the link is still working - as meant), or the host
            // does not let the site open itself: the page and the cron link
            // move the queue instead.
        }
    }
}
