<?php

namespace App\Http\Middleware;

use App\Support\Schedule\WebScheduleRunner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * After a page or an API answer has gone out, queue any daily task whose time
 * has come (WebScheduleRunner) - the live host has no cron, so this is what
 * runs fees:assign, fees:accrue and the morning reminders there.
 *
 * Only queues: the work itself is done by DrainQueueAfterResponse, which is
 * listed after this one so it works the job in the same request. Queueing is
 * a couple of queries at most once per five minutes, so unlike the drain it
 * does not wait for a server that closes the connection first.
 *
 * Off in the test suite (where the queue is sync and every request would
 * bill fees) unless a test switches it on.
 */
class RunDailyTasksAfterResponse
{
    /** Tests switch this on; null means on everywhere but the test suite. */
    public static ?bool $enabled = null;

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! (self::$enabled ?? ! app()->runningUnitTests())) {
            return;
        }

        try {
            app(WebScheduleRunner::class)->tick();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
