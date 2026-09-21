<?php

namespace App\Support\Fees;

/**
 * Every number the fee module argues about, in one file (M08-01, M08-06).
 *
 * **Read this before changing anything here.** Thirteen of these are the
 * accountant's to decide and have not been signed yet
 * (`docs/rules/fees.md`). Three were settled by the owner on 2026-09-19 and
 * are marked. Everything else is the *proposed default* from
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
     * A mid-year admission is billed from the instalment they join in.
     *
     * Owner, 2026-09-19. Instalments already past are never raised. Whether
     * the joining instalment is itself pro-rated is question 8, still open -
     * and until it is answered it is charged whole.
     */
    public const BILL_FROM_JOINING_INSTALMENT = true;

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

    /** Q1 · Within one bill line, the fine is cleared before the fee. */
    public const ALLOCATE_FINE_BEFORE_PRINCIPAL = true;

    /** Q2 · Over-payment is held as a credit and applied to the next instalment. */
    public const HOLD_ADVANCE = true;

    /** Q3 · No ceiling on total concession beyond the fee itself. */
    public const CONCESSION_CEILING = null;

    /** Q4 · A concession reduces the fee only, never the fine. */
    public const CONCESSION_TOUCHES_FINE = false;

    /** Q5a · Days after the due date before a fine starts. */
    public const FINE_GRACE_DAYS = 7;

    /** Q5b · FLAT · PER_DAY · PERCENT_PER_MONTH. */
    public const FINE_MODE = self::FINE_PER_DAY;

    public const FINE_FLAT = 'FLAT';

    public const FINE_PER_DAY = 'PER_DAY';

    public const FINE_PERCENT_PER_MONTH = 'PERCENT_PER_MONTH';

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
    public static function fine(float $unpaid, int $daysPastGrace, float $instalmentAmount): float
    {
        if ($daysPastGrace <= 0 || $unpaid <= 0) {
            return 0.0;
        }

        $fine = match (self::FINE_MODE) {
            self::FINE_FLAT => self::FINE_PER_DAY_AMOUNT,
            self::FINE_PER_DAY => self::FINE_PER_DAY_AMOUNT * $daysPastGrace,
            self::FINE_PERCENT_PER_MONTH => $unpaid * (self::FINE_PERCENT / 100) * (int) ceil($daysPastGrace / 30),
            default => 0.0,
        };

        if (self::FINE_CAP_PERCENT !== null) {
            $fine = min($fine, $instalmentAmount * (self::FINE_CAP_PERCENT / 100));
        }

        return Money::round($fine);
    }

    /** Does a write-off of this size need a second person? */
    public static function needsSecondApproval(float $amount): bool
    {
        return self::WRITE_OFF_SECOND_APPROVAL_ABOVE !== null
            && $amount > self::WRITE_OFF_SECOND_APPROVAL_ABOVE;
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
            'How a part payment is allocated',
            'What happens to an over-payment',
            'Any ceiling on total concession',
            'The late fee — grace, rate and cap',
            'Rounding',
            'Write-off authority and approval',
            'Receipt cancellation and numbering',
        ];
    }
}
