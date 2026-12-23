<?php

namespace App\Listeners\Inventory;

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Events\FeeRefunded;
use App\Services\Inventory\HandoverDueService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps "Dena baaki" in step with fee money (inventory-module.md §5.9,
 * M19-34): a kit-linked fee head paid owes the kit; the receipt cancelled
 * takes it back; a refund flags it. All the rules are HandoverDueService's.
 *
 * Runs synchronously, after the fee transaction has committed (the events
 * are ShouldDispatchAfterCommit), and idempotently (the dues' unique key).
 * A failure here must never undo or block the receipt - the money has moved
 * and the parent holds the paper - so it is reported and logged with the
 * receipt number instead.
 *
 * Found by Laravel's event discovery (the handle* methods); not registered
 * by hand as well, or every event would be heard twice.
 */
class RecordHandoverDues
{
    public function __construct(private readonly HandoverDueService $dues) {}

    public function handleFeePaymentRecorded(FeePaymentRecorded $event): void
    {
        $this->safely(fn () => $this->dues->recordPayment($event), "receipt {$event->receiptNo}", ['receipt_id' => $event->receiptId]);
    }

    public function handleFeeReceiptCancelled(FeeReceiptCancelled $event): void
    {
        $this->safely(fn () => $this->dues->receiptCancelled($event), "cancellation of receipt {$event->receiptNo}", ['receipt_id' => $event->receiptId]);
    }

    public function handleFeeRefunded(FeeRefunded $event): void
    {
        $this->safely(fn () => $this->dues->refunded($event), "refund (fee ledger entry {$event->ledgerEntryId})", ['ledger_entry_id' => $event->ledgerEntryId]);
    }

    /** @param  array<string, mixed>  $context */
    private function safely(callable $work, string $what, array $context): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            report($e);
            Log::warning("Inventory: could not update the kits owed for fee {$what}: {$e->getMessage()}", $context);
        }
    }
}
