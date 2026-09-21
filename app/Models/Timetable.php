<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One version of the school's routine. A draft is worked on; publishing
 * gives it the day it takes effect and archives the one before it, so last
 * term's timetable still reads the way it ran (ADR-011).
 */
class Timetable extends Model
{
    use BelongsToSchool, BelongsToSession, SoftDeletesKeepingKeys;

    public const DRAFT = 'DRAFT';

    public const PUBLISHED = 'PUBLISHED';

    public const ARCHIVED = 'ARCHIVED';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'generated_at' => 'datetime',
            'published_at' => 'datetime',
            'stats' => 'array',
        ];
    }

    /** @return HasMany<TimetableEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(TimetableEntry::class);
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function isPublished(): bool
    {
        return $this->status === self::PUBLISHED;
    }

    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', self::DRAFT);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::PUBLISHED);
    }

    /** What could not be placed, with the reason. */
    public function unplaced(): array
    {
        return $this->stats['unplaced'] ?? [];
    }

    public function placedCount(): int
    {
        return (int) ($this->stats['placed'] ?? 0);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::DRAFT => __('Draft'),
            self::PUBLISHED => __('Running'),
            default => __('Replaced'),
        };
    }
}
