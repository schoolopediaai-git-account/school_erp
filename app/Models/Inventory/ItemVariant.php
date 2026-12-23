<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One size of an item - School shirt 28 (M19-18). **Stock is counted here.**
 * An item without sizes has exactly one, the default, with an empty size.
 *
 * @property int $id
 * @property int $school_id
 * @property int $item_id
 * @property string $size
 * @property bool $is_default
 * @property string|null $sale_rate
 * @property bool $is_active
 * @property int $sort_order
 * @property-read Item $item
 */
class ItemVariant extends Model
{
    use BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    protected $guarded = [];

    protected bool $keepsKeysAlive = true;

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'sale_rate' => 'decimal:2',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return HasMany<StockBalance, $this> */
    public function balances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    /** "School shirt · 28", or just "Chalk" for the default size. */
    public function label(): string
    {
        $name = (string) ($this->item?->name ?? '');

        return $this->size === '' ? $name : $name.' · '.$this->size;
    }

    public function activityLabel(): string
    {
        return $this->label();
    }
}
