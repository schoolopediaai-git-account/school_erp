<?php

namespace App\Services;

use App\Events\FeeDemandsRaised;
use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlanInstalment;
use App\Models\FeeStructureVersion;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a student owes, and every rupee that moved against it (M08-03, ADR-009).
 *
 * This is the only door into the fee ledger. Everything that will later touch
 * money - the collect screen, the gateway callback, the waiver flow, the
 * rollover - comes through here, because the alternative is what the legacy
 * ERP did: three screens each posting their own rows in their own shape, and
 * no two reports agreeing afterwards.
 *
 * Three rules it enforces and never bends:
 *
 *   1. **The caller never chooses a sign.** `charge()` is positive and
 *      `payment()` is negative because of what they are, not because of what
 *      was passed in. A balance is then always a SUM.
 *   2. **Nothing is ever edited or deleted.** A mistake is corrected by
 *      `reverse()`, which posts the negation and links back. The model throws
 *      on update and delete; production grants say the same thing again.
 *   3. **Raising a bill is idempotent.** A queued listener that retries must
 *      not bill a child twice, so demands are keyed on
 *      (assignment, head, instalment) and a second call adds nothing.
 *
 * Amounts here are **gross**. Concessions and fines are their own entries and
 * arrive in M08-07; allocation of a part payment arrives with M08-06. Nothing
 * in this file decides a rule the accountant has still to sign (M08-01).
 */
