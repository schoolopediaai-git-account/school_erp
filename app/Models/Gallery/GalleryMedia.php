<?php

namespace App\Models\Gallery;

use App\Support\Gallery\YoutubeLink;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One photo of a Gallery post, or its video - YouTube's or an MP4
 * (docs/design/gallery-plan.md 2).
 *
 * A photo is on the public disk (gallery/YYYY/MM/<uuid>.webp, its thumbnail
 * <uuid>_thumb.webp) or, at the same path, on the media server the school
 * uses (`store`; file_url and thumb_url are then its addresses there). A
 * YouTube video is only its id and the pasted link. An MP4 is kept like a
 * photo, its thumbnail a frame of it; an MP4 on another site has no path,
 * only its link in file_url.
 *
 * @property int $id
 * @property int $post_id
 * @property int $sort
 * @property string $type image | youtube | video
 * @property string $store local | r2 | cloudinary: where path and thumb_path are
 * @property ?string $path
 * @property ?string $thumb_path
 * @property ?string $file_url
 * @property ?string $thumb_url
 * @property ?int $width
 * @property ?int $height
 * @property ?string $youtube_id
 * @property ?string $youtube_url
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class GalleryMedia extends Model
{
    public const TYPE_IMAGE = 'image';

    public const TYPE_YOUTUBE = 'youtube';

    /** An MP4: uploaded, or a link to one on another site. */
    public const TYPE_MP4 = 'video';

    public const DISK = 'public';

    protected $connection = 'gallery';

    protected $table = 'gallery_media';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'post_id' => 'integer',
            'sort' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    /** @return BelongsTo<GalleryPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(GalleryPost::class, 'post_id')->withTrashed();
    }

    public function isYoutube(): bool
    {
        return $this->type === self::TYPE_YOUTUBE;
    }

    public function isMp4(): bool
    {
        return $this->type === self::TYPE_MP4;
    }

    /** An MP4 on another site, not uploaded here. */
    public function isLink(): bool
    {
        return $this->isMp4() && $this->path === null;
    }

    /**
     * What goes after /gallery/player/ to play this video in the app; null
     * for a photo. An MP4's carries a token, so the numbers cannot be tried
     * one by one.
     */
    public function playerId(): ?string
    {
        return match (true) {
            $this->isYoutube() => $this->youtube_id,
            $this->isMp4() => 'file/'.$this->id.'/'.$this->playerToken(),
            default => null,
        };
    }

    public function playerToken(): string
    {
        return substr(hash_hmac('sha256', 'gallery-player|'.$this->id, (string) config('app.key')), 0, 32);
    }

    /** The full photo, the MP4, or the YouTube watch link. */
    public function url(): ?string
    {
        if ($this->isYoutube()) {
            return $this->youtube_id !== null ? YoutubeLink::watchUrl($this->youtube_id) : $this->youtube_url;
        }

        return $this->file_url ?? ($this->path !== null ? Storage::disk(self::DISK)->url($this->path) : null);
    }

    /** The small picture: the photo's thumbnail, a frame of an MP4 (may be null), or YouTube's own. */
    public function thumbUrl(): ?string
    {
        if ($this->isYoutube()) {
            return $this->youtube_id !== null ? YoutubeLink::thumbnailUrl($this->youtube_id) : null;
        }

        if ($this->thumb_url !== null) {
            return $this->thumb_url;
        }

        $path = $this->thumb_path ?? ($this->isMp4() ? null : $this->path);

        return $path !== null ? Storage::disk(self::DISK)->url($path) : null;
    }
}
