<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a receipt (M08-09).
 *
 * The head name, the instalment and the due date are **copied in**, not read
 * through the demand: a receipt printed today and reprinted next March must say
 * the same thing, even if the head has since been renamed or retired.
 */
class FeeReceiptLine extends Model
{
    public $timestamps = false;

    /** A fee deleted off its receipt (FeeEntryRemovalService). */
    public const NOT_REMOVED = 'not_removed';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope(self::NOT_REMOVED, fn (Builder $query) => $query->whereNull($query->getModel()->qualifyColumn('removed_at')));
    }

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'principal_amount' => 'decimal:2',
            'fine_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<FeeReceipt, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(FeeReceipt::class, 'fee_receipt_id')->withoutGlobalScope(FeeReceipt::NOT_REMOVED);
    }

    /** @return BelongsTo<FeeDemand, $this> may be null once a demand is gone */
    public function demand(): BelongsTo
    {
        return $this->belongsTo(FeeDemand::class, 'fee_demand_id');
    }

    public function total(): float
    {
        return round((float) $this->principal_amount + (float) $this->fine_amount, 2);
    }
}
