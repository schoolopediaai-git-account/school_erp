<?php

namespace App\Listeners\Accounts;

use App\Events\FeeInstalmentRefundCancelled;
use App\Events\FeeInstalmentsRefunded;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\PostingService;
use App\Services\Accounts\StudentCompanyResolver;
use App\Support\Context\AccountsContext;

/**
 * Instalment refunds into the books (owner, 2026-11-19).
 *
 *   refund -> PV  Dr fee_refund            ("Fees refund", Indirect Expenses)  the fee paid on the instalments
 *                 Cr the bank account it went out of, else cash/bank by mode   what went back
 *                 Cr fee_refund_deduction  ("Fee refund deduction", Indirect Incomes)  what the school kept
 *   cancel -> PostingService::cancel() of that PV
 *
 * Both ledgers are system ledgers put in place on first use, so a chart laid
 * down before refunds existed gets them the first time one posts.
 *
 * Reads only the event, never a fee table (ADR-008). Posts in the student's
 * company (StudentCompanyResolver); a cancel reverses the voucher where it was
 * posted.
 */
class FeeRefundPoster
{
    public const REFUND_LEDGER = 'fee_refund';

    public const DEDUCTION_LEDGER = 'fee_refund_deduction';

    public function __construct(
        private readonly PostingService $posting,
        private readonly ChartOfAccountsService $chart,
        private readonly AccountsContext $companies,
        private readonly StudentCompanyResolver $resolver,
    ) {}

    public static function refundKey(int $refundId): string
    {
        return "fee_instalment_refund:{$refundId}";
    }

    public function refund(FeeInstalmentsRefunded $event): Voucher
    {
        $posted = $this->posting->bySourceKeyInAnyCompany(self::refundKey($event->refundId));
        if ($posted !== null) {
            return $posted;
        }

        return $this->companies->forCompany(
            $this->resolver->companyIdFor($event->studentId),
            fn () => $this->postRefund($event),
        );
    }

    private function postRefund(FeeInstalmentsRefunded $event): Voucher
    {
        $lines = [
            ['ledger_id' => $this->chart->systemLedger(self::REFUND_LEDGER, $event->schoolId)->id, 'debit' => $event->grossAmount, 'narration' => 'Fees refund'],
        ];

        if (bccomp($event->netAmount, '0', 2) > 0) {
            $lines[] = ['ledger_id' => $this->payingLedgerId($event), 'credit' => $event->netAmount, 'narration' => $event->modeCode];
        }

        if (bccomp($event->deductionAmount, '0', 2) > 0) {
            $lines[] = ['ledger_id' => $this->chart->systemLedger(self::DEDUCTION_LEDGER, $event->schoolId)->id, 'credit' => $event->deductionAmount, 'narration' => 'Kept from the refund'];
        }

        $narration = "Fee refund {$event->refundNo}".($event->studentName !== null ? " - {$event->studentName}" : '')." - {$event->reason}";

        return $this->posting->post([
            'type' => Voucher::PAYMENT,
            'voucher_date' => $event->refundedOn,
            'narration' => mb_substr($narration, 0, 500),
            'source_key' => self::refundKey($event->refundId),
            'source_type' => 'fee_instalment_refund',
            'source_id' => $event->refundId,
        ], $lines);
    }

    /** The reversal, or null when the refund never reached the books. */
    public function cancellation(FeeInstalmentRefundCancelled $event): ?Voucher
    {
        $voucher = $this->posting->bySourceKeyInAnyCompany(self::refundKey($event->refundId));

        if ($voucher === null || $voucher->status === Voucher::CANCELLED) {
            return null;
        }

        return $this->posting->cancel($voucher, mb_substr("Fee refund {$event->refundNo} cancelled: {$event->reason}", 0, 200), $event->userId);
    }

    /**
     * The bank account picked on the form - the one the fee came into, unless
     * changed - while it is still one of the school's bank accounts in use;
     * otherwise the payment mode's ledger.
     */
    private function payingLedgerId(FeeInstalmentsRefunded $event): int
    {
        if ($event->depositLedgerId !== null) {
            // scope-exempt: the school and the company are named in the where().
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
}
