<?php

namespace App\Models\Payroll;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * How payroll counts days and statutory deductions, from a date (payroll
 * design §5.1, §6, §15). Read through PayrollSettingsService::on(), which
 * hands back an unsaved instance carrying the §15 defaults when the school
 * has saved nothing yet. Rates are percents.
 *
 * @property int|null $id
 * @property int $school_id
 * @property Carbon $effective_from
 * @property string $day_basis
 * @property bool $attendance_deduction
 * @property int|null $lates_per_half_day
 * @property string $pf_employee_rate
 * @property string $pf_employer_rate
 * @property string|null $pf_wage_ceiling
 * @property string $esi_employee_rate
 * @property string $esi_employer_rate
 * @property string $esi_gross_limit
 */
class PayrollSetting extends Model
{
    use BelongsToSchool;

    /** Calendar days in the month (October = 31). The default (§15, Q1). */
    public const DAY_BASIS_CALENDAR = 'calendar';

    /** Every month counts as 30 days. */
    public const DAY_BASIS_FIXED_30 = 'fixed_30';

    /** Working days only: Sundays and staff holidays left out. */
    public const DAY_BASIS_WORKING = 'working';

    public const DAY_BASES = [self::DAY_BASIS_CALENDAR, self::DAY_BASIS_FIXED_30, self::DAY_BASIS_WORKING];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'attendance_deduction' => 'boolean',
            'lates_per_half_day' => 'integer',
            'pf_employee_rate' => 'decimal:3',
            'pf_employer_rate' => 'decimal:3',
            'pf_wage_ceiling' => 'decimal:2',
            'esi_employee_rate' => 'decimal:3',
            'esi_employer_rate' => 'decimal:3',
            'esi_gross_limit' => 'decimal:2',
        ];
    }
}
