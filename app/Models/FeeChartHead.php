<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * A fee head on one fee chart (owner, 2026-11-18): a head is on the charts
 * ticked on its drawer, each by its own row - there is no "every chart".
 * Written only through FeeChartService.
 */
class FeeChartHead extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fee_chart_id' => 'integer',
            'fee_head_id' => 'integer',
        ];
    }
}
