<?php

namespace App\Events;

use App\Models\FeeDemand;
use App\Models\FeeReceipt;
use App\Support\Fees\Money;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Money was taken at the counter and a receipt issued (M10-17).
 *
 * Dispatched only once the collection transaction commits, so a listener never
 * sees a receipt that was rolled back. The payload is plain data - ids, codes
 * and two-decimal amount strings - so the accounts listener (M10-04) never has
 * to read a fee table (ADR-008). `fromReceipt()` is the one place that turns a
 * receipt into this shape; the accounts back-fill builds it the same way.
 */
class FeePaymentRecorded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<array{fee_head_id: int|null, head_name: string, amount: string}>  $heads  what the receipt cleared of each fee head, fine excluded
     */
    public function __construct(
        public readonly int $schoolId,
        public readonly int $receiptId,
        public readonly string $receiptNo,
        public readonly string $receiptDate,
        public readonly string $modeCode,
        public readonly string $totalAmount,
        public readonly array $heads,
        public readonly string $fineAmount,
        public readonly string $advanceAmount,
        public readonly ?int $studentId = null,
        public readonly ?string $studentName = null,
        // The school's bank account picked at the counter; null leaves the
        // payment mode's ledger to take it.
        public readonly ?int $depositLedgerId = null,
        // Who took it, for a voucher posted when nobody is signed in: a
        // background import posts after its own user is signed out again.
        public readonly ?int $collectedBy = null,
    ) {}

    public static function fromReceipt(FeeReceipt $receipt): self
    {
        $lines = $receipt->relationLoaded('lines') ? $receipt->lines : $receipt->lines()->get();

        // The head is read through the demand: the line keeps only the frozen
        // name. A demand belongs to one session but is looked up by id here,
        // so a receipt from any session resolves.
        $headOf = FeeDemand::query()
            ->whereIn('id', $lines->pluck('fee_demand_id')->filter()->unique()->all())
            ->pluck('fee_head_id', 'id');

        $heads = [];

        foreach ($lines as $line) {
            $headId = $headOf[$line->fee_demand_id] ?? null;
            $key = $headId ?? 'name:'.$line->head_name;

            $heads[$key] ??= ['fee_head_id' => $headId !== null ? (int) $headId : null, 'head_name' => (string) $line->head_name, 'amount' => 0.0];
            $heads[$key]['amount'] += (float) $line->principal_amount;
        }

        $heads = array_values(array_filter(
            array_map(fn (array $h) => [...$h, 'amount' => number_format(Money::paise($h['amount']), 2, '.', '')], $heads),
            fn (array $h) => (float) $h['amount'] > 0,
        ));

        return new self(
            schoolId: (int) $receipt->school_id,
            receiptId: (int) $receipt->id,
            receiptNo: (string) $receipt->receipt_no,
            receiptDate: $receipt->receipt_date->toDateString(),
            modeCode: (string) ($receipt->mode_code ?? 'CASH'),
            totalAmount: number_format((float) $receipt->total_amount, 2, '.', ''),
            heads: $heads,
            fineAmount: number_format((float) $receipt->fine_amount, 2, '.', ''),
            advanceAmount: number_format((float) $receipt->advance_amount, 2, '.', ''),
            studentId: $receipt->student_id !== null ? (int) $receipt->student_id : null,
            studentName: $receipt->student?->fullName(),
            depositLedgerId: $receipt->deposit_ledger_id !== null ? (int) $receipt->deposit_ledger_id : null,
            collectedBy: $receipt->collected_by !== null ? (int) $receipt->collected_by : null,
        );
    }
}
