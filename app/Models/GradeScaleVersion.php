<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A grade scale as it stood from a date. Locked once a grade has been given
 * on it, so a marksheet printed next year says what it said this year.
 */
class GradeScaleVersion extends Model
{
    use BelongsToSchool, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'locked_at' => 'datetime'];
    }

    /** @return BelongsTo<GradeScale, $this> */
    public function scale(): BelongsTo
    {
        return $this->belongsTo(GradeScale::class, 'grade_scale_id');
    }

    /** @return HasMany<GradeBand, $this> best grade first */
    public function bands(): HasMany
    {
        return $this->hasMany(GradeBand::class)->orderBy('sort_order');
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /**
     * Marks turn into its grades: it has grades and each says the percentage
     * it starts from (a "Marks -> grade" or "Marks or grade" scale).
     */
    public function convertsMarks(): bool
    {
        $bands = $this->relationLoaded('bands') ? $this->bands : $this->bands()->get();

        return $bands->isNotEmpty() && $bands->every(fn (GradeBand $band) => $band->min_percent !== null);
    }

    /**
     * The band a percentage falls in: the highest whose lowest percentage it
     * reaches. Not rounded first - 90.5 is below 91.
     */
    public function bandFor(float $percent): ?GradeBand
    {
        $bands = $this->relationLoaded('bands') ? $this->bands : $this->bands()->get();

        return $bands
            ->filter(fn (GradeBand $band) => $band->min_percent !== null && $percent >= (float) $band->min_percent)
            ->sortByDesc(fn (GradeBand $band) => (float) $band->min_percent)
            ->first();
    }
}
