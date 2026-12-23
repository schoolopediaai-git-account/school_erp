<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One item size in a stock count: what the computer held when the count
 * started, what was counted (null = not counted), the difference, and why.
 * Quantities in the item's own unit.
 *
 * @property int $id
 * @property int $school_id
 * @property int $stock_count_id
 * @property int $item_variant_id
 * @property string $system_qty
 * @property string|null $counted_qty
 * @property string|null $difference
 * @property string|null $reason
 * @property-read ItemVariant $variant
 */
class StockCountLine extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'system_qty' => 'decimal:3',
            'counted_qty' => 'decimal:3',
            'difference' => 'decimal:3',
        ];
    }

    /** @return BelongsTo<StockCount, $this> */
    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class, 'stock_count_id');
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        // scope-exempt: a removed size still names its count line.
        return $this->belongsTo(ItemVariant::class, 'item_variant_id')->withTrashed();
    }
}
