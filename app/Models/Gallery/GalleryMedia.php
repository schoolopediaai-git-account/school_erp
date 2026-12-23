<?php

namespace App\Models\Gallery;

use App\Support\Gallery\YoutubeLink;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One photo of a Gallery post, or its YouTube video
 * (docs/design/gallery-plan.md 2).
 *
 * A photo is on the public disk (gallery/YYYY/MM/<uuid>.webp, its thumbnail
 * <uuid>_thumb.webp); a video is only its YouTube id and the pasted link.
 *
 * @property int $id
 * @property int $post_id
 * @property int $sort
 * @property string $type image | youtube
 * @property ?string $path
 * @property ?string $thumb_path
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

    /** The full photo, or the YouTube watch link for a video. */
    public function url(): ?string
    {
        if ($this->isYoutube()) {
            return $this->youtube_id !== null ? YoutubeLink::watchUrl($this->youtube_id) : $this->youtube_url;
        }

        return $this->path !== null ? Storage::disk(self::DISK)->url($this->path) : null;
    }

    /** The small picture: the photo's thumbnail, or YouTube's own for a video. */
    public function thumbUrl(): ?string
    {
        if ($this->isYoutube()) {
            return $this->youtube_id !== null ? YoutubeLink::thumbnailUrl($this->youtube_id) : null;
        }

        $path = $this->thumb_path ?? $this->path;

        return $path !== null ? Storage::disk(self::DISK)->url($path) : null;
    }
}
