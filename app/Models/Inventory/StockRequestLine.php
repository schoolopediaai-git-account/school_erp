<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One item of a stock request (M19-31). The size may be blank - the asker
 * may not know it, and the store keeper chooses it when giving. `qty` and
 * `qty_given` are in the item's own unit. Written only by
 * StockRequestService.
 *
 * @property int $id
 * @property int $school_id
 * @property int $stock_request_id
 * @property int $item_id
 * @property int|null $item_variant_id
 * @property string $qty
 * @property string $qty_given
 * @property int $sort_order
 * @property-read Item $item
 * @property-read ItemVariant|null $variant
 * @property-read StockRequest $request
 */
class StockRequestLine extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'qty_given' => 'decimal:3',
        ];
    }

    /** Still to give, in the item's own unit ("2.000"); never below nought. */
    public function remaining(): string
    {
        $left = bcsub((string) $this->qty, (string) $this->qty_given, 3);

        return bccomp($left, '0', 3) > 0 ? $left : '0.000';
    }

    /** "Beaker · 250 ml", or the item alone when no size was chosen. */
    public function label(): string
    {
        return $this->variant !== null ? $this->variant->label() : (string) ($this->item?->name ?? '');
    }

    /** @return BelongsTo<StockRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(StockRequest::class, 'stock_request_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        // scope-exempt: a removed item still names what was asked for.
        return $this->belongsTo(Item::class)->withTrashed();
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        // scope-exempt: a removed size still names what was asked for.
        return $this->belongsTo(ItemVariant::class, 'item_variant_id')->withTrashed();
    }
}
