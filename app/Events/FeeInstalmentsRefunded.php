<?php

namespace App\Events;

use App\Models\FeeRefund;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Ticked instalments were handed back to a student (owner, 2026-11-19).
 *
 * Plain data - ids, codes and two-decimal amount strings - so the accounts
 * listener never reads a fee table. Dispatched **inside** the transaction
 * that writes the refund: the voucher is part of the refund, and a refusal
 * from the books (a locked month, a closed year) refuses the refund with it
 * and gives the number back.
 */
class FeeInstalmentsRefunded
{
    use Dispatchable;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $refundId,
        public readonly string $refundNo,
        public readonly string $refundedOn,
        public readonly string $modeCode,
        // What the instalments had paid of the fee: Dr Fees refund.
        public readonly string $grossAmount,
        // What the school keeps: Cr Fee refund deduction.
        public readonly string $deductionAmount,
        // What went back: Cr cash / the bank account.
        public readonly string $netAmount,
        public readonly string $reason,
        public readonly int $studentId,
        public readonly ?string $studentName = null,
        // The school's bank account it went out of; null leaves the payment
        // mode's ledger to pay it.
        public readonly ?int $depositLedgerId = null,
    ) {}

    public static function fromRefund(FeeRefund $refund): self
    {
        return new self(
            schoolId: (int) $refund->school_id,
            refundId: (int) $refund->id,
            refundNo: (string) $refund->refund_no,
            refundedOn: $refund->refunded_on->toDateString(),
            modeCode: (string) $refund->mode_code,
            grossAmount: bcadd((string) $refund->gross_amount, '0', 2),
            deductionAmount: bcadd((string) $refund->deduction_amount, '0', 2),
            netAmount: bcadd((string) $refund->net_amount, '0', 2),
            reason: (string) $refund->reason,
            studentId: (int) $refund->student_id,
            studentName: $refund->student?->fullName(),
            depositLedgerId: $refund->deposit_ledger_id !== null ? (int) $refund->deposit_ledger_id : null,
        );
    }
}
