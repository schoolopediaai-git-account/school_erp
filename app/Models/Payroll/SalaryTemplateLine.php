<?php

namespace App\Models\Payroll;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A template's component and its default value: rupees for `fixed`, a
 * percent for `percent_of` and `percent_of_gross`, a default amount for
 * `manual` (payroll design §16.1).
 *
 * @property int $id
 * @property int $school_id
 * @property int $template_id
 * @property int $component_id
 * @property string|null $value
 */
class SalaryTemplateLine extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'decimal:3'];
    }

    /** @return BelongsTo<SalaryTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(SalaryTemplate::class, 'template_id');
    }

    /** @return BelongsTo<SalaryComponent, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'component_id');
    }
}
