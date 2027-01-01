<?php

namespace App\Models\Gallery;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A Gallery post (docs/design/gallery-plan.md): photos (one, or a slider of
 * up to 10) or one YouTube video, with an optional caption. Every post goes
 * to everyone; Remove is a soft delete.
 *
 * Lives on the `gallery` connection, its own database. posted_by is the main
 * database's users.id as a plain number - poster() looks the user up there.
 *
 * @property int $id
 * @property string $kind photos | video
 * @property ?string $title the event the post is from, optional
 * @property ?string $caption
 * @property int $posted_by
 * @property Carbon $posted_at
 * @property ?Carbon $show_until the last day it shows; null is Lifetime
 * @property int $position the feed order, highest first (dragged on the Gallery page)
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property ?Carbon $deleted_at
 */
class GalleryPost extends Model
{
    use SoftDeletes;

    public const KIND_PHOTOS = 'photos';

    public const KIND_VIDEO = 'video';

    protected $connection = 'gallery';

    protected $table = 'gallery_posts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'posted_by' => 'integer',
            'posted_at' => 'date',
            'show_until' => 'date',
        ];
    }

    /** @return HasMany<GalleryMedia, $this> in slider order */
    public function media(): HasMany
    {
        return $this->hasMany(GalleryMedia::class, 'post_id')->orderBy('sort')->orderBy('id');
    }

    /** @return HasMany<GallerySave, $this> */
    public function saves(): HasMany
    {
        return $this->hasMany(GallerySave::class, 'post_id');
    }

    /**
     * Posts dated from $from to $to (Y-m-d, both inclusive); either may be
     * empty for an open end.
     *
     * @param  Builder<GalleryPost>  $query
     */
    public function scopeBetweenDates(Builder $query, ?string $from, ?string $to): void
    {
        if ($from !== null && $from !== '') {
            $query->whereDate('posted_at', '>=', $from);
        }

        if ($to !== null && $to !== '') {
            $query->whereDate('posted_at', '<=', $to);
        }
    }

    /**
     * Posts that show today: Lifetime ones, and those whose last day is not over.
     *
     * @param  Builder<GalleryPost>  $query
     */
    public function scopeShowing(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('show_until')->orWhereDate('show_until', '>=', now()->toDateString()));
    }

    /** @param  Builder<GalleryPost>  $query */
    public function scopeLifetime(Builder $query): void
    {
        $query->whereNull('show_until');
    }

    /** @param  Builder<GalleryPost>  $query */
    public function scopeEnded(Builder $query): void
    {
        $query->whereDate('show_until', '<', now()->toDateString());
    }

    /** Its last day is over: only who may post still finds it, under Ended. */
    public function isEnded(): bool
    {
        return $this->show_until !== null && $this->show_until->toDateString() < now()->toDateString();
    }

    /** @param  Builder<GalleryPost>  $query */
    /**
     * The feed's order: the order set by dragging on the Gallery page
     * (highest position first). A new post takes the next position, so it
     * starts at the top; date and id only break a tie.
     */
    public function scopeNewestFirst(Builder $query): void
    {
        $query->orderByDesc('position')->orderByDesc('posted_at')->orderByDesc('id');
    }

    public function isVideo(): bool
    {
        return $this->kind === self::KIND_VIDEO;
    }

    /** A slider post: more than one photo. */
    public function isGroup(): bool
    {
        if ($this->kind !== self::KIND_PHOTOS) {
            return false;
        }

        return ($this->relationLoaded('media') ? $this->media->count() : $this->media()->count()) > 1;
    }

    /** Who posted it - from the main database (no relation across the two). */
    public function poster(): ?User
    {
        return User::query()->find($this->posted_by);
    }
}
