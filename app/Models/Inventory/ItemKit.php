<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Models\SchoolClass;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kit or set - "Class 5 uniform set" (inventory-module.md §2.6, M19-25).
 * Its lines name items, not sizes; the size is picked at sale or handover.
 *
 * `fee_head_id` links it to a fee head for "Dena baaki" (§5.9): paying that
 * head at Collect fees makes the student owed this kit. Several kits may
 * share a head (one per class); the student's class picks between them.
 *
 * Written through InventoryKitService.
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property int|null $class_id
 * @property int|null $fee_head_id
 * @property bool $is_active
 * @property string|null $notes
 * @property int $sort_order
 * @property-read Collection<int, ItemKitLine> $lines
 */
class ItemKit extends Model
{
    use BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    protected $guarded = [];

    protected bool $keepsKeysAlive = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /** @return HasMany<ItemKitLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ItemKitLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    public function activityLabel(): string
    {
        return $this->name;
    }
}
