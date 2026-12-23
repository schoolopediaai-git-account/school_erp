<?php

namespace App\Listeners\Accounts;

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Services\Accounts\ChequeService;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts a fee paid by cheque into the cheque register, in hand (M10-22), and
 * takes it out of play when the receipt is cancelled at the counter.
 *
 * Reads only the events' data (ADR-008). Separate from PostFeesToAccounts so
 * the posting listener stays exactly as it is; like it, it never lets a
 * failure here undo or block the receipt - the money has moved.
 *
 * Found by Laravel's event discovery (the handle* methods).
 *
 * The cheque goes into the register of the company the receipt's money is
 * in (FeePoster::companyIdForReceipt - multi-company contract §4).
 */
class RecordFeeCheque
{
    public function __construct(
        private readonly ChequeService $cheques,
        private readonly AccountsContext $companies,
        private readonly FeePoster $fees,
    ) {}

    public function handleFeePaymentRecorded(FeePaymentRecorded $event): void
    {
        try {
            $this->companies->forCompany(
                $this->fees->companyIdForReceipt($event->receiptId, $event->studentId),
                fn () => $this->cheques->recordFeeCheque($event),
            );
        } catch (Throwable $e) {
            report($e);
            Log::warning("Accounts: could not register the cheque of fee receipt {$event->receiptNo}: {$e->getMessage()}", ['receipt_id' => $event->receiptId]);
        }
    }

    public function handleFeeReceiptCancelled(FeeReceiptCancelled $event): void
    {
        try {
            $this->companies->forCompany(
                $this->fees->companyIdForReceipt($event->receiptId, null),
                fn () => $this->cheques->feeReceiptCancelled($event),
            );

        } catch (Throwable $e) {
            report($e);
            Log::warning("Accounts: could not cancel the cheque of fee receipt {$event->receiptNo}: {$e->getMessage()}", ['receipt_id' => $event->receiptId]);
        }
    }
}
