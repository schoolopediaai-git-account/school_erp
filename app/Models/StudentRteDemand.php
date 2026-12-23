<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One tick on Collect fees: this instalment (bill line) of an RTE student is
 * paid by the government (design §5.10). Holds no money - the fee ledger's
 * rte_transfer entries follow the ticks.
 *
 * Written only through RteService.
 */
class StudentRteDemand extends Model
{
    use BelongsToSchool, BelongsToSession;

    protected $guarded = [];

    /** @return BelongsTo<FeeDemand, $this> */
    public function demand(): BelongsTo
    {
        return $this->belongsTo(FeeDemand::class, 'fee_demand_id');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
