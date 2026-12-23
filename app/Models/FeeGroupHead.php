<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One head inside a fee group, at the group's own amount for it.
 *
 * The head's amount (fee_heads.amount) is only the default offered when it is
 * added here. Changing this amount touches nothing already billed (ADR-011).
 *
 * Written only through FeeGroupService.
 */
class FeeGroupHead extends Pivot
{
    use BelongsToSchool;

    protected $table = 'fee_group_heads';

    public $incrementing = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<FeeGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(FeeGroup::class, 'fee_group_id');
    }

    /** @return BelongsTo<FeeHead, $this> */
    public function head(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class, 'fee_head_id');
    }
}
