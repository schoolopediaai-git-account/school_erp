<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One instalment closed by a TC fee adjustment. Never changed or deleted.
 *
 * @property int $id
 * @property int $fee_tc_adjustment_id
 * @property int $fee_demand_id
 * @property string $head_name
 * @property string $gross_amount
 * @property string $paid_amount
 * @property string $adjusted_fee
 * @property string $adjusted_fine
 * @property int|null $waiver_entry_id
 */
class FeeTcAdjustmentLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'gross_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'adjusted_fee' => 'decimal:2',
            'adjusted_fine' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LedgerIsAppendOnly('A TC fee adjustment line never changes.'));
        static::deleting(fn () => throw new LedgerIsAppendOnly('A TC fee adjustment line is never deleted.'));
    }

    /** @return BelongsTo<FeeTcAdjustment, $this> */
    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(FeeTcAdjustment::class, 'fee_tc_adjustment_id');
    }

    /** @return BelongsTo<FeeDemand, $this> */
    public function demand(): BelongsTo
    {
        return $this->belongsTo(FeeDemand::class, 'fee_demand_id');
    }
}
