<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An rte_transfer was reversed - the student was taken off RTE, the head is
 * no longer covered, the bill line was cancelled, or the government's rate
 * changed - so the parent owes that part again and the claim is smaller.
 *
 * Heard inside the fee transaction, like FeeRteTransferred: if accounts
 * cannot reverse the voucher, the fee reversal does not happen either.
 */
class FeeRteTransferReversed
{
    use Dispatchable;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $ledgerEntryId,
        public readonly int $reversalEntryId,
        public readonly string $reason,
    ) {}
}
