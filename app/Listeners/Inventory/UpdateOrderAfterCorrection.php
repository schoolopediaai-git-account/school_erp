<?php

namespace App\Listeners\Inventory;

use App\Events\StockReversed;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockEntry;
use App\Services\Inventory\PurchaseOrderService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A Stock in made against an order to a shop was corrected ("Correct a
 * mistake"): its pieces no longer count as come, so the order's lines and
 * status are worked out again (M19-09, PurchaseOrderService::syncReceived).
 *
 * Runs after the reversal has committed (StockReversed is
 * ShouldDispatchAfterCommit) and is idempotent - syncReceived works the
 * figures out from scratch. A failure never undoes the correction; it is
 * logged with the entry number, and the next Stock in against the order
 * (or opening it) puts the figures right again.
 *
 * Found by Laravel's event discovery; not registered by hand as well.
 */
class UpdateOrderAfterCorrection
{
    public function __construct(private readonly PurchaseOrderService $orders) {}

    public function handle(StockReversed $event): void
    {
        if ($event->originalType !== StockEntry::RECEIVE) {
            return;
        }

        try {
            $orderId = StockEntry::query()->whereKey($event->originalId)->value('purchase_order_id');
            $order = $orderId !== null ? PurchaseOrder::query()->find((int) $orderId) : null;

            if ($order !== null) {
                $this->orders->syncReceived($order);
            }
        } catch (Throwable $e) {
            report($e);
            Log::error("Order not updated after the correction of {$event->originalNumber}: {$e->getMessage()}", ['stock_entry_id' => $event->originalId]);
        }
    }
}
