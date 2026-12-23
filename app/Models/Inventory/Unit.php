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
 * A unit an item is counted in (inventory-module.md §4). A base unit ("pcs")
 * has no base_unit_id and a factor of 1; "Box" points at pcs with factor 10.
 * One level only. Stock always moves in the item's own (base) unit.
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property string $code
 * @property int|null $base_unit_id
 * @property string $factor
 * @property bool $allows_fraction
 * @property bool $is_active
 * @property int $sort_order
 * @property-read Unit|null $baseUnit
 */
class Unit extends Model
{
    use BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    protected $guarded = [];

    protected bool $keepsKeysAlive = true;

    protected function casts(): array
    {
        return [
            'factor' => 'decimal:3',
            'allows_fraction' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function isBase(): bool
    {
        return $this->base_unit_id === null;
    }

    /** The base unit this one is counted in: itself for a base unit. */
    public function baseId(): int
    {
        return (int) ($this->base_unit_id ?? $this->id);
    }

    /** @param Builder<Unit> $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('name');
    }

    /** @return BelongsTo<Unit, $this> */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    /** @return HasMany<Unit, $this> the larger units counted in this one */
    public function packs(): HasMany
    {
        return $this->hasMany(Unit::class, 'base_unit_id');
    }

    /** "Box (10 pcs)" for a pack, "pcs" for a base unit. */
    public function describe(): string
    {
        if ($this->isBase()) {
            return $this->code;
        }

        $factor = rtrim(rtrim((string) $this->factor, '0'), '.');

        return $this->code.' ('.$factor.' '.($this->baseUnit?->code ?? '').')';
    }

    public function activityLabel(): string
    {
        return $this->name;
    }
}
