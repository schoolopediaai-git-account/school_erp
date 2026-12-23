<?php

namespace App\Http\Resources;

use App\Models\Notice;
use App\Services\NoticeService;
use App\Support\Staff\StaffPhotoUrl;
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
            // What a person reads: "All staff", or for CUSTOM a short summary
            // of the chosen readers ("Class teacher · 2 staff · 3 students").
            // A parent is told how many students, never the other children's
            // names.
            'audience_label' => $this->audienceLabel(! app(NoticeService::class)->readsAsParent($request->user())),
            'is_pinned' => (bool) $this->is_pinned,
            // The one link and the one document a notice may carry - null
            // rather than absent. `attachment` is shaped as homework's is, and
            // its `url` is a signed address that lives for thirty minutes.
            'link_url' => $this->link_url,
            'attachment' => $this->hasAttachment() ? [
                'name' => $this->attachment_name,
                'mime' => $this->attachment_mime,
                'bytes' => (int) $this->attachment_bytes,
                'label' => $this->attachmentLabel(),
                'url' => app(NoticeService::class)->attachmentUrl($this->resource),
            ] : null,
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
                // The sender's photograph for a staff caller; null for a parent (StaffPhotoUrl).
                'by_photo_url' => StaffPhotoUrl::forUser($this->publishedBy, $request->user()),
                'at' => $this->published_at?->toIso8601String(),
            ],
        ];
    }
}
