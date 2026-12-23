<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An inventory item (inventory-module.md §4). Only name and unit are
 * required. Stock is never counted here: it is counted per size, on
 * ItemVariant - an item with no sizes has one default variant.
 *
 * Written through InventoryMasterService, which keeps the variants.
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property string|null $code
 * @property int|null $category_id
 * @property int $unit_id
 * @property string|null $purchase_rate
 * @property string|null $sale_rate
 * @property string|null $reorder_level
 * @property bool $is_returnable
 * @property bool $is_active
 * @property string|null $notes
 * @property-read Unit $unit
 * @property-read ItemCategory|null $category
 */
class Item extends Model
{
    use BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    protected $guarded = [];

    protected bool $keepsKeysAlive = true;

    protected function casts(): array
    {
        return [
            'purchase_rate' => 'decimal:2',
            'sale_rate' => 'decimal:2',
            'reorder_level' => 'decimal:3',
            'is_returnable' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Name or code containing what was typed. LIKE rather than FULLTEXT: a
     * store keeper types "cop" for Copy, and FULLTEXT ignores words that short.
     *
     * @param  Builder<Item>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        $query->where(fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like));
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<ItemCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ItemCategory::class, 'category_id');
    }

    /** @return HasMany<ItemVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ItemVariant::class)->orderBy('sort_order')->orderBy('id');
    }

    public function activityLabel(): string
    {
        return $this->name;
    }
}
