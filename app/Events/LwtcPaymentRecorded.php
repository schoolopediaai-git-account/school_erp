<?php

namespace App\Events;

use App\Models\LwtcReceipt;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Money was received from a student who left without a TC.
 *
 * Plain data - ids, codes and a two-decimal amount string - so the accounts
 * listener never reads an LWTC table. Dispatched **inside** the transaction
 * that writes the receipt, not after it: the voucher is part of the receive,
 * and a refusal from the books (a locked month, a closed year - the date is
 * typed, so it can be anywhere) refuses the receive with it and gives the
 * receipt number back. Fee receipts work the other way round because a
 * parent at the counter must never be turned away; nobody is waiting here.
 */
class LwtcPaymentRecorded
{
    use Dispatchable;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $receiptId,
        public readonly string $receiptNo,
        public readonly string $receivedOn,
        public readonly string $modeCode,
        public readonly string $amount,
        public readonly ?int $studentId = null,
        public readonly ?string $studentName = null,
        // The school's bank account picked on the form; null leaves the
        // payment mode's ledger to take it.
        public readonly ?int $depositLedgerId = null,
    ) {}

    public static function fromReceipt(LwtcReceipt $receipt): self
    {
        return new self(
            schoolId: (int) $receipt->school_id,
            receiptId: (int) $receipt->id,
            receiptNo: (string) $receipt->receipt_no,
            receivedOn: $receipt->received_at->toDateString(),
            modeCode: (string) $receipt->mode_code,
            amount: bcadd((string) $receipt->amount, '0', 2),
            studentId: (int) $receipt->student_id,
            studentName: $receipt->student?->fullName(),
            depositLedgerId: $receipt->deposit_ledger_id !== null ? (int) $receipt->deposit_ledger_id : null,
        );
    }
}
