<?php

namespace App\Models\Inventory;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * **The real stock record** (inventory-module.md §11.3). One row per store a
 * line touched: signed qty in the item's own unit, the cost per unit at that
 * moment, and the signed value moved. Stock = SUM(qty).
 *
 * Append-only, like the fee ledger (ADR-009): the model refuses an update or
 * a delete. A mistake gets opposite rows from a reversal entry.
 *
 * @property int $id
 * @property int $school_id
 * @property int $store_id
 * @property int $item_variant_id
 * @property int $stock_entry_id
 * @property int $stock_entry_line_id
 * @property Carbon $moved_on
 * @property string $qty
 * @property string $unit_cost
 * @property string $value
 */
class StockMovement extends Model
{
    use BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'moved_on' => 'date',
            'qty' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'value' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LedgerIsAppendOnly('A stock movement is never changed. Reverse its entry instead.'));
        static::deleting(fn () => throw new LedgerIsAppendOnly('A stock movement is never deleted. Reverse its entry instead.'));
    }

    /** @return BelongsTo<StockEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(StockEntry::class, 'stock_entry_id');
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ItemVariant::class, 'item_variant_id')->withTrashed();
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }
}
