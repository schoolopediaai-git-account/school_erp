<?php

namespace App\Listeners\Accounts;

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Events\FeeRefunded;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Posts fee money to accounts as it happens (M10-04).
 *
 * Runs synchronously, after the fee transaction has committed (the events are
 * ShouldDispatchAfterCommit). A posting that fails - a locked month, a closed
 * year - must never undo or block the receipt: the money has moved and the
 * parent holds the paper. So the failure is reported and logged with the
 * receipt number, and `php artisan accounts:post-fees` posts it later.
 *
 * Found by Laravel's event discovery (the handle* methods); not registered by
 * hand as well, or every event would be heard twice.
 */
class PostFeesToAccounts
{
    public function __construct(private readonly FeePoster $poster) {}

    public function handleFeePaymentRecorded(FeePaymentRecorded $event): void
    {
        $this->safely(fn () => $this->poster->receipt($event), "receipt {$event->receiptNo}", ['receipt_id' => $event->receiptId]);
    }

    public function handleFeeReceiptCancelled(FeeReceiptCancelled $event): void
    {
        $this->safely(fn () => $this->poster->cancellation($event), "cancellation of receipt {$event->receiptNo}", ['receipt_id' => $event->receiptId]);
    }

    public function handleFeeRefunded(FeeRefunded $event): void
    {
        $this->safely(fn () => $this->poster->refund($event), "refund (fee ledger entry {$event->ledgerEntryId})", ['ledger_entry_id' => $event->ledgerEntryId]);
    }

    /** @param  array<string, mixed>  $context */
    private function safely(callable $post, string $what, array $context): void
    {
        try {
            $post();
        } catch (Throwable $e) {
            report($e);
            Log::warning("Accounts: could not post fee {$what}: {$e->getMessage()} Run accounts:post-fees once the cause is fixed.", $context);
        }
    }
}
