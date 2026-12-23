<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeeTcAdjustment;
use App\Models\FeeTcAdjustmentLine;
use App\Models\Student;
use App\Models\TransferCertificate;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "TC taken" on Collect fees (owner, 2026-11-19).
 *
 * A student took a TC without paying what was due. The school either
 * collects it, or ticks those dues and presses TC taken:
 *
 *   - each ticked line is closed the way a write-off closes one: a waiver of
 *     what it owes (reference_type tc_adjustment - FeeTcAdjustment::LEDGER_REF;
 *     the late fee part as its own "Fine waived:" waiver) and status
 *     WRITTEN_OFF, so it is owed by nobody, fines no more and drops off every
 *     dues and defaulter list. The sheet shows it as "TC taken";
 *   - a fee_tc_adjustments row keeps what the student was assigned at the
 *     start, the concessions, what was paid, what was adjusted (fee and late
 *     fee) and what the fees came to after the TC - for the TC fee
 *     adjustments report;
 *   - nothing goes to Accounts: the books are cash basis and no money moved
 *     (owner's choice, same as Waive off and Write off);
 *   - Undo, with a reason, reopens the lines and reverses the waivers. The
 *     row stays, marked undone.
 *
 * The TC itself is issued on Students -> Transfer certificates as always; when
 * one is issued it is linked, but it need not be (a TC given on paper).
 */
class FeeTcAdjustmentService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeLedgerService $ledger,
        private readonly FeeCalculationService $sums,
        private readonly ActivityLogger $activity,
    ) {}

    /** The student's adjustment that stands this session, if any (the newest). */
    public function standing(Student $student, ?int $sessionId = null): ?FeeTcAdjustment
    {
        return FeeTcAdjustment::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->standing()
            ->latest('id')
            ->first();
    }

    /**
     * The bill lines closed by an adjustment that stands, with what it closed.
     *
     * @param  list<int>  $demandIds
     * @return array<int, float> demand id => fee and late fee adjusted
     */
    public function closedLines(array $demandIds): array
    {
        if ($demandIds === []) {
            return [];
        }

        return FeeTcAdjustmentLine::query()
            ->whereIn('fee_demand_id', $demandIds)
            ->whereHas('adjustment', fn ($q) => $q->whereNull('undone_at'))
            ->get()
            ->mapWithKeys(fn (FeeTcAdjustmentLine $l) => [(int) $l->fee_demand_id => round((float) $l->adjusted_fee + (float) $l->adjusted_fine, 2)])
            ->all();
    }

    /**
     * Close the ticked dues of a student who took a TC.
     *
     * @param  list<int>  $demandIds
     *
     * @throws DomainRefusal
     */
    public function adjust(Student $student, array $demandIds, string $reason, int $userId, Carbon|string|null $on = null): FeeTcAdjustment
    {
        $demandIds = array_values(array_unique(array_map('intval', $demandIds)));
        $reason = trim($reason);

        if ($demandIds === []) {
            throw DomainRefusal::forField('selected', __('Tick the dues to close first.'));
        }

        if (mb_strlen($reason) < 3) {
            throw DomainRefusal::forField('reason', __('Say why these dues are closed - for example, TC taken without paying.'));
        }

        $session = $this->context->session();
        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session first.'));
        }

        $on = Carbon::parse($on ?? today());

        return DB::transaction(function () use ($student, $demandIds, $reason, $userId, $on, $session) {
            // Two people closing the same student's dues queue here.
            $demands = FeeDemand::query()->whereIn('id', $demandIds)->where('student_id', $student->id)
                ->with('head')->lockForUpdate()->get()->keyBy('id');

            if ($demands->count() !== count($demandIds)) {
                throw new DomainRefusal(__('One of the ticked dues is not this student’s.'));
            }

            $sheet = $this->sums->sheet($student, $on, (int) $session->id);
            $lines = collect($sheet['lines'])->keyBy(fn (array $l) => (int) $l['demand']->id);
            $plan = [];

            foreach ($demandIds as $id) {
                $line = $lines[$id] ?? null;
                $name = ($demands[$id]->head?->name ?? __('Fee')).' — '.$demands[$id]->instalmentLabel();

                if ($line === null || ! $demands[$id]->isOpen() || $line['balance'] <= 0.004) {
                    throw new DomainRefusal(__(':fee has nothing left to pay.', ['fee' => $name]));
                }

                $fine = min((float) $line['balance'], (float) ($line['fine_owing'] ?? 0));
                $plan[$id] = [
                    'name' => mb_substr($name, 0, 120),
                    'line' => $line,
                    'fee' => Money::paise((float) $line['balance'] - $fine),
                    'fine' => Money::paise($fine),
                ];
            }

            $adjustedFee = Money::paise(array_sum(array_column($plan, 'fee')));
            $adjustedFine = Money::paise(array_sum(array_column($plan, 'fine')));
            $assigned = (float) $sheet['totals']['gross'];

            $adjustment = FeeTcAdjustment::create([
                'school_id' => $student->school_id,
                'student_id' => $student->id,
                'academic_session_id' => $session->id,
                'transfer_certificate_id' => TransferCertificate::query()->where('student_id', $student->id)
                    ->where('status', TransferCertificate::ISSUED)->latest('id')->value('id'),
                'adjusted_on' => $on->toDateString(),
                'reason' => mb_substr($reason, 0, 300),
                'assigned_amount' => $assigned,
                'concession_amount' => Money::paise((float) $sheet['totals']['concession'] + (float) $sheet['totals']['relief']),
                'paid_amount' => (float) $sheet['totals']['paid'],
                'adjusted_fee' => $adjustedFee,
                'adjusted_fine' => $adjustedFine,
                'after_tc_amount' => Money::paise($assigned - $adjustedFee),
                'adjusted_by' => $userId,
            ]);

            foreach ($plan as $id => $row) {
                $waiverId = $this->close($demands[$id], $row['line'], $adjustment, $on);

                FeeTcAdjustmentLine::create([
                    'fee_tc_adjustment_id' => $adjustment->id,
                    'fee_demand_id' => $id,
                    'head_name' => $row['name'],
                    'gross_amount' => (float) $row['line']['gross'],
                    'paid_amount' => (float) $row['line']['paid'],
                    'adjusted_fee' => $row['fee'],
                    'adjusted_fine' => $row['fine'],
                    'waiver_entry_id' => $waiverId,
                ]);
            }

            $this->activity->log(
                'fees.tc_adjusted',
                sprintf(
                    'TC taken: closed %s of dues for %s across %d lines (assigned %s, after TC %s) - %s',
                    Money::rupees($adjustedFee + $adjustedFine),
                    $student->fullName(),
                    count($plan),
                    Money::rupees($assigned),
                    Money::rupees((float) $adjustment->after_tc_amount),
                    $reason,
                ),
                $adjustment,
                subjectLabel: $student->fullName(),
            );

            return $adjustment->refresh();
        });
    }

    /**
     * Bring the dues back: reopen the lines and reverse their waivers.
     *
     * @throws DomainRefusal
     */
    public function undo(FeeTcAdjustment $adjustment, string $reason, int $userId): void
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw DomainRefusal::forField('reason', __('Say why the dues are coming back.'));
        }

        DB::transaction(function () use ($adjustment, $reason, $userId) {
            /** @var FeeTcAdjustment $locked */
            $locked = FeeTcAdjustment::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();

            if ($locked->isUndone()) {
                throw new DomainRefusal(__('This TC adjustment is already undone.'));
            }

            $demandIds = $locked->lines()->pluck('fee_demand_id')->all();

            FeeDemand::query()->whereIn('id', $demandIds)->where('status', FeeDemand::WRITTEN_OFF)
                ->update(['status' => FeeDemand::OPEN]);

            $waivers = FeeLedgerEntry::query()
                ->where('reference_type', FeeTcAdjustment::LEDGER_REF)
                ->where('reference_id', $locked->id)
                ->where('type', FeeLedgerEntry::WAIVER)
                ->whereDoesntHave('reversedBy')
                ->get();

            foreach ($waivers as $waiver) {
                $this->ledger->reverse($waiver, 'TC adjustment undone: '.$reason);
            }

            $locked->update([
                'undone_at' => now(),
                'undone_by' => $userId,
                'undo_reason' => mb_substr($reason, 0, 300),
            ]);

            $this->activity->log(
                'fees.tc_adjust_undone',
                sprintf('Undid TC fee adjustment for %s (%s brought back) - %s', $locked->student?->fullName() ?? __('a student'), Money::rupees($locked->adjustedTotal()), $reason),
                $locked,
                subjectLabel: $locked->student?->fullName(),
            );

            $adjustment->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Close one line: waive what the ledger says it owes - the late fee
     * already charged as a "Fine waived:" waiver of its own - and mark it
     * closed. A late fee only worked out to today (never charged) needs no
     * waiver: a closed line fines no more. Returns the fee waiver's id.
     *
     * @param  array<string, mixed>  $line  the line as sheet() gave it
     */
    private function close(FeeDemand $demand, array $line, FeeTcAdjustment $adjustment, Carbon $on): ?int
    {
        $owes = $demand->balance();
        $postedFineOwing = Money::paise(max(0.0, min(
            $owes,
            $this->sums->postedFine($demand) - (float) ($line['fine_paid'] ?? 0) - (float) ($line['fine_waived'] ?? 0),
        )));
        $fee = Money::paise($owes - $postedFineOwing);
        $feeEntry = null;

        if ($fee > 0.004) {
            $feeEntry = $this->ledger->post(FeeLedgerEntry::WAIVER, $demand, $fee, $on, 'TC taken: '.$adjustment->reason, FeeTcAdjustment::LEDGER_REF, (int) $adjustment->id);
        }

        if ($postedFineOwing > 0.004) {
            $this->ledger->post(FeeLedgerEntry::WAIVER, $demand, $postedFineOwing, $on, FeeCalculationService::FINE_WAIVED.' TC taken - '.$adjustment->reason, FeeTcAdjustment::LEDGER_REF, (int) $adjustment->id);
        }

        $demand->update(['status' => FeeDemand::WRITTEN_OFF]);

        return $feeEntry?->id;
    }
}
