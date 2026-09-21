<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One head's amount on one version (M08-02).
 *
 * `instalment_seq` null means the amount is for the year and splits across the
 * plan's instalments; set means the head is charged on that instalment alone -
 * an admission fee on the first, an exam fee on the third.
 */
class FeeStructureLine extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    /** @return BelongsTo<FeeStructureVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(FeeStructureVersion::class, 'fee_structure_version_id');
    }

    /** @return BelongsTo<FeeHead, $this> */
    public function head(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class, 'fee_head_id');
    }

    /** True when the amount is annual and has still to be spread. */
    public function isAnnual(): bool
    {
        return $this->instalment_seq === null;
    }
}
