<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;

/**
 * The government's per-child rate for RTE students in one academic session
 * (design §5.10, RTE Act 12(2)). An RTE child's claim is their covered fees,
 * capped at this; `amount` null is no cap.
 *
 * Written only through RteService.
 */
class RteRate extends Model
{
    use BelongsToSchool, BelongsToSession;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }
}
