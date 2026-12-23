<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A fee chart a class is drawn on (FeeChart). One row per (chart, class).
 * `is_main` 1 = the class's main chart (one per class), NULL = an extra chart
 * for the class (owner, 2026-11-01: some students of a class on another chart).
 * A class with no row is on the first chart, as its main.
 *
 * Written only through FeeChartService.
 */
class FeeChartClass extends Pivot
{
    use BelongsToSchool;

    protected $table = 'fee_chart_classes';

    public $incrementing = true;

    protected $guarded = [];

    // `is_main` is written as 1 or NULL, never 0 - a 0 would count as a
    // second "main" in the unique key. So no boolean cast.

    /** @return BelongsTo<FeeChart, $this> */
    public function chart(): BelongsTo
    {
        return $this->belongsTo(FeeChart::class, 'fee_chart_id');
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'school_class_id');
    }
}
