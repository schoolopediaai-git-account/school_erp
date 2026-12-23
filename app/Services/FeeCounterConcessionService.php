<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeBillingRule;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeeReceipt;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A concession given while the parent is at the counter (owner, 2026-10-14:
 * "fees collect ke time vi student ko concession de sake").
 *
 * Two ways, and both end where a concession always ends - as concession
 * entries on the bill lines, never as an edit to anything:
 *
 *   - **From the school's list.** The same grant the Concessions page makes
 *     (FeeConcessionService::grant): the same approval, and it keeps coming
 *     off the student's later instalments as grants do.
 *   - **Typed on the spot.** A rupee figure or a percentage, with a reason,
 *     on the unpaid lines the cashier picks. A one-time concession, posted
 *     as `concession` entries marked REF_COUNTER_CONCESSION so no rule's
 *     refresh ever takes it back. Above the school's counter limit (Fee
 *     setup -> Settings, FeeRules::counterConcessionLimit) for the student
 *     this session it needs fees.concession.approve - the principal.
 *
 * What a typed concession may touch: the **fee** still owed on an open line -
 * never the fine (FeeRules::CONCESSION_TOUCHES_FINE), never what was paid,
 * never below nothing. Lines the government pays (RTE), a quarter whose rest
 * was made monthly (its months take it instead) and one-off charges such as
 * a library fine are left out.
 *
 * Nothing here posts to Accounts: the books are cash-basis (FeePoster posts
 * receipts), so a concession is simply money that never arrives.
 */
class FeeCounterConcessionService
{
    public const AMOUNT = 'AMOUNT';

