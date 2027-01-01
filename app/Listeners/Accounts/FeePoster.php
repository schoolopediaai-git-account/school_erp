<?php

namespace App\Listeners\Accounts;

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Events\FeeRefunded;
use App\Exceptions\DomainRefusal;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\PostingService;
use App\Services\Accounts\StudentCompanyResolver;
use App\Support\Context\AccountsContext;

/**
 * Turns the fee module's events into vouchers (M10-04, contract section 7).
 *
 * Cash basis: money in at the counter is income the day it arrives; a
 * concession, waiver or write-off moved no money and posts nothing.
 *
 *   receipt  -> RV  Dr the bank account picked at the counter, else cash/bank by payment mode
 *                   Cr each fee head's income ledger, Cr late_fine for the fine,
 *                   Cr advance_fee for what was held as an advance
 *   cancel   -> PostingService::cancel() of that RV
 *   refund   -> PV  Dr advance_fee (what came out of a held advance)
 *                   Dr each fee head (when the refund names heads), else suspense
 *                   Cr cash/bank
 *
 * Reads only the event, never a fee table (ADR-008). Every voucher carries a
 * source_key, so a replay - a retried listener, the accounts:post-fees
 * back-fill - writes nothing twice. Throws on failure; the listener decides
 * whether to swallow, the back-fill command reports.
 *
 * Companies (multi-company contract §4): a receipt or a refund posts in the
 * student's company (StudentCompanyResolver), whichever company anybody has
 * open; a cancellation posts in the company the receipt was posted in - the
 * voucher's own, not the student's company of today.
 */
