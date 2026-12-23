<?php

namespace App\Support\Push;

/**
 * One push for one login: the words on the phone's lock screen and where the
 * app opens when it is tapped. Sent to every phone the login has the app on.
 *
 * Plain data, so it travels in a queued job as an array. Every `data` value
 * is a string - FCM refuses anything else.
 */
final class PushMessage
{
    /**
     * @param  array<string, string>  $extra  more data keys, e.g. a date
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $title,
        public readonly string $body,
        public readonly string $route,
        public readonly string $type,
        public readonly ?string $id = null,
        public readonly array $extra = [],
        // Who it is for: the person as a parent or as staff (Audience).
        public readonly string $for = Audience::STAFF,
    ) {}

    /**
     * What the app reads when the notification is tapped.
     *
     * @return array<string, string>
     */
    public function data(): array
    {
        $data = array_map(fn ($value) => (string) $value, $this->extra);
        $data['route'] = $this->route;
        $data['type'] = $this->type;
        $data[Audience::KEY] = Audience::normalise($this->for);

        if ($this->id !== null) {
            $data['id'] = $this->id;
        }

        return $data;
    }

    /** @return array{user_id: int, title: string, body: string, route: string, type: string, id: ?string, extra: array<string, string>, for: string} */
    public function toArray(): array
    {
        return [
            'user_id' => $this->userId,
            'title' => $this->title,
            'body' => $this->body,
            'route' => $this->route,
            'type' => $this->type,
            'id' => $this->id,
            'extra' => $this->extra,
            'for' => $this->for,
        ];
    }

    /** @param  array{user_id: int, title: string, body: string, route: string, type: string, id?: ?string, extra?: array<string, string>, for?: string}  $row */
    public static function fromArray(array $row): self
    {
        return new self(
            (int) $row['user_id'],
            (string) $row['title'],
            (string) $row['body'],
            (string) $row['route'],
            (string) $row['type'],
            isset($row['id']) ? (string) $row['id'] : null,
            $row['extra'] ?? [],
            Audience::normalise($row['for'] ?? null),
        );
    }
}
