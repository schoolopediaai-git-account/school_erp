<?php

namespace App\Listeners\Inventory;

use App\Events\StockReversed;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockRequest;
use App\Services\Inventory\StockRequestService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A Stock out that gave a teacher's request ("Ask for items") was corrected
 * ("Correct a mistake"): its pieces no longer count as given, so the
 * request's lines and status are worked out again
 * (StockRequestService::syncGiven).
 *
 * Runs after the reversal has committed (StockReversed is
 * ShouldDispatchAfterCommit) and is idempotent - syncGiven works the figures
 * out from scratch. A failure never undoes the correction; it is logged with
 * the entry number.
 *
 * Found by Laravel's event discovery; not registered by hand as well.
 */
class UpdateRequestAfterCorrection
{
    public function __construct(private readonly StockRequestService $requests) {}

    public function handle(StockReversed $event): void
    {
        if ($event->originalType !== StockEntry::ISSUE) {
            return;
        }

        try {
            $requestId = DB::table('stock_request_entries')->where('stock_entry_id', $event->originalId)->value('stock_request_id');
            $request = $requestId !== null ? StockRequest::query()->find((int) $requestId) : null;

            if ($request !== null) {
                $this->requests->syncGiven($request);
            }
        } catch (Throwable $e) {
            report($e);
            Log::error("Request not updated after the correction of {$event->originalNumber}: {$e->getMessage()}", ['stock_entry_id' => $event->originalId]);
        }
    }
}
