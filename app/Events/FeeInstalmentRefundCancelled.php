<?php

namespace App\Events;

use App\Models\FeeRefund;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An instalment refund was cancelled. Plain data, dispatched inside the
 * cancelling transaction: the accounts listener reverses its voucher, and a
 * refusal there (a locked month) refuses the cancel too.
 */
class FeeInstalmentRefundCancelled
{
    use Dispatchable;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $refundId,
        public readonly string $refundNo,
        public readonly string $reason,
        public readonly ?int $userId = null,
    ) {}

    public static function fromRefund(FeeRefund $refund): self
    {
        return new self(
            schoolId: (int) $refund->school_id,
            refundId: (int) $refund->id,
            refundNo: (string) $refund->refund_no,
            reason: (string) ($refund->cancel_reason ?? 'Refund cancelled'),
            userId: $refund->cancelled_by !== null ? (int) $refund->cancelled_by : null,
        );
    }
}
