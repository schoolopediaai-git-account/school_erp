<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * How much of one item size one store holds, and its value at average cost.
 * A cache of stock_movements: kept in step by StockService inside the same
 * transaction, and rebuilt from the movements by
 * `php artisan inventory:rebuild-balances`. Never written anywhere else.
 *
 * @property int $id
 * @property int $school_id
 * @property int $store_id
 * @property int $item_variant_id
 * @property string $qty
 * @property string $avg_cost
 * @property string $value
 * @property Carbon|null $last_moved_on
 * @property-read ItemVariant $variant
 * @property-read Store $store
 */
class StockBalance extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'avg_cost' => 'decimal:4',
            'value' => 'decimal:2',
            'last_moved_on' => 'date',
        ];
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ItemVariant::class, 'item_variant_id');
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
