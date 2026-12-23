<?php

namespace App\Events;

use App\Models\FeeReceipt;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A receipt was cancelled and what it paid unwound (M10-17).
 *
 * Plain data, dispatched after the cancelling transaction commits. The
 * accounts listener reverses the voucher the receipt posted.
 */
class FeeReceiptCancelled implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $receiptId,
        public readonly string $receiptNo,
        public readonly string $reason,
        public readonly string $cancelledOn,
    ) {}

    public static function fromReceipt(FeeReceipt $receipt): self
    {
        return new self(
            schoolId: (int) $receipt->school_id,
            receiptId: (int) $receipt->id,
            receiptNo: (string) $receipt->receipt_no,
            reason: (string) ($receipt->cancel_reason ?? 'Receipt cancelled'),
            cancelledOn: ($receipt->cancelled_at ?? now())->toDateString(),
        );
    }
}
