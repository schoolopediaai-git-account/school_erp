<?php

namespace App\Models\Payroll;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Staff;
use App\Models\User;
use Database\Factories\Payroll\StaffSalaryStructureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A staff member's salary from a date (payroll design §4.4, §4.5; ADR-011).
 *
 * Versions, not edits: a raise is a new row with a later `effective_from`,
 * so an old month always regenerates with the salary it was paid on. The
 * version in force on a day is the latest one on or before it
 * (SalarySetupService::structureOn).
 *
 * `gross` is the stated gross - what `percent_of_gross` earnings are a
 * percent of - and otherwise a snapshot of the full monthly gross.
 *
 * `pay_basis` (§17 Phase 2A): `monthly` - the components, cut by days - or
 * `hourly` for guest and part-time staff: Basic is `hourly_rate` x the hours
 * typed on the sheet, never cut by days; the other components and the
 * statutory flags apply as for anyone.
 *
 * @property int $id
 * @property int $school_id
 * @property int $staff_id
 * @property int|null $template_id
 * @property Carbon $effective_from
 * @property string $gross
 * @property string $pay_basis
 * @property string|null $hourly_rate
 * @property bool $attendance_deduction
 * @property bool $pf_applicable
 * @property bool $esi_applicable
 * @property bool $pt_applicable
 * @property string|null $note
 * @property int|null $created_by
 */
class StaffSalaryStructure extends Model
{
    /** @use HasFactory<StaffSalaryStructureFactory> */
    use BelongsToSchool, HasFactory;

    public const PAY_MONTHLY = 'monthly';

    public const PAY_HOURLY = 'hourly';

    public const PAY_BASES = [self::PAY_MONTHLY, self::PAY_HOURLY];

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = ['pay_basis' => self::PAY_MONTHLY];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'gross' => 'decimal:2',
            'hourly_rate' => 'decimal:2',
            'attendance_deduction' => 'boolean',
            'pf_applicable' => 'boolean',
            'esi_applicable' => 'boolean',
            'pt_applicable' => 'boolean',
        ];
    }

    public function isHourly(): bool
    {
        return $this->pay_basis === self::PAY_HOURLY;
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<SalaryTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(SalaryTemplate::class, 'template_id');
    }

    /** @return HasMany<StaffSalaryStructureLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StaffSalaryStructureLine::class, 'structure_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
