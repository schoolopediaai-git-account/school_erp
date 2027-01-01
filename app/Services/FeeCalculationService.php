<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Models\FeeInstalmentSplit;
use App\Models\FeeLedgerEntry;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptLine;
use App\Models\FeeTcAdjustmentLine;
use App\Models\Student;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a student owes today, and how a payment is spread across it (M08-06).
 *
 * The single source of truth for every figure the module shows. The collect
 * screen, the dues list, the defaulter report, the parent portal and the API
 * all ask this class - which is the one thing the legacy ERP never did, and the
 * reason no two of its reports agreed.
 *
 * **Everything it decides comes from `FeeRules`.** Not one number is written
 * here, so a signed rule sheet is a constant changed in one file and a test
 * re-run (M08-01).
 *
 * One pattern runs through it, and it is worth naming because it is what keeps
 * the ledger honest: **post the difference between what the rules say and what
 * the ledger already holds.** Concessions and fines are both computed from
 * rules, both change over time, and both must end up as real entries or the
 * balance would be a lie. So `refresh()` works out the right figure, subtracts
 * what has been posted, and posts only the gap. Run it twice and nothing moves
 * the second time.
 */
class FeeCalculationService
{
    /** How a waived late fee's ledger entry begins - how it is told from any other waiver. */
    public const FINE_WAIVED = 'Fine waived:';

    /** Concession entries that no rule posted, so no rule's refresh takes back. */
    private const NOT_A_RULE = [FeeLedgerEntry::REF_RTE_SHORTFALL, FeeLedgerEntry::REF_COUNTER_CONCESSION];

