<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One "pay monthly instead of quarterly" for one student (owner, 2026-10-13):
 * from which instalment, who did it and why, and when it was put back.
 *
 * The monthly bill lines point here (`fee_demands.fee_instalment_split_id`).
 * Written only through FeeInstalmentSplitService.
 */
class FeeInstalmentSplit extends Model
{
    use BelongsToSchool, BelongsToSession;

    /**
     * `reference_type` on the ledger entries a split posts - the adjustment
     * that moves the quarter's balance off and the charge on each month - so
     * they are told from any other adjustment or charge.
     */
    public const LEDGER_REF = 'instalment_split';

    /** The reason written on those entries. */
    public const REASON = 'Split into monthly instalments';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'from_seq' => 'integer',
            'undone_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return HasMany<FeeDemand, $this> the monthly lines it made */
    public function demands(): HasMany
    {
        return $this->hasMany(FeeDemand::class, 'fee_instalment_split_id');
    }

    /** @return BelongsTo<User, $this> */
    public function splitBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'split_by');
    }

    public function isUndone(): bool
    {
        return $this->undone_at !== null;
    }
}