    public const PERCENT = 'PERCENT';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeCalculationService $calculator,
        private readonly FeeLedgerService $ledger,
        private readonly FeeConcessionService $concessions,
        private readonly RteService $rte,
        private readonly ActivityLogger $activity,
    ) {}

    // ------------------------------------------------------------ the list

    /**
     * What the cashier is told when a typed concession would take the
     * student's counter concessions this session above the school's limit.
     */
    public static function overLimitMessage(float $limit, float $total): string
    {
        return __('You can give up to :limit concession to one student this session. This makes it :total. Above :limit needs the principal’s permission: ask the principal to give it, or give less.', [
            'limit' => Money::rupees($limit),
            'total' => Money::rupees($total),
        ]);
    }

    /**
     * Save the school's counter concession limit (Fee setup -> Settings).
     * Only somebody who can approve concessions - the admin or the
     * principal - may change it. Logged when it changes.
     */
    public function saveLimit(float $limit): FeeBillingRule
    {
        if (! auth()->user()?->can('fees.concession.approve')) {
            throw DomainRefusal::forField('concessionLimit', __('Only the admin or the principal can change the concession limit.'));
        }

        $limit = Money::paise($limit);

        if ($limit < 0 || $limit > 9999999) {
            throw DomainRefusal::forField('concessionLimit', __('Type an amount from 0 to 99,99,999.'));
        }

        $before = FeeRules::counterConcessionLimit();
        $rule = FeeBillingRule::query()->updateOrCreate([], ['counter_concession_limit' => $limit]);

        if (abs($before - $limit) > 0.004) {
            $this->activity->log(
                'fee.counter_concession_limit',
                sprintf('Concession limit at the counter changed from %s to %s', Money::rupees($before), Money::rupees($limit)),
                $rule,
                ['counter_concession_limit' => ['from' => $before, 'to' => $limit]],
            );
        }

        return $rule;
    }

    /**
     * The school's concessions this student can still be given: active, and
     * not already held this session (a revoked one may be given again).
     *
     * @return array<int, string> id => "Sibling discount — ₹10,000.00 a year · Tuition"
     */
    public function options(Student $student): array
    {
        $held = FeeConcessionGrant::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $this->context->sessionId())
            ->where('status', '!=', FeeConcessionGrant::REVOKED)
            ->pluck('fee_concession_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return FeeConcession::query()
            ->where('is_active', true)
            ->whereNotIn('id', $held)
            ->with('heads')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (FeeConcession $c) => [(int) $c->id => $this->ruleLabel($c)])
            ->all();
    }

    /** "Sibling discount — ₹10,000.00 a year · Tuition, Transport" - what the rule gives, in words. */
    public function ruleLabel(FeeConcession $concession): string
    {
        $heads = $concession->heads->pluck('name')->implode(', ');

        return sprintf(
            '%s — %s',
            $concession->name,
            __(':amount a year · :heads', [
                'amount' => Money::rupees((float) $concession->amount),
                'heads' => $heads !== '' ? $heads : __('every fee'),
            ]),
        );
    }

    /**
     * What granting this concession would take off the student's bill, today,
     * before anything is saved - worked out by the same rule the calculation
     * service applies once it is granted.
     *
     * `saves` is what comes off what is still unpaid; `credit` is what would
     * come off instalments already paid, and so be held as credit.
     *
     * @return array{saves: float, credit: float, needs_approval: bool}
     */
    public function grantPreview(Student $student, FeeConcession $concession, Carbon|string|null $on = null): array
    {
        $session = $this->context->session();
        $on = Carbon::parse($on ?? now());

        $draft = new FeeConcessionGrant([
            'student_id' => $student->id,
            'academic_session_id' => $session?->id,
            'fee_concession_id' => $concession->id,
            'status' => FeeConcessionGrant::ACTIVE,
            'valid_from' => ($session?->starts_on ?? $on)->toDateString(),
        ]);
        $draft->setRelation('concession', $concession->loadMissing('heads'));

        $saves = 0.0;
        $credit = 0.0;

        foreach ($this->calculator->sheet($student, $on)['lines'] as $line) {
            /** @var FeeDemand $demand */
            $demand = $line['demand'];

            if (! $demand->isOpen()) {
                continue;
            }

            $now = max($this->calculator->postedConcession($demand), $this->calculator->entitledConcession($demand, $on));
            $then = max($this->calculator->postedConcession($demand), $this->calculator->entitledConcession($demand, $on, $draft));
            $more = Money::paise($then - $now);

            if ($more <= 0.004) {
                continue;
            }

            $off = min($more, $line['balance']);
            $saves += $off;
            $credit += $more - $off;
        }

        return [
            'saves' => Money::paise($saves),
            'credit' => Money::paise($credit),
            'needs_approval' => (bool) $concession->requires_approval,
        ];
    }

    /**
     * Give a concession from the school's list - the Concessions page's grant,
     * from the counter. One that needs approval waits, and nothing comes off
     * until it is approved.
     */
    public function grant(Student $student, FeeConcession $concession, ?string $reason = null): FeeConcessionGrant
    {
        $session = $this->openSession();

        if (! $concession->is_active) {
            throw DomainRefusal::forField('concessionId', __('That concession is no longer in use. Pick another.'));
        }

        return $this->concessions->grant($student, $concession, $session->starts_on, null, $reason !== null && trim($reason) !== '' ? trim($reason) : null);
    }

    /**
     * The student's grants this session that are not revoked, for the panel:
     * in force, or waiting for approval.
     *
     * @return list<array{name: string, status: string, reason: ?string}>
     */
    public function grants(Student $student): array
    {
        return FeeConcessionGrant::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $this->context->sessionId())
            ->where('status', '!=', FeeConcessionGrant::REVOKED)
            ->with('concession')
            ->orderBy('id')
            ->get()
            ->map(fn (FeeConcessionGrant $g) => [
                'name' => (string) $g->concession?->name,
                'status' => (string) $g->status,
                'reason' => $g->reason !== null && trim((string) $g->reason) !== '' ? (string) $g->reason : null,
            ])
            ->values()
            ->all();
    }

    // ---------------------------------------------------------- typed here

    /**
     * The lines a typed concession could come off, oldest first, with how
     * much fee is still owed on each - the fine left out.
     *
     * @param  list<int>|null  $demandIds  the ticked months; null, every unpaid line
     * @return list<array{demand: FeeDemand, head: ?string, label: string, owing: float}>
     */
    public function eligibleLines(Student $student, Carbon|string|null $on = null, ?array $demandIds = null, ?int $headId = null): array
    {
        $on = Carbon::parse($on ?? now());
        $covered = $this->rte->coveredDemandIds($student);
        $chosen = $demandIds === null ? null : array_map('intval', $demandIds);
        $lines = [];

        foreach ($this->calculator->quote($student, $on)['lines'] as $line) {
            /** @var FeeDemand $demand */
            $demand = $line['demand'];
            $id = (int) $demand->id;

            if ($chosen !== null && ! in_array($id, $chosen, true)) {
                continue;
            }

            if ($headId !== null && (int) $demand->fee_head_id !== $headId) {
                continue;
            }

            // The government's, a quarter that is now months, a one-off charge.
            if ($line['rte'] > 0.004 || in_array($id, $covered, true) || $demand->isSplit() || $demand->isOneOff()) {
                continue;
            }

            // The late fee not yet paid or waived; the rest of the balance is fee.
            $fineOwing = (float) $line['fine_owing'];
            $owing = Money::paise(min($line['balance'], $line['balance'] - $fineOwing));

            if ($owing <= 0.004) {
                continue;
            }

            $lines[] = [
                'demand' => $demand,
                'head' => $line['head'],
                'label' => $line['label'],
                'owing' => $owing,
            ];
        }

        return $lines;
    }

    /**
     * What a typed concession would come to, line by line, before it is given.
     *
     * AMOUNT spreads the rupees over the lines oldest first, never more than
     * a line's fee still owed; PERCENT takes that share of each line's fee
     * still owed. `over` is what an amount asks for beyond what the lines owe.
     *
     * @param  list<int>|null  $demandIds
     * @return array{lines: list<array{demand: FeeDemand, head: ?string, label: string, owing: float, concession: float}>, total: float, over: float}
     */
    public function preview(Student $student, string $kind, float $value, ?array $demandIds = null, ?int $headId = null, Carbon|string|null $on = null): array
    {
        return $this->spread($this->eligibleLines($student, $on, $demandIds, $headId), $kind, $value);
    }

    /**
     * preview() over lines already read (eligibleLines) - so a screen that
     * has them does not work the student's bill out twice.
     *
     * @param  list<array{demand: FeeDemand, head: ?string, label: string, owing: float}>  $lines
     * @return array{lines: list<array{demand: FeeDemand, head: ?string, label: string, owing: float, concession: float}>, total: float, over: float}
     */
    public function spread(array $lines, string $kind, float $value): array
    {
        $left = Money::paise(max(0.0, $value));
        $total = 0.0;

        foreach ($lines as $i => $line) {
            if ($kind === self::PERCENT) {
                $off = Money::round(min($line['owing'], $line['owing'] * min(100.0, max(0.0, $value)) / 100));
            } else {
                $off = Money::paise(min($left, $line['owing']));
                $left = Money::paise($left - $off);
            }

            $lines[$i]['concession'] = $off;
            $total += $off;
        }

        return [
            'lines' => array_values(array_filter($lines, fn (array $l) => $l['concession'] > 0.004)),
            'total' => Money::paise($total),
            'over' => $kind === self::PERCENT ? 0.0 : $left,
        ];
    }

    /**
     * Give a concession typed at the counter. One transaction: the figures are
     * brought up to date, worked out again, and one concession entry posted
     * on each line it comes off. Returns what was given.
     *
     * @param  list<int>|null  $demandIds
     * @return array{total: float, lines: int}
     */
    public function give(Student $student, string $kind, float $value, string $reason, ?array $demandIds = null, ?int $headId = null, Carbon|string|null $on = null): array
    {
        $session = $this->openSession();
        $on = Carbon::parse($on ?? now());
        $reason = trim($reason);

        if (! in_array($kind, [self::AMOUNT, self::PERCENT], true)) {
            throw DomainRefusal::forField('adhocKind', __('Choose rupees or a percentage.'));
        }

        if ($value <= 0) {
            throw DomainRefusal::forField('adhocValue', __('Type a concession above nothing.'));
        }

        if ($kind === self::PERCENT && $value > 100) {
            throw DomainRefusal::forField('adhocValue', __('A percentage goes up to 100.'));
        }

        if ($reason === '') {
            throw DomainRefusal::forField('adhocReason', __('Say why this concession is given.'));
        }

        if ($demandIds === []) {
            throw DomainRefusal::forField('adhocScope', __('Tick the months it is for first, or choose all unpaid fees.'));
        }

        return DB::transaction(function () use ($student, $kind, $value, $reason, $demandIds, $headId, $on, $session) {
            // Today's fines and rule concessions first, so the figures this
            // works from are the ones the counter will charge.
            $this->calculator->refresh($student, $on, $session->id);

            $plan = $this->preview($student, $kind, $value, $demandIds, $headId, $on);

            if ($plan['over'] > 0.004) {
                throw DomainRefusal::forField('adhocValue', __('That is :over more than the fees still owed on those lines (:owed). Give no more than that.', [
                    'over' => Money::rupees($plan['over']),
                    'owed' => Money::rupees($plan['total']),
                ]));
            }

            if ($plan['total'] <= 0.004) {
                throw DomainRefusal::forField('adhocValue', __('Nothing is left to give a concession on there: those lines are paid, on RTE, or owe only a late fee.'));
            }

            // The limit counts what this student has already been given at
            // the counter this session, so it cannot be split to slip under.
            $soFar = array_sum(array_column($this->calculator->counterConcessions($student, $session->id), 'amount'));

            if (FeeRules::counterConcessionNeedsApprover(Money::paise($soFar + $plan['total'])) && ! auth()->user()?->can('fees.concession.approve')) {
                throw DomainRefusal::forField('adhocValue', self::overLimitMessage(FeeRules::counterConcessionLimit(), Money::paise($soFar + $plan['total'])));
            }

            foreach ($plan['lines'] as $line) {
                $this->ledger->post(
                    FeeLedgerEntry::CONCESSION,
                    $line['demand'],
                    $line['concession'],
                    $on,
                    mb_substr($reason, 0, 200),
                    FeeLedgerEntry::REF_COUNTER_CONCESSION,
                );
            }

            // Once more after posting: a line this clears drops its unpaid late
            // fee, and every page reads the ledger (owner, 2026-11-24).
            $this->calculator->refresh($student, $on, $session->id);

            $this->activity->log(
                'fee.concession.counter',
                sprintf(
                    'Gave %s a concession of %s at the counter%s on %d bill line%s — %s',
                    $student->fullName(),
                    Money::rupees($plan['total']),
                    $kind === self::PERCENT ? sprintf(' (%s%%)', rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.')) : '',
                    count($plan['lines']),
                    count($plan['lines']) === 1 ? '' : 's',
                    $reason,
                ),
                $student,
            );

            return ['total' => $plan['total'], 'lines' => count($plan['lines'])];
        });
    }

    // ------------------------------------------------------------ receipt

    /**
     * The concession on the fees a receipt paid, as it stood when the receipt
     * was issued - "Sibling discount ₹2,500.00" for a rule's, "₹500.00" for
     * what was typed at the counter: its reason and who gave it stay off the
     * receipt (owner, 2026-11-05). Read from the ledger, which is append-only,
     * up to the receipt's own time, so a reprint reads the same later.
     *
     * @return array{total: float, parts: list<string>}
     */
    public function onReceipt(FeeReceipt $receipt): array
    {
        $demandIds = $receipt->lines->pluck('fee_demand_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        if ($demandIds === [] || $receipt->created_at === null) {
            return ['total' => 0.0, 'parts' => []];
        }

        $at = $receipt->created_at;

        $entries = FeeLedgerEntry::query()
            ->whereIn('fee_demand_id', $demandIds)
            ->ofType(FeeLedgerEntry::CONCESSION)
            ->where(fn ($q) => $q->whereNull('reference_type')->orWhere('reference_type', '!=', FeeLedgerEntry::REF_RTE_SHORTFALL))
            ->where('posted_at', '<=', $at)
            ->whereDoesntHave('reversedBy', fn ($q) => $q->where('posted_at', '<=', $at))
            ->orderBy('id')
            ->get(['id', 'amount', 'reference_type']);

        if ($entries->isEmpty()) {
            return ['total' => 0.0, 'parts' => []];
        }

        $parts = [];
        $byRule = $entries->filter(fn (FeeLedgerEntry $e) => $e->reference_type === null);

        if ($byRule->isNotEmpty()) {
            $names = FeeConcessionGrant::query()
                ->where('student_id', $receipt->student_id)
                ->where('academic_session_id', $receipt->academic_session_id)
                ->where('status', FeeConcessionGrant::ACTIVE)
                ->with('concession')
                ->get()
                ->map(fn (FeeConcessionGrant $g) => (string) $g->concession?->name)
                ->filter()
                ->implode(', ');

            $parts[] = trim(($names !== '' ? $names : __('By rule')).' '.Money::rupees(abs((float) $byRule->sum('amount'))));
        }

        $atCounter = $entries->filter(fn (FeeLedgerEntry $e) => $e->reference_type === FeeLedgerEntry::REF_COUNTER_CONCESSION);

        if ($atCounter->isNotEmpty()) {
            $parts[] = Money::rupees(abs((float) $atCounter->sum('amount')));
        }

        return ['total' => Money::paise(abs((float) $entries->sum('amount'))), 'parts' => $parts];
    }

    // ------------------------------------------------------------ internal

    /** The session concessions go into - refused when there is none, or it is closed. */
    private function openSession(): AcademicSession
    {
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session before giving a concession.'));
        }

        if ($session->isClosed()) {
            throw new DomainRefusal(__('This session is closed, so no concession can be given in it.'));
        }

        return $session;
    }
}
