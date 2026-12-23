<?php

namespace App\Services;

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Exceptions\DomainRefusal;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptLine;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Taking money, and the receipt that proves it (M08-08, M08-09, M08-11).
 *
 * The counter's only door. Everything it does happens in one transaction: the
 * ledger is brought up to date, the payment is allocated, the entries are
 * posted, the number is drawn and the receipt is written. A collection that
 * half-happened - money posted, no receipt; or a number issued against nothing -
 * is the failure this class exists to make impossible.
 *
 * **The cashier never decides anything.** They choose a student, a figure and a
 * mode. How that figure is spread comes from `FeeCalculationService`, which
 * reads `FeeRules`. There is no field on the screen that changes what is owed.
 */
class FeeCollectionService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeCalculationService $calculator,
        private readonly FeeLedgerService $ledger,
        private readonly ActivityLogger $activity,
        private readonly LookupCatalogue $lookups,
        private readonly FeeCollectionOrderService $order,
    ) {}

    /**
     * Take a payment and issue the receipt.
     *
     * `demand_ids` pays those bill lines only - the months ticked at the
     * counter - oldest first; more than they owe is refused rather than
     * spread to other months or held.
     *
     * `fines` false leaves the late fee alone: a payment brought over from
     * the old ERP, dated in the past, pays what that ERP charged, not a fine
     * this one would work out for the same day.
     *
     * **Collect fees in order** (FeeCollectionOrderService, owner
     * 2026-10-24): while the school has it on, the payment is spread
     * previous year first, then instalment by instalment, and a payment that
     * puts money on a later line while an earlier owing line is left unpaid
     * is refused - for every caller. `in_order` false leaves the rule out: a
     * payment brought over from the old ERP is history, not a choice.
     *
     * `fine_for` (demand id => rupees, with `fines` false): the late fee an
     * imported payment says it paid. Nothing else is taken as fine.
     *
     * @param  array{mode_code?: string, instrument_no?: ?string, instrument_date?: ?string, bank_code?: ?string, deposit_ledger_id?: ?int, remark?: ?string, on?: ?string, demand_ids?: list<int>|null, fines?: bool, in_order?: bool, fine_for?: array<int, float>}  $details
     */
    public function collect(Student $student, float $amount, array $details = []): FeeReceipt
    {
        $amount = Money::paise($amount);

        if ($amount <= 0.004) {
            throw DomainRefusal::forField('amount', __('Enter how much is being paid.'));
        }

        $modeCode = strtoupper($details['mode_code'] ?? 'CASH');

        if (! in_array($modeCode, $this->lookups->codes('payment_mode'), true)) {
            throw DomainRefusal::forField('mode_code', "\"{$modeCode}\" is not a payment mode this school takes.");
        }

        $bankCode = filled($details['bank_code'] ?? null) ? strtoupper(trim((string) $details['bank_code'])) : null;

        if ($bankCode !== null && ! in_array($bankCode, $this->lookups->codes('bank'), true)) {
            throw DomainRefusal::forField('bank_code', __('Pick the bank from the list.'));
        }

        // The school's account it goes into: one of its own bank accounts,
        // in use - never on a cash receipt, which lands in the cash ledger.
        $depositId = $modeCode !== 'CASH' && filled($details['deposit_ledger_id'] ?? null) ? (int) $details['deposit_ledger_id'] : null;

        // Multi-company (plan §4.3, §5.6): only a bank account of the
        // student's own company, and only a student this cashier may take
        // fees for.
        $companies = app(FeeCompanyService::class);
        $companies->assertMayCollectFor((int) $student->id);

        if ($depositId !== null) {
            $companies->assertDepositLedger((int) $student->id, $depositId);
        }

        $on = Carbon::parse($details['on'] ?? now());
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session before collecting fees.'));
        }

        return DB::transaction(function () use ($student, $amount, $details, $modeCode, $bankCode, $depositId, $on, $session) {
            // The fine is recomputed before the money is touched, so the figure
            // on the screen and the figure in the ledger cannot disagree.
            $this->calculator->refresh($student, $on, $session->id, $details['fines'] ?? true);

            $only = $details['demand_ids'] ?? null;
            $inOrder = ($details['in_order'] ?? true) && $this->order->enabled();
            $plan = $this->calculator->allocate($student, $amount, $on, $session->id, $only, $details['fines'] ?? true, $inOrder, $details['fine_for'] ?? null);

            if ($inOrder) {
                $this->keepOrder($student, $plan['allocations'], $on, $session->id, $details['fines'] ?? true, $only !== null ? 'selected' : 'amount');
            }

            if ($only !== null && $plan['unallocated'] > 0.004) {
                throw DomainRefusal::forField('amount', __(
                    'That is :amount more than the chosen months owe. Take no more than their balance, or tick more months.',
                    [
                        'amount' => Money::rupees($plan['unallocated']),
                    ],
                ));
            }

            if ($plan['allocations'] === [] && $plan['unallocated'] > 0 && ! FeeRules::HOLD_ADVANCE) {
                throw new DomainRefusal(__('This student owes nothing, and the school does not hold advances.'));
            }

            if ($plan['unallocated'] > 0.004 && ! FeeRules::HOLD_ADVANCE) {
                throw DomainRefusal::forField('amount', __(
                    'That is :amount more than is owed. Take the exact amount.',
                    [
                        'amount' => Money::rupees($plan['unallocated']),
                    ],
                ));
            }

            $receipt = FeeReceipt::create([
                'school_id' => $student->school_id,
                'academic_session_id' => $session->id,
                'student_id' => $student->id,
                'receipt_no' => app(ReceiptSeries::class)->nextFeeNumber((int) $student->id, $session),
                'receipt_date' => $on->toDateString(),
                'mode_id' => $this->lookups->id('payment_mode', $modeCode),
                'instrument_no' => $details['instrument_no'] ?? null,
                'instrument_date' => $details['instrument_date'] ?? null,
                // The id, not the name: the name is always read from the list.
                'bank_id' => $bankCode !== null ? $this->lookups->id('bank', $bankCode) : null,
                'deposit_ledger_id' => $depositId,
                'total_amount' => $amount,
                'fine_amount' => Money::paise(array_sum(array_column($plan['allocations'], 'fine'))),
                'advance_amount' => $plan['unallocated'],
                'remark' => $details['remark'] ?? null,
                'status' => FeeReceipt::ISSUED,
                'collected_by' => auth()->id(),
            ]);

            foreach ($plan['allocations'] as $allocation) {
                $demand = $allocation['demand'];

                $this->ledger->payment(
                    $demand,
                    $allocation['amount'],
                    $on,
                    'Receipt '.$receipt->receipt_no,
                );

                FeeReceiptLine::create([
                    'fee_receipt_id' => $receipt->id,
                    'fee_demand_id' => $demand->id,
                    // Frozen: a reprint must read the same after a rename.
                    'head_name' => $demand->head?->name ?? '—',
                    'instalment_seq' => $demand->instalment_seq,
                    'due_date' => $demand->due_date,
                    'principal_amount' => $allocation['principal'],
                    'fine_amount' => $allocation['fine'],
                ]);
            }

            // Over-payment is held against the student rather than against any
            // one bill line, so it can be applied to whatever falls due next.
            if ($plan['unallocated'] > 0.004) {
                $this->ledger->post(
                    FeeLedgerEntry::PAYMENT,
                    null,
                    $plan['unallocated'],
                    $on,
                    'Advance against receipt '.$receipt->receipt_no,
                    'FeeReceipt',
                    $receipt->id,
                    $student,
                );
            }

            $this->activity->log(
                'fee.collected',
                sprintf(
                    'Collected %s from %s — receipt %s, %s%s',
                    Money::rupees($amount),
                    $student->fullName(),
                    $receipt->receipt_no,
                    $modeCode,
                    $plan['unallocated'] > 0.004 ? ', '.Money::rupees($plan['unallocated']).' held as advance' : '',
                ),
                $receipt,
            );

            $receipt->load('lines');

            // Heard only after this transaction commits (accounts posts it, M10-04).
            event(FeePaymentRecorded::fromReceipt($receipt));

            return $receipt;
        });
    }

    /**
     * Give up part of what a student owes, at the counter, with a reason.
     *
     * Spread exactly the way a payment would be (FeeCalculationService::
     * allocate) - oldest instalment first, the fee before the fine - so a
     * waiver and the payment after it never pull against each other. Each
     * share is a waiver entry on its bill line: reasoned, and reversible like
     * any other entry. More than is owed is refused, not held.
     *
     * @return float what was waived
     */
    public function waiveOff(Student $student, float $amount, string $reason, Carbon|string|null $on = null, ?array $onlyDemandIds = null): float
    {
        $amount = Money::paise($amount);
        $on = Carbon::parse($on ?? now());
        $session = $this->context->session();

        if ($amount <= 0.004) {
            throw DomainRefusal::forField('waive', __('Waive a figure above nothing.'));
        }

        if (trim($reason) === '') {
            throw DomainRefusal::forField('waiveReason', __('Say why this is being waived.'));
        }

        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session before waiving fees.'));
        }

        return DB::transaction(function () use ($student, $amount, $reason, $on, $session, $onlyDemandIds) {
            $this->calculator->refresh($student, $on, $session->id);
            // Spread the way the payment after it will be, so the two never pull apart.
            $plan = $this->calculator->allocate($student, $amount, $on, $session->id, $onlyDemandIds, inOrder: $this->order->enabled());

            if ($plan['unallocated'] > 0.004) {
                throw DomainRefusal::forField('waive', __(
                    'That is :amount more than is owed. Waive no more than the balance.',
                    [
                        'amount' => Money::rupees($plan['unallocated']),
                    ],
                ));
            }

            foreach ($plan['allocations'] as $allocation) {
                // The fee part and the late fee part apart: what reaches the
                // fine is a fine waived, and shows as one (owner, 2026-11-17).
                if ($allocation['principal'] > 0.004) {
                    $this->ledger->waive($allocation['demand'], $allocation['principal'], $reason, $on);
                }

                if ($allocation['fine'] > 0.004) {
                    $this->ledger->waive($allocation['demand'], $allocation['fine'], FeeCalculationService::FINE_WAIVED.' '.$reason, $on);
                }
            }

            // Once more after the waiver: a line it cleared drops its unpaid late
            // fee, and every page reads the ledger, not this screen (owner, 2026-11-24).
            $this->calculator->refresh($student, $on, $session->id);

            $this->activity->log(
                'fee.waived',
                sprintf('Waived %s for %s at the counter — %s', Money::rupees($amount), $student->fullName(), $reason),
                $student,
            );

            return $amount;
        });
    }

    /**
     * Give up the late fee on one bill line, with a reason - the fee itself
     * stays owed.
     *
     * The fine is brought up to today first, so what is waived is the whole
     * of it as the counter shows it. What is still owed of the fine is the
     * fine less what was paid of it and what was waived of it (part payments
     * go to the fee, owner 2026-11-17). A fine that keeps running after today
     * is charged again from tomorrow: this forgives what has built up, not
     * what is to come.
     *
     * @return float what was waived
     */
    public function waiveFine(FeeDemand $demand, string $reason, Carbon|string|null $on = null, ?float $amount = null): float
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('fineReason', __('Say why the fine is being waived.'));
        }

        $on = Carbon::parse($on ?? now());
        $student = $demand->student;

        return DB::transaction(function () use ($demand, $student, $reason, $on, $amount) {
            $this->calculator->refresh($student, $on, $demand->academic_session_id);

            $line = collect($this->calculator->quote($student, $on, $demand->academic_session_id)['lines'])
                ->first(fn (array $line) => (int) $line['demand']->id === (int) $demand->id);

            $owing = $line === null ? 0.0 : (float) $line['fine_owing'];

            if ($owing <= 0.004) {
                throw new DomainRefusal(__('There is no fine left to waive on this instalment.'));
            }

            // Part of it, from the line's Fine box: never more than is owed.
            if ($amount !== null) {
                if ($amount > $owing + 0.004) {
                    throw new DomainRefusal(__('Only :amount of late fee is owed on this instalment. Waive no more than that.', ['amount' => Money::rupees($owing)]));
                }

                $owing = Money::paise($amount);
            }

            $this->ledger->waive($demand, $owing, FeeCalculationService::FINE_WAIVED.' '.$reason, $on);

            // So every page shows the late fee as it now stands (owner, 2026-11-24).
            $this->calculator->refresh($student, $on, $demand->academic_session_id);

            $this->activity->log(
                'fee.fine_waived',
                sprintf(
                    'Waived the %s late fee on %s, instalment %d, for %s — %s',
                    Money::rupees($owing),
                    $demand->head?->name ?? 'a fee',
                    $demand->instalment_seq,
                    $student->fullName(),
                    $reason,
                ),
                $student,
            );

            return $owing;
        });
    }

    /**
     * Cancel a receipt and unwind what it paid (M08-11).
     *
     * The receipt keeps its number and stays in the series; every payment it
     * posted is reversed, not deleted. A replacement, when there is one, is
     * linked so the pair reads as one correction rather than two events.
     */
    public function cancel(FeeReceipt $receipt, string $reason, ?FeeReceipt $replacement = null): FeeReceipt
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', __('Say why this receipt is being cancelled.'));
        }

        if ($receipt->isCancelled()) {
            return $receipt;
        }

        // A refunded instalment's money went back already (FeeRefundService).
        app(FeeRefundService::class)->assertReceiptCancellable($receipt);

        if (FeeRules::RECEIPT_CANCEL_WINDOW_DAYS !== null
            && $receipt->receipt_date->diffInDays(now()) > FeeRules::RECEIPT_CANCEL_WINDOW_DAYS) {
            throw new DomainRefusal(__(
                'A receipt can only be cancelled within :count days. Post an adjustment instead.',
                [
                    'count' => FeeRules::RECEIPT_CANCEL_WINDOW_DAYS,
                ],
            ));
        }

        return DB::transaction(function () use ($receipt, $reason, $replacement) {
            foreach ($this->entriesOf($receipt) as $entry) {
                $this->ledger->reverse($entry, 'Receipt '.$receipt->receipt_no.' cancelled: '.$reason);
            }

            $receipt->update([
                'status' => FeeReceipt::CANCELLED,
                'cancel_reason' => $reason,
                'cancelled_by' => auth()->id(),
                'cancelled_at' => now(),
                'replaced_by_receipt_id' => $replacement?->id,
            ]);

            // The lines it paid owe again: bring their late fee up to today so
            // every page shows what the counter will ask for (owner, 2026-11-24).
            if ($receipt->student !== null) {
                $this->calculator->refresh($receipt->student, now(), (int) $receipt->academic_session_id);
            }

            $this->activity->log(
                'receipt.cancelled',
                sprintf(
                    'Cancelled receipt %s for %s (%s) — %s',
                    $receipt->receipt_no,
                    $receipt->student?->fullName() ?? 'a student',
                    Money::rupees((float) $receipt->total_amount),
                    $reason,
                ),
                $receipt,
            );

            $receipt->refresh();

            // Heard only after this transaction commits (accounts reverses it, M10-04).
            event(FeeReceiptCancelled::fromReceipt($receipt));

            return $receipt;
        });
    }

    /** The day's takings, by mode - the counter's close-of-day (M08-28). */
    public function dayBook(Carbon|string|null $on = null, ?int $userId = null): array
    {
        $on = Carbon::parse($on ?? now())->toDateString();

        $receipts = FeeReceipt::query()
            ->issued()
            ->whereDate('receipt_date', $on)
            ->when($userId !== null, fn ($q) => $q->where('collected_by', $userId))
            ->with(['mode', 'student'])
            ->orderBy('id')
            ->get();

        $byMode = $receipts
            ->groupBy(fn (FeeReceipt $r) => $r->mode?->name ?? '—')
            ->map(fn ($group) => [
                'count' => $group->count(),
                'total' => Money::paise((float) $group->sum('total_amount')),
            ]);

        return [
            'date' => $on,
            'receipts' => $receipts,
            'by_mode' => $byMode,
            'total' => Money::paise((float) $receipts->sum('total_amount')),
            'fine' => Money::paise((float) $receipts->sum('fine_amount')),
        ];
    }

    // -------------------------------------------------------------- internal

    /**
     * Refuse a payment that pays a later line while an earlier owing line is
     * left unpaid (Collect fees in order). A waiver given with it in the same
     * transaction is already on the ledger, so the lines read as it left them.
     *
     * @param  list<array{demand: FeeDemand, amount: float, fine: float, principal: float}>  $allocations
     *
     * @throws DomainRefusal
     */
    private function keepOrder(Student $student, array $allocations, Carbon $on, int $sessionId, bool $fines, string $field): void
    {
        $paying = [];

        foreach ($allocations as $allocation) {
            $paying[(int) $allocation['demand']->id] = $allocation['amount'];
        }

        $blocking = $this->order->blocking($this->calculator->quote($student, $on, $sessionId, $fines)['lines'], $paying);

        if ($blocking !== null) {
            throw DomainRefusal::forField($field, $this->order->refusal($blocking));
        }
    }

    /** @return Collection<int, FeeLedgerEntry> */
    /** @return Collection<int, FeeLedgerEntry> the payments a receipt posted */
    public function entriesOf(FeeReceipt $receipt)
    {
        return FeeLedgerEntry::query()
            ->where('student_id', $receipt->student_id)
            ->where('type', FeeLedgerEntry::PAYMENT)
            ->whereNull('reversal_of_id')
            ->where(fn ($q) => $q->where('reason', 'like', '%'.$receipt->receipt_no)
                ->orWhere(fn ($r) => $r->where('reference_type', 'FeeReceipt')->where('reference_id', $receipt->id)))
            ->get();
    }
}
