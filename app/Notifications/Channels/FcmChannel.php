<?php

namespace App\Notifications\Channels;

use App\Models\User;
use App\Support\Push\Audience;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * The phone push for a notification, through Firebase Cloud Messaging.
 *
 * A notification that lists this channel in via() has a toFcm() returning
 * {title, body, route, type, id?, extra?}. This only queues the push
 * (Push::queue); SendPushMessages sends it to every phone the person has the
 * app on, with a notification block (so Android shows it while the app is
 * closed) and {route, type, id} - plus any `extra` keys, e.g. an admit card's
 * exam_id and student_id - as data for the app to open on tap.
 *
 * Its data carries `for` too (parent or staff, Support\Push\Audience).
 *
 * Never throws into the request: the database notification beside it is the
 * record, the push only a nudge.
 */
class FcmChannel
{
    public function __construct(private readonly Push $push) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! method_exists($notification, 'toFcm')) {
            return;
        }

        try {
            /** @var array{title: string, body: string, route: string, type: string, id?: int|string|null, extra?: array<string, int|string>} $push */
            $push = $notification->toFcm($notifiable);

            $this->push->queue([new PushMessage(
                (int) $notifiable->id,
                $push['title'],
                $push['body'],
                $push['route'],
                $push['type'],
                isset($push['id']) ? (string) $push['id'] : null,
                array_map(fn ($value) => (string) $value, $push['extra'] ?? []),
                // The same audience as the bell row beside it.
                Audience::resolve($notifiable, $notification, $this->kindOf($notification, $notifiable, $push['type'])),
            )]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The kind the bell row is written under - what the push's audience is
     * read from, so the two never disagree; the push's type when the
     * notification keeps no kind.
     */
    private function kindOf(Notification $notification, User $notifiable, string $type): string
    {
        $data = match (true) {
            method_exists($notification, 'toDatabase') => $notification->toDatabase($notifiable),
            method_exists($notification, 'toArray') => $notification->toArray($notifiable),
            default => [],
        };

        return is_array($data) && is_string($data['kind'] ?? null) ? $data['kind'] : $type;
    }
}
