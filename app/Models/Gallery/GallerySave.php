<?php

namespace App\Models\Gallery;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A user's save mark on a Gallery post (docs/design/gallery-plan.md 2).
 * Private to that user; one per user and post.
 *
 * user_id is the main database's users.id as a plain number.
 *
 * @property int $id
 * @property int $post_id
 * @property int $user_id
 * @property Carbon $saved_at
 */
class GallerySave extends Model
{
    public $timestamps = false;

    protected $connection = 'gallery';

    protected $table = 'gallery_saves';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'post_id' => 'integer',
            'user_id' => 'integer',
            'saved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GalleryPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(GalleryPost::class, 'post_id');
    }
}
