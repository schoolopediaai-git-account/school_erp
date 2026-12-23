<?php

namespace App\Models\Payroll;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One base of a `percent_of` component: "DA is a percent of Basic" is one
 * row, "of Basic + DA" two (payroll design §16.1).
 *
 * @property int $id
 * @property int $school_id
 * @property int $component_id
 * @property int $base_component_id
 */
class SalaryComponentBase extends Pivot
{
    use BelongsToSchool;

    protected $table = 'salary_component_bases';

    public $incrementing = true;

    protected $guarded = [];

    /** @return BelongsTo<SalaryComponent, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'component_id');
    }

    /** @return BelongsTo<SalaryComponent, $this> */
    public function base(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'base_component_id');
    }
}
