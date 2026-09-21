<?php

namespace App\Http\Resources;

use App\Models\Notice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A notice, or an event - which is a notice carrying a date.
 *
 * `event` is null on a plain notice rather than absent, so a client has one
 * branch rather than a key check.
 *
 * @mixin Notice
 */
class NoticeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'title' => $this->title,
            'body' => $this->body,
            'audience' => $this->audience,
            'is_pinned' => (bool) $this->is_pinned,
            'event' => $this->isEvent() ? [
                'on' => $this->event_on->toDateString(),
                'at' => $this->event_time,
                'venue' => $this->venue,
                'label' => $this->whenLabel(),
            ] : null,
            'shows' => [
                'from' => $this->publish_on?->toDateString(),
                'until' => $this->expires_on?->toDateString(),
            ],
            'published' => [
                'by' => $this->publishedBy?->name,
                'at' => $this->published_at?->toIso8601String(),
            ],
        ];
    }
}