class FeePoster
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly ChartOfAccountsService $chart,
        private readonly AccountsContext $companies,
        private readonly StudentCompanyResolver $resolver,
    ) {}

    /**
     * The company a fee receipt's money is in: the company its voucher was
     * posted in, once it was; before that the student's company (the default
     * company when the receipt names no student).
     */
    public function companyIdForReceipt(int $receiptId, ?int $studentId): int
    {
        $posted = $this->liveVoucher($receiptId);

        if ($posted !== null) {
            return (int) $posted->company_id;
        }

        return $studentId !== null ? $this->resolver->companyIdFor($studentId) : $this->companies->defaultCompanyId();
    }

    public static function receiptKey(int $receiptId): string
    {
        return "fee_receipt:{$receiptId}:paid";
    }

    /**
     * The key of a receipt posted again in another company after the
     * student's company changed (StudentCompanyChangeService, plan §5.4) -
     * one per change, so a student moved back and forth never meets the
     * cancelled voucher of an earlier move.
     */
    public static function movedKey(int $receiptId, int $changeId): string
    {
        return "fee_receipt:{$receiptId}:paid:moved:{$changeId}";
    }

    /**
     * The receipt's voucher that counts now: the newest one not cancelled
     * (a moved receipt's posting in its new company), else the first ever
     * posted (a cancelled receipt's). Null: never posted.
     */
    public function liveVoucher(int $receiptId): ?Voucher
    {
        // scope-exempt: across this school's companies on purpose; the school scope still applies.
        $live = Voucher::query()->withoutGlobalScope('company')
            ->where('source_type', 'fee_receipt')
            ->where('source_id', $receiptId)
            ->whereNull('reversal_of_id')
            ->where('status', '!=', Voucher::CANCELLED)
            ->orderByDesc('id')
            ->first();

        return $live ?? $this->posting->bySourceKeyInAnyCompany(self::receiptKey($receiptId));
    }

    /**
     * Post a receipt again in another company under $sourceKey (movedKey) -
     * the second half of moving it; the caller has cancelled the old voucher.
     */
    public function repostIn(int $companyId, FeePaymentRecorded $event, string $sourceKey): Voucher
    {
        return $this->companies->forCompany($companyId, fn () => $this->postReceipt($event, $sourceKey));
    }

    public static function refundKey(int $ledgerEntryId): string
    {
        return "fee_refund:{$ledgerEntryId}";
    }

    /**
     * The bank account picked at the counter, while it is still one of the
     * school's bank accounts in use; otherwise the payment mode's ledger.
     */
    private function depositLedgerId(FeePaymentRecorded $event): int
    {
        if ($event->depositLedgerId !== null) {
            // scope-exempt: a queued listener may run without a school context; the school and the company are named in the where().
            $picked = Ledger::query()->withoutGlobalScopes()
                ->whereKey($event->depositLedgerId)
                ->where('school_id', $event->schoolId)
                ->where('company_id', $this->companies->companyId())
                ->where('kind', Ledger::BANK)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->value('id');

            if ($picked !== null) {
                return (int) $picked;
            }
        }

        return $this->chart->ledgerForPaymentMode($event->modeCode, $event->schoolId)->id;
    }

    public function receipt(FeePaymentRecorded $event): Voucher
    {
        return $this->companies->forCompany(
            $this->companyIdForReceipt($event->receiptId, $event->studentId),
            fn () => $this->postReceipt($event),
        );
    }

    /**
     * A receipt's payment mode or bank account changed (owner, 2026-11-20):
     * its live voucher is altered - same number, edit log written - so the
     * money moves from the old cash / bank ledger to the new one. Null when
     * the receipt never reached Accounts, or its voucher is cancelled.
     *
     * @throws DomainRefusal month locked, year closed
     */
    public function alterForModeChange(FeePaymentRecorded $event, string $reason, ?int $userId = null): ?Voucher
    {
        $voucher = $this->liveVoucher($event->receiptId);

        if ($voucher === null || $voucher->status !== Voucher::POSTED) {
            return null;
        }

        // Lines are worked out in the voucher's company: the bank account
        // must be one of its ledgers, and named ledgers resolve there.
        return $this->companies->forCompany((int) $voucher->company_id, fn () => $this->posting->alter($voucher, [
            'voucher_date' => $voucher->voucher_date->toDateString(),
            'narration' => $voucher->narration,
            'source_type' => 'fee_receipt',
            'source_id' => $event->receiptId,
        ], $this->receiptLines($event), $reason, $userId));
    }

    /** @return list<array<string, mixed>> */
    private function receiptLines(FeePaymentRecorded $event): array
    {
        $lines = [[
            'ledger_id' => $this->depositLedgerId($event),
            'debit' => $event->totalAmount,
            'narration' => $event->modeCode,
        ]];

        foreach ($event->heads as $head) {
            $lines[] = [
                'ledger_id' => $this->headLedgerId($head, $event->schoolId),
                'credit' => $head['amount'],
                'narration' => $head['head_name'],
            ];
        }

        if (bccomp($event->fineAmount, '0', 2) > 0) {
            $lines[] = ['ledger' => 'late_fine', 'credit' => $event->fineAmount, 'narration' => __('Late fine')];
        }

        if (bccomp($event->advanceAmount, '0', 2) > 0) {
            $lines[] = ['ledger' => 'advance_fee', 'credit' => $event->advanceAmount, 'narration' => __('Held as advance')];
        }

        return $lines;
    }

    private function postReceipt(FeePaymentRecorded $event, ?string $sourceKey = null): Voucher
    {
        $lines = $this->receiptLines($event);

        $narration = "Fee receipt {$event->receiptNo}".($event->studentName !== null ? " - {$event->studentName}" : '');

        return $this->posting->post([
            'type' => Voucher::RECEIPT,
            'voucher_date' => $event->receiptDate,
            'narration' => mb_substr($narration, 0, 500),
            'source_key' => $sourceKey ?? self::receiptKey($event->receiptId),
            'source_type' => 'fee_receipt',
            'source_id' => $event->receiptId,
            'created_by' => auth()->id() ?? $event->collectedBy,
        ], $lines);
    }

    /** The reversal, or null when the receipt never reached accounts (nothing to undo). */
    public function cancellation(FeeReceiptCancelled $event): ?Voucher
    {
        // The receipt's own company - where it sits now, after any move;
        // cancel() posts the reversal there.
        $voucher = $this->liveVoucher($event->receiptId);

        if ($voucher === null) {
            return null;
        }

        return $this->posting->cancel($voucher, mb_substr("Receipt {$event->receiptNo} cancelled: {$event->reason}", 0, 200));
    }

    public function refund(FeeRefunded $event): Voucher
    {
        // A replay finds the refund wherever it was posted.
        $posted = $this->posting->bySourceKeyInAnyCompany(self::refundKey($event->ledgerEntryId));
        if ($posted !== null) {
            return $posted;
        }

        // A refund is money out of the student's company of today (it names
        // no receipt to follow).
        return $this->companies->forCompany(
            $this->resolver->companyIdFor($event->studentId),
            fn () => $this->postRefund($event),
        );
    }

    private function postRefund(FeeRefunded $event): Voucher
    {
        $lines = [];

        $placed = '0.00';

        if (bccomp($event->advanceAmount, '0', 2) > 0) {
            $lines[] = ['ledger' => 'advance_fee', 'debit' => $event->advanceAmount, 'narration' => __('Advance refunded')];
            $placed = bcadd($placed, $event->advanceAmount, 2);
        }

        foreach ($event->heads as $head) {
            $lines[] = ['ledger_id' => $this->headLedgerId($head, $event->schoolId), 'debit' => $head['amount'], 'narration' => $head['head_name']];
            $placed = bcadd($placed, $head['amount'], 2);
        }

        // A refund that names no head and is more than any advance held: the
        // accountant moves it out of suspense with a journal.
        $rest = bcsub($event->amount, $placed, 2);
        if (bccomp($rest, '0', 2) > 0) {
            $lines[] = ['ledger' => 'suspense', 'debit' => $rest, 'narration' => __('Fee refund - head not recorded')];
        }

        $lines[] = [
            'ledger_id' => $this->chart->ledgerForPaymentMode($event->modeCode, $event->schoolId)->id,
            'credit' => $event->amount,
            'narration' => $event->modeCode,
        ];

        return $this->posting->post([
            'type' => Voucher::PAYMENT,
            'voucher_date' => $event->refundedOn,
            'narration' => mb_substr("Fee refund - {$event->reason}", 0, 500),
            'source_key' => self::refundKey($event->ledgerEntryId),
            'source_type' => 'fee_refund',
            'source_id' => $event->ledgerEntryId,
        ], $lines);
    }

    /** @param  array{fee_head_id: int|null, head_name: string, amount: string}  $head */
    private function headLedgerId(array $head, int $schoolId): int
    {
        // A line whose demand is gone keeps only its frozen name; the money
        // still has to land in income, so it goes to miscellaneous income.
        return $head['fee_head_id'] !== null
            ? $this->chart->ledgerForFeeHead($head['fee_head_id'], $head['head_name'], $schoolId)->id
            : $this->chart->ledgerId('misc_income', $schoolId);
    }
}
