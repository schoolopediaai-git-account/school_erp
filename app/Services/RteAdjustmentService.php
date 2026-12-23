<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\RteClaim;
use App\Models\RteClaimAdjustment;
use App\Services\Accounts\RteReceiptQuery;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\DB;

/**
 * RTE claims: what the government has paid against a session's claim, and
 * adjusting that money to students (docs/design/rte-claim-received-plan.md
 * §3, §4).
 *
 * **Received** is read from Accounts (RteReceiptQuery, ADR-008): every
 * posted Receipt on the RTE fee income ledger whose line names the session.
 * The fee side never reads the voucher tables itself.
 *
 * The government pays a session as one sum, so Received and Still due are
 * session totals. To show which students are paid for, the accountant
 * adjusts the received money to students (rte_claim_adjustments, one row per
 * student per session). Adjusting moves no money and posts nothing to
 * Accounts; adjusted money can never be more than Received, and when a
 * cancelled Receipt leaves too much adjusted the page says so and refuses
 * more until some are undone.
 *
 * All sums are worked in whole paise so a split never loses or makes a paisa.
 */
class RteAdjustmentService
{
    public function __construct(
        private readonly RteClaimService $claims,
        private readonly RteService $rte,
        private readonly RteReceiptQuery $receipts,
        private readonly ActivityLogger $activity,
    ) {}

    /** What the government has paid against one session's claim, from Accounts. */
    public function received(int $sessionId): float
    {
        return Money::paise((float) ($this->receipts->receivedBySession()[$sessionId] ?? '0.00'));
    }

    /**
     * The session's figures for the tiles and the status line. Every figure
     * is the whole session, never narrowed by the page's filters.
     *
     * @return array{claim: float, received: float, still_due: float, adjusted: float, available: float, over_adjusted: float, students: int, adjusted_students: int, part_students: int, pending_students: int, status: string, claimModel: RteClaim|null}
     */
    public function summary(int $sessionId): array
    {
        $rows = $this->claims->rows($sessionId)->filter(fn (array $r) => $r['tag'] !== null);
        $claim = self::paise((float) $rows->sum('claim'));
        $received = self::paise($this->received($sessionId));
        $adjusted = $this->adjustedPaise($sessionId);
        $claimModel = RteClaim::query()->where('academic_session_id', $sessionId)->first();
        $stillDue = max(0, $claim - $received);

        return [
            'claim' => self::rupees($claim),
            'received' => self::rupees($received),
            'still_due' => self::rupees($stillDue),
            'adjusted' => self::rupees($adjusted),
            'available' => self::rupees(max(0, $received - $adjusted)),
            'over_adjusted' => self::rupees(max(0, $adjusted - $received)),
            'students' => $rows->count(),
            'adjusted_students' => $rows->where('tag', RteClaimAdjustment::ADJUSTED)->count(),
            'part_students' => $rows->where('tag', RteClaimAdjustment::PART)->count(),
            'pending_students' => $rows->where('tag', RteClaimAdjustment::PENDING)->count(),
            'status' => $this->statusLine($claimModel, $claim, $stillDue),
            'claimModel' => $claimModel,
        ];
    }

    /**
     * "All sessions": one row per academic session with a claim or money
     * received, newest first - how much the government owes in total, and
     * since when.
     *
     * @return list<array{session_id: int, session: string, claim: float, received: float, still_due: float, status: string}>
     */
    public function allSessions(): array
    {
        $received = array_map(fn ($amount) => self::paise((float) $amount), $this->receipts->receivedBySession());
        $statuses = RteClaim::query()->get()->keyBy('academic_session_id');
        $out = [];

        foreach (AcademicSession::query()->orderByDesc('starts_on')->get(['id', 'name']) as $session) {
            $id = (int) $session->id;
            $claim = self::paise((float) $this->claims->rows($id)->sum('claim'));
            $got = $received[$id] ?? 0;

            if ($claim <= 0 && $got <= 0) {
                continue;
            }

            $stillDue = max(0, $claim - $got);
            $out[] = [
                'session_id' => $id,
                'session' => (string) $session->name,
                'claim' => self::rupees($claim),
                'received' => self::rupees($got),
                'still_due' => self::rupees($stillDue),
                'status' => $this->statusLine($statuses->get($id), $claim, $stillDue),
            ];
        }

        return $out;
    }

    /**
     * The students whose claim is still pending, in register order, with the
     * system's suggestion ticked: from the top until the money not yet
     * adjusted runs out (the last one may be partly adjusted).
     *
     * @return array{available: float, students: list<array<string, mixed>>, suggested: list<int>}
     */
    public function proposal(int $sessionId): array
    {
        $available = max(0, self::paise($this->received($sessionId)) - $this->adjustedPaise($sessionId));
        $left = $available;
        $students = [];
        $suggested = [];

        foreach ($this->claims->rows($sessionId) as $row) {
            if ($row['pending'] <= 0.004) {
                continue;
            }

            $give = min(self::paise($row['pending']), $left);
            $left -= $give;

            if ($give > 0) {
                $suggested[] = $row['student_id'];
            }

            $students[] = [...$row, 'suggested' => self::rupees($give)];
        }

        return ['available' => self::rupees($available), 'students' => $students, 'suggested' => $suggested];
    }

