<?php

namespace App\Http\Controllers;

use App\Support\Queue\SelfTick;
use App\Support\Queue\WebQueueRunner;
use App\Support\Schedule\WebScheduleRunner;
use Illuminate\Http\Response;
use Throwable;

/**
 * The cron link (owner, 2026-11-18): the school's host gives FTP only - no
 * SSH, no cron - so a free online cron service (cron-job.org and the like)
 * opens /queue/tick/<key> every minute. Each visit starts any daily task whose
 * time has come and works the queue for up to SECONDS - so a big fee payments
 * import, a students import or a report goes on at night with nobody on the
 * website.
 *
 * No sign-in: the key is the proof. It is made from the app's own APP_KEY, so
 * nothing has to be typed into .env, and Settings -> Daily tasks shows the
 * whole link to the admin. A wrong key is a plain 404.
 */
class QueueTickController extends Controller
{
    /** Seconds of queue work per visit - under the host's 30-second limit. */
    public const SECONDS = 20;

    /** The key in the link: the same on every visit, different for every installation. */
    public static function key(): string
    {
        return substr(hash_hmac('sha256', 'queue-tick', (string) config('app.key')), 0, 32);
    }

    /** The whole link, for Settings -> Daily tasks. */
    public static function url(): string
    {
        return route('queue.tick', ['key' => self::key()]);
    }

    public function __invoke(string $key, WebScheduleRunner $schedule, WebQueueRunner $queue, SelfTick $tick): Response
    {
        abort_unless(hash_equals(self::key(), $key), 404);

        // Opened by the site itself (SelfTick), the caller lets go after a
        // couple of seconds: the work goes on regardless.
        ignore_user_abort(true);
        $tick->arrived();

        try {
            $schedule->tick();
        } catch (Throwable $e) {
            report($e);
        }

        $worked = $queue->drain(self::SECONDS);
        $tick->ran($worked);

        // Still work waiting: the next visit, without waiting for a cron
        // service or a page (owner, 2026-11-25). Stops when the queue is
        // empty - with Background work off, as soon as no import waits
        // (owner, 2026-12-04). When a page was working the queue (busy), or
        // the import's next step is held back a moment, a short pause first,
        // so the visits do not follow each other back to back.
        if ($tick->keepGoing($queue)) {
            if (! $worked) {
                sleep(5);
            }

            $tick->kick();
        }

        return response(($worked ? 'worked' : 'idle').' '.now()->format('Y-m-d H:i:s'), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
