<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use Illuminate\Database\Eloquent\Model;

/**
 * Where a mid-year admission's bill starts - one row per school, set on Fee
 * setup (owner, 2026-10-06). No row is the rule the module shipped with
 * (FeeRules::MID_YEAR_FROM): billed from the instalment the child joins in.
 *
 * Also whether fees are collected in order - previous year first, then
 * instalment by instalment (owner, 2026-10-24). On by default
 * (FeeCollectionOrderService).
 *
 * And how much concession one student may be given at the counter this
 * session without the principal's permission (owner, 2026-11-26) - set by
 * whoever can approve concessions; FeeRules::COUNTER_CONCESSION_LIMIT until
 * a school saves its own.
 *
 * @property string $mid_year_from
 * @property bool $collect_in_order
 * @property string|float $counter_concession_limit
 * @property string $defaulter_rule DAYS or MONTH_DAY (FeeDefaulterRuleService)
 * @property int $defaulter_days
 * @property int $defaulter_month_day
 */
class FeeBillingRule extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['collect_in_order' => 'boolean', 'counter_concession_limit' => 'decimal:2', 'defaulter_days' => 'integer', 'defaulter_month_day' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => self::forget());
        static::deleted(fn () => self::forget());
    }

    /** The school's rule, or the shipped one while it has saved none. */
    public static function current(): self
    {
        // Read once per school per request - every bill planned asks - and
        // kept in the container, so a new request (or test) never sees an old one.
        $key = self::key();

        if (app()->bound($key)) {
            return app($key);
        }

        $rule = self::query()->first() ?? new self(['mid_year_from' => FeeRules::MID_YEAR_FROM, 'collect_in_order' => true, 'counter_concession_limit' => FeeRules::COUNTER_CONCESSION_LIMIT]);

        app()->instance($key, $rule);

        return $rule;
    }

    /** Is a mid-year admission billed every instalment of the session? */
    public function billsWholeSession(): bool
    {
        return $this->mid_year_from === FeeRules::MID_YEAR_FROM_SESSION_START;
    }

    /** Are fees taken in order - previous year first, then instalment by instalment? */
    public function collectsInOrder(): bool
    {
        // A row saved before the column existed reads as the default: on.
        return $this->collect_in_order ?? true;
    }

    /** Rupees one student may be given at the counter this session without the principal. */
    public function counterConcessionLimit(): float
    {
        // A row saved before the column existed reads as the default.
        return $this->counter_concession_limit === null
            ? FeeRules::COUNTER_CONCESSION_LIMIT
            : (float) $this->counter_concession_limit;
    }

    public static function forget(): void
    {
        app()->forgetInstance(self::key());
    }

    private static function key(): string
    {
        return 'fee-billing-rule.'.(app(SchoolContext::class)->schoolId() ?? 0);
    }
}
