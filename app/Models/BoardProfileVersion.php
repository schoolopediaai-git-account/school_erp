<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Support\Exams\BoardRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One board's rules from a day (M01-05, ADR-019). Written only through
 * BoardProfileService; read-only once a result has been made on it.
 */
class BoardProfileVersion extends Model
{
    use BelongsToSchool, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'rules' => 'array',
            'locked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Lookup, $this> */
    public function board(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'board_id');
    }

    /** @return HasMany<Result, $this> */
    public function results(): HasMany
    {
        return $this->hasMany(Result::class);
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /** The rules, as the engine reads them. @return array<string, mixed> */
    public function rulesNormalised(): array
    {
        return BoardRules::normalise($this->rules);
    }

    public function scopeLatestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('effective_from');
    }
}
