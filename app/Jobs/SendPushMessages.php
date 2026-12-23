<?php

namespace App\Jobs;

use App\Support\Push\PushMessage;
use App\Support\Push\PushSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Pushes to phones, sent away from the request that caused them (Push::queue).
 *
 * Holds plain arrays, not models: which phones a login has is looked up when
 * the job runs, so a phone signed out in the meantime gets nothing.
 *
 * One try. A batch that half went out and is tried again would send the
 * other half twice - a parent getting the same push twice is worse than one
 * missed nudge, and the notification is in the app's list either way.
 */
class SendPushMessages implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /**
     * @param  list<array{user_id: int, title: string, body: string, route: string, type: string, id: ?string, extra: array<string, string>}>  $messages
     */
    public function __construct(public readonly array $messages) {}

    public function handle(PushSender $sender): void
    {
        // Runs after the response, often for the whole school at once: a
        // closed browser tab or the page's time limit must not stop it.
        ignore_user_abort(true);

        if (function_exists('set_time_limit') && (int) ini_get('max_execution_time') > 0) {
            @set_time_limit(max($this->timeout, 300));
        }

        $sender->send(array_map(fn (array $row) => PushMessage::fromArray($row), $this->messages));
    }
}
