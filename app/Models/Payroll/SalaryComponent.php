<?php

namespace App\Models\Payroll;

use App\Models\Accounts\Ledger;
use App\Models\Concerns\BelongsToSchool;
use Database\Factories\Payroll\SalaryComponentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One part of a salary - Basic, DA, HRA, PF, "Smart class allowance"
 * (payroll design §4.1, §16.1).
 *
 * The school owns the list, the names and the numbers. Code owns only the
 * ways an amount is worked out (CALC_*) and the statutory codes it must
 * recognise (SYSTEM_CODES): PF and ESI are worked out from the payroll
 * settings, not from `percent`; TDS and manual ones are typed on the sheet;
 * ADVANCE is Phase 2.
 *
 * Never deleted - switched off (`is_active`).
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property string $short_name
 * @property string $kind
 * @property string $calc
 * @property string|null $percent
 * @property string|null $max_amount
 * @property bool $prorate
 * @property bool $counts_for_pf
 * @property bool $counts_for_esi
 * @property bool $taxable
 * @property int|null $ledger_id
 * @property string|null $system_code
 * @property int $sort_order
 * @property bool $is_active
 */
class SalaryComponent extends Model
{
    /** @use HasFactory<SalaryComponentFactory> */
    use BelongsToSchool, HasFactory;

    public const KIND_EARNING = 'earning';

    public const KIND_DEDUCTION = 'deduction';

    public const KINDS = [self::KIND_EARNING, self::KIND_DEDUCTION];

    /** A rupee amount (the structure line's value). */
    public const CALC_FIXED = 'fixed';

    /** A percent of one or more other components (salary_component_bases). */
    public const CALC_PERCENT_OF = 'percent_of';

    /**
     * A percent of gross. For an earning, of the structure's stated gross
     * (the gross-first path); for a deduction, of the month's earned gross.
     */
    public const CALC_PERCENT_OF_GROSS = 'percent_of_gross';

    /** Looked up in salary_component_slabs on the month's earned gross. */
    public const CALC_SLAB = 'slab';

    /** Typed on the sheet each month (TDS, a bonus). */
    public const CALC_MANUAL = 'manual';

    public const CALCS = [self::CALC_FIXED, self::CALC_PERCENT_OF, self::CALC_PERCENT_OF_GROSS, self::CALC_SLAB, self::CALC_MANUAL];

    public const BASIC = 'BASIC';

    public const DA = 'DA';

    public const HRA = 'HRA';

    public const PF = 'PF';

    public const ESI = 'ESI';

    public const PT = 'PT';

    public const TDS = 'TDS';

    public const ADVANCE = 'ADVANCE';

    public const SYSTEM_CODES = [self::BASIC, self::DA, self::HRA, self::PF, self::ESI, self::PT, self::TDS, self::ADVANCE];

    /** Worked out by the calculator from the payroll settings and the structure's flags, never from a value. */
    public const STATUTORY = [self::PF, self::ESI, self::PT];

