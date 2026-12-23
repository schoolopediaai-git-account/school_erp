<?php

namespace App\Models\SmartClass;

use App\Models\Concerns\SoftDeletesKeepingKeys;
use Database\Factories\SmartClass\ChapterFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A chapter of a subject (docs/design/smart-class-elibrary-plan.md 3.3,
 * 6.1). Shared by E-library, Games and Quiz.
 *
 * It hangs on the subject only: a class subject's chapter is in its
 * subject's E-library class; a general subject may have chapters too
 * (optional there).
 *
 * @property int $id
 * @property int $subject_id
 * @property ?string $number
 * @property string $name
 * @property int $sort_order
 * @property bool $is_active
 * @property ?int $created_by
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property ?Carbon $deleted_at
 */
class Chapter extends Model
{
    /** @use HasFactory<ChapterFactory> */
    use HasFactory, SoftDeletesKeepingKeys;

    protected $connection = 'smartclass';

    protected $table = 'sc_chapters';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'created_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return HasMany<Topic, $this> */
    public function topics(): HasMany
    {
        return $this->hasMany(Topic::class);
    }

    /** @return HasMany<Document, $this> every PDF of the chapter: its topics' and the whole-chapter ones */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /** "Ch 3 Fractions", or just the name when it has no number. */
    public function label(): string
    {
        return $this->number !== null && $this->number !== ''
            ? __('Ch :number', ['number' => $this->number]).' '.$this->name
            : $this->name;
    }

    /**
     * @param  Builder<Chapter>  $query
     * @return Builder<Chapter>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<Chapter>  $query
     * @return Builder<Chapter>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
