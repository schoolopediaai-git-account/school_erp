<?php

namespace App\Events;

use App\Models\FeeLedgerEntry;
use App\Support\Fees\Money;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An RTE student's covered fee moved off the parent's dues onto the
 * government's RTE claim (design §5.10, accounts plan §6.3).
 *
 * Accounts do **not** listen: a claim is not income. Nothing reaches the
 * books until the government actually pays, and the accountant enters that
 * receipt by hand. Only a reversal (FeeRteTransferReversed) is heard, to
 * cancel a voucher posted before this rule.
 *
 * Plain data only - ids, names and two-decimal strings (ADR-008).
 * `valueDate` is the bill line's due date.
 */
class FeeRteTransferred
{
    use Dispatchable;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $ledgerEntryId,
        public readonly int $studentId,
        public readonly string $studentName,
        public readonly ?int $feeHeadId,
        public readonly string $headName,
        public readonly int $instalmentSeq,
        public readonly string $amount,
        public readonly string $valueDate,
    ) {}

    public static function fromEntry(FeeLedgerEntry $entry): self
    {
        $demand = $entry->demand;

        return new self(
            schoolId: (int) $entry->school_id,
            ledgerEntryId: (int) $entry->id,
            studentId: (int) $entry->student_id,
            studentName: (string) ($demand?->student?->fullName() ?? ''),
            feeHeadId: $demand?->fee_head_id !== null ? (int) $demand->fee_head_id : null,
            headName: (string) ($demand?->head?->name ?? ''),
            instalmentSeq: (int) ($demand?->instalment_seq ?? 0),
            amount: number_format(Money::paise(abs((float) $entry->amount)), 2, '.', ''),
            valueDate: $entry->value_date->toDateString(),
        );
    }
}
