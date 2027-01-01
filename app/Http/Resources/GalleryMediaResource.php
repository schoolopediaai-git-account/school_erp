<?php

namespace App\Http\Resources;

use App\Models\Gallery\GalleryMedia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One photo or one video (YouTube or MP4) inside a Gallery post.
 *
 *   - `image`: `url` is the resized photo (longest side 1600px), `thumb_url`
 *     the small square one; `width` / `height` are the resized photo's, so
 *     the app can size the slider before the photo arrives. `youtube_id` and
 *     `youtube_url` are null.
 *   - `youtube`: `youtube_id` is what the in-app player needs, `youtube_url`
 *     the link the school pasted, `thumb_url` YouTube's own picture.
 *
 *   - `video`: an MP4, the school's own or on another site. `url` is the file,
 *     `thumb_url` a frame of it (may be null), `width` / `height` its shape
 *     (may be null).
 *
 * `player_id` is what goes after /gallery/player/ to play either kind of
 * video in the app; null for a photo.
 *
 * Every key is always there (null rather than absent), so the app has one
 * parser for every kind.
 *
 * @mixin GalleryMedia
 */
class GalleryMediaResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'url' => $this->url(),
            'thumb_url' => $this->thumbUrl(),
            'width' => $this->width !== null ? (int) $this->width : null,
            'height' => $this->height !== null ? (int) $this->height : null,
            'youtube_id' => $this->youtube_id,
            'youtube_url' => $this->youtube_url,
            'player_id' => $this->playerId(),
        ];
    }
}
