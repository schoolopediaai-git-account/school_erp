<?php

namespace App\Listeners\Accounts;

use App\Events\StockAdjusted;
use App\Events\StockHandedOver;
use App\Events\StockIssued;
use App\Events\StockReceived;
use App\Events\StockReturned;
use App\Events\StockReversed;
use App\Events\StockSold;
use App\Events\StockWrittenOff;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Posts stock to accounts as it moves (M19-03). What posts where is
 * StockPoster's docblock.
 *
 * Runs synchronously after the stock transaction has committed (the events
 * are ShouldDispatchAfterCommit). A posting that fails - a locked month, a
 * closed year, a ledger the school switched off, a vendor bill booked twice -
 * never undoes the stock entry: the things are in (or out of) the store, and
 * for a sale the parent has paid. So it is surfaced, not swallowed: reported
 * to the error log with the entry number and the reason, shown as "Not in
 * accounts" on the entry for whoever may see the books (Inventory ->
 * Entries), and `php artisan accounts:post-inventory` posts it once the
 * cause is fixed.
 *
 * Found by Laravel's event discovery (the handle* methods); not registered by
 * hand as well, or every event would be heard twice.
 */
class PostStockToAccounts
{
    public function __construct(private readonly StockPoster $poster) {}

    public function handleStockReceived(StockReceived $event): void
    {
        $this->safely(fn () => $this->poster->received($event), "Stock in {$event->number}", $event->entryId);
    }

    public function handleStockIssued(StockIssued $event): void
    {
        $this->safely(fn () => $this->poster->issued($event), "Stock out {$event->number}", $event->entryId);
    }

    public function handleStockSold(StockSold $event): void
    {
        $this->safely(fn () => $this->poster->posted($event), "sale {$event->number}", $event->entryId);
    }

    public function handleStockHandedOver(StockHandedOver $event): void
    {
        $this->safely(fn () => $this->poster->posted($event), "handover {$event->number}", $event->entryId);
    }

    public function handleStockReturned(StockReturned $event): void
    {
        $this->safely(fn () => $this->poster->posted($event), "return {$event->number}", $event->entryId);
    }

    public function handleStockWrittenOff(StockWrittenOff $event): void
    {
        $this->safely(fn () => $this->poster->posted($event), "write-off {$event->number}", $event->entryId);
    }

    public function handleStockAdjusted(StockAdjusted $event): void
    {
        $this->safely(fn () => $this->poster->posted($event), "count correction {$event->number}", $event->entryId);
    }

    public function handleStockReversed(StockReversed $event): void
    {
        $this->safely(fn () => $this->poster->reversed($event), "correction {$event->reversalNumber} of {$event->originalNumber}", $event->originalId);
    }

    private function safely(callable $post, string $what, int $entryId): void
    {
        try {
            $post();
        } catch (Throwable $e) {
            report($e);
            Log::warning("Accounts: could not post inventory {$what}: {$e->getMessage()} Run accounts:post-inventory once the cause is fixed.", ['stock_entry_id' => $entryId]);
        }
    }
}
