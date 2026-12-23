<?php

namespace App\Notifications;

use App\Notifications\Channels\FcmChannel;
use App\Support\Push\Push;
use Illuminate\Notifications\Notification;

/**
 * The one notification any section can send without a class of its own -
 * built by App\Support\Push\Notify, never by hand.
 *
 * The bell (database) always; a push to the phone too when push is on, this
 * person has the app on a phone, and the sender did not ask for bell only.
 * Everything is copied in when it is sent, so the bell still reads as a
 * sentence after the thing it is about has changed.
 *
 * Bell data: kind, icon, accent, title, body, url, plus the sender's data.
 * Push data: route, type (= kind), id, plus the sender's data - every value a
 * string (FCM refuses anything else).
 */
class AppAlert extends Notification
{
    /**
     * @param  array<string, int|string|bool|null>  $data
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $url = null,
        public readonly string $route = '/',
        public readonly ?string $itemId = null,
        public readonly array $data = [],
        public readonly string $icon = 'notice',
        public readonly string $accent = 'amber',
        public readonly bool $push = true,
        // Parent or staff (Support\Push\Audience); null: by kind, then by person.
        public readonly ?string $audience = null,
    ) {}

    /** Who it is for, when the sender said (Notify::forParents / forStaff). */
    public function audience(object $notifiable): ?string
    {
        return $this->audience;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->push && app(Push::class)->reaches($notifiable)
            ? ['database', FcmChannel::class]
            : ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            ...$this->data,
            'kind' => $this->kind,
            'icon' => $this->icon,
            'accent' => $this->accent,
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
        ];
    }

    /** @return array{title: string, body: string, route: string, type: string, id: ?string, extra: array<string, string>} */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => mb_strimwidth($this->body, 0, 140, '…'),
            'route' => $this->route,
            'type' => $this->kind,
            'id' => $this->itemId,
            'extra' => array_map(
                fn ($value) => is_bool($value) ? ($value ? '1' : '0') : (string) $value,
                array_filter($this->data, fn ($value) => $value !== null),
            ),
        ];
    }
}
