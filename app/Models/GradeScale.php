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

    /**
     * Either: every grade has its starting percentage, so marks turn into it,
     * and a teacher may also pick it directly (marks-or-grade-plan.md 2a).
     */
    public const BOTH = 'BOTH';

    /** @var list<string> */
    public const KINDS = [self::MARKS, self::DIRECT, self::BOTH];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'for_total' => 'boolean'];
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

    /** Its grades carry percentages, so marks turn into a grade on it. */
    public function convertsMarks(): bool
    {
        return in_array($this->kind, [self::MARKS, self::BOTH], true);
    }

    /** A teacher may pick one of its grades directly. */
    public function givesDirectly(): bool
    {
        return in_array($this->kind, [self::DIRECT, self::BOTH], true);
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

    /** How its grades are given, in words: it follows the bands (a % on every grade or none). */
    public function kindLabel(): string
    {
        return $this->convertsMarks() ? __('From marks or picked') : __('Picked only');
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
