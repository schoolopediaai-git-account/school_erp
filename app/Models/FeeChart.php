<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of the school's fee charts on Fee setup (owner, 2026-10-31): the
 * junior classes priced on one, the senior classes on another, each laid
 * out the same way.
 *
 * Presentation only - which classes and which heads are drawn together.
 * Billing, collection and the ledger never read it. A class on no chart
 * belongs to the first one (lowest sort_order, then id).
 *
 * Written only through FeeChartService.
 */
class FeeChart extends Model
{
    use BelongsToSchool, SoftDeletesKeepingKeys;

    /** Its unique name carries `alive`, so a removed chart frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsToMany<SchoolClass, $this> the classes put on it by hand */
    public function classes(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class, 'fee_chart_classes')
            ->using(FeeChartClass::class)
            ->withPivot(['id', 'school_id'])
            ->withTimestamps();
    }

    /** @return HasMany<FeeHead, $this> the heads drawn on this chart only */
    public function heads(): HasMany
    {
        return $this->hasMany(FeeHead::class);
    }
}
