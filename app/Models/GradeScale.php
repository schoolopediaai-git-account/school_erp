<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A grade scale the school uses (M11-05). Its bands live on dated versions
 * (ADR-011): the one in force on an exam's first day grades that exam, and a
 * version somebody has been graded on is never edited again.
 *
 * Written only through GradeScaleService.
 */
class GradeScale extends Model
{
    use BelongsToSchool, SoftDeletesKeepingKeys;

    /** A percentage is turned into a grade. */
    public const MARKS = 'MARKS';

    /** The teacher chooses the grade. */
    public const DIRECT = 'DIRECT';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return HasMany<GradeScaleVersion, $this> newest first */
    public function versions(): HasMany
    {
        return $this->hasMany(GradeScaleVersion::class)->orderByDesc('effective_from');
    }

    /** @return HasMany<GradeScaleUse, $this> */
    public function uses(): HasMany
    {
        return $this->hasMany(GradeScaleUse::class);
    }

    public function convertsMarks(): bool
    {
        return $this->kind === self::MARKS;
    }

    /** The version in force on a day - the latest that had started by then. */
    public function versionOn(Carbon|string $day): ?GradeScaleVersion
    {
        $day = Carbon::parse($day)->toDateString();

        return ($this->relationLoaded('versions') ? $this->versions : $this->versions()->get())
            ->first(fn (GradeScaleVersion $v) => $v->effective_from->toDateString() <= $day);
    }

    /** The version in force today, or the first one if none has started. */
    public function currentVersion(): ?GradeScaleVersion
    {
        $versions = $this->relationLoaded('versions') ? $this->versions : $this->versions()->get();

        return $this->versionOn(now()) ?? $versions->last();
    }

    public function kindLabel(): string
    {
        return $this->convertsMarks() ? __('Marks → grade') : __('Graded directly');
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
