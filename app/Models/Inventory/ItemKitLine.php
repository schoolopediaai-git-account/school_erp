<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One item of a kit, and how many (in the item's own unit). An item, not a
 * size. Replaced as a whole when the kit is saved.
 *
 * @property int $id
 * @property int $school_id
 * @property int $item_kit_id
 * @property int $item_id
 * @property string $qty
 * @property int $sort_order
 * @property-read Item $item
 */
class ItemKitLine extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['qty' => 'decimal:3', 'sort_order' => 'integer'];
    }

    /** @return BelongsTo<ItemKit, $this> */
    public function kit(): BelongsTo
    {
        return $this->belongsTo(ItemKit::class, 'item_kit_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        // scope-exempt: a removed item still names the kit line it was on.
        return $this->belongsTo(Item::class)->withTrashed();
    }
}
