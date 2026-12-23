<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use Illuminate\Database\Eloquent\Model;

/**
 * How much the school's late fee is - one row per school, set on Fee setup.
 * No row is the rule the module shipped with (FeeRules' constants).
 */
class FeeFineRule extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(fn () => self::forget());
        static::deleted(fn () => self::forget());
    }

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'percent' => 'float',
            'cap_percent' => 'float',
            'grace_days' => 'integer',
            'applies_from' => 'date',
            'max_months' => 'integer',
            'fine_on_one_time' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** The school's rule, or the shipped one while it has saved none. */
    public static function current(): self
    {
        // Read once per school per request - every bill line asks - and kept
        // in the container, so a new request (or test) never sees an old one.
        $key = self::key();

        if (app()->bound($key)) {
            return app($key);
        }

        $rule = self::query()->first() ?? new self([
            'mode' => FeeRules::FINE_MODE,
            // Null: each bill keeps the grace it was billed with.
            'grace_days' => null,
            'applies_from' => null,
            'amount' => FeeRules::FINE_PER_DAY_AMOUNT,
            'percent' => FeeRules::FINE_PERCENT,
            'cap_percent' => FeeRules::FINE_CAP_PERCENT,
            'max_months' => null,
            'fine_on_one_time' => false,
            'is_active' => true,
        ]);

        app()->instance($key, $rule);

        return $rule;
    }

    public static function forget(): void
    {
        app()->forgetInstance(self::key());
    }

    private static function key(): string
    {
        return 'fee-fine-rule.'.(app(SchoolContext::class)->schoolId() ?? 0);
    }
}