    /**
     * Save "Adjust to students": the money not yet adjusted is spread over
     * the ticked students in register order, each up to their pending claim,
     * until it runs out. Adds to what each already has.
     *
     * @param  list<int|string>  $studentIds
     * @return array{amount: float, students: int}
     */
    public function adjust(int $sessionId, array $studentIds): array
    {
        $wanted = array_values(array_unique(array_map('intval', $studentIds)));

        if ($wanted === []) {
            throw new DomainRefusal(__('Tick at least one student to adjust the money to.'));
        }

        return DB::transaction(function () use ($sessionId, $wanted) {
            $claim = $this->lockClaim($sessionId);
            $received = self::paise($this->received($sessionId));
            $adjusted = $this->adjustedPaise($sessionId);

            if ($adjusted > $received) {
                throw new DomainRefusal(self::overAdjustedMessage(self::rupees($adjusted - $received)));
            }

            $left = $received - $adjusted;

            if ($left <= 0) {
                throw new DomainRefusal(__('There is no received money left to adjust. The accountant enters the government’s payment in Accounts → Vouchers → Receipt first.'));
            }

            $rows = $this->claims->rows($sessionId)
                ->filter(fn (array $r) => in_array($r['student_id'], $wanted, true) && $r['pending'] > 0.004)
                ->values();

            if ($rows->isEmpty()) {
                throw new DomainRefusal(__('None of the ticked students has a claim still pending.'));
            }

            $total = 0;
            $count = 0;

            foreach ($rows as $row) {
                if ($left <= 0) {
                    break;
                }

                $give = min(self::paise($row['pending']), $left);
                $left -= $give;
                $total += $give;
                $count++;

                $line = RteClaimAdjustment::query()->firstOrNew(
                    ['academic_session_id' => $sessionId, 'student_id' => $row['student_id']],
                    ['created_by' => auth()->id()],
                );
                $line->amount = self::rupees(self::paise((float) ($line->amount ?? 0)) + $give);
                $line->save();
            }

            $this->activity->log(
                'fee.rte.adjust',
                sprintf(
                    'Adjusted %s of the RTE money received for %s to %d %s',
                    Money::rupees(self::rupees($total)),
                    $this->sessionName($sessionId),
                    $count,
                    $count === 1 ? 'student' : 'students',
                ),
                $claim,
            );

            return ['amount' => self::rupees($total), 'students' => $count];
        });
    }

    /**
     * Undo one student's adjustment for a session: the money goes back to
     * "not yet adjusted". Returns the amount taken off.
     */
    public function undo(int $sessionId, int $studentId): float
    {
        return DB::transaction(function () use ($sessionId, $studentId) {
            $claim = $this->lockClaim($sessionId);

            $line = RteClaimAdjustment::query()
                ->where('academic_session_id', $sessionId)
                ->where('student_id', $studentId)
                ->with('student')
                ->first();

            if ($line === null) {
                throw new DomainRefusal(__('Nothing is adjusted to this student for this session.'));
            }

            $amount = Money::paise((float) $line->amount);
            $name = $line->student?->fullName() ?? 'student #'.$studentId;
            $line->delete();

            $this->activity->log(
                'fee.rte.adjust.undo',
                sprintf('Undid the %s of RTE money adjusted to %s for %s', Money::rupees($amount), $name, $this->sessionName($sessionId)),
                $claim,
            );

            return $amount;
        });
    }

    /** What is adjusted to one student for a session. */
    public function adjustedFor(int $sessionId, int $studentId): float
    {
        return Money::paise((float) RteClaimAdjustment::query()
            ->where('academic_session_id', $sessionId)
            ->where('student_id', $studentId)
            ->value('amount'));
    }

    /** "₹500.00 more is adjusted than received. Undo some adjustments." */
    public static function overAdjustedMessage(float $amount): string
    {
        return __(':amount more is adjusted than received. Undo some adjustments.', ['amount' => Money::rupees($amount)]);
    }

    /**
     * The claim's status line: "Received" once a claim is fully paid,
     * otherwise "Submitted on 12 Nov 2026 · ref ..." or "Draft".
     */
    private function statusLine(?RteClaim $claim, int $claimPaise, int $stillDuePaise): string
    {
        if ($claimPaise > 0 && $stillDuePaise === 0) {
            return __('Received');
        }

        return $claim?->statusLine() ?? __('Draft');
    }

    /** The session's claim row, locked so two people adjusting at once queue up. */
    private function lockClaim(int $sessionId): RteClaim
    {
        $claim = $this->rte->claimFor($sessionId);
        $claim = RteClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();

        if ($claim->status === RteClaim::CLOSED) {
            throw new DomainRefusal(__('This claim is closed. Its adjustments cannot be changed.'));
        }

        return $claim;
    }

    private function adjustedPaise(int $sessionId): int
    {
        return self::paise((float) RteClaimAdjustment::query()
            ->where('academic_session_id', $sessionId)
            ->sum('amount'));
    }

    private function sessionName(int $sessionId): string
    {
        return (string) (AcademicSession::query()->whereKey($sessionId)->value('name') ?? $sessionId);
    }

    private static function rupees(int $paise): float
    {
        return $paise / 100;
    }

    private static function paise(float $rupees): int
    {
        return (int) round($rupees * 100);
    }
}
