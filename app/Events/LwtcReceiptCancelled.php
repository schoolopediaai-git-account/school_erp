<?php

namespace App\Events;

use App\Models\LwtcReceipt;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An LWTC receipt was cancelled. Plain data, dispatched inside the cancelling
 * transaction: the accounts listener reverses the voucher it posted, and a
 * refusal there (a locked month) refuses the cancel too, so the books and
 * the receipt never disagree.
 */
class LwtcReceiptCancelled
{
    use Dispatchable;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $receiptId,
        public readonly string $receiptNo,
        public readonly string $reason,
        public readonly ?int $userId = null,
    ) {}

    public static function fromReceipt(LwtcReceipt $receipt): self
    {
        return new self(
            schoolId: (int) $receipt->school_id,
            receiptId: (int) $receipt->id,
            receiptNo: (string) $receipt->receipt_no,
            reason: (string) ($receipt->cancel_reason ?? 'Receipt cancelled'),
            userId: $receipt->cancelled_by !== null ? (int) $receipt->cancelled_by : null,
        );
    }
}
