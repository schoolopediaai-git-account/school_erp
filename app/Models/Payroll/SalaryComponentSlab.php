<?php

namespace App\Models\Payroll;

use App\Models\Concerns\BelongsToSchool;
use Database\Factories\Payroll\SalaryComponentSlabFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One band of a `slab` component: from this gross, to that gross, so much
 * (payroll design §4.2). The rows sharing the latest `effective_from` on or
 * before a month are that month's slab; `to_amount` null is "and above".
 *
 * @property int $id
 * @property int $school_id
 * @property int $component_id
 * @property Carbon $effective_from
 * @property string $from_amount
 * @property string|null $to_amount
 * @property string $amount
 */
class SalaryComponentSlab extends Model
{
    /** @use HasFactory<SalaryComponentSlabFactory> */
    use BelongsToSchool, HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'from_amount' => 'decimal:2',
            'to_amount' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<SalaryComponent, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'component_id');
    }
}
