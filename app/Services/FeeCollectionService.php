<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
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
    ) {}

    /**
     * Take a payment and issue the receipt.
     *
     * @param  array{mode_code?: string, instrument_no?: ?string, instrument_date?: ?string, bank_name?: ?string, remark?: ?string, on?: ?string}  $details
     */
    public function collect(Student $student, float $amount, array $details = []): FeeReceipt
    {
        $amount = Money::paise($amount);

        if ($amount <= 0.004) {
            throw DomainRefusal::forField('amount', 'Enter how much is being paid.');
        }

        $modeCode = strtoupper($details['mode_code'] ?? 'CASH');

        if (! in_array($modeCode, $this->lookups->codes('payment_mode'), true)) {
            throw DomainRefusal::forField('mode_code', "\"{$modeCode}\" is not a payment mode this school takes.");
        }

        $on = Carbon::parse($details['on'] ?? now());
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal('Pick an academic session before collecting fees.');
        }

        return DB::transaction(function () use ($student, $amount, $details, $modeCode, $on, $session) {
            // The fine is recomputed before the money is touched, so the figure
            // on the screen and the figure in the ledger cannot disagree.
            $this->calculator->refresh($student, $on, $session->id);

            $plan = $this->calculator->allocate($student, $amount, $on, $session->id);

            if ($plan['allocations'] === [] && $plan['unallocated'] > 0 && ! FeeRules::HOLD_ADVANCE) {
                throw new DomainRefusal('This student owes nothing, and the school does not hold advances.');
            }

            if ($plan['unallocated'] > 0.004 && ! FeeRules::HOLD_ADVANCE) {
                throw DomainRefusal::forField('amount', sprintf(
                    'That is %s more than is owed. Take the exact amount.',
                    Money::rupees($plan['unallocated']),
                ));
            }

            $receipt = FeeReceipt::create([
                'school_id' => $student->school_id,
                'academic_session_id' => $session->id,
                'student_id' => $student->id,
                'receipt_no' => $this->nextReceiptNumber($session->name),
                'receipt_date' => $on->toDateString(),
                'mode_id' => $this->lookups->id('payment_mode', $modeCode),
                'instrument_no' => $details['instrument_no'] ?? null,
                'instrument_date' => $details['instrument_date'] ?? null,
                'bank_name' => $details['bank_name'] ?? null,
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

            return $receipt->load('lines');
        });
    }

    /**
     * Give up part of what a student owes, at the counter, with a reason.
     *
     * Spread exactly the way a payment would be (FeeCalculationService::
     * allocate) - oldest instalment first, the fine before the fee - so a
     * waiver and the payment after it never pull against each other. Each
     * share is a waiver entry on its bill line: reasoned, and reversible like
     * any other entry. More than is owed is refused, not held.
     *
     * @return float what was waived
     */
    public function waiveOff(Student $student, float $amount, string $reason, Carbon|string|null $on = null): float
    {
        $amount = Money::paise($amount);
        $on = Carbon::parse($on ?? now());
        $session = $this->context->session();

        if ($amount <= 0.004) {
            throw DomainRefusal::forField('waive', 'Waive a figure above nothing.');
        }

        if (trim($reason) === '') {
            throw DomainRefusal::forField('waiveReason', 'Say why this is being waived.');
        }

        if ($session === null) {
            throw new DomainRefusal('Pick an academic session before waiving fees.');
        }

        return DB::transaction(function () use ($student, $amount, $reason, $on, $session) {
            $this->calculator->refresh($student, $on, $session->id);
            $plan = $this->calculator->allocate($student, $amount, $on, $session->id);

            if ($plan['unallocated'] > 0.004) {
                throw DomainRefusal::forField('waive', sprintf(
                    'That is %s more than is owed. Waive no more than the balance.',
                    Money::rupees($plan['unallocated']),
                ));
            }

            foreach ($plan['allocations'] as $allocation) {
                $this->ledger->waive($allocation['demand'], $allocation['amount'], $reason, $on);
            }

            $this->activity->log(
                'fee.waived',
                sprintf('Waived %s for %s at the counter — %s', Money::rupees($amount), $student->fullName(), $reason),
                $student,
            );

            return $amount;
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
            throw DomainRefusal::forField('reason', 'Say why this receipt is being cancelled.');
        }

        if ($receipt->isCancelled()) {
            return $receipt;
        }

        if (FeeRules::RECEIPT_CANCEL_WINDOW_DAYS !== null
            && $receipt->receipt_date->diffInDays(now()) > FeeRules::RECEIPT_CANCEL_WINDOW_DAYS) {
            throw new DomainRefusal(sprintf(
                'A receipt can only be cancelled within %d days. Post an adjustment instead.',
                FeeRules::RECEIPT_CANCEL_WINDOW_DAYS,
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

            return $receipt->refresh();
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
     * The next number in the series.
     *
     * One series for the whole school, restarting each session with the session
     * in the number (FeeRules::RECEIPT_SERIES_PER_SESSION):
     * `2026-27/00142`.
     *
     * Locked while it is read, so twenty counters collecting at once get twenty
     * different numbers. The shape follows StudentService::nextAdmissionNumber
     * deliberately - when the shared DocumentNumberService lands (M01-16), both
     * become a one-line change.
     */
    private function nextReceiptNumber(string $sessionName): string
    {
        $prefix = FeeRules::RECEIPT_SERIES_PER_SESSION ? $sessionName.'/' : '';

        $last = FeeReceipt::where('receipt_no', 'like', $prefix.'%')
            // Longest first, then highest: plain string ordering puts /9999
            // above /10000, and the school would start reusing numbers.
            ->orderByRaw('LENGTH(receipt_no) DESC, receipt_no DESC')
            ->lockForUpdate()
            ->value('receipt_no');

        $sequence = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }

    /** @return Collection<int, FeeLedgerEntry> */
    private function entriesOf(FeeReceipt $receipt)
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
