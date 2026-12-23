<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A student put on a price list for a session (M08-03).
 *
 * The version is named here and never changes. That is the whole of ADR-011 in
 * one foreign key: a fee rise next October cannot reach back and make this
 * student's April receipt reprint at a different number.
 *
 * Written only through FeeLedgerService.
 */
class FeeAssignment extends Model
{
    use BelongsToSchool, BelongsToSession, RecordsActivity;

    /** Matched by scope when the student was admitted or promoted. */
    public const AUTO = 'AUTO';

    /** Somebody overrode the match, and `note` says why. */
    public const MANUAL = 'MANUAL';

    public const ACTIVE = 'ACTIVE';

    public const CANCELLED = 'CANCELLED';

    protected $guarded = [];

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<FeeStructureVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(FeeStructureVersion::class, 'fee_structure_version_id');
    }

    /** @return BelongsTo<FeeGroup, $this> the fee group that put this head on them; null when given on its own */
    public function group(): BelongsTo
    {
        return $this->belongsTo(FeeGroup::class, 'fee_group_id');
    }

    /** @return HasMany<FeeDemand, $this> */
    public function demands(): HasMany
    {
        return $this->hasMany(FeeDemand::class)->orderBy('due_date');
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /** @param Builder<FeeAssignment> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::ACTIVE);
    }
}
