<?php

namespace App\Services;

use App\Events\FeeDemandsRaised;
use App\Events\FeeRefunded;
use App\Events\FeeRteTransferred;
use App\Events\FeeRteTransferReversed;
use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeAssignment;
use App\Models\FeeBillingRule;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeInstalmentSplit;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlanInstalment;
use App\Models\FeeStructureVersion;
use App\Models\Student;
use App\Models\StudentRteDemand;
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
            throw new DomainRefusal(__('That fee structure has not been published yet, so nobody can be put on it.'));
        }

        $existing = FeeAssignment::where('student_id', $student->id)
            ->where('academic_session_id', $version->academic_session_id)
            ->where('fee_structure_version_id', $version->id)
            ->first();

        if ($existing && ! $existing->isActive()) {
            // One row per (student, session, version) - the unique key says
            // so, and the cancelled row is the record of what was unwound. It
            // cannot be quietly reused: its bill lines are cancelled and would
            // never be raised again, so the child would be "assigned" and owe
            // nothing.
            throw new DomainRefusal(__(
                ':student was taken off ":structure" earlier this session, and the same price list cannot be given to them again. Give them a different price list, or publish a new version of this one.',
                [
                    'student' => $student->fullName(),
                    'structure' => $version->structure?->name ?? __('this price list'),
                ],
            ));
        }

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
            throw new DomainRefusal(__('This student is not enrolled in the selected session, so there is no class to price them by.'));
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

    /**
     * Put a student on the price list they match and raise their bill, in one
     * transaction - so a refusal half way (an instalment with no due date)
     * leaves them unassigned rather than assigned and owing nothing.
     *
     * The one path for `fees:assign` and the Fee setup screen's "Assign
     * matching price list". Returns null when nothing matches them yet;
     * otherwise the demands this call raised (none, if they were already
     * billed - it is idempotent).
     *
     * @return Collection<int, FeeDemand>|null
     */
    public function assignAndBill(Student $student, Carbon|string|null $on = null, ?int $sessionId = null): ?Collection
    {
        return DB::transaction(function () use ($student, $on, $sessionId) {
            $assignment = $this->assignByScope($student, $on, $sessionId);

            if ($assignment === null) {
                return null;
            }

            $demands = $this->raiseDemands($assignment, $on);

            // Concessions and any late fee posted now, so every page reads the
            // same figure as the counter (owner, 2026-11-24). Resolved here,
            // not injected: the calculator itself depends on this service.
            app(FeeCalculationService::class)->refresh($student, $on ?? now(), $assignment->academic_session_id);

            return $demands;
        });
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
     * Where the bill starts is the school's choice (FeeBillingRule, owner
     * 2026-10-06). With SESSION_START a mid-year admission "joins" in
     * instalment 1 - every instalment is raised - but the day they joined is
     * still returned, so planDemands dates the instalments already behind
     * them on that day.
     *
     * @param  array<int, array{instalment: FeePlanInstalment|null}>  $schedule
     * @return array{0: int, 1: Carbon|null}
     */
    private function joiningInstalment(array $schedule, ?Student $student, ?AcademicSession $session): array
    {
        if ($student?->admission_date === null || $session === null) {
            return [1, null];
        }

        $joined = $student->admission_date->copy()->startOfDay();

        if ($joined->lte($session->starts_on)) {
            return [1, null];
        }

        if (FeeBillingRule::current()->billsWholeSession()) {
            return [1, $joined];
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
     *     the ones already behind them are never raised - or, when the school
     *     chose "from the start of the session" (FeeBillingRule, 2026-10-06),
     *     every instalment; either way no line falls due before the day they
     *     joined, so nobody is late before they arrived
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
            throw new DomainRefusal(__('This fee assignment has been cancelled, so no bill can be raised on it.'));
        }

        $version = $assignment->version;

        if ($version->isDraft()) {
            throw new DomainRefusal(__('That fee structure has not been published yet.'));
        }

        $when = Carbon::parse($postedOn ?? now());
        $session = AcademicSession::find($assignment->academic_session_id);
        $plan = $this->planDemands($version, $assignment->student, $session);

        return DB::transaction(function () use ($assignment, $version, $plan, $when) {
            $this->structures->lock($version);

            $raised = collect();

            // A once-a-year charge already raised on another instalment is
            // the same charge (standIns) - never a second one.
            $covered = array_values($this->standIns(
                collect($plan)->keyBy(fn (array $line) => $line['head']->id.'-'.$line['seq']),
                FeeDemand::where('fee_assignment_id', $assignment->id)->get(),
            ));

            foreach ($plan as $line) {
                $existing = FeeDemand::where('fee_assignment_id', $assignment->id)
                    ->where('fee_head_id', $line['head']->id)
                    ->where('instalment_seq', $line['seq'])
                    ->exists();

                if ($existing || in_array($line['head']->id.'-'.$line['seq'], $covered, true)) {
                    continue;
                }

                $instalment = $line['instalment'] ?? throw $this->undatedInstalment($line['seq'], $version);

                $demand = FeeDemand::create([
                    'school_id' => $assignment->school_id,
                    'academic_session_id' => $assignment->academic_session_id,
                    'student_id' => $assignment->student_id,
                    'fee_assignment_id' => $assignment->id,
                    'fee_head_id' => $line['head']->id,
                    'instalment_seq' => $line['seq'],
                    'fee_plan_instalment_id' => $instalment->id,
                    'due_date' => $line['due_date']?->toDateString(),
                    'grace_days' => $instalment->grace_days,
                    'gross_amount' => $line['amount'],
                    'status' => FeeDemand::OPEN,
                ]);

                $this->charge($demand, $line['amount'], $when);

                $raised->push($demand);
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
     * What a price list bills this student, line by line - without writing
     * anything.
     *
     * The one place the rules of "who is billed what" live (see
     * raiseDemands): the new-admission window and each head's applies-to, the
     * joining instalment of a mid-year admission, a once-a-year charge moved
     * to it, a due date never before the day they joined, and a zero line
     * raising nothing. `raiseDemands` writes exactly these rows;
     * FeeAssignmentService::preview shows them before anybody is assigned, so
     * the two cannot disagree.
     *
     * A line whose instalment has no due date this session comes back with
     * `instalment` and `due_date` null; raising it is refused.
     *
     * `$everyHead` is for a figure quoted before anybody is picked (the head
     * assignment screen): with no student there is nobody to be new or
     * continuing, so every head is shown rather than the new-admission ones
     * dropped. Billing never passes it.
     *
     * @return list<array{head: FeeHead, seq: int, instalment: FeePlanInstalment|null, due_date: Carbon|null, amount: float, once: bool}>
     */
    public function planDemands(FeeStructureVersion $version, ?Student $student, ?AcademicSession $session, bool $everyHead = false): array
    {
        $schedule = $this->structures->scheduleFor($version, $session?->id ?? $version->academic_session_id);

        $isNew = $student !== null && $session !== null && $this->isNewAdmission($student, $session);
        [$joinSeq, $joinedOn] = $this->joiningInstalment($schedule, $student, $session);

        $plan = [];

        foreach ($schedule as $slotSeq => $slot) {
            foreach ($slot['lines'] as $line) {
                if ($line['amount'] <= 0 || (! ($everyHead && $student === null) && ! $line['head']->appliesTo($isNew, $student))) {
                    continue;
                }

                $seq = $slotSeq;

                if ($seq < $joinSeq) {
                    if (! ($line['once'] ?? false)) {
                        continue;
                    }

                    $seq = $joinSeq;
                }

                $instalment = $schedule[$seq]['instalment'];

                // Copied onto the demand, not read through: moving next
                // year's calendar must not re-age a bill already raised. Never
                // before the day they joined - for every line, so an
                // instalment already behind a mid-year admission billed from
                // the session start falls due on the admission date, and no
                // fine is counted from its original date (owner, 2026-10-06).
                $due = $instalment === null ? null : (
                    $joinedOn !== null && $joinedOn->gt($instalment->due_date)
                        ? $joinedOn->copy()
                        : $instalment->due_date->copy()
                );

                $plan[] = [
                    'head' => $line['head'],
                    'seq' => $seq,
                    'instalment' => $instalment,
                    'due_date' => $due,
                    'amount' => (float) $line['amount'],
                    'once' => (bool) ($line['once'] ?? false),
                ];
            }
        }

        return $plan;
    }

    /**
     * A once-a-year head (an admission fee, annual charges) is charged once
     * on an assignment, whichever instalment it sits on. When the rules move
     * it - the school changed where a mid-year bill starts, or an admission
     * date was corrected - a line already raised for it on another instalment
     * stands in for the planned one: it is kept (and re-dated if unpaid), and
     * the planned line is not raised. So the charge never doubles, and an
     * admission fee already paid is never billed again.
     *
     * Only for a head the plan bills once; a cancelled line stands in for
     * nothing.
     *
     * @param  Collection<string, array{head: FeeHead, seq: int, once: bool}>  $plan  keyed "head-seq"
     * @param  iterable<FeeDemand>  $demands  every demand of the assignment
     * @return array<int, string> demand id => the plan key it stands in for
     */
    private function standIns(Collection $plan, iterable $demands): array
    {
        $demands = collect($demands);
        $perHead = $plan->countBy(fn (array $line) => $line['head']->id);
        $standIns = [];

        foreach ($plan as $key => $line) {
            $headId = (int) $line['head']->id;

            if (! $line['once'] || ($perHead[$headId] ?? 0) !== 1) {
                continue;
            }

            $own = $demands->first(fn (FeeDemand $d) => (int) $d->fee_head_id === $headId
                && (int) $d->instalment_seq === (int) $line['seq']
                && $d->status !== FeeDemand::CANCELLED);

            if ($own !== null) {
                continue;
            }

            $other = $demands->first(fn (FeeDemand $d) => (int) $d->fee_head_id === $headId
                && (int) $d->instalment_seq !== (int) $line['seq']
                && $d->status !== FeeDemand::CANCELLED);

            if ($other !== null) {
                $standIns[(int) $other->id] = (string) $key;
            }
        }

        return $standIns;
    }

    /** Raising a bill on an instalment the plan has no date for is refused. */
    public function undatedInstalment(int $seq, FeeStructureVersion $version): DomainRefusal
    {
        return new DomainRefusal(__(
            'Instalment :seq of ":plan" has no due date for this session yet. Set the plan dates before billing.',
            [
                'seq' => $seq,
                'plan' => $version->structure->plan->name,
            ],
        ));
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
            throw DomainRefusal::forField('reason', __('Say why this fee assignment is being cancelled.'));
        }

        return DB::transaction(function () use ($assignment, $reason) {
            foreach ($assignment->demands as $demand) {
                $this->refuseCarried($demand);
            }

            foreach ($assignment->demands as $demand) {
                // A payment still standing blocks it. One whose receipt was
                // cancelled has been reversed already, and no longer counts.
                if ($demand->entries()->ofType(FeeLedgerEntry::PAYMENT)->whereDoesntHave('reversedBy')->exists()) {
                    throw new DomainRefusal(
                        __('Money has already been taken against :head. Refund it before cancelling the assignment.', ['head' => $demand->head->name]),
                    );
                }

                // Each original entry not yet reversed - reversing a cancelled
                // receipt's payment a second time would put the money back.
                foreach ($demand->entries()->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')->get() as $entry) {
                    $this->reverse($entry, $reason);
                }

                $demand->update(['status' => FeeDemand::CANCELLED]);
            }

            $assignment->update(['status' => FeeAssignment::CANCELLED, 'note' => $reason]);

            return $assignment->refresh();
        });
    }

    /**
     * Take one bill line off: every entry still standing on it is reversed -
     * never deleted - and the line is marked cancelled, exactly as
     * cancelAssignment does line by line. A line that has taken money is
     * refused: that is a refund.
     *
     * Used when a billed plan's instalments are added to or taken away
     * (FeePlanDatesService::saveInstalments); the caller bills the
     * assignment again with rebillOnNewInstalments in the same transaction.
     */
    public function cancelDemand(FeeDemand $demand, string $reason): FeeDemand
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', __('Say why this bill line is being cancelled.'));
        }

        return DB::transaction(function () use ($demand, $reason) {
            $this->refuseCarried($demand);

            if ($demand->entries()->ofType(FeeLedgerEntry::PAYMENT)->whereDoesntHave('reversedBy')->exists()) {
                throw new DomainRefusal(__(
                    'Money has already been taken against :head. Refund it before changing this bill.',
                    [
                        'head' => $demand->head?->name ?? __('this fee'),
                    ],
                ));
            }

            foreach ($demand->entries()->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')->get() as $entry) {
                $this->reverse($entry, $reason);
            }

            $demand->update(['status' => FeeDemand::CANCELLED]);

            return $demand->refresh();
        });
    }

    /**
     * Bill an assignment again after its plan's instalments were added to or
     * taken away (owner, 2026-10-15: "bill ulta karo"). The caller has
     * cancelled its lines on the plan (cancelDemand) and laid the plan out
     * again (FeeStructureService::relayInstalments); this raises the lines
     * the same rules raise (planDemands) over the new instalments, so a
     * yearly ₹12,000 billed over four quarters becomes ₹4,000 over three.
     *
     * Only the heads it was billed for before (`$headIds`) - a head the
     * assignment was not charged for does not appear because the dates
     * changed.
     *
     * The key (assignment, head, instalment) is unique, so a line on a seq
     * that was billed before comes back on the same row - reopened with the
     * new amount, date and instalment, and a fresh charge; its old charge
     * and the reversal stay beside it. A new seq gets a new row. A line
     * already standing is left alone, so a retry bills nobody twice.
     *
     * @param  list<int>  $headIds
     * @return Collection<int, FeeDemand> the lines raised or reopened
     */
    public function rebillOnNewInstalments(FeeAssignment $assignment, array $headIds, string $reason): Collection
    {
        if (! $assignment->isActive()) {
            throw new DomainRefusal(__('This fee assignment has been cancelled, so no bill can be raised on it.'));
        }

        $version = $assignment->version;
        $session = AcademicSession::find($assignment->academic_session_id);
        $when = now();

        return DB::transaction(function () use ($assignment, $version, $session, $headIds, $reason, $when) {
            $raised = collect();

            foreach ($this->planDemands($version, $assignment->student, $session) as $line) {
                if (! in_array((int) $line['head']->id, $headIds, true)) {
                    continue;
                }

                $instalment = $line['instalment'] ?? throw $this->undatedInstalment($line['seq'], $version);

                $existing = FeeDemand::query()
                    ->where('fee_assignment_id', $assignment->id)
                    ->where('fee_head_id', $line['head']->id)
                    ->where('instalment_seq', $line['seq'])
                    ->where('split_part', 0)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null && $existing->status !== FeeDemand::CANCELLED) {
                    continue;
                }

                $attributes = [
                    'fee_plan_instalment_id' => $instalment->id,
                    'due_date' => $line['due_date']?->toDateString(),
                    'grace_days' => $instalment->grace_days,
                    'gross_amount' => $line['amount'],
                    'status' => FeeDemand::OPEN,
                ];

                if ($existing !== null) {
                    $existing->update($attributes);
                    $demand = $existing;
                } else {
                    $demand = FeeDemand::create([
                        'school_id' => $assignment->school_id,
                        'academic_session_id' => $assignment->academic_session_id,
                        'student_id' => $assignment->student_id,
                        'fee_assignment_id' => $assignment->id,
                        'fee_head_id' => $line['head']->id,
                        'instalment_seq' => $line['seq'],
                        ...$attributes,
                    ]);
                }

                $this->charge($demand, $line['amount'], $when, $reason);

                $raised->push($demand);
            }

            if ($raised->isNotEmpty()) {
                $this->activity->log(
                    'fee.rebilled',
                    sprintf(
                        'Billed %s again on the new instalments of "%s": %s across %d bill lines',
                        $assignment->student?->fullName() ?? 'a student',
                        $version->structure->plan->name,
                        Money::rupees((float) $raised->sum('gross_amount')),
                        $raised->count(),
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
     * Bring a student's bills in line with the rules that bill them - after
     * the admission date was corrected ("admitted 21 Sep 2026" was the day the
     * record was typed in, the child has been here since 2025), or after the
     * school changed where a mid-year admission's bill starts (FeeBillingRule,
     * Fee setup's "Apply to existing mid-year admissions").
     *
     * Every active assignment in a session still open is billed again by
     * the same rules (planDemands):
     *
     *   - an instalment now owed - a month before the old joining date, or
     *     every month once the bill starts at the session start - is raised,
     *     or a cancelled one reopened
     *   - an unpaid line no longer owed - the date moved later, an admission
     *     fee for a child now on the roll from an earlier year, or the school
     *     going back to billing from the joining instalment - is cancelled,
     *     its entries reversed, not deleted. A line the government was paying
     *     (RTE) loses its tick too, and its transfer is reversed with the
     *     reversing voucher like any other entry (reverse())
     *   - an unpaid line whose due date no longer matches the plan gets the
     *     plan's date. An RTE line keeps its tick
     *
     * A line that has taken money is never touched: that is a refund, and
     * refunds are their own flow. It is reported instead.
     *
     * `$dryRun` works out exactly the same figures and writes nothing - the
     * preview on Fee setup and the apply are this one method, so they cannot
     * disagree. A plan line with no due date is refused in both, as
     * raiseDemands refuses it.
     *
     * @return array{added: float, added_lines: int, removed: float, removed_lines: int, redated_lines: int, rte_lines: int, kept_paid: list<string>}
     */
    public function rebillForAdmissionChange(Student $student, string $reason, bool $dryRun = false): array
    {
        $result = ['added' => 0.0, 'added_lines' => 0, 'removed' => 0.0, 'removed_lines' => 0, 'redated_lines' => 0, 'rte_lines' => 0, 'kept_paid' => []];

        $assignments = FeeAssignment::query()
            ->where('student_id', $student->id)
            ->where('status', FeeAssignment::ACTIVE)
            ->with(['version.structure.plan', 'demands.head'])
            ->get();

        foreach ($assignments as $assignment) {
            $session = AcademicSession::find($assignment->academic_session_id);

            if ($session === null || $session->isClosed() || $assignment->version->isDraft()) {
                continue;
            }

            $plan = collect($this->planDemands($assignment->version, $student, $session))
                ->keyBy(fn (array $line) => $line['head']->id.'-'.$line['seq']);

            $work = function () use ($assignment, $plan, $student, $session, $reason, $dryRun, &$result) {
                if (! $dryRun) {
                    // Two people pressing Apply at once: the second waits
                    // here, then reads the lines the first one left, so a
                    // cancelled line is never reopened - and charged - twice.
                    FeeAssignment::query()->whereKey($assignment->id)->lockForUpdate()->first();
                    $assignment->load('demands.head');
                }

                $marked = StudentRteDemand::query()
                    ->where('academic_session_id', $session->id)
                    ->where('student_id', $student->id)
                    ->pluck('fee_demand_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $unmarked = [];

                // A once-a-year line on another instalment is kept as the
                // planned one rather than cancelled and raised again.
                $standIns = $this->standIns($plan, $assignment->demands);

                foreach ($assignment->demands as $demand) {
                    // A month of a quarter paid month by month goes with its
                    // quarter, below - never reopened or re-dated on its own.
                    if ($demand->isSplitPart()) {
                        continue;
                    }

                    $key = $demand->fee_head_id.'-'.$demand->instalment_seq;
                    $line = isset($standIns[(int) $demand->id]) ? $plan->get($standIns[(int) $demand->id]) : $plan->get($key);
                    $paid = $demand->entries()->ofType(FeeLedgerEntry::PAYMENT)->whereDoesntHave('reversedBy')->exists();

                    // A quarter paid month by month: kept while it is still
                    // owed; when it no longer is, it goes with every month it
                    // was split into - unless money was taken on any of them.
                    if ($demand->isSplit()) {
                        if ($line !== null) {
                            continue;
                        }

                        $family = $assignment->demands->filter(fn (FeeDemand $d) => (int) $d->split_from_id === (int) $demand->id && $d->status !== FeeDemand::CANCELLED);

                        if ($paid || $family->contains(fn (FeeDemand $d) => $d->entries()->ofType(FeeLedgerEntry::PAYMENT)->whereDoesntHave('reversedBy')->exists())) {
                            $result['kept_paid'][] = sprintf('%s, instalment %d', $demand->head?->name, $demand->instalment_seq);

                            continue;
                        }

                        $full = $demand->fullGross();

                        if (! $dryRun) {
                            foreach ([$demand, ...$family->all()] as $member) {
                                foreach ($member->entries()->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')->get() as $entry) {
                                    $this->reverse($entry, $reason);
                                }

                                $member->update(['status' => FeeDemand::CANCELLED]);
                            }
                        }

                        $result['removed'] += $full;
                        $result['removed_lines']++;

                        continue;
                    }

                    // Its charge is already standing on another instalment.
                    if ($demand->status === FeeDemand::CANCELLED && in_array($key, $standIns, true)) {
                        continue;
                    }

                    if ($line === null) {
                        if ($demand->status === FeeDemand::CANCELLED) {
                            continue;
                        }

                        // Brought into a later year as Previous year pending
                        // fees: that line owes it now, so this one stays.
                        if ($paid || $demand->status === FeeDemand::CARRIED) {
                            $result['kept_paid'][] = sprintf('%s, instalment %d', $demand->head?->name, $demand->instalment_seq);

                            continue;
                        }

                        if (in_array((int) $demand->id, $marked, true)) {
                            $result['rte_lines']++;
                            $unmarked[] = (int) $demand->id;
                        }

                        if (! $dryRun) {
                            // Every entry still standing, an rte_transfer
                            // included - reverse() takes its voucher off too.
                            foreach ($demand->entries()->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')->get() as $entry) {
                                $this->reverse($entry, $reason);
                            }

                            $demand->update(['status' => FeeDemand::CANCELLED]);
                        }

                        $result['removed'] += (float) $demand->gross_amount;
                        $result['removed_lines']++;

                        continue;
                    }

                    $due = $line['due_date']?->toDateString();

                    // Owed again after being taken off: the same row comes
                    // back - the key (assignment, head, instalment) is unique.
                    if ($demand->status === FeeDemand::CANCELLED) {
                        if (! $dryRun) {
                            $demand->update(['status' => FeeDemand::OPEN, 'due_date' => $due, 'gross_amount' => $line['amount']]);
                            $this->charge($demand, $line['amount'], now(), $reason);
                        }

                        $result['added'] += $line['amount'];
                        $result['added_lines']++;

                        continue;
                    }

                    if (! $paid && $demand->isOpen() && $due !== null && $demand->due_date?->toDateString() !== $due) {
                        if (! $dryRun) {
                            $demand->update(['due_date' => $due]);
                        }

                        $result['redated_lines']++;
                    }
                }

                // The ticks of lines just cancelled go, and the claim is worked
                // out again: a cancelled line no longer uses up the
                // government's rate per child.
                if (! $dryRun && $unmarked !== []) {
                    app(RteService::class)->forgetCancelledLines($student, $unmarked, (int) $session->id);
                }

                // Lines never raised: exactly what raiseDemands writes.
                if ($dryRun) {
                    $raised = [
                        ...$assignment->demands->map(fn (FeeDemand $d) => $d->fee_head_id.'-'.$d->instalment_seq)->all(),
                        ...array_values($standIns),
                    ];

                    foreach ($plan as $key => $line) {
                        if (in_array($key, $raised, true)) {
                            continue;
                        }

                        if ($line['instalment'] === null) {
                            throw $this->undatedInstalment($line['seq'], $assignment->version);
                        }

                        $result['added'] += $line['amount'];
                        $result['added_lines']++;
                    }
                } else {
                    $raised = $this->raiseDemands($assignment);
                    $result['added'] += (float) $raised->sum('gross_amount');
                    $result['added_lines'] += $raised->count();
                }
            };

            $dryRun ? $work() : DB::transaction($work);
        }

        $result['added'] = round($result['added'], 2);
        $result['removed'] = round($result['removed'], 2);

        if (! $dryRun && $result['added_lines'] + $result['removed_lines'] + $result['redated_lines'] > 0) {
            $this->activity->log(
                'fee.rebilled',
                sprintf(
                    'Billed %s again (%s): %s added across %d lines, %s taken off across %d lines%s',
                    $student->fullName(),
                    $reason,
                    Money::rupees($result['added']),
                    $result['added_lines'],
                    Money::rupees($result['removed']),
                    $result['removed_lines'],
                    $result['kept_paid'] === [] ? '' : '; paid and kept: '.implode(', ', $result['kept_paid']),
                ),
                $student,
            );
        }

        return $result;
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
            throw DomainRefusal::forField('reason', __('A waiver needs a reason.'));
        }

        return $this->post(FeeLedgerEntry::WAIVER, $demand, $amount, $on, $reason);
    }

    /**
     * Move an RTE student's covered fee off the parent's dues onto the
     * government's RTE claim (design §5.10). Always reduces what the parent
     * owes; the caller passes how much, never which way.
     *
     * Dated with the bill line's due date. Nothing goes to the books here:
     * the claim is not income until the government pays, and the accountant
     * enters that receipt in Accounts (FeeRteTransferred has no accounts
     * listener).
     *
     * The one way an rte_transfer is written; post() refuses the type. Which
     * bill lines get one, and how much, is RteService's to work out.
     */
    public function rteTransfer(FeeDemand $demand, float $amount, ?string $reason = null): FeeLedgerEntry
    {
        if ($amount < 0) {
            throw DomainRefusal::forField('amount', __('Post how much, not which way. The kind of entry decides the sign.'));
        }

        if ($amount < 0.005) {
            throw DomainRefusal::forField('amount', __('A ledger entry of nothing is not an entry.'));
        }

        if ($demand->due_date === null) {
            throw new DomainRefusal(__('That bill line has no due date, so it cannot be dated on the RTE claim.'));
        }

        return DB::transaction(function () use ($demand, $amount, $reason) {
            $entry = $this->write(
                $demand,
                FeeLedgerEntry::RTE_TRANSFER,
                -round($amount, 2),
                $demand->due_date,
                $reason ?? 'RTE: paid by the government',
                FeeLedgerEntry::REF_RTE,
            );

            event(FeeRteTransferred::fromEntry($entry->setRelation('demand', $demand)));

            return $entry;
        });
    }

    /**
     * The part of an RTE student's covered fee above the government's
     * per-child rate: the school's loss, never the parent's (design §5.10).
     * A concession entry - the ledger already knows how to carry one - marked
     * so a concession rule's refresh never takes it back.
     */
    public function rteShortfall(FeeDemand $demand, float $amount): FeeLedgerEntry
    {
        return $this->post(
            FeeLedgerEntry::CONCESSION,
            $demand,
            $amount,
            $demand->due_date,
            'RTE: government rate below fee',
            FeeLedgerEntry::REF_RTE_SHORTFALL,
        );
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
            throw DomainRefusal::forField('reason', __('An adjustment needs a reason.'));
        }

        if (abs($signedAmount) < 0.005) {
            throw DomainRefusal::forField('amount', __('An adjustment of nothing is not an adjustment.'));
        }

        return $this->write($demand, FeeLedgerEntry::ADJUSTMENT, round($signedAmount, 2), $on, $reason);
    }

    /**
     * Bring what is still owed on a line into a later session (owner,
     * 2026-10-24, PreviousYearDuesService): a carry_forward entry of minus
     * the amount closes it here - not paid, not waived, moved - and the line
     * is marked CARRIED. The entry names what it was moved to
     * (`$referenceType`, `$referenceId`); undoing it is reverse() of this
     * entry and the line back to OPEN, done by the same service.
     */
    public function carryOut(FeeDemand $demand, float $amount, string $reason, string $referenceType, int $referenceId, Carbon|string|null $on = null): FeeLedgerEntry
    {
        if ($amount < 0.005) {
            throw DomainRefusal::forField('amount', __('A ledger entry of nothing is not an entry.'));
        }

        $entry = $this->write($demand, FeeLedgerEntry::CARRY_FORWARD, -round($amount, 2), $on, $reason, $referenceType, $referenceId);

        $demand->update(['status' => FeeDemand::CARRIED]);

        return $entry;
    }

    /**
     * Move what is still owed on a quarter off it, onto its monthly lines
     * (FeeInstalmentSplitService, owner 2026-10-13). An adjustment that
     * reduces what is owed, marked with the split, so it is told from a
     * clerk's correction: it is not relief, and undoing the split reverses
     * exactly it. The monthly lines are charged with chargeSplitMonth().
     */
    public function moveToMonths(FeeDemand $quarter, float $amount, FeeInstalmentSplit $split, Carbon|string|null $on = null): FeeLedgerEntry
    {
        if ($amount < 0.005) {
            throw DomainRefusal::forField('amount', __('A ledger entry of nothing is not an entry.'));
        }

        return $this->write($quarter, FeeLedgerEntry::ADJUSTMENT, -round($amount, 2), $on, FeeInstalmentSplit::REASON, FeeInstalmentSplit::LEDGER_REF, (int) $split->id);
    }

    /** What one month of a split quarter owes - a charge marked with the split. */
    public function chargeSplitMonth(FeeDemand $month, float $amount, FeeInstalmentSplit $split, Carbon|string|null $on = null): FeeLedgerEntry
    {
        return $this->post(FeeLedgerEntry::CHARGE, $month, $amount, $on, FeeInstalmentSplit::REASON, FeeInstalmentSplit::LEDGER_REF, (int) $split->id);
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
            throw DomainRefusal::forField('reason', __('Say why this balance is being written off.'));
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
                throw new DomainRefusal(__('There is nothing outstanding to write off.'));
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
            throw DomainRefusal::forField('reason', __('Say why this money is being refunded.'));
        }

        $entry = $this->post(
            FeeLedgerEntry::REFUND,
            null,
            $amount,
            $on,
            $reason,
            student: $student,
        );

        // Accounts pays it out of cash (M10-04); heard after any open transaction commits.
        event(FeeRefunded::fromEntry($entry));

        return $entry;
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
            throw new DomainRefusal(__('A reversal is posted by reverse(), so that it always points at what it undoes.'));
        }

        if ($type === FeeLedgerEntry::RTE_TRANSFER) {
            throw new DomainRefusal(__('An RTE transfer is posted by rteTransfer(), so that accounts hear of it.'));
        }

        if ($amount < 0) {
            throw DomainRefusal::forField('amount', __('Post how much, not which way. The kind of entry decides the sign.'));
        }

        if ($amount < 0.005) {
            throw DomainRefusal::forField('amount', __('A ledger entry of nothing is not an entry.'));
        }

        $signed = in_array($type, FeeLedgerEntry::OWES_LESS, true)
            ? -round($amount, 2)
            : round($amount, 2);

        if ($demand === null && $student === null) {
            throw new DomainRefusal(__('An entry that belongs to no bill line must still name the student it belongs to.'));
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
            throw DomainRefusal::forField('reason', __('Say why this entry is being reversed.'));
        }

        if ($entry->isReversal()) {
            throw new DomainRefusal(__('That entry is itself a reversal. Post a fresh entry rather than reversing a reversal.'));
        }

        $already = FeeLedgerEntry::where('reversal_of_id', $entry->id)->first();

        if ($already) {
            return $already;
        }

        return DB::transaction(function () use ($entry, $reason) {
            $reversal = FeeLedgerEntry::create([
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

            // Whoever reverses it - RteService, a cancelled assignment, a
            // re-bill - the RTE claim in the books comes off with it, in this
            // same transaction.
            if ($entry->type === FeeLedgerEntry::RTE_TRANSFER) {
                FeeRteTransferReversed::dispatch((int) $entry->school_id, (int) $entry->id, (int) $reversal->id, $reason);
            }

            return $reversal;
        });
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

    /**
     * A line brought into a later year (carryOut) is owed there now:
     * cancelling it here would leave both the old line gone and the new one
     * standing. Taking the new line off first puts this one back.
     */
    private function refuseCarried(FeeDemand $demand): void
    {
        if ($demand->status === FeeDemand::CARRIED) {
            throw new DomainRefusal(__(
                ':head was brought into the next year as Previous year pending fees. Remove that line on Collect fees first.',
                [
                    'head' => $demand->head?->name ?? __('This fee'),
                ],
            ));
        }
    }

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
                __('That bill line is :status and no longer takes entries.', ['status' => $demand->status]),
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
            FeeLedgerEntry::RTE_TRANSFER => 'Moved to the RTE claim',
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