    /**
     * The components a school starts with (payroll design §4.1). The school
     * may rename, switch off or add to them. Consumed by
     * SalarySetupService::seedDefaults(); `bases` names the system codes a
     * `percent_of` component is a percent of.
     *
     * @var list<array{name: string, short_name: string, kind: string, calc: string, percent: ?string, max_amount: ?string, prorate: bool, counts_for_pf: bool, counts_for_esi: bool, taxable: bool, system_code: ?string, sort_order: int, bases: list<string>}>
     */
    public const DEFAULTS = [
        ['name' => 'Basic', 'short_name' => 'Basic', 'kind' => self::KIND_EARNING, 'calc' => self::CALC_FIXED, 'percent' => null, 'max_amount' => null,
            'prorate' => true, 'counts_for_pf' => true, 'counts_for_esi' => true, 'taxable' => true, 'system_code' => self::BASIC, 'sort_order' => 10, 'bases' => []],
        ['name' => 'Dearness allowance', 'short_name' => 'DA', 'kind' => self::KIND_EARNING, 'calc' => self::CALC_PERCENT_OF, 'percent' => null, 'max_amount' => null,
            'prorate' => true, 'counts_for_pf' => true, 'counts_for_esi' => true, 'taxable' => true, 'system_code' => self::DA, 'sort_order' => 20, 'bases' => [self::BASIC]],
        ['name' => 'House rent allowance', 'short_name' => 'HRA', 'kind' => self::KIND_EARNING, 'calc' => self::CALC_PERCENT_OF, 'percent' => null, 'max_amount' => null,
            'prorate' => true, 'counts_for_pf' => false, 'counts_for_esi' => true, 'taxable' => true, 'system_code' => self::HRA, 'sort_order' => 30, 'bases' => [self::BASIC]],
        ['name' => 'Conveyance allowance', 'short_name' => 'Conv.', 'kind' => self::KIND_EARNING, 'calc' => self::CALC_FIXED, 'percent' => null, 'max_amount' => null,
            'prorate' => true, 'counts_for_pf' => false, 'counts_for_esi' => true, 'taxable' => true, 'system_code' => null, 'sort_order' => 40, 'bases' => []],
        ['name' => 'Special allowance', 'short_name' => 'Spl.', 'kind' => self::KIND_EARNING, 'calc' => self::CALC_FIXED, 'percent' => null, 'max_amount' => null,
            'prorate' => true, 'counts_for_pf' => false, 'counts_for_esi' => true, 'taxable' => true, 'system_code' => null, 'sort_order' => 50, 'bases' => []],
        ['name' => 'Provident fund', 'short_name' => 'PF', 'kind' => self::KIND_DEDUCTION, 'calc' => self::CALC_PERCENT_OF, 'percent' => '12', 'max_amount' => null,
            'prorate' => false, 'counts_for_pf' => false, 'counts_for_esi' => false, 'taxable' => false, 'system_code' => self::PF, 'sort_order' => 110, 'bases' => []],
        ['name' => 'Employees’ state insurance', 'short_name' => 'ESI', 'kind' => self::KIND_DEDUCTION, 'calc' => self::CALC_PERCENT_OF_GROSS, 'percent' => '0.75', 'max_amount' => null,
            'prorate' => false, 'counts_for_pf' => false, 'counts_for_esi' => false, 'taxable' => false, 'system_code' => self::ESI, 'sort_order' => 120, 'bases' => []],
        ['name' => 'Professional tax', 'short_name' => 'PT', 'kind' => self::KIND_DEDUCTION, 'calc' => self::CALC_SLAB, 'percent' => null, 'max_amount' => null,
            'prorate' => false, 'counts_for_pf' => false, 'counts_for_esi' => false, 'taxable' => false, 'system_code' => self::PT, 'sort_order' => 130, 'bases' => []],
        ['name' => 'Income tax (TDS)', 'short_name' => 'TDS', 'kind' => self::KIND_DEDUCTION, 'calc' => self::CALC_MANUAL, 'percent' => null, 'max_amount' => null,
            'prorate' => false, 'counts_for_pf' => false, 'counts_for_esi' => false, 'taxable' => false, 'system_code' => self::TDS, 'sort_order' => 140, 'bases' => []],
        ['name' => 'Advance recovery', 'short_name' => 'Adv.', 'kind' => self::KIND_DEDUCTION, 'calc' => self::CALC_MANUAL, 'percent' => null, 'max_amount' => null,
            'prorate' => false, 'counts_for_pf' => false, 'counts_for_esi' => false, 'taxable' => false, 'system_code' => self::ADVANCE, 'sort_order' => 150, 'bases' => []],
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'percent' => 'decimal:3',
            'max_amount' => 'decimal:2',
            'prorate' => 'boolean',
            'counts_for_pf' => 'boolean',
            'counts_for_esi' => 'boolean',
            'taxable' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function isEarning(): bool
    {
        return $this->kind === self::KIND_EARNING;
    }

    public function isDeduction(): bool
    {
        return $this->kind === self::KIND_DEDUCTION;
    }

    public function isStatutory(): bool
    {
        return in_array($this->system_code, self::STATUTORY, true);
    }

    /** Typed on the sheet: a manual component, TDS and the advance recovery. */
    public function isManual(): bool
    {
        return $this->calc === self::CALC_MANUAL || in_array($this->system_code, [self::TDS, self::ADVANCE], true);
    }

    /** @param  Builder<SalaryComponent>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @param  Builder<SalaryComponent>  $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('id');
    }

    /** @return BelongsToMany<SalaryComponent, $this> what a percent_of component is a percent of */
    public function bases(): BelongsToMany
    {
        return $this->belongsToMany(SalaryComponent::class, 'salary_component_bases', 'component_id', 'base_component_id')
            ->using(SalaryComponentBase::class)
            ->withPivot('school_id')
            ->withTimestamps();
    }

    /** @return HasMany<SalaryComponentBase, $this> */
    public function baseRows(): HasMany
    {
        return $this->hasMany(SalaryComponentBase::class, 'component_id');
    }

    /** @return HasMany<SalaryComponentSlab, $this> */
    public function slabs(): HasMany
    {
        return $this->hasMany(SalaryComponentSlab::class, 'component_id');
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }
}
