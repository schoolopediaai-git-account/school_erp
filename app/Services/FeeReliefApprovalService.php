<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeeReliefRequest;
use App\Models\Student;
use App\Models\User;
use App\Notifications\FeeReliefDecided;
use App\Notifications\FeeReliefRequested;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Waive off, typed concession and late fee waiver above the counter limit:
 * the principal's approval (owner, 2026-12-07).
 *
 * The limit is Fee setup -> Settings -> "Concession limit at the counter"
 * (FeeRules::counterConcessionLimit). It counts all a student was let off at
 * the counter this session - typed concessions, waive offs, late fee
 * waivers - plus what is still waiting, so it cannot be split to slip under.
 * At 0, every waive off goes to the principal.
 *
 * Whoever may not decide and goes above it saves nothing - not the payment
 * either. One request is kept instead; super admin and everybody holding
 * `fees.relief.approve` (the principal by default, the director too - owner,
 * 2026-12-11) see it on the bell and the dashboard, and
 * approve it (the relief is posted then; the payment is taken afterwards at
 * the counter) or refuse it with a reason. The asker hears back on the bell.
 */
class FeeReliefApprovalService
{
    /**
     * Who decides (owner, 2026-12-11): super admin, and whoever holds this
     * tick on Settings -> Permissions - the principal by default. It was the
     * principal's role alone until then.
     */
    public const ABILITY = 'fees.relief.approve';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    public static function isApprover(?User $user): bool
    {
        $role = $user?->role;

        return $role !== null && ($role->isSuperAdmin() || Abilities::allows($user, self::ABILITY));
    }

    /**
     * What the student was let off at the counter this session, and what is
     * waiting for approval.
     */
    public function reliefSoFar(Student $student, ?int $sessionId = null): float
    {
        $sessionId ??= $this->context->sessionId();

        $given = (float) FeeLedgerEntry::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where(fn ($q) => $q->where('type', FeeLedgerEntry::WAIVER)
                ->orWhere(fn ($q) => $q->where('type', FeeLedgerEntry::CONCESSION)->where('reference_type', FeeLedgerEntry::REF_COUNTER_CONCESSION)))
            ->whereDoesntHave('reversedBy')
            ->get(['amount'])
            ->sum(fn (FeeLedgerEntry $e) => abs((float) $e->amount));

        $waiting = (float) FeeReliefRequest::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->pending()
            ->get(['waive_amount', 'concession_amount'])
            ->sum(fn (FeeReliefRequest $r) => $r->total());

        return Money::paise($given + $waiting);
    }

    /** Whether letting this student off $adding more needs the principal. */
    public function needsApproval(?User $user, Student $student, float $adding): bool
    {
        if ($adding <= 0.004 || self::isApprover($user)) {
            return false;
        }

        return FeeRules::counterConcessionNeedsApprover(Money::paise($this->reliefSoFar($student) + $adding));
    }

    /**
     * Keep the request and tell the principal and super admin.
     *
     * @param  list<int>  $demandIds
     */
    public function request(
        User $by,
        Student $student,
        string $kind,
        float $waive,
        ?string $waiveReason,
        float $concession,
        ?string $concessionReason,
        array $demandIds,
        Carbon|string $on,
    ): FeeReliefRequest {
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session first.'));
        }

        $request = DB::transaction(function () use ($by, $student, $kind, $waive, $waiveReason, $concession, $concessionReason, $demandIds, $on, $session) {
            $request = FeeReliefRequest::create([
                'academic_session_id' => $session->id,
                'student_id' => $student->id,
                'kind' => $kind,
                'waive_amount' => Money::paise($waive),
                'waive_reason' => $waiveReason !== null ? mb_substr(trim($waiveReason), 0, 200) : null,
                'concession_amount' => Money::paise($concession),
                'concession_reason' => $concessionReason !== null ? mb_substr(trim($concessionReason), 0, 200) : null,
                'demand_ids' => array_values(array_map('intval', $demandIds)),
                'value_date' => Carbon::parse($on)->toDateString(),
                'status' => FeeReliefRequest::PENDING,
                'requested_by' => $by->id,
            ]);

            $this->activity->log(
                'fee.relief_requested',
                sprintf('Asked the principal to approve %s off for %s — %s', Money::rupees($request->total()), $student->fullName(), $this->what($request)),
                $student,
            );

            return $request;
        });

        Notification::send($this->approvers()->reject(fn (User $u) => $u->id === $by->id), new FeeReliefRequested($request));

