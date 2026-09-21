<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The price list as it stood from a date (M08-02, ADR-011).
 *
 * A version has three lives, and which one it is in is the only thing that
 * decides whether it can be edited:
 *
 *   draft      `published_at` null - charges nobody, safe to throw away
 *   published  resolvable, and demands can be raised on it
 *   locked     `locked_at` set, because a demand was raised - read-only for
 *              good, so a fee increase is a new version and never a rewrite
 *              of the one somebody has already been billed on
 *
 * That third state is what M08-18 tests: publish a new version, regenerate
 * last month's receipt, and the amount must not move.
 */
class FeeStructureVersion extends Model
{
    use BelongsToSchool, BelongsToSession, RecordsActivity, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'published_at' => 'datetime',
            'locked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FeeStructure, $this> */
    public function structure(): BelongsTo
    {
        return $this->belongsTo(FeeStructure::class, 'fee_structure_id');
    }

    /** @return HasMany<FeeStructureLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FeeStructureLine::class);
    }

    /** @return HasMany<FeeStructureScope, $this> */
    public function scopes(): HasMany
    {
        return $this->hasMany(FeeStructureScope::class);
    }

    public function isDraft(): bool
    {
        return $this->published_at === null;
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /** Can its lines and scopes still be changed? */
    public function isEditable(): bool
    {
        return ! $this->isLocked();
    }

    /** @param Builder<FeeStructureVersion> $query */
    public function scopePublished(Builder $query): void
    {
        $query->whereNotNull('published_at');
    }
}
