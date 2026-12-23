<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\RteClaim;
use App\Models\RteRate;
use App\Models\Student;
use App\Models\StudentRteDemand;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * RTE students' fees: what the government pays, and moving it there
 * (design §5.10, owner 2026-10-05).
 *
 * Which of an RTE student's instalments the government pays is ticked for
 * that student on Collect fees, one bill line at a time (student_rte_demands -
 * owner, 2026-10-06), so a school can cover some months and not others. The
 * lines are billed like everybody's; then the part the parent still owes on
 * each ticked line is moved onto the government's
 * RTE claim by an `rte_transfer` entry - so it is never a due, never fined,
 * never on a defaulter list or a receipt, and accounts post it as
 * Dr RTE Receivable - Govt / Cr RTE Fee Income.
 *
 * **How much is claimed.** Each covered line's claim is what the parent still
 * owes on it (the fee, less a rule's concession, payments and waivers - a
 * fine is never covered). When the session has a government rate per child,
 * the child's claims together stop at it, spent in instalment order; what is
 * left over is the school's loss - an "RTE shortfall" concession, never the
 * parent's (RTE Act 12(2), §5.10).
 *
 * **Post the gap.** sync() works out what the ledger should hold and posts
 * only the difference, the same pattern as concessions and fines
 * (FeeCalculationService::refresh). Running it twice moves nothing the second
 * time, so a retried listener or a re-bill never transfers twice. A line
 * holding more than it should is reversed whole and posted again at the
 * right figure - never edited, never nibbled at.
 *
 * Only open bill lines in a session still open are touched. A line written
 * off or carried forward keeps what it had, and still counts against the
 * government rate.
 */
class RteService
{
    public const REASON_APPLIED = 'RTE: paid by the government';

    public const REASON_NOT_RTE = 'RTE: student is no longer RTE';

    public const REASON_NOT_COVERED = 'RTE: instalment no longer paid by the government';

