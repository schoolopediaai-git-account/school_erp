<?php

namespace App\Models\Payroll;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One component of a structure version: rupees for `fixed`, a percent for
 * `percent_of` and `percent_of_gross`, the default amount for `manual`
 * (payroll design §16.1). A null value on a percent component falls back to
 * the component's own `percent`. `is_override` is "Template se alag".
 *
 * @property int $id
 * @property int $school_id
 * @property int $structure_id
 * @property int $component_id
 * @property string|null $value
 * @property bool $is_override
 */
class StaffSalaryStructureLine extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:3',
            'is_override' => 'boolean',
        ];
    }

    /** @return BelongsTo<StaffSalaryStructure, $this> */
    public function structure(): BelongsTo
    {
        return $this->belongsTo(StaffSalaryStructure::class, 'structure_id');
    }

    /** @return BelongsTo<SalaryComponent, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'component_id');
    }
}
