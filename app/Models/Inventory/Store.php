<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Where stock is kept - Main store, Lab room (inventory-module.md §4).
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property int|null $incharge_staff_id
 * @property string|null $notes
 * @property bool $is_active
 * @property int $sort_order
 */
class Store extends Model
{
    use BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    protected $guarded = [];

    protected bool $keepsKeysAlive = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /** @param Builder<Store> $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('name');
    }

    /** @return BelongsTo<Staff, $this> */
    public function incharge(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'incharge_staff_id');
    }

    /** @return HasMany<StockBalance, $this> */
    public function balances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    public function activityLabel(): string
    {
        return $this->name;
    }
}
