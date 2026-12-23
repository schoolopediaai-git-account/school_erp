<?php

namespace App\Http\Middleware;

use App\Support\Queue\WebQueueRunner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * After a page has gone to the browser, spend a few seconds on the queue
 * (WebQueueRunner) - so on the live server any page anybody opens moves an
 * import or a report along, and an import finishes even after the person who
 * uploaded it has left the page.
 *
 * Only where the response really has been sent before this runs: PHP-FPM and
 * LiteSpeed close the connection first (fastcgi_finish_request /
 * litespeed_finish_request, which Symfony calls when it sends). Anywhere else
 * - `php artisan serve`, mod_php - the browser would sit waiting for the
 * queue, so nothing happens here and the import page drives the queue itself.
 */
class DrainQueueAfterResponse
{
    /** Seconds of queue work after each page. */
    public const SECONDS = 20;

    /**
     * Tests say whether the response counts as sent; null asks PHP.
     *
     * @var (Closure(): bool)|null
     */
    public static ?Closure $responseSentUsing = null;

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! $this->responseAlreadySent()) {
            return;
        }

        try {
            // The visitor has their page; carry on even if they close the tab.
            ignore_user_abort(true);
            app(WebQueueRunner::class)->drain(self::SECONDS);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function responseAlreadySent(): bool
    {
        if (self::$responseSentUsing !== null) {
            return (bool) (self::$responseSentUsing)();
        }

        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }
}
