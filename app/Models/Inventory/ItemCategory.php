<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What kind of thing an item is - Stationery, Uniform (inventory-module.md
 * §4). Written through InventoryMasterService.
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property int|null $ledger_id
 * @property bool $is_active
 * @property int $sort_order
 */
class ItemCategory extends Model
{
    use BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    protected $guarded = [];

    protected bool $keepsKeysAlive = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /** @param Builder<ItemCategory> $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('name');
    }

    /** @return HasMany<Item, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class, 'category_id');
    }

    public function activityLabel(): string
    {
        return $this->name;
    }
}
