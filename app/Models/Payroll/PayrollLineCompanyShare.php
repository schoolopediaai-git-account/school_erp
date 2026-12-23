<?php

namespace App\Models\Payroll;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * A paid sheet line's company split, frozen the day the sheet was paid
 * (multi-company plan §5.5, PayrollRunService::pay). Written once, never
 * changed: the vouchers, held salaries paid later, statutory deposits and
 * reversals all read it.
 *
 * @property int $id
 * @property int $school_id
 * @property int $run_id
 * @property int $line_id
 * @property int $company_id
 * @property string $percent
 */
class PayrollLineCompanyShare extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['percent' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('A paid sheet\'s company split is never changed.'));
    }
}
