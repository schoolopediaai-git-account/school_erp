<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * An every-chart fee head taken off one fee chart (its column's ×). The head
 * is not drawn on that chart. Written only through FeeChartService.
 */
class FeeHeadChartHide extends Model
{
    use BelongsToSchool;

    protected $table = 'fee_head_chart_hides';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fee_head_id' => 'integer',
            'fee_chart_id' => 'integer',
        ];
    }
}
