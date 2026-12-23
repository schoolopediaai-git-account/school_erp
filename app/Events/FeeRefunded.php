<?php

namespace App\Events;

use App\Models\FeeLedgerEntry;
use App\Support\Fees\Money;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Money was handed back to a student (M10-17, refund from M08-26).
 *
 * A refund is a student-level fee entry: it names no bill line, so no fee head
 * and - the screen does not ask - no payment mode. The payload therefore says
 * how much of it came out of an advance the student had on deposit
 * (`advanceAmount`) and leaves the rest for the accounts side to place; the
 * mode is the counter's default, cash. `heads` is empty until refunds are
 * taken per head.
 */
class FeeRefunded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<array{fee_head_id: int|null, head_name: string, amount: string}>  $heads
     */
    public function __construct(
        public readonly int $schoolId,
        public readonly int $ledgerEntryId,
        public readonly int $studentId,
        public readonly string $amount,
        public readonly string $advanceAmount,
        public readonly string $modeCode,
        public readonly string $refundedOn,
        public readonly string $reason,
        public readonly array $heads = [],
    ) {}

    public static function fromEntry(FeeLedgerEntry $entry): self
    {
        $amount = Money::paise(abs((float) $entry->amount));

        // What the student held as advance just before this refund: money
        // posted against no bill line (an over-payment is a negative entry
        // there, an earlier refund a positive one).
        $held = -1 * (float) FeeLedgerEntry::query()
            ->where('student_id', $entry->student_id)
            ->where('academic_session_id', $entry->academic_session_id)
            ->whereNull('fee_demand_id')
            ->where('id', '<', $entry->id)
            ->sum('amount');

        $fromAdvance = Money::paise(max(0.0, min($amount, $held)));

        return new self(
            schoolId: (int) $entry->school_id,
            ledgerEntryId: (int) $entry->id,
            studentId: (int) $entry->student_id,
            amount: number_format($amount, 2, '.', ''),
            advanceAmount: number_format($fromAdvance, 2, '.', ''),
            modeCode: 'CASH',
            refundedOn: ($entry->value_date ?? now())->toDateString(),
            reason: (string) ($entry->reason ?? 'Fee refund'),
        );
    }
}
