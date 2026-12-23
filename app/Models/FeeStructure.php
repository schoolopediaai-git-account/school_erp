<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named price list on one plan (M08-02) - "Class I-V, quarterly".
 *
 * The structure itself holds no amounts. Those live on its dated versions, so
 * that raising next year's fee never changes what last year's receipt says
 * (ADR-011, M08-18).
 *
 * Written only through FeeStructureService.
 */
class FeeStructure extends Model
{
    use BelongsToSchool, RecordsActivity;

    /** Made on the Fee setup screen: a class price list, or an add-on. */
    public const ORIGIN_SETUP = 'SETUP';

    /**
     * Made by giving one head at one amount to students by hand
     * (HeadAssignmentService). Always an add-on with a single line; kept off
     * the screens that list price lists.
     */
    public const ORIGIN_HEAD = 'HEAD';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_addon' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<FeePlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(FeePlan::class, 'fee_plan_id');
    }

    /** @return HasMany<FeeStructureVersion, $this> newest first */
    public function versions(): HasMany
    {
        return $this->hasMany(FeeStructureVersion::class)->orderByDesc('effective_from');
    }

    public function isHeadWise(): bool
    {
        return $this->origin === self::ORIGIN_HEAD;
    }

    /** @param Builder<FeeStructure> $query */
    public function scopeHeadWise(Builder $query): void
    {
        $query->where('origin', self::ORIGIN_HEAD);
    }

    /**
     * The price lists and add-ons somebody set up - not a head given by hand.
     *
     * @param  Builder<FeeStructure>  $query
     */
    public function scopeFromSetup(Builder $query): void
    {
        $query->where('origin', '!=', self::ORIGIN_HEAD);
    }
}
