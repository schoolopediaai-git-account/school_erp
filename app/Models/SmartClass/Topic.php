<?php

namespace App\Models\SmartClass;

use App\Models\Concerns\SoftDeletesKeepingKeys;
use Database\Factories\SmartClass\TopicFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A topic under a chapter (docs/design/smart-class-elibrary-plan.md 6.1).
 * E-library PDFs hang on it now; games and quizzes later, on the same id.
 *
 * @property int $id
 * @property int $chapter_id
 * @property string $name
 * @property int $sort_order
 * @property bool $is_active
 * @property ?int $created_by
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property ?Carbon $deleted_at
 */
class Topic extends Model
{
    /** @use HasFactory<TopicFactory> */
    use HasFactory, SoftDeletesKeepingKeys;

    protected $connection = 'smartclass';

    protected $table = 'sc_topics';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'chapter_id' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'created_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Chapter, $this> */
    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    /** @return HasMany<Document, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * @param  Builder<Topic>  $query
     * @return Builder<Topic>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<Topic>  $query
     * @return Builder<Topic>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
