<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A kind of leave the school gives: casual, sick, earned, without pay. */
class LeaveType extends Model
{
    use BelongsToSchool, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'days_per_year' => 'decimal:1',
            'is_paid' => 'boolean',
            'half_day_allowed' => 'boolean',
            'carries_forward' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** Leave with no yearly limit: as much as is approved. */
    public function isUnlimited(): bool
    {
        return $this->days_per_year === null;
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
