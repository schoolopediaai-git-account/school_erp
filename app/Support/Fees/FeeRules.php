<?php

namespace App\Support\Fees;

use App\Models\FeeBillingRule;
use App\Models\FeeFineRule;
use Illuminate\Support\Carbon;

/**
 * Every number the fee module argues about, in one file (M08-01, M08-06).
 *
 * **Read this before changing anything here.** Thirteen of these are the
 * accountant's to decide and have not been signed yet
 * (`docs/rules/fees.md`). Three were settled by the owner on 2026-09-19 and
 * are marked (one of them, where a mid-year bill starts, is the school's own
 * choice since 2026-10-06). Everything else is the *proposed default* from
 * `docs/design/fees-module.md` §5, implemented so the module works end to end
 * and can be demonstrated.
 *
 * That is a deliberate trade, and this file is the whole of its cost: when the
 * sheet comes back signed, changing a rule is editing a constant here and
 * re-running the tests - not hunting through screens. Nothing outside this file
 * may hard-code any of these numbers.
 *
 * Each constant names the question it answers, so a signed sheet can be walked
 * down this file line by line.
 */
class FeeRules
{
    // ------------------------------------------------- settled by the owner

    /**
     * Concessions are a flat rupee amount. Never a percentage.
     *
     * Owner, 2026-09-19. Two concessions on one head add up and together stop
     * at the gross - the bill reaches zero and no further. The cost is that a
     * concession does not follow a fee rise; see design §5.2.
     */
    public const CONCESSION_IS_FLAT = true;

    /**
     * Where a mid-year admission's bill starts, until the school saves its own
     * choice on Fee setup (FeeBillingRule).
     *
     * Owner, 2026-09-19: from the instalment they join in - instalments
     * already past are never raised. Owner, 2026-10-06: the school may choose
     * SESSION_START instead, when every instalment is raised and the ones
     * already due fall due on the admission date (so no fine runs from a day
     * before the child arrived). Whether the joining instalment is itself
     * pro-rated is question 8 - until it is answered it is charged whole.
     */
    public const MID_YEAR_FROM = self::MID_YEAR_FROM_JOINING;

    /** Billed from the instalment the child joins in. The shipped default. */
    public const MID_YEAR_FROM_JOINING = 'JOINING';

    /** Billed every instalment of the session, whenever the child joined. */
    public const MID_YEAR_FROM_SESSION_START = 'SESSION_START';

    /**
     * A transfer certificate carries no refund rule.
     *
     * Owner, 2026-09-19. Not-yet-due instalments are cancelled; everything
     * else is a judgement, made through a named action with a reason. Nothing
     * in the code proposes a refund figure.
     */
    public const TC_HAS_NO_REFUND_RULE = true;

    // --------------------------------------- proposed, awaiting a signature

    /** Q1 · A part payment clears the oldest due date first. */
    public const ALLOCATE_OLDEST_FIRST = true;

    /**
     * Q1 · Within one bill line, the fee is cleared before the fine. A part
     * payment never touches the late fee: the fine stays owed on its own until
     * it is paid in full or waived (owner, 2026-11-17).
     */
    public const ALLOCATE_FINE_BEFORE_PRINCIPAL = false;

    /** Q2 · Over-payment is held as a credit and applied to the next instalment. */
    public const HOLD_ADVANCE = true;

    /** Q3 · No ceiling on total concession beyond the fee itself. */
    public const CONCESSION_CEILING = null;

    /** Q4 · A concession reduces the fee only, never the fine. */
    public const CONCESSION_TOUCHES_FINE = false;

    /** Q5a · Days after the due date before a fine starts. */
    public const FINE_GRACE_DAYS = 7;

    /**
     * Q5b · FLAT · PER_DAY · PERCENT_PER_MONTH · PER_MONTH_STEP, or NONE. The school sets its
     * own on Fee setup (FeeFineRule); these four are the rule until it does.
     */
    public const FINE_MODE = self::FINE_PER_DAY;

    public const FINE_NONE = 'NONE';

