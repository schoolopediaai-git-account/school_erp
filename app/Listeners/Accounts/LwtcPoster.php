<?php

namespace App\Listeners\Accounts;

use App\Events\LwtcPaymentRecorded;
use App\Events\LwtcReceiptCancelled;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\PostingService;
use App\Services\Accounts\StudentCompanyResolver;
use App\Support\Context\AccountsContext;

/**
 * Money recovered from students who left without a TC, in the books.
 *
 * Cash basis, like FeePoster: typing what an LWTC student owes posts
 * nothing; only money received does.
 *
 *   receive -> RV  Dr the bank account picked on the form, else cash/bank by payment mode
 *                  Cr lwtc_fees_recovered ("LWTC fees recovered", Fee income)
 *   cancel  -> PostingService::cancel() of that RV
 *
 * Reads only the event, never an LWTC table (ADR-008). Every voucher carries
 * a source_key, so a replay writes nothing twice. Throws: PostLwtcToAccounts
 * runs inside the receive's transaction, and a refusal from the books
 * refuses the receive.
 *
 * Companies (multi-company contract §4): a receipt posts in the student's
 * company; a cancellation in the company the receipt was posted in.
 */
class LwtcPoster
{
    public const LEDGER = 'lwtc_fees_recovered';

    public function __construct(
        private readonly PostingService $posting,
        private readonly ChartOfAccountsService $chart,
        private readonly AccountsContext $companies,
        private readonly StudentCompanyResolver $resolver,
    ) {}

    public static function receiptKey(int $receiptId): string
    {
        return "lwtc_receipt:{$receiptId}:paid";
    }

    /** See FeePoster::movedKey(). */
    public static function movedKey(int $receiptId, int $changeId): string
    {
        return "lwtc_receipt:{$receiptId}:paid:moved:{$changeId}";
    }

    /** The receipt's voucher that counts now (FeePoster::liveVoucher()). */
    public function liveVoucher(int $receiptId): ?Voucher
    {
        // scope-exempt: across this school's companies on purpose; the school scope still applies.
        $live = Voucher::query()->withoutGlobalScope('company')
            ->where('source_type', 'lwtc_receipt')
            ->where('source_id', $receiptId)
            ->whereNull('reversal_of_id')
            ->where('status', '!=', Voucher::CANCELLED)
            ->orderByDesc('id')
            ->first();

        return $live ?? $this->posting->bySourceKeyInAnyCompany(self::receiptKey($receiptId));
    }

    /** Post a receipt again in another company (StudentCompanyChangeService). */
    public function repostIn(int $companyId, LwtcPaymentRecorded $event, string $sourceKey): Voucher
    {
        return $this->companies->forCompany($companyId, fn () => $this->postReceipt($event, $sourceKey));
    }

    public function receipt(LwtcPaymentRecorded $event): Voucher
    {
        $posted = $this->posting->bySourceKeyInAnyCompany(self::receiptKey($event->receiptId));
        if ($posted !== null) {
            return $posted;
        }

        $companyId = $event->studentId !== null
            ? $this->resolver->companyIdFor($event->studentId)
            : $this->companies->defaultCompanyId();

        return $this->companies->forCompany($companyId, fn () => $this->postReceipt($event));
    }

    private function postReceipt(LwtcPaymentRecorded $event, ?string $sourceKey = null): Voucher
    {
        $narration = "LWTC receipt {$event->receiptNo}".($event->studentName !== null ? " - {$event->studentName}" : '');

        return $this->posting->post([
            'type' => Voucher::RECEIPT,
            'voucher_date' => $event->receivedOn,
            'narration' => mb_substr($narration, 0, 500),
            'source_key' => $sourceKey ?? self::receiptKey($event->receiptId),
            'source_type' => 'lwtc_receipt',
            'source_id' => $event->receiptId,
        ], [
            ['ledger_id' => $this->depositLedgerId($event), 'debit' => $event->amount, 'narration' => $event->modeCode],
            // systemLedger(): a chart laid down before LWTC gets the ledger on first use.
            ['ledger_id' => $this->chart->systemLedger(self::LEDGER, $event->schoolId)->id, 'credit' => $event->amount, 'narration' => 'LWTC fees recovered'],
        ]);
    }

    /** The reversal, or null when the receipt never reached the books. */
    public function cancellation(LwtcReceiptCancelled $event): ?Voucher
    {
        // The receipt's own company - where it sits now, after any move.
        $voucher = $this->liveVoucher($event->receiptId);

        if ($voucher === null) {
            return null;
        }

        return $this->posting->cancel($voucher, mb_substr("LWTC receipt {$event->receiptNo} cancelled: {$event->reason}", 0, 200), $event->userId);
    }

    /**
     * The bank account picked on the form, while it is still one of the
     * school's bank accounts in use; otherwise the payment mode's ledger.
     */
    private function depositLedgerId(LwtcPaymentRecorded $event): int
    {
        if ($event->depositLedgerId !== null) {
            // scope-exempt: the school and the company are named in the where(), as FeePoster does.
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