        return $request;
    }

    /** Post the relief, and tell whoever asked. A note is optional (the app may send one). */
    public function approve(FeeReliefRequest $request, User $by, ?string $note = null): FeeReliefRequest
    {
        $this->assertMayDecide($by);
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 300) : null;

        $request = DB::transaction(function () use ($request, $by, $note) {
            $request = FeeReliefRequest::query()->lockForUpdate()->findOrFail($request->id);
            $this->assertWaiting($request);

            if ((int) $request->academic_session_id !== (int) $this->context->sessionId()) {
                throw new DomainRefusal(__('This request is for another session. Pick that session in the top bar to approve it.'));
            }

            $student = $request->student;
            $on = Carbon::today();
            $ids = $request->demand_ids ?: null;

            // The waiting request counts toward the limit; it is done now.
            $request->forceFill(['status' => FeeReliefRequest::APPROVED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note])->save();

            if ($request->kind === FeeReliefRequest::FINE) {
                $demand = FeeDemand::query()->where('student_id', $student->id)->findOrFail((int) ($ids[0] ?? 0));
                app(FeeCollectionService::class)->waiveFine($demand, (string) $request->waive_reason, $on, (float) $request->waive_amount);
            } else {
                if ((float) $request->concession_amount > 0.004) {
                    app(FeeCounterConcessionService::class)->give($student, FeeCounterConcessionService::AMOUNT, (float) $request->concession_amount, (string) $request->concession_reason, $ids, null, $on);
                }

                if ((float) $request->waive_amount > 0.004) {
                    app(FeeCollectionService::class)->waiveOff($student, (float) $request->waive_amount, (string) $request->waive_reason, $on, $ids);
                }
            }

            $this->activity->log(
                'fee.relief_approved',
                sprintf('Approved %s off for %s, asked by %s — %s', Money::rupees($request->total()), $student->fullName(), $request->requester?->name ?? '?', $this->what($request)),
                $student,
            );

            return $request;
        });

        $request->requester?->notify(new FeeReliefDecided($request));

        return $request;
    }

    public function refuse(FeeReliefRequest $request, User $by, string $note): FeeReliefRequest
    {
        $this->assertMayDecide($by);

        if (mb_strlen(trim($note)) < 3) {
            throw DomainRefusal::forField('refuseNote', __('Say why it is refused.'));
        }

        $request = DB::transaction(function () use ($request, $by, $note) {
            $request = FeeReliefRequest::query()->lockForUpdate()->findOrFail($request->id);
            $this->assertWaiting($request);

            $request->forceFill([
                'status' => FeeReliefRequest::REFUSED,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => mb_substr(trim($note), 0, 300),
            ])->save();

            $this->activity->log(
                'fee.relief_refused',
                sprintf('Refused %s off for %s, asked by %s — %s', Money::rupees($request->total()), $request->student?->fullName() ?? '?', $request->requester?->name ?? '?', $request->decision_note),
                $request->student,
            );

            return $request;
        });

        $request->requester?->notify(new FeeReliefDecided($request));

        return $request;
    }

    /** How many wait for the principal, this session. */
    public function waitingCount(): int
    {
        return FeeReliefRequest::query()->where('academic_session_id', $this->context->sessionId())->pending()->count();
    }

    /**
     * One asker's requests this session: how many, and how much, by status.
     *
     * @return array{sent: int, sent_amount: float, waiting: int, waiting_amount: float, approved: int, approved_amount: float, refused: int}
     */
    public function askerFigures(User $user): array
    {
        $rows = FeeReliefRequest::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('requested_by', $user->id)
            ->get(['status', 'waive_amount', 'concession_amount']);

        $of = fn (string $status) => $rows->where('status', $status);

        return [
            'sent' => $rows->count(),
            'sent_amount' => Money::paise($rows->sum(fn ($r) => $r->total())),
            'waiting' => $of(FeeReliefRequest::PENDING)->count(),
            'waiting_amount' => Money::paise($of(FeeReliefRequest::PENDING)->sum(fn ($r) => $r->total())),
            'approved' => $of(FeeReliefRequest::APPROVED)->count(),
            'approved_amount' => Money::paise($of(FeeReliefRequest::APPROVED)->sum(fn ($r) => $r->total())),
            'refused' => $of(FeeReliefRequest::REFUSED)->count(),
        ];
    }

    /** "Waive off ₹500, concession ₹200" - what a request asks for, in words. */
    public function what(FeeReliefRequest $request): string
    {
        if ($request->kind === FeeReliefRequest::FINE) {
            return __('late fee :amount waived', ['amount' => Money::rupees((float) $request->waive_amount)]);
        }

        return implode(', ', array_filter([
            (float) $request->waive_amount > 0.004 ? __('waive off :amount', ['amount' => Money::rupees((float) $request->waive_amount)]) : null,
            (float) $request->concession_amount > 0.004 ? __('concession :amount', ['amount' => Money::rupees((float) $request->concession_amount)]) : null,
        ]));
    }

    /**
     * Super admin and everybody who may decide (isApprover): the role's
     * ticks, each person's own ticks and the licence, all as the screens
     * read them. Staff logins only - a parent never holds a fee tick.
     *
     * @return Collection<int, User>
     */
    public function approvers(): Collection
    {
        return User::query()
            ->whereHas('role', fn ($q) => $q->whereIn('scope', ['system', 'staff']))
            ->with('role')
            ->get()
            ->filter(fn (User $user) => self::isApprover($user))
            ->values();
    }

    private function assertMayDecide(User $by): void
    {
        if (! self::isApprover($by)) {
            throw new DomainRefusal(__('Only the principal, super admin or somebody allowed to approve waive offs can decide this.'));
        }
    }

    private function assertWaiting(FeeReliefRequest $request): void
    {
        if ($request->status !== FeeReliefRequest::PENDING) {
            throw new DomainRefusal(__('This request was already decided.'));
        }
    }
}
