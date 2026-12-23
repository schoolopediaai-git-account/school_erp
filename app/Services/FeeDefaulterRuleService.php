<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\FeeBillingRule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * When an unpaid fee puts a student on the defaulter lists (owner,
 * 2026-12-04) - a school setting on Fee setup -> Settings:
 *
 *  - DAYS: a number of days after the due date. 0 is the day after the due
 *    date, which is how the lists always worked and stays the default.
 *  - MONTH_DAY: after a day of the due month - "every month after the 20th":
 *    an instalment due on 10 May shows from 21 May. One due after that day
 *    (the 25th) shows from the day after its own due date.
 *
 * Both come down to one date: a fee line is defaulted when its due date is
 * before lateBefore(). Every defaulter list asks it - Fee dues -> Defaulters,
 * Reports -> Fee defaulters, the defaulter notices and the notice filter -
 * so they always agree. The late fee is its own rule and does not follow it.
 */
class FeeDefaulterRuleService
{
    public const DAYS = 'DAYS';

    public const MONTH_DAY = 'MONTH_DAY';

    public const RULES = [self::DAYS, self::MONTH_DAY];

    /** Days a school can wait after the due date. */
    public const MAX_DAYS = 365;

    /** Day of the month: up to the 28th, so every month has it. */
    public const MAX_MONTH_DAY = 28;

    public function __construct(private readonly ActivityLogger $activity) {}

    /** @return array{rule: string, days: int, month_day: int} */
    public function current(): array
    {
        $saved = FeeBillingRule::current();
        $rule = in_array($saved->defaulter_rule, self::RULES, true) ? $saved->defaulter_rule : self::DAYS;

        return [
            'rule' => $rule,
            'days' => min(self::MAX_DAYS, max(0, (int) ($saved->defaulter_days ?? 0))),
            'month_day' => min(self::MAX_MONTH_DAY, max(1, (int) ($saved->defaulter_month_day ?? 20))),
        ];
    }

    /**
     * A fee line due before this day is defaulted on $on (today when null).
     *
     *  - DAYS n: $on minus n days - due on the 10th with 5 days shows on the 16th.
     *  - MONTH_DAY d: after the d-th, every line due this month or earlier
     *    (and before today); on or before the d-th, only those of earlier
     *    months.
     */
    public function lateBefore(?CarbonInterface $on = null): CarbonImmutable
    {
        $on = CarbonImmutable::parse($on ?? today())->startOfDay();
        $rule = $this->current();

        if ($rule['rule'] === self::MONTH_DAY) {
            return $on->day > $rule['month_day'] ? $on : $on->startOfMonth();
        }

        return $on->subDays($rule['days']);
    }

    /** Is a fee due on this day defaulted on $on? */
    public function isLate(CarbonInterface $dueDate, ?CarbonInterface $on = null): bool
    {
        return CarbonImmutable::parse($dueDate)->startOfDay()->lt($this->lateBefore($on));
    }

    /** "5 days after the due date", "After the 20th of the month it is due". */
    public function describe(?array $rule = null): string
    {
        $rule ??= $this->current();

        if ($rule['rule'] === self::MONTH_DAY) {
            return __('After the :day of the month it is due', ['day' => self::ordinal($rule['month_day'])]);
        }

        return $rule['days'] === 0
            ? __('The day after the due date')
            : trans_choice('{1}1 day after the due date|[2,*]:count days after the due date', $rule['days'], ['count' => $rule['days']]);
    }

    /** Save the setting. Logged when it changes. */
    public function save(string $rule, int $days, int $monthDay): FeeBillingRule
    {
        if (! in_array($rule, self::RULES, true)) {
            throw DomainRefusal::forField('defaulterRule', __('Pick when a fee counts as defaulted.'));
        }

        if ($rule === self::DAYS && ($days < 0 || $days > self::MAX_DAYS)) {
            throw DomainRefusal::forField('defaulterDays', __('Type a number of days from 0 to :max.', ['max' => self::MAX_DAYS]));
        }

        if ($rule === self::MONTH_DAY && ($monthDay < 1 || $monthDay > self::MAX_MONTH_DAY)) {
            throw DomainRefusal::forField('defaulterMonthDay', __('Type a day of the month from 1 to :max.', ['max' => self::MAX_MONTH_DAY]));
        }

        $before = $this->current();
        $after = ['rule' => $rule, 'days' => $days, 'month_day' => $monthDay];

        $saved = FeeBillingRule::query()->updateOrCreate([], [
            'defaulter_rule' => $rule,
            'defaulter_days' => $days,
            'defaulter_month_day' => $monthDay,
        ]);

        if ($this->describe($before) !== $this->describe($after)) {
            $this->activity->log(
                'fee.defaulter_rule',
                'A fee now counts as defaulted: '.$this->describe($after),
                $saved,
                ['defaulter_rule' => ['from' => $this->describe($before), 'to' => $this->describe($after)]],
            );
        }

        return $saved;
    }

    /** "20th", "1st", "22nd". */
    public static function ordinal(int $day): string
    {
        $suffix = in_array($day % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$day % 10] ?? 'th');

        return $day.$suffix;
    }
}
