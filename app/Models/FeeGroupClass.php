<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A class a fee group is for (owner, 2026-10-13). Its students are given the
 * group with one button, and a new admission gets it on admission.
 *
 * Written only through FeeGroupService (and the fee sheet import).
 */
class FeeGroupClass extends Pivot
{
    use BelongsToSchool;

    protected $table = 'fee_group_classes';

    public $incrementing = true;

    protected $guarded = [];

    /** @return BelongsTo<FeeGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(FeeGroup::class, 'fee_group_id');
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'school_class_id');
    }
}
