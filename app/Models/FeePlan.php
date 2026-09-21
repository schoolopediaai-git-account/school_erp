<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * When fees fall due (M08-02) - a cycle and the calendar it generates.
 *
 * The cycle is a column rather than a lookup because code branches on it: it
 * decides how many instalments there are and how far apart their due dates
 * sit. ADR-017 keeps that kind of value out of the lookups table for exactly
 * this reason - a school adding "FORTNIGHTLY" from a settings screen would
 * produce a plan nothing knows how to generate.
 *
 * Written only through FeeStructureService.
 */
class FeePlan extends Model
{
    use BelongsToSchool, RecordsActivity;

    /** Charged once, ever - an admission fee. */
    public const ONE_TIME = 'ONE_TIME';

    /** Once a session. */
    public const ANNUAL = 'ANNUAL';

    public const TERMLY = 'TERMLY';

    public const QUARTERLY = 'QUARTERLY';

    public const MONTHLY = 'MONTHLY';

    /** Any number of instalments, dates entered by the school. */
    public const CUSTOM = 'CUSTOM';

    /** How many instalments each cycle makes. CUSTOM is told. */
    public const COUNTS = [
        self::ONE_TIME => 1,
        self::ANNUAL => 1,
        self::TERMLY => 2,
        self::QUARTERLY => 4,
        self::MONTHLY => 12,
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return HasMany<FeePlanInstalment, $this> */
    public function instalments(): HasMany
    {
        return $this->hasMany(FeePlanInstalment::class)->orderBy('seq');
    }

    /** @return HasMany<FeeStructure, $this> */
    public function structures(): HasMany
    {
        return $this->hasMany(FeeStructure::class);
    }

    /** Months between one due date and the next. Null when there is only one. */
    public function monthStep(): ?int
    {
        return match ($this->cycle) {
            self::TERMLY => 6,
            self::QUARTERLY => 3,
            self::MONTHLY, self::CUSTOM => 1,
            default => null,
        };
    }
}