    /** Grants read once per student per session, for one request. */
    private array $grantCache = [];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeLedgerService $ledger,
    ) {}

    // ---------------------------------------------------------- concessions

    /**
     * What the rules say this bill line's concession should be.
     *
     * Flat amounts, added up, stopping at the gross - the bill reaches zero and
     * no further (FeeRules::CONCESSION_IS_FLAT, owner 2026-09-19).
     *
     * Two things have to happen for the figure to be right, and getting either
     * wrong multiplies what the school gives away:
     *
     *   1. **A year's concession is split across the instalments**, the same
     *      way the fee is, so ₹10,000 against a quarterly tuition comes off
     *      ₹2,500 at a time rather than wiping out the first quarter.
     *   2. **An instalment's share is then divided between the heads it
     *      covers**, not given to each of them. A concession that covers
     *      everything, on a bill with tuition and a bus fee, is one concession
     *      - not two.
     */
    public function entitledConcession(FeeDemand $demand, Carbon|string|null $on = null, ?FeeConcessionGrant $extra = null): float
    {
        // A one-off charge (a library fine) is on no price list, so no
        // concession rule reaches it.
        if ($demand->isOneOff()) {
            return 0.0;
        }

        // A month of a quarter paid month by month: the quarter's own
        // concession was already inside what moved onto the months. Only what
        // the rules give the quarter beyond that - a grant approved since -
        // is spread over its months.
        if ($demand->isSplitPart()) {
            return $this->splitPartConcession($demand, $on, $extra);
        }

        // $extra: a grant not yet saved, for "what would this save" before
        // it is given (FeeCounterConcessionService::grantPreview).
        $grants = $this->grantsFor($demand->student_id, $demand->academic_session_id)
            ->when($extra !== null, fn (Collection $all) => $all->concat([$extra]))
            ->filter(fn (FeeConcessionGrant $grant) => $grant->appliesOn($on ?? $demand->due_date));

        if ($grants->isEmpty()) {
            return 0.0;
        }

        $instalments = max(1, (int) $demand->assignment?->version?->structure?->plan?->instalment_count);
        $seq = (int) $demand->instalment_seq;

        // The other lines of this same instalment, in a fixed order, so the
        // share each one gets does not move between two runs.
        $siblings = FeeDemand::query()
            ->where('fee_assignment_id', $demand->fee_assignment_id)
            ->where('instalment_seq', $seq)
            // The quarter stands for its months: they are not lines of
            // their own here, or one fee would take two shares.
            ->where('split_part', 0)
            ->with('head')
            ->orderBy('fee_head_id')
            ->get();

        $mine = 0.0;

        foreach ($grants as $grant) {
            $yearly = (float) $grant->concession->amount;

            if ($grant->concession->cap_amount !== null) {
                $yearly = min($yearly, (float) $grant->concession->cap_amount);
            }

            $share = Money::split($yearly, $instalments)[$seq] ?? 0.0;

            // Spend this instalment's share across the heads this grant
            // covers, in order, capped by what each line is worth.
            foreach ($siblings as $line) {
                if ($share <= 0.004) {
                    break;
                }

                if ($line->head === null || ! $grant->concession->covers($line->head)) {
                    continue;
                }

                $take = min($share, $line->fullGross());
                $share = Money::paise($share - $take);

                if ($line->id === $demand->id) {
                    $mine += $take;
                }
            }
        }

        // Never more than the line is worth, however many grants there are -
        // and never more than the parent is left with once the government's
        // RTE share is off it, or the line would end up in credit. A
        // concession typed at the counter has taken its part already.
        $room = max(0.0, $demand->fullGross() - $this->rteCovered($demand) - $this->rteShortfall($demand) - $this->counterConcession($demand));

        return Money::round(min($mine, $room));
    }

    /**
     * One month's share of what the rules give its quarter beyond the
     * concession the quarter already held when it was split - spread over the
     * months as the fee was (FeeInstalmentSplitService::shares), never more
     * than the month is worth. A concession withdrawn after the split is not
     * taken back from the months: the quarter's own stays where it was.
     */
    private function splitPartConcession(FeeDemand $demand, Carbon|string|null $on, ?FeeConcessionGrant $extra = null): float
    {
        $quarter = $demand->splitFrom;

        if ($quarter === null || ! $quarter->isSplit()) {
            return 0.0;
        }

        $beyond = Money::paise($this->entitledConcession($quarter, $on, $extra) - $this->postedConcession($quarter));

        if ($beyond <= 0.004) {
            return 0.0;
        }

        $months = FeeDemand::query()
            ->where('split_from_id', $quarter->id)
            ->where('fee_instalment_split_id', $demand->fee_instalment_split_id)
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->orderBy('split_part')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $at = array_search((int) $demand->id, $months, true);

        if ($at === false) {
            return 0.0;
        }

        $share = FeeInstalmentSplitService::shares($beyond, count($months))[$at];

        return Money::round(min($share, (float) $demand->gross_amount));
    }

    /**
     * What has actually been posted against this line as a concession by a
     * rule. The RTE shortfall and a concession typed at the counter are
     * concession entries too, but not a rule's: each is reported on its own
     * (rteShortfall, counterConcession) and never unwound here.
     */
    public function postedConcession(FeeDemand $demand): float
    {
        return Money::paise(abs((float) $this->standingQuery($demand, FeeLedgerEntry::CONCESSION)
            ->where(fn ($q) => $q->whereNull('reference_type')->orWhereNotIn('reference_type', self::NOT_A_RULE))
            ->sum('amount')));
    }

    /**
     * What was given on this line at the counter, typed for this one student
     * (FeeCounterConcessionService) - standing, so one taken back is not.
     */
    public function counterConcession(FeeDemand $demand): float
    {
        return Money::paise(abs((float) $this->standingQuery($demand, FeeLedgerEntry::CONCESSION)
            ->where('reference_type', FeeLedgerEntry::REF_COUNTER_CONCESSION)
            ->sum('amount')));
    }

    // ------------------------------------------------------------------ RTE

    /**
     * What the government pays on this line for an RTE student - its standing
     * rte_transfer entries (design §5.10). Never owed by the parent, never
     * fined, never a due.
     */
    public function rteCovered(FeeDemand $demand): float
    {
        return Money::paise(abs($this->standing($demand, FeeLedgerEntry::RTE_TRANSFER)));
    }

    /** The part of a covered line above the government's rate: given up by the school. */
    public function rteShortfall(FeeDemand $demand): float
    {
        return Money::paise(abs((float) $this->standingQuery($demand, FeeLedgerEntry::CONCESSION)
            ->where('reference_type', FeeLedgerEntry::REF_RTE_SHORTFALL)
            ->sum('amount')));
    }

    // ---------------------------------------------------------------- fines

    /**
     * What the fine on this line comes to today.
     *
     * Calculated on the **unpaid fee** only, never on a fine already charged
     * (FeeRules::FINE_ON_FINE), and never on a balance carried forward from a
     * previous session (FeeRules::FINE_ON_CARRIED_FORWARD).
     */
    public function dueFine(FeeDemand $demand, Carbon|string|null $on = null): float
    {
        if (! $demand->isOpen()) {
            return 0.0;
        }

        // Late fees stopped on Fee setup ("Remove unpaid late fees"): the
        // line keeps what it has - the late fee paid - and nothing is added
        // until "Work out late fees now" (FeeFineResetService).
        if (! FeeFineRule::current()->is_active) {
            return $this->postedFine($demand);
        }

        // A one-off charge is a fine already (a library fine): it never
        // attracts a late fee of its own.
        if ($demand->isOneOff()) {
            return 0.0;
        }

        if (! FeeRules::FINE_ON_CARRIED_FORWARD && $this->isCarriedForward($demand)) {
            return 0.0;
        }

        // Not a day before the rule's "Counted from" date (owner, 2026-11-25).
        $days = $demand->fineDaysLate($on);

        if ($days <= 0) {
            return 0.0;
        }

        return FeeRules::fine(max(0, $this->unpaidFee($demand)), $days, (float) $demand->gross_amount, $demand->fineMonthsLate($on));
    }

    /**
     * The fee still unpaid on a line - the fine already charged does not
     * attract one. The RTE share and its shortfall are nobody's late payment.
     * Zero or less: the fee is paid, and its late fee is settled with it.
     */
    private function unpaidFee(FeeDemand $demand): float
    {
        return Money::paise(
            (float) $demand->gross_amount
            - $this->postedConcession($demand)
            - $this->counterConcession($demand)
            - $this->rteCovered($demand)
            - $this->rteShortfall($demand)
            // A fee waived (not the late fee waived) is not owed, so it is
            // never late either (owner, 2026-11-24).
            - $this->feeWaivedSoFar($demand)
            // Only what was paid of the fee: the late fee paid is not fee. A
            // fine later waived was not paid (fineSettled()): that money is fee.
            - ($this->paidSoFar($demand) - min(
                $this->finePaidSoFar($demand),
                max(0.0, $this->postedFine($demand) - $this->fineWaivedSoFar($demand)),
            ))
        );
    }

    /**
     * The fee given up on a line after it fell due: waivers and adjustments,
     * without the late fee waived (Waive fine), which is not fee.
     */
    public function feeWaivedSoFar(FeeDemand $demand): float
    {
        return Money::paise($this->reliefSoFar($demand) - $this->fineWaivedSoFar($demand));
    }

    /**
     * A line whose fee is cleared with the help of a concession, a fee waiver
     * or the RTE share takes no unpaid late fee (owner, 2026-11-24: "balance
     * 0 hoga to usmain fine apply nahi hoga"). What is left of the late fee
     * is what was already paid or waived; null when the rule does not apply.
     * A fee cleared by payments alone keeps its late fee owing (fee first,
     * 2026-11-17), or paying just the fee would skip every late fee.
     */
    private function fineAfterRelief(FeeDemand $demand): ?float
    {
        if ($this->unpaidFee($demand) > 0.004) {
            return null;
        }

        $given = $this->postedConcession($demand) + $this->counterConcession($demand)
            + $this->rteCovered($demand) + $this->rteShortfall($demand) + $this->feeWaivedSoFar($demand);

        if ($given <= 0.004) {
            return null;
        }

        $posted = $this->postedFine($demand);
        $waived = min($posted, $this->fineWaivedSoFar($demand));

        // As fineSettled(): a waiver wins, only the rest counts as paid.
        return Money::paise($waived + min($this->finePaidSoFar($demand), max(0.0, $posted - $waived)));
    }

    public function postedFine(FeeDemand $demand): float
    {
        return Money::paise($this->standing($demand, FeeLedgerEntry::FINE));
    }

    /** What has been received against this line. */
    public function paidSoFar(FeeDemand $demand): float
    {
        return Money::paise(abs($this->standing($demand, FeeLedgerEntry::PAYMENT)));
    }

    /**
     * What was given up or corrected on this line after it fell due: waivers
     * (stored negative) and adjustments (either sign). Positive means less is
     * owed. Without it a waived line would still read as owing.
     */
    public function reliefSoFar(FeeDemand $demand): float
    {
        // What a split moved onto the monthly lines is not relief: the
        // months owe it (FeeInstalmentSplitService).
        $adjusted = (float) $this->standingQuery($demand, FeeLedgerEntry::ADJUSTMENT)
            ->where(fn ($q) => $q->whereNull('reference_type')->orWhere('reference_type', '!=', FeeInstalmentSplit::LEDGER_REF))
            ->sum('amount');

        return Money::paise(-($this->standing($demand, FeeLedgerEntry::WAIVER) + $adjusted));
    }

    /**
     * The part of reliefSoFar() that is the late fee waived (Waive fine), so
     * the counter can show the fine as what is left of it after the waiver.
     */
    public function fineWaivedSoFar(FeeDemand $demand): float
    {
        return Money::paise(abs((float) $this->standingQuery($demand, FeeLedgerEntry::WAIVER)
            ->where('reason', 'like', self::FINE_WAIVED.'%')
            ->sum('amount')));
    }

    /**
     * The late fee paid on a line: the fine part of every receipt not
     * cancelled. The receipt carries the split; the ledger holds one payment.
     */
    public function finePaidSoFar(FeeDemand $demand): float
    {
        return Money::paise((float) FeeReceiptLine::query()
            ->where('fee_demand_id', $demand->id)
            ->whereHas('receipt', fn ($q) => $q->where('status', FeeReceipt::ISSUED))
            ->sum('fine_amount'));
    }

    /**
     * How the late fee on a line was settled: [paid, waived]. A fine is
     * either paid or waived, never both - a waiver wins, and only what is
     * left after it counts as paid. A receipt from before 2026-11-17 (fine
     * first) may say it paid a fine that was waived after; that money paid
     * the fee.
     *
     * @return array{0: float, 1: float}
     */
    private function fineSettled(FeeDemand $demand, float $fine): array
    {
        $waived = Money::paise(min($fine, $this->fineWaivedSoFar($demand)));
        $paid = Money::paise(min($this->finePaidSoFar($demand), max(0.0, $fine - $waived)));

        return [$paid, $waived];
    }

    /**
     * The late fee still owed on a line: the fine less what was paid of it and
     * what was waived of it - never more than the line owes. Part payments go
     * to the fee, so this stays until the fine is paid or waived.
     */
    private function fineOwing(float $fine, float $finePaid, float $fineWaived, float $balance): float
    {
        return Money::paise(max(0.0, min($balance, $fine - $finePaid - $fineWaived)));
    }

    /**
     * Every fee assigned to a student this session - paid, open or written
     * off - line by line, with the same figures quote() uses. What the
     * counter shows as "fees assigned", and the dues report under Details.
     *
     * @return array{lines: list<array<string, mixed>>, totals: array<string, float>}
     */
    public function sheet(Student $student, Carbon|string|null $on = null, ?int $sessionId = null): array
    {
        $on = Carbon::parse($on ?? now());
        $lines = [];
        $totals = ['gross' => 0.0, 'concession' => 0.0, 'fine' => 0.0, 'relief' => 0.0, 'paid' => 0.0, 'balance' => 0.0, 'rte' => 0.0, 'carried' => 0.0];

        $demands = FeeDemand::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->with(['head', 'assignment.version.structure.plan'])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();

        // Lines closed by "TC taken" (FeeTcAdjustmentService), with what was
        // closed: shown as TC taken, not as written off.
        $tcClosed = FeeTcAdjustmentLine::query()
            ->whereIn('fee_demand_id', $demands->modelKeys())
            ->whereHas('adjustment', fn ($q) => $q->whereNull('undone_at'))
            ->get()
            ->mapWithKeys(fn ($l) => [(int) $l->fee_demand_id => Money::paise((float) $l->adjusted_fee + (float) $l->adjusted_fine)])
            ->all();

        foreach ($demands as $demand) {
            // A quarter made monthly with nothing paid or given on it before:
            // all of it is on its months, which are listed instead.
            if ($demand->isSplit() && (float) $demand->gross_amount < 0.005) {
                continue;
            }

            $open = $demand->status === FeeDemand::OPEN;
            // A closed line keeps what was posted; an open one is worked out
            // to today, as the counter would charge it.
            // The RTE shortfall shows as concession - the school gave it up -
            // and the government's share in a column of its own.
            $rte = $this->rteCovered($demand);
            $concession = Money::paise(($open ? max($this->postedConcession($demand), $this->entitledConcession($demand, $on)) : $this->postedConcession($demand))
                + $this->rteShortfall($demand) + $this->counterConcession($demand));
            $fine = $open ? $this->fineNow($demand, $on) : $this->postedFine($demand);
            $paid = $this->paidSoFar($demand);
            $relief = $this->reliefSoFar($demand);
            // Brought into a later year (Previous year pending fees): owed
            // there, not here - neither paid nor waived.
            $carried = $this->carriedOut($demand);
            $balance = max(0.0, Money::paise((float) $demand->gross_amount + $fine - $concession - $rte - $paid - $relief - $carried));
            [$finePaid, $fineWaived] = $this->fineSettled($demand, $fine);

            $line = [
                'demand' => $demand,
                'head' => $demand->head?->name,
                'instalment' => $demand->instalment_seq,
                // "Instalment 2", or "August (from Jul-Sep)" for a month of a
                // quarter paid month by month.
                'label' => $this->lineLabel($demand),
                'split' => $demand->isSplit(),
                'due_date' => $demand->due_date,
                'days_overdue' => $balance > 0.004 ? $demand->daysOverdue($on) : 0,
                'months_overdue' => $balance > 0.004 ? $demand->monthsOverdue($on) : 0,
                // "N months late" only where a late fee can be: not on an old
                // line due before the late fee's From date with none on it (owner, 2026-11-25).
                'late_shown' => $balance > 0.004 && $demand->daysOverdue($on) > 0 && ! ($demand->beforeFineStart() && $fine <= 0.004),
                'gross' => (float) $demand->gross_amount,
                'concession' => $concession,
                'fine' => $fine,
                'relief' => $relief,
                // Of the relief, the late fee waived - never more than the fine.
                'fine_waived' => $fineWaived,
                // Of the payments, the late fee paid.
                'fine_paid' => $finePaid,
                'fine_owing' => $this->fineOwing($fine, $finePaid, $fineWaived, $balance),
                'paid' => $paid,
                'rte' => $rte,
                'carried' => $carried,
                'balance' => $balance,
                // Closed by "TC taken": what was closed (part of relief).
                'tc_adjusted' => $tcClosed[(int) $demand->id] ?? 0.0,
                'status' => match (true) {
                    $demand->status === FeeDemand::WRITTEN_OFF && isset($tcClosed[(int) $demand->id]) => 'TC_TAKEN',
                    $demand->status === FeeDemand::WRITTEN_OFF => 'WRITTEN_OFF',
                    $demand->status === FeeDemand::CARRIED => 'CARRIED',
                    // Settled by the government's share, not by the parent.
                    $balance <= 0.004 && $rte > 0.004 && $paid <= 0.004 => 'RTE',
                    $balance <= 0.004 => 'PAID',
                    $paid > 0.004 || $relief > 0.004 => 'PART_PAID',
                    $demand->daysOverdue($on) > 0 => 'OVERDUE',
                    default => 'DUE',
                },
            ];

            $lines[] = $line;

            foreach (array_keys($totals) as $key) {
                $totals[$key] = Money::paise($totals[$key] + $line[$key]);
            }
        }

        return ['lines' => $lines, 'totals' => $totals];
    }

    // -------------------------------------------------------------- refresh

    /**
     * Bring the ledger up to date with the rules, and post only the gap.
     *
     * Called before anything is quoted or collected, and by the nightly fine
     * run. Idempotent by construction: it posts differences, so running it
     * twice moves nothing the second time.
     *
     * `$fines` false brings concessions up to date and leaves fines alone.
     *
     * @return array{concession: float, fine: float} what this call posted
     */
    public function refresh(Student $student, Carbon|string|null $on = null, ?int $sessionId = null, bool $fines = true): array
    {
        // A grant may have been approved since this instance last looked.
        $this->grantCache = [];

        $on = Carbon::parse($on ?? now());
        $posted = ['concession' => 0.0, 'fine' => 0.0];

        DB::transaction(function () use ($student, $on, $sessionId, $fines, &$posted) {
            foreach ($this->openDemands($student, $sessionId) as $demand) {
                $entitled = $this->entitledConcession($demand, $on);
                $already = $this->postedConcession($demand);
                $concessionGap = Money::paise($entitled - $already);

                if ($concessionGap > 0.004) {
                    $this->ledger->concession($demand, $concessionGap, $on, 'Concession applied by rule');
                    $posted['concession'] += $concessionGap;
                } elseif ($concessionGap < -0.004) {
                    // A grant was revoked or narrowed, so the ledger is holding
                    // more concession than the rules now allow. Reverse what
                    // was posted and re-post the right figure rather than
                    // nibbling at entries: the statement then reads as one
                    // correction, and nothing was edited to get there.
                    $this->unwindConcession($demand, 'Concession revoked or reduced');

                    if ($entitled > 0.004) {
                        $this->ledger->concession($demand, $entitled, $on, 'Concession re-applied by rule');
                    }

                    $posted['concession'] += $concessionGap;
                }

                // Concessions only - the RTE conversion's first step, before
                // the covered fee has moved and could look late.
                if (! $fines) {
                    continue;
                }

                // Cleared with a concession or waiver: the unpaid late fee
                // comes off, the part paid or waived stays (fineAfterRelief).
                $afterRelief = $this->isCarriedForward($demand) ? null : $this->fineAfterRelief($demand);

                if ($afterRelief !== null) {
                    $cut = Money::paise($this->postedFine($demand) - $afterRelief);

                    if ($cut > 0.004) {
                        $this->cutFineTo($demand, $afterRelief, $on);
                        $posted['fine'] -= $cut;
                    }

                    continue;
                }

                $due = $this->dueFine($demand, $on);
                $fineGap = Money::paise($due - $this->postedFine($demand));

                if ($fineGap > 0.004) {
                    $this->ledger->fine($demand, $fineGap, $on, 'Late fee');
                    $posted['fine'] += $fineGap;
                } elseif ($fineGap < -0.004 && ! $this->isCarriedForward($demand) && $this->unpaidFee($demand) > 0.004) {
                    // The school lowered its late fee, or gave more days before
                    // it starts: a line still owing its fee is charged by the
                    // rule as it is now. Reversed and re-posted, never edited -
                    // as a revoked concession is above. A line whose fee is
                    // paid keeps the late fee it was paid with: the fee owing
                    // nothing makes the rule say 0, which is not the school
                    // lowering anything (owner, 2026-10-24 - the paid late fee
                    // was being reversed into a credit on the next collect).
                    $this->rechargeFine($demand, $due, $on);
                    $posted['fine'] += $fineGap;
                }
            }
        });

        return $posted;
    }

    // ---------------------------------------------------------------- quote

    /**
     * Everything the collect screen shows, in one read.
     *
     * Read-only: it reports the fine that *would* be posted rather than posting
     * it, so opening a student's page never moves money. `collect()` refreshes
     * first, which is why the counter and this screen cannot disagree.
     *
     * `fines` false reads only the fine already posted, never the rule's
     * figure for the day (a payment brought over from the old ERP).
     *
     * @return array{lines: list<array<string, mixed>>, total: float, overdue: float, advance: float}
     */
    public function quote(Student $student, Carbon|string|null $on = null, ?int $sessionId = null, bool $fines = true): array
    {
        $on = Carbon::parse($on ?? now());
        $lines = [];
        $total = 0.0;
        $overdue = 0.0;

        foreach ($this->openDemands($student, $sessionId) as $demand) {
            $rte = $this->rteCovered($demand);
            $concession = Money::paise(max($this->postedConcession($demand), $this->entitledConcession($demand, $on)) + $this->rteShortfall($demand) + $this->counterConcession($demand));
            $fine = $fines ? $this->fineNow($demand, $on) : $this->postedFine($demand);
            $paid = $this->paidSoFar($demand);
            // Waivers and corrections count too, or a waived line reads as owed.
            $relief = $this->reliefSoFar($demand);

            // The government's RTE share is never the parent's to pay.
            $balance = Money::paise((float) $demand->gross_amount + $fine - $concession - $rte - $paid - $relief);

            if ($balance <= 0.004) {
                continue;
            }

            $days = $demand->daysOverdue($on);
            [$finePaid, $fineWaived] = $this->fineSettled($demand, $fine);

            $lines[] = [
                'demand' => $demand,
                'head' => $demand->head?->name,
                'instalment' => $demand->instalment_seq,
                'label' => $this->lineLabel($demand),
                'split' => false,
                'due_date' => $demand->due_date,
                'days_overdue' => $days,
                'months_overdue' => $days > 0 ? $demand->monthsOverdue($on) : 0,
                'late_shown' => $days > 0 && ! ($demand->beforeFineStart() && $fine <= 0.004),
                'gross' => (float) $demand->gross_amount,
                'concession' => $concession,
                'fine' => $fine,
                'relief' => $relief,
                'fine_waived' => $fineWaived,
                'fine_paid' => $finePaid,
                'fine_owing' => $this->fineOwing($fine, $finePaid, $fineWaived, $balance),
                'paid' => $paid,
                'rte' => $rte,
                'balance' => $balance,
            ];

            $total += $balance;

            if ($days > 0) {
                $overdue += $balance;
            }
        }

        return [
            'lines' => $lines,
            'total' => Money::paise($total),
            'overdue' => Money::paise($overdue),
            'advance' => $this->advanceHeld($student, $sessionId),
        ];
    }

    // ------------------------------------------------------- leaving school

    /**
     * What a student owes that has fallen due by a day, in every session -
     * the dues check a transfer certificate is refused on (M14-03).
     *
     * Only instalments due on or before the day count: a pupil leaving in
     * August owes the July quarter, not the October one they will never
     * attend. Each line is worked out as the counter would charge it that
     * day (quote()), fine included; an advance the school already holds for
     * that session is set against it, because that money is paid.
     *
     * @return array{total: float, lines: list<array<string, mixed>>}
     */
    public function dueBy(Student $student, Carbon|string $on): array
    {
        $day = Carbon::parse($on)->endOfDay();
        $total = 0.0;
        $lines = [];

        $sessions = FeeDemand::query()
            ->where('student_id', $student->id)
            ->open()
            ->distinct()
            ->pluck('academic_session_id');

        foreach ($sessions as $sessionId) {
            $quote = $this->quote($student, $day, (int) $sessionId);
            $due = array_values(array_filter($quote['lines'], fn (array $line) => $line['due_date'] !== null && $line['due_date']->lte($day)));
            $owed = Money::paise(array_sum(array_column($due, 'balance')) - $quote['advance']);

            if ($owed > 0.004) {
                $total += $owed;
                array_push($lines, ...$due);
            }
        }

        return ['total' => Money::paise($total), 'lines' => $lines];
    }

    /**
     * The last month a student's fees are paid through, in one session - "the
     * month up to which the pupil has paid school dues" on a TC.
     *
     * An instalment covers from its due month until the next one falls due,
     * and the last covers to the end of the session (the same reading as
     * FeeLedgerService). So the answer is the month before the first
     * instalment that still owes anything, or the session's last month when
     * none does. A written-off line is settled; a carried-forward one is not.
     *
     * @return array{charged: bool, month: ?Carbon} month null: nothing paid yet
     */
    public function paidUpTo(Student $student, int $sessionId, Carbon|string|null $on = null): array
    {
        $lines = collect($this->sheet($student, $on, $sessionId)['lines'])->filter(fn (array $l) => $l['due_date'] !== null);

        if ($lines->isEmpty()) {
            return ['charged' => false, 'month' => null];
        }

        $session = AcademicSession::query()->find($sessionId);

        $firstOpen = $lines
            ->groupBy(fn (array $l) => $l['due_date']->format('Y-m'))
            ->sortKeys()
            ->first(fn ($group) => collect($group)->contains(fn (array $l) => ! in_array($l['status'], ['PAID', 'WRITTEN_OFF', 'TC_TAKEN'], true)));

        if ($firstOpen === null) {
            return ['charged' => true, 'month' => $session?->ends_on?->copy()->startOfMonth() ?? $lines->max('due_date')->copy()->startOfMonth()];
        }

        $month = Carbon::parse(collect($firstOpen)->first()['due_date'])->startOfMonth()->subMonthNoOverflow();
        $opens = $session?->starts_on?->copy()->startOfMonth();

        return ['charged' => true, 'month' => $opens && $month->lt($opens) ? null : $month];
    }

    /** Money paid but not yet owed - held as a credit (FeeRules::HOLD_ADVANCE). */
    public function advanceHeld(Student $student, ?int $sessionId = null): float
    {
        $balance = (float) FeeLedgerEntry::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->sum('amount');

        return $balance < 0 ? Money::paise(abs($balance)) : 0.0;
    }

    // ------------------------------------------------------------ allocation

    /**
     * How a payment of this size would be spread.
     *
     * Oldest due date first; within one line, the fee before the fine
     * (FeeRules::ALLOCATE_OLDEST_FIRST, ALLOCATE_FINE_BEFORE_PRINCIPAL -
     * question 1 of the sheet the accountant signs).
     *
     * The split is reported, not stored as two entries: one payment entry per
     * bill line keeps the ledger simple, and the receipt carries the breakdown
     * because that is where a parent reads it.
     *
     * `$inOrder` spreads it in the order "Collect fees in order" takes fees
     * (FeeCollectionOrderService::sort): previous year lines first, then
     * instalment by instalment. The caller decides whether the school's rule
     * applies; this only orders.
     *
     * `$fineFor` (demand id => rupees) is the late fee a payment brought over
     * from a sheet or the old ERP says it paid (`fines` false). Only that much
     * is taken as fine - never a fine this ERP worked out on its own: the
     * school decides whether such a fine is received or waived (owner,
     * 2026-11-20).
     *
     * @param  array<int, float>|null  $fineFor
     * @return array{allocations: list<array{demand: FeeDemand, amount: float, fine: float, principal: float}>, unallocated: float}
     */
    public function allocate(Student $student, float $amount, Carbon|string|null $on = null, ?int $sessionId = null, ?array $onlyDemandIds = null, bool $fines = true, bool $inOrder = false, ?array $fineFor = null): array
    {
        $left = Money::paise($amount);
        $allocations = [];

        $lines = $this->quote($student, $on, $sessionId, $fines)['lines'];

        if ($inOrder) {
            $lines = app(FeeCollectionOrderService::class)->sort($lines);
        }

        // The months the cashier ticked, and no others - still oldest first.
        if ($onlyDemandIds !== null) {
            $chosen = array_map('intval', $onlyDemandIds);
            $lines = array_values(array_filter($lines, fn (array $line) => in_array((int) $line['demand']->id, $chosen, true)));
        }

        if (! FeeRules::ALLOCATE_OLDEST_FIRST) {
            $lines = array_reverse($lines);
        }

        foreach ($lines as $line) {
            if ($left <= 0.004) {
                break;
            }

            $take = min($left, $line['balance']);

            // The late fee not yet paid or waived. With the fee first (owner,
            // 2026-11-17) the fine is reached only once the fee is cleared.
            $fineOwing = $line['fine_owing'];

            // A payment brought over from a sheet or the old ERP (`fines`
            // false) pays only the fine it says it paid ($fineFor), fine
            // first; the rest goes to the fee and stops there. A fine this
            // ERP charged is never taken out of it (owner, 2026-11-20).
            if (! $fines) {
                $toFine = min($take, $fineOwing, Money::paise((float) ($fineFor[(int) $line['demand']->id] ?? 0.0)));
                $take = min($take, Money::paise($line['balance'] - $fineOwing + $toFine));
            } elseif (FeeRules::ALLOCATE_FINE_BEFORE_PRINCIPAL) {
                $toFine = min($take, $fineOwing);
            } elseif ($take < $line['balance'] - 0.004) {
                // Short of the whole line: the fee only. The late fee is never
                // part paid - it is paid all at once with the fee, or waived;
                // what is left goes on to the next line.
                $take = min($take, Money::paise($line['balance'] - $fineOwing));
                $toFine = 0.0;
            } else {
                $toFine = $fineOwing;
            }

            if ($take <= 0.004) {
                continue;
            }

            $allocations[] = [
                'demand' => $line['demand'],
                'amount' => Money::paise($take),
                'fine' => Money::paise($toFine),
                'principal' => Money::paise($take - $toFine),
            ];

            $left = Money::paise($left - $take);
        }

        return [
            'allocations' => $allocations,
            // Over-payment. Held as a credit, or refused, per FeeRules::HOLD_ADVANCE.
            'unallocated' => Money::paise($left),
        ];
    }

    // -------------------------------------------------------------- internal

    /**
     * Entries of one kind that still stand - a reversed one does not.
     *
     * A reversal is its own entry of its own type, so the balance is right
     * without any help; but a question like "how much fine has been charged"
     * has to leave out the fine somebody already took back, or a waived fine
     * would still look chargeable.
     */
    /**
     * The fine on an open line as the school's rule makes it today. A line
     * brought forward from last session keeps what it carried.
     */
    private function fineNow(FeeDemand $demand, Carbon $on): float
    {
        if ($this->isCarriedForward($demand)) {
            return $this->postedFine($demand);
        }

        // Cleared with a concession or waiver: no unpaid late fee is left.
        $afterRelief = $this->fineAfterRelief($demand);

        if ($afterRelief !== null) {
            return min($afterRelief, $this->postedFine($demand));
        }

        // The fee cleared with its late fee still owed (fee first, owner
        // 2026-11-17): the fine charged stays until it is paid or waived.
        return $this->unpaidFee($demand) <= 0.004
            ? $this->postedFine($demand)
            : $this->dueFine($demand, $on);
    }

    /**
     * Charge an open line's fine again at a lower figure: every fine entry
     * reversed, the new one posted. A fine waived on the line is reversed too
     * and given again, no more than the new fine - or the waiver would take
     * off more than is now charged.
     */
    private function rechargeFine(FeeDemand $demand, float $due, Carbon $on): void
    {
        $fines = $demand->entries()->ofType(FeeLedgerEntry::FINE)->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')->get();
        $waivers = $demand->entries()->ofType(FeeLedgerEntry::WAIVER)->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')
            ->where('reason', 'like', self::FINE_WAIVED.'%')->get();

        foreach ($fines as $entry) {
            $this->ledger->reverse($entry, 'Late fee changed by the school');
        }

        $waived = 0.0;

        foreach ($waivers as $entry) {
            $waived += abs((float) $entry->amount);
            $this->ledger->reverse($entry, 'Late fee changed by the school');
        }

        if ($due > 0.004) {
            $this->ledger->fine($demand, $due, $on, 'Late fee, by the school\'s rule');
        }

        $again = Money::paise(min($waived, $due));

        if ($again > 0.004) {
            $this->ledger->waive($demand, $again, $waivers->first()?->reason ?? self::FINE_WAIVED.' after the late fee changed', $on);
        }
    }

    /**
     * A line whose fee an imported payment cleared: its late fee still unpaid
     * comes off, the part paid or waived stays (owner, 2026-12-30). The fee
     * was paid before the ERP; the late fee is only there because the ERP
     * did not know yet. A line still owing its fee is left as it is.
     *
     * @return float what came off
     */
    public function dropUnpaidFineOnCleared(FeeDemand $demand, Carbon|string|null $on = null): float
    {
        if (! $demand->isOpen() || $this->isCarriedForward($demand) || $this->unpaidFee($demand) > 0.004) {
            return 0.0;
        }

        $posted = $this->postedFine($demand);
        $waived = min($posted, $this->fineWaivedSoFar($demand));
        // As fineSettled(): a waiver wins, only the rest counts as paid.
        $keep = Money::paise($waived + min($this->finePaidSoFar($demand), max(0.0, $posted - $waived)));
        $cut = Money::paise($posted - $keep);

        if ($cut <= 0.004) {
            return 0.0;
        }

        $this->cutFineTo($demand, $keep, Carbon::parse($on ?? now()), 'Late fee off: fee was paid before the ERP (old payments import)');

        return $cut;
    }

    /**
     * Take an open line's late fee down to $keep (what was paid or waived of
     * it): every fine entry reversed, $keep posted again. A Waive fine entry
     * stays as it is - $keep already holds it.
     */
    private function cutFineTo(FeeDemand $demand, float $keep, Carbon $on, string $reason = 'Late fee off: fee cleared with a concession or waiver'): void
    {
        $fines = $demand->entries()->ofType(FeeLedgerEntry::FINE)->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')->get();

        foreach ($fines as $entry) {
            $this->ledger->reverse($entry, $reason);
        }

        if ($keep > 0.004) {
            $this->ledger->fine($demand, $keep, $on, 'Late fee paid, kept when the fee was cleared');
        }
    }

    /**
     * How much a student has been let off this session, for the cards above
     * the fees: the concession with what it was granted for, and what was
     * waived - the late fee waived shown on its own.
     *
     * @return array{concession: float, concessions: list<array{name: string, reason: ?string}>, waived: float, fine_waived: float}
     */
    public function reliefSummary(Student $student, Carbon|string|null $on = null, ?int $sessionId = null): array
    {
        $sessionId ??= $this->context->sessionId();
        $sheet = $this->sheet($student, $on, $sessionId);

        $concessions = $this->grantsFor($student->id, $sessionId)
            ->map(fn (FeeConcessionGrant $grant) => [
                'name' => (string) $grant->concession?->name,
                // Why this child has it: what the clerk typed, else the list's reason.
                'reason' => trim((string) $grant->reason) !== '' ? (string) $grant->reason : $grant->concession?->reason?->name,
            ])
            ->values()
            ->all();

        // Typed at the counter: "₹500.00 · Hardship · by Ravi".
        foreach ($this->counterConcessions($student, $sessionId) as $given) {
            $concessions[] = [
                'name' => implode(' · ', array_filter([Money::rupees($given['amount']), $given['reason'], $given['by'] ? __('by :name', ['name' => $given['by']]) : null])),
                'reason' => null,
            ];
        }

        $waivers = FeeLedgerEntry::query()
            ->whereIn('fee_demand_id', collect($sheet['lines'])->map(fn (array $line) => $line['demand']->id))
            ->ofType(FeeLedgerEntry::WAIVER)
            ->whereNull('reversal_of_id')
            ->whereDoesntHave('reversedBy')
            ->get(['amount', 'reason']);

        return [
            'concession' => $sheet['totals']['concession'],
            'concessions' => $concessions,
            'waived' => Money::paise(abs((float) $waivers->sum('amount'))),
            'fine_waived' => Money::paise(abs((float) $waivers
                ->filter(fn (FeeLedgerEntry $e) => str_starts_with((string) $e->reason, self::FINE_WAIVED))
                ->sum('amount'))),
        ];
    }

    /**
     * The concessions typed at the counter for a student this session, still
     * standing - one per giving: the same reason, by the same person, on the
     * same day. The entries are per bill line; this is how a person reads them.
     *
     * @return list<array{amount: float, reason: string, by: ?string, on: Carbon}>
     */
    public function counterConcessions(Student $student, ?int $sessionId = null): array
    {
        $entries = FeeLedgerEntry::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->ofType(FeeLedgerEntry::CONCESSION)
            ->where('reference_type', FeeLedgerEntry::REF_COUNTER_CONCESSION)
            ->whereDoesntHave('reversedBy')
            ->orderBy('id')
            ->get(['id', 'amount', 'reason', 'value_date', 'created_by']);

        // Who gave it, by name - read once for the lot.
        $names = User::query()->whereIn('id', $entries->pluck('created_by')->filter()->unique()->values())->pluck('name', 'id');

        return $entries
            ->groupBy(fn (FeeLedgerEntry $e) => $e->value_date?->toDateString().'|'.$e->created_by.'|'.$e->reason)
            ->map(fn (Collection $group) => [
                'amount' => Money::paise(abs((float) $group->sum('amount'))),
                'reason' => (string) $group->first()->reason,
                'by' => $names[$group->first()->created_by] ?? null,
                'on' => Carbon::parse($group->first()->value_date),
            ])
            ->values()
            ->all();
    }

    /**
     * How a bill line is named under its head. A quarter whose rest was made
     * monthly says so, so the paid part left on it is not read as a bill.
     */
    private function lineLabel(FeeDemand $demand): string
    {
        return $demand->isSplit()
            ? __('Instalment :n (rest made monthly)', ['n' => $demand->instalment_seq])
            : $demand->instalmentLabel();
    }

    private function standing(FeeDemand $demand, string $type): float
    {
        return (float) $this->standingQuery($demand, $type)->sum('amount');
    }

    /** @return HasMany<FeeLedgerEntry, FeeDemand> */
    private function standingQuery(FeeDemand $demand, string $type): HasMany
    {
        return $demand->entries()
            ->ofType($type)
            ->whereDoesntHave('reversedBy');
    }

    /**
     * Take back every concession posted against a bill line.
     *
     * Each one is reversed - never deleted - so the original, the reversal and
     * whatever replaces it all stay on the statement.
     */
    private function unwindConcession(FeeDemand $demand, string $reason): void
    {
        // A rule's concessions only: the RTE shortfall is RteService's, and
        // one typed at the counter stands until somebody takes it back.
        $entries = $demand->entries()
            ->ofType(FeeLedgerEntry::CONCESSION)
            ->whereDoesntHave('reversedBy')
            ->where(fn ($q) => $q->whereNull('reference_type')->orWhereNotIn('reference_type', self::NOT_A_RULE))
            ->get();

        foreach ($entries as $entry) {
            $this->ledger->reverse($entry, $reason);
        }
    }

    /** @return Collection<int, FeeDemand> oldest due first */
    private function openDemands(Student $student, ?int $sessionId = null): Collection
    {
        return FeeDemand::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->open()
            ->with(['head', 'assignment.version.structure.plan'])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, FeeConcessionGrant> */
    private function grantsFor(int $studentId, int $sessionId): Collection
    {
        $key = $studentId.':'.$sessionId;

        return $this->grantCache[$key] ??= FeeConcessionGrant::query()
            ->where('student_id', $studentId)
            ->where('academic_session_id', $sessionId)
            ->live()
            ->with('concession.heads')
            ->get();
    }

    /**
     * Does a carry forward still stand on this line? A line brought into a
     * later year (FeeLedgerService::carryOut) owes nothing here and gets no
     * late fee; once that is undone - the carry reversed - it is an ordinary
     * line again.
     */
    private function isCarriedForward(FeeDemand $demand): bool
    {
        return $this->standingQuery($demand, FeeLedgerEntry::CARRY_FORWARD)->whereNull('reversal_of_id')->exists();
    }

    /** What was brought from this line into a later year and still stands there. Positive. */
    public function carriedOut(FeeDemand $demand): float
    {
        return Money::paise(max(0.0, -$this->standing($demand, FeeLedgerEntry::CARRY_FORWARD)));
    }
}
