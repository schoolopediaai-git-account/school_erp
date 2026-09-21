<?php

namespace App\Services;

use App\Models\FeeConcessionGrant;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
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
    public function entitledConcession(FeeDemand $demand, Carbon|string|null $on = null): float
    {
        $grants = $this->grantsFor($demand->student_id, $demand->academic_session_id)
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

                $take = min($share, (float) $line->gross_amount);
                $share = Money::paise($share - $take);

                if ($line->id === $demand->id) {
                    $mine += $take;
                }
            }
        }

        // Never more than the line is worth, however many grants there are.
        return Money::round(min($mine, (float) $demand->gross_amount));
    }

    /** What has actually been posted against this line as a concession. */
    public function postedConcession(FeeDemand $demand): float
    {
        return Money::paise(abs($this->standing($demand, FeeLedgerEntry::CONCESSION)));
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

        if (! FeeRules::FINE_ON_CARRIED_FORWARD && $this->isCarriedForward($demand)) {
            return 0.0;
        }

        $days = $demand->daysOverdue($on);

        if ($days <= 0) {
            return 0.0;
        }

        // The fee still unpaid - the fine already charged does not attract one.
        $unpaid = Money::paise(
            (float) $demand->gross_amount
            - $this->postedConcession($demand)
            - $this->paidSoFar($demand)
        );

        return FeeRules::fine(max(0, $unpaid), $days, (float) $demand->gross_amount);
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
        return Money::paise(-(
            $this->standing($demand, FeeLedgerEntry::WAIVER)
            + $this->standing($demand, FeeLedgerEntry::ADJUSTMENT)
        ));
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
        $totals = ['gross' => 0.0, 'concession' => 0.0, 'fine' => 0.0, 'relief' => 0.0, 'paid' => 0.0, 'balance' => 0.0];

        $demands = FeeDemand::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->with(['head', 'assignment.version.structure.plan'])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();

        foreach ($demands as $demand) {
            $open = $demand->status === FeeDemand::OPEN;
            // A closed line keeps what was posted; an open one is worked out
            // to today, as the counter would charge it.
            $concession = $open ? max($this->postedConcession($demand), $this->entitledConcession($demand, $on)) : $this->postedConcession($demand);
            $fine = $open ? max($this->postedFine($demand), $this->dueFine($demand, $on)) : $this->postedFine($demand);
            $paid = $this->paidSoFar($demand);
            $relief = $this->reliefSoFar($demand);
            $balance = max(0.0, Money::paise((float) $demand->gross_amount + $fine - $concession - $paid - $relief));

            $line = [
                'demand' => $demand,
                'head' => $demand->head?->name,
                'instalment' => $demand->instalment_seq,
                'due_date' => $demand->due_date,
                'days_overdue' => $balance > 0.004 ? $demand->daysOverdue($on) : 0,
                'gross' => (float) $demand->gross_amount,
                'concession' => $concession,
                'fine' => $fine,
                'relief' => $relief,
                'paid' => $paid,
                'balance' => $balance,
                'status' => match (true) {
                    $demand->status === FeeDemand::WRITTEN_OFF => 'WRITTEN_OFF',
                    $demand->status === FeeDemand::CARRIED => 'CARRIED',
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
     * @return array{concession: float, fine: float} what this call posted
     */
    public function refresh(Student $student, Carbon|string|null $on = null, ?int $sessionId = null): array
    {
        // A grant may have been approved since this instance last looked.
        $this->grantCache = [];

        $on = Carbon::parse($on ?? now());
        $posted = ['concession' => 0.0, 'fine' => 0.0];

        DB::transaction(function () use ($student, $on, $sessionId, &$posted) {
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

                $fineGap = Money::paise($this->dueFine($demand, $on) - $this->postedFine($demand));

                if ($fineGap > 0.004) {
                    $this->ledger->fine($demand, $fineGap, $on, 'Late fee');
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
     * @return array{lines: list<array<string, mixed>>, total: float, overdue: float, advance: float}
     */
    public function quote(Student $student, Carbon|string|null $on = null, ?int $sessionId = null): array
    {
        $on = Carbon::parse($on ?? now());
        $lines = [];
        $total = 0.0;
        $overdue = 0.0;

        foreach ($this->openDemands($student, $sessionId) as $demand) {
            $concession = max($this->postedConcession($demand), $this->entitledConcession($demand, $on));
            $fine = max($this->postedFine($demand), $this->dueFine($demand, $on));
            $paid = $this->paidSoFar($demand);
            // Waivers and corrections count too, or a waived line reads as owed.
            $relief = $this->reliefSoFar($demand);

            $balance = Money::paise((float) $demand->gross_amount + $fine - $concession - $paid - $relief);

            if ($balance <= 0.004) {
                continue;
            }

            $days = $demand->daysOverdue($on);

            $lines[] = [
                'demand' => $demand,
                'head' => $demand->head?->name,
                'instalment' => $demand->instalment_seq,
                'due_date' => $demand->due_date,
                'days_overdue' => $days,
                'gross' => (float) $demand->gross_amount,
                'concession' => $concession,
                'fine' => $fine,
                'relief' => $relief,
                'paid' => $paid,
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
     * Oldest due date first; within one line, the fine before the fee
     * (FeeRules::ALLOCATE_OLDEST_FIRST, ALLOCATE_FINE_BEFORE_PRINCIPAL -
     * question 1 of the sheet the accountant signs).
     *
     * The split is reported, not stored as two entries: one payment entry per
     * bill line keeps the ledger simple, and the receipt carries the breakdown
     * because that is where a parent reads it.
     *
     * @return array{allocations: list<array{demand: FeeDemand, amount: float, fine: float, principal: float}>, unallocated: float}
     */
    public function allocate(Student $student, float $amount, Carbon|string|null $on = null, ?int $sessionId = null): array
    {
        $left = Money::paise($amount);
        $allocations = [];

        $lines = $this->quote($student, $on, $sessionId)['lines'];

        if (! FeeRules::ALLOCATE_OLDEST_FIRST) {
            $lines = array_reverse($lines);
        }

        foreach ($lines as $line) {
            if ($left <= 0.004) {
                break;
            }

            $take = min($left, $line['balance']);

            // Payments go to the fine first, so what is still owed of the
            // fine is simply the fine less whatever has already been received.
            $fineOwing = max(0.0, Money::paise($line['fine'] - $line['paid']));

            $toFine = FeeRules::ALLOCATE_FINE_BEFORE_PRINCIPAL ? min($take, $fineOwing) : 0.0;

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
    private function standing(FeeDemand $demand, string $type): float
    {
        return (float) $demand->entries()
            ->ofType($type)
            ->whereDoesntHave('reversedBy')
            ->sum('amount');
    }

    /**
     * Take back every concession posted against a bill line.
     *
     * Each one is reversed - never deleted - so the original, the reversal and
     * whatever replaces it all stay on the statement.
     */
    private function unwindConcession(FeeDemand $demand, string $reason): void
    {
        $entries = $demand->entries()
            ->ofType(FeeLedgerEntry::CONCESSION)
            ->whereDoesntHave('reversedBy')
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

    /** Was this line raised as an opening balance brought from last session? */
    private function isCarriedForward(FeeDemand $demand): bool
    {
        return $demand->entries()->ofType(FeeLedgerEntry::CARRY_FORWARD)->exists();
    }
}