class FeeLedgerService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeStructureService $structures,
        private readonly ActivityLogger $activity,
    ) {}

    // ----------------------------------------------------------- assignment

    /** Put a student on a price list. Does not bill them - `raiseDemands` does. */
    public function assign(
        Student $student,
        FeeStructureVersion $version,
        string $source = FeeAssignment::AUTO,
        ?string $note = null,
        ?int $enrollmentId = null,
    ): FeeAssignment {
        if ($version->isDraft()) {
            throw new DomainRefusal('That fee structure has not been published yet, so nobody can be put on it.');
        }

        $existing = FeeAssignment::where('student_id', $student->id)
            ->where('academic_session_id', $version->academic_session_id)
            ->where('fee_structure_version_id', $version->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        return FeeAssignment::create([
            'school_id' => $student->school_id,
            'academic_session_id' => $version->academic_session_id,
            'student_id' => $student->id,
            'enrollment_id' => $enrollmentId ?? $this->enrollmentIdFor($student, $version->academic_session_id),
            'fee_structure_version_id' => $version->id,
            'source' => $source,
            'status' => FeeAssignment::ACTIVE,
            'note' => $note,
            'assigned_by' => auth()->id(),
        ]);
    }

    /**
     * Find the price list this student's class and category match, and put
     * them on it. Returns null when the school has not priced them yet.
     *
     * This is what M08-23 will call from `StudentAdmitted` and
     * `StudentPromoted`; it is here rather than in a listener so that the
     * manual screen and the event take exactly the same path.
     */
    public function assignByScope(Student $student, Carbon|string|null $on = null, ?int $sessionId = null): ?FeeAssignment
    {
        $sessionId ??= $this->context->sessionId();
        $enrollment = $student->enrollments()->where('academic_session_id', $sessionId)->first();

        if ($enrollment === null) {
            throw new DomainRefusal('This student is not enrolled in the selected session, so there is no class to price them by.');
        }

        $version = $this->structures->versionFor(
            $enrollment->school_class_id,
            $student->category_id,
            $on,
            $sessionId,
            $enrollment->stream_id,
        );

        if ($version === null) {
            return null;
        }

        return $this->assign($student, $version, FeeAssignment::AUTO, enrollmentId: $enrollment->id);
    }

    // --------------------------------------------------------------- billing

    /**
     * Is this child a new admission for this session?
     *
     * Not simply "admitted on or after the first of April": a school takes
     * next year's admissions from December, so a child admitted in February
     * is new to the session that starts in April. The window is
     * `FeeRules::NEW_ADMISSION_WINDOW_MONTHS`. And whatever the date, a child
     * enrolled in an earlier session has been here before.
     */
    public function isNewAdmission(Student $student, AcademicSession $session): bool
    {
        if ($student->admission_date === null) {
            return false;
        }

        $opens = $session->starts_on->copy()->subMonthsNoOverflow(FeeRules::NEW_ADMISSION_WINDOW_MONTHS)->startOfDay();

        if ($student->admission_date->lt($opens) || $student->admission_date->gt($session->ends_on)) {
            return false;
        }

        return ! $student->enrollments()
            ->whereHas('academicSession', fn ($q) => $q->where('starts_on', '<', $session->starts_on))
            ->exists();
    }

    /**
     * The instalment a student joins in, and the day they joined.
     *
     * An instalment covers from the first of its due month until the next one
     * begins - a quarter due on 20 July covers July to September - and the
     * first covers from the day the session opens. A child admitted on 3
     * October joins in the October quarter; one on the roll before the session
     * began joins in the first.
     *
     * @param  array<int, array{instalment: FeePlanInstalment|null}>  $schedule
     * @return array{0: int, 1: Carbon|null}
     */
    private function joiningInstalment(array $schedule, ?Student $student, ?AcademicSession $session): array
    {
        if (! FeeRules::BILL_FROM_JOINING_INSTALMENT || $student?->admission_date === null || $session === null) {
            return [1, null];
        }

        $joined = $student->admission_date->copy()->startOfDay();

        if ($joined->lte($session->starts_on)) {
            return [1, null];
        }

        $join = 1;
        $start = $session->starts_on->copy()->startOfDay();

        foreach ($schedule as $seq => $slot) {
            $due = $slot['instalment']?->due_date;

            if ($seq > 1 && $due !== null) {
                $monthStart = $due->copy()->startOfMonth();
                $start = $monthStart->gt($start) ? $monthStart : $start;
            }

            if ($start->gt($joined)) {
                break;
            }

            $join = $seq;
        }

        return [$join, $joined];
    }

    /**
     * Raise this assignment's bill: one demand per head per instalment, and a
     * charge entry for each.
     *
     * Idempotent - calling it twice bills nobody twice, because the demands
     * are keyed on (assignment, head, instalment) and only a newly created one
     * gets a charge. That matters: ADR-008's listeners retry.
     *
     * Raising a bill **locks the structure version** (ADR-011). From that
     * moment the school can still raise fees, but only by publishing a new
     * version - never by editing the one this child was billed on.
     *
     * A line priced at zero raises no demand at all. A head somebody is not
     * charged for is not a bill line waiting to be paid.
     *
     * **Who is billed what** (owner, 2026-09-19, and design section 3.4):
     *
     *   - a mid-year admission is billed from the instalment they join in -
     *     the ones already behind them are never raised, and the one they
     *     join in falls due no earlier than the day they joined, so nobody is
     *     late before they arrived
     *   - a once-a-year charge (an admission fee, annual charges) is owed by
     *     whoever is on the roll that year, so it moves to the joining
     *     instalment rather than vanishing with the instalments skipped
     *   - a head for new admissions only is not charged to a child who has
     *     been here since Nursery, and one for continuing students is not
     *     charged to a child who arrived this year
     *
     * @return Collection<int, FeeDemand> the demands raised by this call
     */
    public function raiseDemands(FeeAssignment $assignment, Carbon|string|null $postedOn = null): Collection
    {
        if (! $assignment->isActive()) {
            throw new DomainRefusal('This fee assignment has been cancelled, so no bill can be raised on it.');
        }

        $version = $assignment->version;

        if ($version->isDraft()) {
            throw new DomainRefusal('That fee structure has not been published yet.');
        }

        $when = Carbon::parse($postedOn ?? now());
        $schedule = $this->structures->scheduleFor($version, $assignment->academic_session_id);

        $session = AcademicSession::find($assignment->academic_session_id);
        $student = $assignment->student;
        $isNew = $student !== null && $session !== null && $this->isNewAdmission($student, $session);
        [$joinSeq, $joinedOn] = $this->joiningInstalment($schedule, $student, $session);

        return DB::transaction(function () use ($assignment, $version, $schedule, $when, $isNew, $joinSeq, $joinedOn) {
            $this->structures->lock($version);

            $raised = collect();

            foreach ($schedule as $slotSeq => $slot) {
                foreach ($slot['lines'] as $line) {
                    if ($line['amount'] <= 0 || ! $line['head']->appliesTo($isNew)) {
                        continue;
                    }

                    $seq = $slotSeq;

                    if ($seq < $joinSeq) {
                        if (! ($line['once'] ?? false)) {
                            continue;
                        }

                        $seq = $joinSeq;
                    }

                    $existing = FeeDemand::where('fee_assignment_id', $assignment->id)
                        ->where('fee_head_id', $line['head']->id)
                        ->where('instalment_seq', $seq)
                        ->exists();

                    if ($existing) {
                        continue;
                    }

                    $instalment = $schedule[$seq]['instalment'];

                    if ($instalment === null) {
                        throw new DomainRefusal(sprintf(
                            'Instalment %d of "%s" has no due date for this session yet. Set the plan dates before billing.',
                            $seq,
                            $version->structure->plan->name,
                        ));
                    }

                    $demand = FeeDemand::create([
                        'school_id' => $assignment->school_id,
                        'academic_session_id' => $assignment->academic_session_id,
                        'student_id' => $assignment->student_id,
                        'fee_assignment_id' => $assignment->id,
                        'fee_head_id' => $line['head']->id,
                        'instalment_seq' => $seq,
                        'fee_plan_instalment_id' => $instalment->id,
                        // Copied, not read through: moving next year's calendar
                        // must not re-age a bill already raised. Never before
                        // the day they joined.
                        'due_date' => ($seq === $joinSeq && $joinedOn !== null && $joinedOn->gt($instalment->due_date)
                            ? $joinedOn
                            : $instalment->due_date)->toDateString(),
                        'grace_days' => $instalment->grace_days,
                        'gross_amount' => $line['amount'],
                        'status' => FeeDemand::OPEN,
                    ]);

                    $this->charge($demand, $line['amount'], $when);

                    $raised->push($demand);
                }
            }

            if ($raised->isNotEmpty()) {
                $this->activity->log(
                    'fee.billed',
                    sprintf(
                        'Billed %s %s across %d bill lines on "%s"',
                        $assignment->student?->fullName() ?? 'a student',
                        Money::rupees((float) $raised->sum('gross_amount')),
                        $raised->count(),
                        $version->structure->name,
                    ),
                    $assignment,
                );

                FeeDemandsRaised::dispatch(
                    $assignment->student_id,
                    $assignment->id,
                    $assignment->academic_session_id,
                    $raised->pluck('id')->all(),
                    round((float) $raised->sum('gross_amount'), 2),
                );
            }

            return $raised;
        });
    }

    /**
     * Cancel an assignment and unwind what it charged.
     *
     * Every entry it raised is reversed - not deleted - so the bill, the
     * mistake and the correction all stay on the record. A demand that has
     * already taken money is refused: that is a refund, and refunds are their
     * own flow (M08-26).
     */
    public function cancelAssignment(FeeAssignment $assignment, string $reason): FeeAssignment
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', 'Say why this fee assignment is being cancelled.');
        }

        return DB::transaction(function () use ($assignment, $reason) {
            foreach ($assignment->demands as $demand) {
                if ($demand->entries()->ofType(FeeLedgerEntry::PAYMENT)->exists()) {
                    throw new DomainRefusal(
                        "Money has already been taken against {$demand->head->name}. Refund it before cancelling the assignment.",
                    );
                }

                foreach ($demand->entries()->whereNull('reversal_of_id')->get() as $entry) {
                    $this->reverse($entry, $reason);
                }

                $demand->update(['status' => FeeDemand::CANCELLED]);
            }

            $assignment->update(['status' => FeeAssignment::CANCELLED, 'note' => $reason]);

            return $assignment->refresh();
        });
    }

    // ---------------------------------------------------------- posting

    /** What the price list says is owed. Always positive. */
    public function charge(FeeDemand $demand, float $amount, Carbon|string|null $on = null, ?string $reason = null): FeeLedgerEntry
    {
        return $this->post(FeeLedgerEntry::CHARGE, $demand, $amount, $on, $reason);
    }

    /** Given up before it fell due, from a rule. Always reduces what is owed. */
    public function concession(FeeDemand $demand, float $amount, Carbon|string|null $on = null, ?string $reason = null): FeeLedgerEntry
    {
        return $this->post(FeeLedgerEntry::CONCESSION, $demand, $amount, $on, $reason);
    }

    /** A late fee. Always positive. */
    public function fine(FeeDemand $demand, float $amount, Carbon|string|null $on = null, ?string $reason = null): FeeLedgerEntry
    {
        return $this->post(FeeLedgerEntry::FINE, $demand, $amount, $on, $reason);
    }

    /** Money received. Always reduces what is owed. */
    public function payment(FeeDemand $demand, float $amount, Carbon|string|null $on = null, ?string $reason = null): FeeLedgerEntry
    {
        return $this->post(FeeLedgerEntry::PAYMENT, $demand, $amount, $on, $reason);
    }

    /** Given up after it fell due, case by case. Needs a reason. */
    public function waive(FeeDemand $demand, float $amount, string $reason, Carbon|string|null $on = null): FeeLedgerEntry
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', 'A waiver needs a reason.');
        }

        return $this->post(FeeLedgerEntry::WAIVER, $demand, $amount, $on, $reason);
    }

    /**
     * A correction that is neither a concession nor a waiver.
     *
     * The only entry whose sign the caller chooses, because it is the only one
     * that can go either way - and the only one that always needs a reason.
     */
    public function adjust(FeeDemand $demand, float $signedAmount, string $reason, Carbon|string|null $on = null): FeeLedgerEntry
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', 'An adjustment needs a reason.');
        }

        if (abs($signedAmount) < 0.005) {
            throw DomainRefusal::forField('amount', 'An adjustment of nothing is not an adjustment.');
        }

        return $this->write($demand, FeeLedgerEntry::ADJUSTMENT, round($signedAmount, 2), $on, $reason);
    }

    /**
     * Give up every open balance a student has (M08-26).
     *
     * What the legacy system did in one irreversible click, done as a set of
     * waivers instead: each one an entry with a reason, each one reversible,
     * and the demands marked written off rather than deleted.
     *
     * The commonest reason is a student leaving on a transfer certificate
     * still owing money - and per the owner's decision of 2026-09-19 there is
     * no rule about that, so this is somebody's judgement, recorded as one.
     *
     * @return array{lines: int, amount: float}
     */
    public function writeOff(Student $student, string $reason, ?int $sessionId = null): array
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', 'Say why this balance is being written off.');
        }

        return DB::transaction(function () use ($student, $reason, $sessionId) {
            $lines = 0;
            $amount = 0.0;

            $demands = FeeDemand::where('student_id', $student->id)
                ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
                ->open()
                ->get();

            foreach ($demands as $demand) {
                $balance = $demand->balance();

                if ($balance <= 0.004) {
                    continue;
                }

                $this->waive($demand, $balance, $reason);
                $demand->update(['status' => FeeDemand::WRITTEN_OFF]);

                $lines++;
                $amount += $balance;
            }

            if ($lines === 0) {
                throw new DomainRefusal('There is nothing outstanding to write off.');
            }

            $this->activity->log(
                'fee.written_off',
                sprintf(
                    'Wrote off %s for %s across %d bill lines — %s',
                    Money::rupees($amount),
                    $student->fullName(),
                    $lines,
                    $reason,
                ),
                $student,
            );

            return ['lines' => $lines, 'amount' => round($amount, 2)];
        });
    }

    /**
     * Hand money back (M08-26).
     *
     * A positive entry: the student owes it again. Never a negative receipt,
     * and never automatic - on a transfer certificate the system cancels what
     * is not yet due and proposes no figure at all (design §5.7).
     */
    public function refund(Student $student, float $amount, string $reason, Carbon|string|null $on = null): FeeLedgerEntry
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', 'Say why this money is being refunded.');
        }

        return $this->post(
            FeeLedgerEntry::REFUND,
            null,
            $amount,
            $on,
            $reason,
            student: $student,
        );
    }

    /**
     * Post an entry. The type decides the sign; the caller passes how much,
     * never whether it is plus or minus.
     */
    public function post(
        string $type,
        ?FeeDemand $demand,
        float $amount,
        Carbon|string|null $on = null,
        ?string $reason = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?Student $student = null,
    ): FeeLedgerEntry {
        if (! in_array($type, FeeLedgerEntry::TYPES, true)) {
            throw new DomainRefusal("\"{$type}\" is not a kind of ledger entry.");
        }

        if ($type === FeeLedgerEntry::REVERSAL) {
            throw new DomainRefusal('A reversal is posted by reverse(), so that it always points at what it undoes.');
        }

        if ($amount < 0) {
            throw DomainRefusal::forField('amount', 'Post how much, not which way. The kind of entry decides the sign.');
        }

        if ($amount < 0.005) {
            throw DomainRefusal::forField('amount', 'A ledger entry of nothing is not an entry.');
        }

        $signed = in_array($type, FeeLedgerEntry::OWES_LESS, true)
            ? -round($amount, 2)
            : round($amount, 2);

        if ($demand === null && $student === null) {
            throw new DomainRefusal('An entry that belongs to no bill line must still name the student it belongs to.');
        }

        return $this->write($demand, $type, $signed, $on, $reason, $referenceType, $referenceId, $student);
    }

    /**
     * Undo an entry by posting its negation.
     *
     * The original stays. An auditor asking "what happened here" gets both the
     * mistake and the correction, which is the only answer worth having.
     */
    public function reverse(FeeLedgerEntry $entry, string $reason): FeeLedgerEntry
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', 'Say why this entry is being reversed.');
        }

        if ($entry->isReversal()) {
            throw new DomainRefusal('That entry is itself a reversal. Post a fresh entry rather than reversing a reversal.');
        }

        $already = FeeLedgerEntry::where('reversal_of_id', $entry->id)->first();

        if ($already) {
            return $already;
        }

        return FeeLedgerEntry::create([
            'school_id' => $entry->school_id,
            'academic_session_id' => $entry->academic_session_id,
            'student_id' => $entry->student_id,
            'fee_demand_id' => $entry->fee_demand_id,
            'type' => FeeLedgerEntry::REVERSAL,
            'amount' => -1 * (float) $entry->amount,
            'posted_at' => now(),
            'value_date' => now()->toDateString(),
            'reference_type' => $entry->reference_type,
            'reference_id' => $entry->reference_id,
            'reversal_of_id' => $entry->id,
            'reason' => $reason,
            'created_by' => auth()->id(),
        ]);
    }

    // --------------------------------------------------------------- reading

    /** What a student owes across the session. Derived; M08-05 caches it. */
    public function balanceOf(Student $student, ?int $sessionId = null): float
    {
        return round((float) FeeLedgerEntry::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->sum('amount'), 2);
    }

    /**
     * The demands still owing something, oldest due first - which is the order
     * a part payment will be allocated in (design 5.1, and question 1 of the
     * rules the accountant signs).
     *
     * @return Collection<int, FeeDemand> each carrying a `balance` attribute
     */
    public function outstanding(Student $student, ?int $sessionId = null): Collection
    {
        return FeeDemand::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->open()
            ->withSum('entries as balance', 'amount')
            ->with('head')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->map(function (FeeDemand $demand) {
                $demand->balance = round((float) $demand->balance, 2);

                return $demand;
            })
            ->filter(fn (FeeDemand $demand) => $demand->balance > 0.004)
            ->values();
    }

    /** Every entry against a student, oldest first - the statement (M08-12). */
    public function statementFor(Student $student, ?int $sessionId = null): Collection
    {
        return FeeLedgerEntry::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->with('demand.head')
            ->orderBy('value_date')
            ->orderBy('id')
            ->get();
    }

    // -------------------------------------------------------------- internal

    private function write(
        ?FeeDemand $demand,
        string $type,
        float $signed,
        Carbon|string|null $on,
        ?string $reason,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?Student $student = null,
    ): FeeLedgerEntry {
        if ($demand !== null && ! $demand->isOpen() && $type !== FeeLedgerEntry::CHARGE) {
            throw new DomainRefusal(
                "That bill line is {$demand->status} and no longer takes entries.",
            );
        }

        $valueDate = Carbon::parse($on ?? now());

        $entry = FeeLedgerEntry::create([
            'school_id' => $demand?->school_id ?? $student?->school_id ?? $this->context->schoolId(),
            'academic_session_id' => $demand?->academic_session_id ?? $this->context->sessionId(),
            // An advance or a refund belongs to the student rather than to any
            // one bill line, but it still belongs to somebody.
            'student_id' => $demand?->student_id ?? $student?->id,
            'fee_demand_id' => $demand?->id,
            'type' => $type,
            'amount' => $signed,
            'posted_at' => now(),
            'value_date' => $valueDate->toDateString(),
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reason' => $reason,
            'created_by' => auth()->id(),
        ]);

        // Charges are announced once per bill in raiseDemands(); logging each
        // of the five lines as well would bury the interesting rows.
        if ($type !== FeeLedgerEntry::CHARGE) {
            $this->activity->log(
                'fee.'.$type,
                $this->movementSentence($type, $signed, $demand, $reason),
                $entry,
                subjectLabel: $demand?->head?->name,
            );
        }

        return $entry;
    }

    /** "Collected ₹11,374 from Yashvi Lalwani — Tuition, Quarter 1". */
    private function movementSentence(string $type, float $signed, ?FeeDemand $demand, ?string $reason): string
    {
        $verb = match ($type) {
            FeeLedgerEntry::PAYMENT => 'Collected',
            FeeLedgerEntry::CONCESSION => 'Gave a concession of',
            FeeLedgerEntry::FINE => 'Charged a fine of',
            FeeLedgerEntry::WAIVER => 'Waived',
            FeeLedgerEntry::ADJUSTMENT => $signed >= 0 ? 'Added an adjustment of' : 'Adjusted off',
            FeeLedgerEntry::REFUND => 'Refunded',
            FeeLedgerEntry::CARRY_FORWARD => 'Carried forward',
            FeeLedgerEntry::REVERSAL => 'Reversed',
            default => ucfirst($type),
        };

        $who = $demand?->student?->fullName();
        $what = $demand ? trim(($demand->head?->name ?? '').' · instalment '.$demand->instalment_seq) : null;

        return trim(sprintf(
            '%s %s%s%s%s',
            $verb,
            Money::rupees(abs($signed)),
            $who ? ' from '.$who : '',
            $what ? ' — '.$what : '',
            $reason ? ' ('.$reason.')' : '',
        ));
    }

    private function enrollmentIdFor(Student $student, int $sessionId): ?int
    {
        return $student->enrollments()->where('academic_session_id', $sessionId)->value('id');
    }
}
