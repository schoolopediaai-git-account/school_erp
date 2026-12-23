<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One instalment of a fee refund, with its share of the gross, the deduction
 * and what went back. Never changed or deleted: the refund is cancelled
 * instead.
 *
 * @property int $id
 * @property int $fee_refund_id
 * @property int $fee_demand_id
 * @property int|null $fee_head_id
 * @property string $head_name
 * @property string $gross_amount
 * @property string $deduction_amount
 * @property string $net_amount
 */
class FeeRefundLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'gross_amount' => 'decimal:2',
            'deduction_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LedgerIsAppendOnly('A fee refund line never changes; cancel the refund instead.'));
        static::deleting(fn () => throw new LedgerIsAppendOnly('A fee refund line is never deleted; cancel the refund instead.'));
    }

    /** @return BelongsTo<FeeRefund, $this> */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(FeeRefund::class, 'fee_refund_id');
    }

    /** @return BelongsTo<FeeDemand, $this> */
    public function demand(): BelongsTo
    {
        return $this->belongsTo(FeeDemand::class, 'fee_demand_id');
    }
}