    public const FINE_FLAT = 'FLAT';

    public const FINE_PER_DAY = 'PER_DAY';

    public const FINE_PERCENT_PER_MONTH = 'PERCENT_PER_MONTH';

    /**
     * The amount for the 1st month late, twice it in the 2nd, three times in
     * the 3rd ... up to the rule's max_months (owner, 2026-11-24). A month is
     * a calendar month or part of one, counted from the first day late - so
     * 28, 29, 30 or 31 days, and a 366-day year, come out right (owner,
     * 2026-11-25; calendarMonthsLate()).
     */
    public const FINE_PER_MONTH_STEP = 'PER_MONTH_STEP';

    /** Q5b · Rupees per day late, for PER_DAY. */
    public const FINE_PER_DAY_AMOUNT = 50.0;

    /** Q5b · Percent per month or part month, for PERCENT_PER_MONTH. */
    public const FINE_PERCENT = 2.0;

    /** Q5c · A fine never exceeds this share of the instalment. Null = no cap. */
    public const FINE_CAP_PERCENT = 10.0;

    /** Q5d · Sundays, holidays and the summer break all count as late days. */
    public const FINE_COUNTS_EVERY_DAY = true;

    /** Q5e · A fine is calculated on the unpaid fee only, never on a fine. */
    public const FINE_ON_FINE = false;

    /** Q6 · A carried-forward balance accrues no new fine. */
    public const FINE_ON_CARRIED_FORWARD = false;

    /** Q9b · A write-off above this needs a second approval. Null = always one person. */
    public const WRITE_OFF_SECOND_APPROVAL_ABOVE = 5000.0;

    /**
     * Q9c · A concession typed at the counter (Collect fees -> Concession ->
     * Type an amount) that takes a student's counter concessions this session
     * above the school's limit needs somebody with fees.concession.approve
     * (the principal). Below it, fees.concession is enough. The school sets
     * its own limit on Fee setup -> Settings (owner, 2026-11-26,
     * FeeBillingRule::counter_concession_limit); this is the figure until it
     * does.
     */
    public const COUNTER_CONCESSION_LIMIT = 5000.0;

    /** Q10 · A receipt may be cancelled any time, with a reason. Null = no window. */
    public const RECEIPT_CANCEL_WINDOW_DAYS = null;

    /** Q11a · One receipt series for the whole school, not one per mode. */
    public const RECEIPT_SERIES_PER_MODE = false;

    /** Q11b · The series restarts each session, with the session in the number. */
    public const RECEIPT_SERIES_PER_SESSION = true;

    /** Q12 · Transport and hostel are fee heads on the same bill. */
    public const TRANSPORT_ON_SAME_BILL = true;

    /** Q13 · A yearly amount that will not divide puts the remainder first. */
    public const SPLIT_REMAINDER_ON_FIRST = true;

    /**
     * Q14 · How many months before a session its admissions open.
     *
     * Decides who is a **new admission** for a head charged to new admissions
     * only (the admission fee). A child admitted in February for the session
     * that starts in April is new to it, though admitted before it began; a
     * child admitted three years ago is not. A student with an enrolment in
     * an earlier session is never new, whatever the date.
     */
    public const NEW_ADMISSION_WINDOW_MONTHS = 4;

    // ------------------------------------------------------------- helpers