    public const REASON_CHANGED = 'RTE: claim worked out again';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeLedgerService $ledger,
        private readonly FeeCalculationService $calculator,
        private readonly ActivityLogger $activity,
    ) {}

    // ----------------------------------------------------------------- setup

    /** @return list<int> the bill lines (fee_demand ids) ticked as paid by the government, this student and session */
    public function coveredDemandIds(Student $student, ?int $sessionId = null): array
    {
        return StudentRteDemand::query()
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->where('student_id', $student->id)
            ->pluck('fee_demand_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function hasCoverage(Student $student, ?int $sessionId = null): bool
    {
        return StudentRteDemand::query()
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->where('student_id', $student->id)
            ->exists();
    }

    /**
     * The student's bill lines this session, grouped by fee head - what the
     * "RTE covers" panel on Collect fees offers to tick. Each line carries its
     * instalment, due date, amount, what the government pays of it, whether
     * it is ticked, its state and whether it may be ticked: a line the parent
     * has paid anything on may not be (no automatic refunds).
     *
     * @return list<array{id: int, name: string, lines: list<array{id: int, seq: int, due_date: Carbon|null, amount: float, govt: float, paid: float, ticked: bool, state: string, tickable: bool}>}>
     */
    public function instalments(Student $student, ?int $sessionId = null): array
    {
        $sessionId ??= (int) $this->context->sessionId();
        $ticked = $this->coveredDemandIds($student, $sessionId);

        $demands = FeeDemand::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->with('head')
            ->orderBy('fee_head_id')
            ->orderBy('instalment_seq')
            ->orderBy('id')
            ->get();

        return $demands->groupBy('fee_head_id')
            ->map(function ($lines, $headId) use ($ticked) {
                return [
                    'id' => (int) $headId,
                    'name' => (string) ($lines->first()->head?->name ?? ''),
                    'lines' => $lines->map(function (FeeDemand $d) use ($ticked) {
                        $paid = $this->calculator->paidSoFar($d);
                        $govt = $this->calculator->rteCovered($d);
                        $isTicked = in_array((int) $d->id, $ticked, true);

                        return [
                            'id' => (int) $d->id,
                            'seq' => (int) $d->instalment_seq,
                            'due_date' => $d->due_date,
                            'amount' => Money::paise((float) $d->gross_amount),
                            'govt' => $govt,
                            'paid' => $paid,
                            'ticked' => $isTicked,
                            'state' => match (true) {
                                $paid > 0.004 => 'PARENT',
                                $isTicked => 'GOVT',
                                default => 'DUE',
                            },
                            // Paid on by the parent: refund first. Not open: nothing moves on it.
                            'tickable' => $d->isOpen() && ($isTicked || $paid <= 0.004),
                        ];
                    })->values()->all(),
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * Save which of this RTE student's instalments the government pays this
     * session, and move the ledger to match - ticked lines onto the claim,
     * unticked ones back to the parent - in one transaction with accounts'
     * vouchers. Only the student's own open lines of this session can be
     * ticked, and not one the parent has already paid on.
     *
     * @param  list<int|string>  $demandIds
     * @return array{transferred: float, reversed: float, shortfall: float, shortfall_reversed: float, lines: int}
     */
    public function setCoverage(Student $student, array $demandIds, ?int $sessionId = null): array
    {
        $sessionId ??= (int) $this->context->sessionId();
        $session = AcademicSession::query()->find($sessionId);

        if ($session === null || $session->isClosed()) {
            throw new DomainRefusal(__('That session is closed, so its RTE fees cannot change.'));
        }

        if (! $student->is_rte && $demandIds !== []) {
            throw new DomainRefusal(__(':name is not marked RTE. Mark the student RTE on their record first.', ['name' => $student->fullName()]));
        }

        $wanted = collect($demandIds)->map(fn ($id) => (int) $id)->unique()->values();

        $lines = FeeDemand::query()
            ->whereIn('id', $wanted->all())
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->with('head')
            ->get()
            ->keyBy('id');

        if ($lines->count() !== $wanted->count()) {
            throw DomainRefusal::forField('rteDemands', __('One of the ticked instalments is not this student’s bill for this session.'));
        }

        $have = collect($this->coveredDemandIds($student, $sessionId));

        foreach ($wanted->diff($have) as $id) {
            $line = $lines[$id];

            if (! $line->isOpen()) {
                throw DomainRefusal::forField('rteDemands', __(':head, instalment :number is :status and cannot be moved to RTE.', ['head' => $line->head?->name, 'number' => $line->instalment_seq, 'status' => mb_strtolower(str_replace('_', ' ', $line->status))]));
            }

            if ($this->calculator->paidSoFar($line) > 0.004) {
                throw DomainRefusal::forField('rteDemands', __('The parent has already paid on :head, instalment :number. Refund it first, then tick it for RTE.', ['head' => $line->head?->name, 'number' => $line->instalment_seq]));
            }
        }

        return DB::transaction(function () use ($student, $wanted, $have, $sessionId, $lines) {
            StudentRteDemand::query()
                ->where('academic_session_id', $sessionId)
                ->where('student_id', $student->id)
                ->whereNotIn('fee_demand_id', $wanted->all())
                ->delete();

            foreach ($wanted->diff($have) as $id) {
                StudentRteDemand::query()->create([
                    'school_id' => $student->school_id,
                    'academic_session_id' => $sessionId,
                    'student_id' => $student->id,
                    'fee_demand_id' => $id,
                    'created_by' => auth()->id(),
                ]);
            }

            $this->activity->log(
                'fee.rte.covers',
                sprintf(
                    'RTE for %s: the government pays %d instalment(s), %s billed',
                    $student->fullName(),
                    $wanted->count(),
                    Money::rupees((float) $lines->sum('gross_amount')),
                ),
                $student,
            );

            return $this->sync($student, $sessionId);
        });
    }

    /**
     * Move these instalments of an RTE student to the government (the
     * "Govt pays (RTE)" button on a row of Fees assigned, or "Mark selected as
     * RTE"). Only lines that may go are moved - open, this session, not
     * already on RTE, not paid on by the parent; the rest come back in
     * `skipped` with the reason, so the screen can say so.
     *
     * @param  list<int|string>  $demandIds
     * @return array{moved: int, amount: float, skipped: list<string>, done: array{transferred: float, reversed: float, shortfall: float, shortfall_reversed: float, lines: int}}
     */
    public function addCoverage(Student $student, array $demandIds, ?int $sessionId = null): array
    {
        $sessionId ??= (int) $this->context->sessionId();
        $have = $this->coveredDemandIds($student, $sessionId);
        $skipped = [];
        $moving = [];
        $amount = 0.0;

        $lines = FeeDemand::query()
            ->whereIn('id', collect($demandIds)->map(fn ($id) => (int) $id)->unique()->all())
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->with('head')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();

        foreach ($lines as $line) {
            $what = __(':head, instalment :number', ['head' => $line->head?->name, 'number' => $line->instalment_seq]);

            $reason = match (true) {
                in_array((int) $line->id, $have, true) => __('already paid by the government'),
                ! $line->isOpen() => mb_strtolower(str_replace('_', ' ', $line->status)),
                $this->calculator->paidSoFar($line) > 0.004 => __('paid by the parent - refund first'),
                default => null,
            };

            if ($reason === null) {
                $moving[] = (int) $line->id;
                $amount += (float) $line->gross_amount;
            } else {
                $skipped[] = "{$what}: {$reason}";
            }
        }

        if ($moving === []) {
            return ['moved' => 0, 'amount' => 0.0, 'skipped' => $skipped, 'done' => ['transferred' => 0.0, 'reversed' => 0.0, 'shortfall' => 0.0, 'shortfall_reversed' => 0.0, 'lines' => 0]];
        }

        // All of them in one transaction (setCoverage), or none: a voucher
        // Accounts refuses for one instalment leaves every line as it was.
        return ['moved' => count($moving), 'amount' => Money::paise($amount), 'skipped' => $skipped, 'done' => $this->setCoverage($student, [...$have, ...$moving], $sessionId)];
    }

    /**
     * Give these instalments back to the parent ("Undo" on a row): the
     * transfer reversed, and the reversing voucher posted.
     *
     * @param  list<int|string>  $demandIds
     * @return array{transferred: float, reversed: float, shortfall: float, shortfall_reversed: float, lines: int}
     */
    public function removeCoverage(Student $student, array $demandIds, ?int $sessionId = null): array
    {
        $sessionId ??= (int) $this->context->sessionId();
        $drop = collect($demandIds)->map(fn ($id) => (int) $id)->all();

        return $this->setCoverage(
            $student,
            array_values(array_diff($this->coveredDemandIds($student, $sessionId), $drop)),
            $sessionId,
        );
    }

    /**
     * Bill lines a re-bill cancelled (FeeLedgerService::rebillForAdmissionChange
     * - an admission date corrected, or the school's mid-year setting
     * applied): their ticks go, and the student's claim is worked out again,
     * since a cancelled line no longer uses up the government's rate.
     *
     * The transfer on each line was already reversed with the rest of its
     * entries (FeeLedgerService::reverse posts the reversing voucher), so
     * sync() has nothing of theirs left to move. Called inside the re-bill's
     * transaction; a voucher accounts refuse undoes the whole re-bill.
     *
     * @param  list<int>  $demandIds
     */
    public function forgetCancelledLines(Student $student, array $demandIds, int $sessionId): void
    {
        if ($demandIds === []) {
            return;
        }

        DB::transaction(function () use ($student, $demandIds, $sessionId) {
            StudentRteDemand::query()
                ->where('academic_session_id', $sessionId)
                ->where('student_id', $student->id)
                ->whereIn('fee_demand_id', $demandIds)
                ->delete();

            $this->sync($student, $sessionId);
        });
    }

    /** The government's rate per child for a session, or null for no cap. */
    public function rate(?int $sessionId = null): ?float
    {
        $amount = RteRate::query()
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->value('amount');

        return $amount === null ? null : Money::paise((float) $amount);
    }

    /**
     * Set the government's rate per child for a session; blank is no cap.
     * Applies to bills from now on - saving a student's RTE fees on Collect fees, or `fees:rte-sync`, brings
     * students already billed in line.
     */
    public function setRate(mixed $typed, ?int $sessionId = null): RteRate
    {
        $sessionId ??= $this->context->sessionId();
        $typed = is_string($typed) ? trim(str_replace([',', '₹', ' '], '', $typed)) : $typed;

        if ($typed === null || $typed === '') {
            $amount = null;
        } elseif (! is_numeric($typed) || (float) $typed < 0) {
            throw DomainRefusal::forField('rteRate', __('Type the government’s rate per child in rupees, or leave it blank for no limit.'));
        } elseif ((float) $typed > 9999999) {
            throw DomainRefusal::forField('rteRate', __('That rate is more than any school fee. Check the figure.'));
        } else {
            $amount = Money::paise((float) $typed);
        }

        $rate = RteRate::query()->updateOrCreate(
            ['academic_session_id' => $sessionId],
            ['amount' => $amount, 'updated_by' => auth()->id()],
        );

        $this->activity->log(
            'fee.rte.rate',
            $amount === null
                ? 'Took the government RTE rate per child off - the whole covered fee is claimed'
                : sprintf('Set the government RTE rate per child to %s a year', Money::rupees($amount)),
            $rate,
        );

        return $rate;
    }

    /** This session's claim, made as a draft the first time anything is claimed. */
    public function claimFor(int $sessionId): RteClaim
    {
        return RteClaim::query()->firstOrCreate(
            ['academic_session_id' => $sessionId],
            ['school_id' => $this->context->schoolId(), 'status' => RteClaim::DRAFT],
        );
    }

    /**
     * "Mark submitted" on RTE claims: the date the claim was sent to the
     * government and the portal's reference (rte-claim-received-plan §4).
     * Saving again edits both. A claim that was never made is made here.
     */
    public function markSubmitted(int $sessionId, mixed $sentOn, mixed $portalRef): RteClaim
    {
        $typed = is_string($sentOn) ? trim($sentOn) : '';

        if ($typed === '') {
            throw DomainRefusal::forField('submittedOn', __('Pick the date the claim was sent to the government.'));
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $typed);
        } catch (\Throwable) {
            $date = null;
        }

        if (! $date instanceof Carbon || $date->format('Y-m-d') !== $typed) {
            throw DomainRefusal::forField('submittedOn', __('Enter the date as dd/mm/yyyy.'));
        }

        if ($date->isAfter(now()->startOfDay())) {
            throw DomainRefusal::forField('submittedOn', __('The date the claim was sent cannot be in the future.'));
        }

        $ref = is_string($portalRef) ? trim($portalRef) : '';

        if (mb_strlen($ref) > 60) {
            throw DomainRefusal::forField('portalRef', __('Keep the portal reference to 60 letters or fewer.'));
        }

        return DB::transaction(function () use ($sessionId, $date, $ref) {
            $claim = $this->claimFor($sessionId);

            if ($claim->status === RteClaim::CLOSED) {
                throw new DomainRefusal(__('This claim is closed. It cannot be changed.'));
            }

            $claim->forceFill([
                'status' => in_array($claim->status, [RteClaim::DRAFT, RteClaim::SUBMITTED], true) ? RteClaim::SUBMITTED : $claim->status,
                'submitted_on' => $date->toDateString(),
                'portal_ref' => $ref === '' ? null : $ref,
            ])->save();

            $this->activity->log(
                'fee.rte.submitted',
                sprintf('Marked the RTE claim as sent to the government on %s%s', $date->format('d M Y'), $ref === '' ? '' : ' (ref '.$ref.')'),
                $claim,
            );

            return $claim;
        });
    }

    // ------------------------------------------------------------------ plan

    /**
     * What the ledger should hold for this student's RTE in one session,
     * beside what it holds now - without writing anything.
     *
     * @return array{rate: float|null, lines: list<array{demand: FeeDemand, base: float, claim: float, shortfall: float, posted_claim: float, posted_shortfall: float, open: bool, why: string}>, claim: float, shortfall: float, posted_claim: float, posted_shortfall: float, pending: bool}
     */
    public function plan(Student $student, ?int $sessionId = null): array
    {
        $sessionId ??= (int) $this->context->sessionId();
        $covered = $student->is_rte ? $this->coveredDemandIds($student, $sessionId) : [];
        $rate = $student->is_rte ? $this->rate($sessionId) : null;

        $demands = FeeDemand::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->with(['head', 'assignment.version.structure.plan'])
            ->orderBy('due_date')
            ->orderBy('instalment_seq')
            ->orderBy('fee_head_id')
            ->orderBy('id')
            ->get();

        $posted = fn (FeeDemand $d) => [$this->calculator->rteCovered($d), $this->calculator->rteShortfall($d)];

        // A closed line keeps its claim, and that claim still uses up the rate.
        $remaining = $rate;
        foreach ($demands as $demand) {
            if (! $demand->isOpen() && $remaining !== null) {
                $remaining = Money::paise($remaining - $this->calculator->rteCovered($demand));
            }
        }

        $lines = [];

        foreach ($demands as $demand) {
            [$postedClaim, $postedShortfall] = $posted($demand);

            if (! $demand->isOpen()) {
                $lines[] = [
                    'demand' => $demand, 'base' => Money::paise($postedClaim + $postedShortfall),
                    'claim' => $postedClaim, 'shortfall' => $postedShortfall,
                    'posted_claim' => $postedClaim, 'posted_shortfall' => $postedShortfall,
                    'open' => false, 'why' => self::REASON_CHANGED,
                ];

                continue;
            }

            $isCovered = in_array((int) $demand->id, $covered, true);
            $base = 0.0;
            $claim = 0.0;
            $shortfall = 0.0;

            if ($student->is_rte && $isCovered && $demand->due_date !== null) {
                // What the parent would otherwise owe on the fee itself: the
                // fee, less a rule's concession, what was paid and what was
                // waived or corrected. A fine is never part of the claim.
                $concession = max($this->calculator->postedConcession($demand), $this->calculator->entitledConcession($demand));
                $base = max(0.0, Money::paise(
                    (float) $demand->gross_amount
                    - $concession
                    - $this->calculator->counterConcession($demand)
                    - $this->calculator->paidSoFar($demand)
                    - $this->calculator->reliefSoFar($demand)
                ));

                $claim = $remaining === null ? $base : min($base, max(0.0, $remaining));
                $claim = Money::paise($claim);
                $shortfall = Money::paise($base - $claim);

                if ($remaining !== null) {
                    $remaining = Money::paise($remaining - $claim);
                }
            }

            $lines[] = [
                'demand' => $demand,
                'base' => $base,
                'claim' => $claim,
                'shortfall' => $shortfall,
                'posted_claim' => $postedClaim,
                'posted_shortfall' => $postedShortfall,
                'open' => true,
                'why' => match (true) {
                    ! $student->is_rte => self::REASON_NOT_RTE,
                    ! $isCovered => self::REASON_NOT_COVERED,
                    default => self::REASON_CHANGED,
                },
            ];
        }

        $sum = fn (string $key) => Money::paise(array_sum(array_column($lines, $key)));

        $pending = collect($lines)->contains(fn (array $l) => $l['open'] && (
            abs($l['claim'] - $l['posted_claim']) > 0.004 || abs($l['shortfall'] - $l['posted_shortfall']) > 0.004
        ));

        return [
            'rate' => $rate,
            'lines' => $lines,
            'claim' => $sum('claim'),
            'shortfall' => $sum('shortfall'),
            'posted_claim' => $sum('posted_claim'),
            'posted_shortfall' => $sum('posted_shortfall'),
            'pending' => $pending,
        ];
    }

    // ------------------------------------------------------------------ sync

    /**
     * Bring the ledger in line with the plan for one student and session:
     * transfer what is newly covered, reverse what no longer is. Idempotent.
     *
     * Everything in one transaction, accounts' vouchers included - a month
     * locked in accounts refuses the whole sync, and nothing is left half
     * moved.
     *
     * @return array{transferred: float, reversed: float, shortfall: float, shortfall_reversed: float, lines: int}
     */
    public function sync(Student $student, ?int $sessionId = null): array
    {
        $sessionId ??= (int) $this->context->sessionId();
        $done = ['transferred' => 0.0, 'reversed' => 0.0, 'shortfall' => 0.0, 'shortfall_reversed' => 0.0, 'lines' => 0];

        $session = AcademicSession::query()->find($sessionId);

        if ($session === null || $session->isClosed()) {
            return $done;
        }

        DB::transaction(function () use ($student, $sessionId, &$done) {
            $plan = $this->plan($student, $sessionId);

            foreach ($plan['lines'] as $line) {
                if (! $line['open']) {
                    continue;
                }

                /** @var FeeDemand $demand */
                $demand = $line['demand'];
                $touched = false;

                // The school's share and the government's are each brought
                // to their figure on their own; the line adds up again by
                // the end of the transaction.
                if (abs($line['shortfall'] - $line['posted_shortfall']) > 0.004) {
                    $postedShortfall = $line['posted_shortfall'];

                    if ($line['shortfall'] < $postedShortfall) {
                        foreach ($this->standing($demand, FeeLedgerEntry::CONCESSION, FeeLedgerEntry::REF_RTE_SHORTFALL) as $entry) {
                            $this->ledger->reverse($entry, $line['why']);
                        }
                        $done['shortfall_reversed'] += $postedShortfall;
                        $postedShortfall = 0.0;
                    }

                    $gap = Money::paise($line['shortfall'] - $postedShortfall);
                    if ($gap > 0.004) {
                        $this->ledger->rteShortfall($demand, $gap);
                        $done['shortfall'] += $gap;
                    }

                    $touched = true;
                }

                if (abs($line['claim'] - $line['posted_claim']) > 0.004) {
                    $postedClaim = $line['posted_claim'];

                    if ($line['claim'] < $postedClaim) {
                        foreach ($this->standing($demand, FeeLedgerEntry::RTE_TRANSFER) as $entry) {
                            $this->ledger->reverse($entry, $line['why']);
                        }
                        $done['reversed'] += $postedClaim;
                        $postedClaim = 0.0;
                    }

                    $gap = Money::paise($line['claim'] - $postedClaim);
                    if ($gap > 0.004) {
                        $this->ledger->rteTransfer($demand, $gap, self::REASON_APPLIED);
                        $done['transferred'] += $gap;
                    }

                    $touched = true;
                }

                // The government's share is never late: a fine already posted on
                // a line now on the claim comes off, and a waiver of that fine
                // with it (or it would leave the line in credit).
                if ($line['claim'] + $line['shortfall'] > 0.004) {
                    $fines = $this->standing($demand, FeeLedgerEntry::FINE);
                    $waived = $demand->entries()->ofType(FeeLedgerEntry::WAIVER)->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')
                        ->where('reason', 'like', FeeCalculationService::FINE_WAIVED.'%')->get();

                    foreach ($fines->merge($waived) as $entry) {
                        $this->ledger->reverse($entry, 'RTE: no late fee on the government’s share');
                        $touched = true;
                    }
                }

                if ($touched) {
                    $done['lines']++;
                }
            }

            if ($done['transferred'] > 0.004) {
                $this->claimFor($sessionId);
            }

            if ($done['lines'] > 0) {
                $this->activity->log(
                    'fee.rte.synced',
                    trim(sprintf(
                        'RTE for %s: %s moved to the government claim, %s moved back to the parent%s',
                        $student->fullName(),
                        Money::rupees($done['transferred']),
                        Money::rupees($done['reversed']),
                        $done['shortfall'] > 0.004 ? sprintf(', %s above the government rate given up by the school', Money::rupees($done['shortfall'])) : '',
                    )),
                    $student,
                );
            }
        });

        foreach (['transferred', 'reversed', 'shortfall', 'shortfall_reversed'] as $key) {
            $done[$key] = Money::paise($done[$key]);
        }

        return $done;
    }

    /**
     * Sync every session still open in which the student has bills - what
     * happens when a student is marked RTE or taken off it. Taken off, the
     * ticks of each open session go as well: marked RTE again, the school
     * ticks the instalments again (owner, 2026-10-06), nothing comes back by
     * itself.
     *
     * @return array{transferred: float, reversed: float, shortfall: float, shortfall_reversed: float, lines: int}
     */
    public function syncOpenSessions(Student $student): array
    {
        $total = ['transferred' => 0.0, 'reversed' => 0.0, 'shortfall' => 0.0, 'shortfall_reversed' => 0.0, 'lines' => 0];

        $sessions = FeeDemand::query()
            ->where('student_id', $student->id)
            ->distinct()
            ->pluck('academic_session_id');

        foreach ($sessions as $sessionId) {
            $done = DB::transaction(function () use ($student, $sessionId) {
                $session = AcademicSession::query()->find($sessionId);

                if (! $student->is_rte && $session !== null && ! $session->isClosed()) {
                    StudentRteDemand::query()
                        ->where('academic_session_id', $sessionId)
                        ->where('student_id', $student->id)
                        ->delete();
                }

                return $this->sync($student, (int) $sessionId);
            });

            foreach ($total as $key => $value) {
                $total[$key] = $value + $done[$key];
            }
        }

        return $total;
    }

    // ------------------------------------------------------------ old data

    /**
     * Live concession grants that were standing in for RTE before §5.10 - a
     * concession coded RTE, or named with RTE in it, on an RTE student
     * (task M08-38, "Purana data").
     *
     * @return Collection<int, FeeConcessionGrant>
     */
    public function oldConcessionGrants(int $sessionId, ?int $studentId = null)
    {
        return FeeConcessionGrant::query()
            ->where('academic_session_id', $sessionId)
            ->live()
            ->when($studentId !== null, fn ($q) => $q->where('student_id', $studentId))
            ->whereHas('student', fn ($q) => $q->where('is_rte', true))
            ->whereHas('concession', fn ($q) => $q->where('code', 'RTE')->orWhere('name', 'like', '%RTE%'))
            ->with(['concession', 'student'])
            ->get();
    }

    /**
     * Turn an RTE student's old RTE concession into the government claim:
     * the grant revoked, the concession it posted reversed, and the covered
     * instalments ticked for the student moved by an rte_transfer instead -
     * all in one transaction, or none of it. Refused while nothing is ticked,
     * which would leave the parent owing everything the concession used to
     * take off.
     *
     * An instalment the old concession took off but nobody ticked is the
     * parent's again afterwards; `fees:rte-sync --dry-run` shows by how much.
     *
     * @return array{grants: int, transferred: float, reversed: float, shortfall: float, shortfall_reversed: float, lines: int}
     */
    public function convertOldConcession(Student $student, int $sessionId): array
    {
        if (! $this->hasCoverage($student, $sessionId)) {
            throw new DomainRefusal(__('Nothing is ticked as paid by the government for :name yet. Tick it on Collect fees first - converting now would leave the parent owing the whole fee.', ['name' => $student->fullName()]));
        }

        return DB::transaction(function () use ($student, $sessionId) {
            $grants = $this->oldConcessionGrants($sessionId, (int) $student->id);
            $concessions = app(FeeConcessionService::class);

            foreach ($grants as $grant) {
                $concessions->revoke($grant, 'RTE: moved to the government claim (rte_transfer)', refresh: false);
            }

            // The concession entries come off first, without a fine run: the
            // covered fee must not look late on its way to the claim.
            if ($grants->isNotEmpty()) {
                $this->calculator->refresh($student, now(), $sessionId, fines: false);
            }

            return ['grants' => $grants->count()] + $this->sync($student, $sessionId);
        });
    }

    // ------------------------------------------------------------- reading

    /**
     * The RTE card on Collect fees: what the government pays this session,
     * how much of it has fallen due, what the school gives up above the
     * rate, and whether anything is waiting to be moved. Null for a student
     * who is not RTE and has nothing on the claim.
     *
     * `unmarked_new`: open lines billed after the last tick and not ticked -
     * "2 new instalments not marked" (new bills are not covered by
     * themselves).
     *
     * @return array{is_rte: bool, claim: float, due: float, billed: float, shortfall: float, rate: float|null, pending: bool, pending_claim: float, covered: bool, ticked: int, ticked_ids: list<int>, unmarked_new: int, heads: list<array<string, mixed>>, status: string}|null
     */
    public function summary(Student $student, Carbon|string|null $on = null, ?int $sessionId = null): ?array
    {
        $sessionId ??= (int) $this->context->sessionId();
        $on = Carbon::parse($on ?? now())->endOfDay();

        $hasEntries = FeeLedgerEntry::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('type', FeeLedgerEntry::RTE_TRANSFER)
            ->exists();

        if (! $student->is_rte && ! $hasEntries) {
            return null;
        }

        $plan = $this->plan($student, $sessionId);
        $due = 0.0;

        foreach ($plan['lines'] as $line) {
            if ($line['demand']->due_date !== null && $line['demand']->due_date->lte($on)) {
                $due += $line['posted_claim'];
            }
        }

        $claim = RteClaim::query()->where('academic_session_id', $sessionId)->first();
        $heads = $this->instalments($student, $sessionId);
        $ticks = StudentRteDemand::query()->where('academic_session_id', $sessionId)->where('student_id', $student->id);
        $lastTick = (clone $ticks)->max('created_at');
        $unmarkedNew = $lastTick === null ? 0 : FeeDemand::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->open()
            ->where('created_at', '>', $lastTick)
            ->whereNotIn('id', (clone $ticks)->select('fee_demand_id'))
            ->count();
        $billed = collect($heads)->flatMap(fn (array $h) => $h['lines'])->sum('amount');

        return [
            'is_rte' => (bool) $student->is_rte,
            'claim' => $plan['posted_claim'],
            'due' => Money::paise($due),
            'billed' => Money::paise((float) $billed),
            'shortfall' => $plan['posted_shortfall'],
            'rate' => $plan['rate'],
            'pending' => $plan['pending'],
            'pending_claim' => Money::paise($plan['claim'] - $plan['posted_claim']),
            'covered' => $lastTick !== null,
            'ticked' => (clone $ticks)->count(),
            'ticked_ids' => (clone $ticks)->pluck('fee_demand_id')->map(fn ($id) => (int) $id)->all(),
            'unmarked_new' => $unmarkedNew,
            'heads' => $heads,
            'status' => $claim?->statusLabel() ?? __('Draft'),
        ];
    }

    // ------------------------------------------------------------- internal

    /** @return Collection<int, FeeLedgerEntry> */
    private function standing(FeeDemand $demand, string $type, ?string $referenceType = null)
    {
        return $demand->entries()
            ->ofType($type)
            ->whereNull('reversal_of_id')
            ->whereDoesntHave('reversedBy')
            ->when($referenceType !== null, fn ($q) => $q->where('reference_type', $referenceType))
            ->get();
    }
}