    /**
     * What the fine comes to on an unpaid amount, so many days past grace.
     *
     * The one place the fine is worked out. The cap is applied last, against
     * the instalment it belongs to, and the result is rounded once (§5.4).
     */
    public static function fine(float $unpaid, int $daysPastGrace, float $instalmentAmount, ?int $monthsLate = null): float
    {
        // Months late by the calendar when the caller knows the first day late
        // (FeeDemand::fineMonthsLate); 30-day months only for a bare count of days.
        $months = $daysPastGrace <= 0 ? 0 : ($monthsLate ?? (int) ceil($daysPastGrace / 30));

        if ($daysPastGrace <= 0 || $unpaid <= 0) {
            return 0.0;
        }

        // The school's own rule, set on Fee setup.
        $rule = FeeFineRule::current();

        $fine = match ($rule->mode) {
            self::FINE_FLAT => (float) $rule->amount,
            self::FINE_PER_DAY => (float) $rule->amount * $daysPastGrace,
            self::FINE_PERCENT_PER_MONTH => $unpaid * ((float) $rule->percent / 100) * $months,
            self::FINE_PER_MONTH_STEP => (float) $rule->amount * ($rule->max_months === null ? $months : min($months, $rule->max_months)),
            default => 0.0,
        };

        if ($rule->cap_percent !== null) {
            $fine = min($fine, $instalmentAmount * ((float) $rule->cap_percent / 100));
        }

        return Money::round($fine);
    }

    /**
     * How late a line is, in the unit the school's late fee counts in (owner,
     * 2026-11-24): months for a monthly rule (% per month, Grows each month),
     * days for the rest. Counted from the end of the days of grace, the same
     * as fine() - "2 months late" is the 2nd month's late fee.
     */
    public static function lateText(int $daysPastGrace, ?int $monthsLate = null): string
    {
        if (in_array(FeeFineRule::current()->mode, [self::FINE_PERCENT_PER_MONTH, self::FINE_PER_MONTH_STEP], true)) {
            $months = $daysPastGrace <= 0 ? 0 : ($monthsLate ?? (int) ceil($daysPastGrace / 30));

            return trans_choice('{1}1 month late|[2,*]:count months late', $months, ['count' => $months]);
        }

        return trans_choice('{1}1 day late|[2,*]:count days late', $daysPastGrace, ['count' => $daysPastGrace]);
    }

    /**
     * Months late for PER_MONTH_STEP: 30 days or part of them each, counted
     * from the end of the days of grace, never past the limit (null = none).
     */
    public static function monthsLate(int $daysPastGrace, ?int $maxMonths): int
    {
        $months = (int) ceil(max(0, $daysPastGrace) / 30);

        return $maxMonths === null ? $months : min($months, $maxMonths);
    }

    /**
     * Calendar months late, a part month counting as one: day 1 late is in
     * month 1, the same date a month on starts month 2, and so on. A month
     * runs to the same date the next month (31 January -> 28 or 29 February),
     * so the length of each month and a leap year are counted as they fall
     * (owner, 2026-11-25). 0 before the first day late.
     */
    public static function calendarMonthsLate(Carbon $firstDayLate, Carbon $on): int
    {
        $first = $firstDayLate->copy()->startOfDay();
        $on = $on->copy()->startOfDay();

        if ($on->lt($first)) {
            return 0;
        }

        $months = 1;

        while ($first->copy()->addMonthsNoOverflow($months)->lte($on)) {
            $months++;
        }

        return $months;
    }

    /** Does a write-off of this size need a second person? */
    public static function needsSecondApproval(float $amount): bool
    {
        return self::WRITE_OFF_SECOND_APPROVAL_ABOVE !== null
            && $amount > self::WRITE_OFF_SECOND_APPROVAL_ABOVE;
    }

    /** The school's counter concession limit, in rupees (Fee setup -> Settings). */
    public static function counterConcessionLimit(): float
    {
        return FeeBillingRule::current()->counterConcessionLimit();
    }

    /** Does a counter concession that brings the student's total to this need an approver? */
    public static function counterConcessionNeedsApprover(float $studentTotal): bool
    {
        return $studentTotal > self::counterConcessionLimit();
    }

    /**
     * Which rules are still only proposals.
     *
     * The collect screen shows this as a quiet note during the demo, so nobody
     * mistakes a working number for a signed one.
     *
     * @return list<string>
     */
    public static function unsigned(): array
    {
        return [
            __('How a part payment is allocated'),
            __('What happens to an over-payment'),
            __('Any ceiling on total concession'),
            __('Rounding'),
            __('Write-off authority and approval'),
            __('Receipt cancellation and numbering'),
        ];
    }
}
