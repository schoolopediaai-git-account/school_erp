<?php

namespace App\Services;

use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeeReceipt;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;

/**
 * What is still owed, printed at the foot of a receipt (owner, 2026-11-17):
 * the rest of a fee this receipt paid only part of, with its due date, and
 * the next instalment to pay.
 *
 * Read as it stood when the receipt was issued, not today: the ledger is
 * never edited, so its entries up to this receipt's last one give the same
 * figures on every reprint - a later payment, fine or new fee does not change
 * an old receipt.
 */
class FeeReceiptDuesService
{
    /**
     * @return array{left: list<array{name: string, due_date: ?Carbon, amount: float}>, next: ?array{name: string, due_date: ?Carbon, amount: float}}
     */
    public function forReceipt(FeeReceipt $receipt): array
    {
        $none = ['left' => [], 'next' => null];

        if ($receipt->isCancelled()) {
            return $none;
        }

        // The last ledger entry this receipt wrote: its payments on each fee,
        // or the advance it held.
        $cutoff = FeeLedgerEntry::query()
            ->where('student_id', $receipt->student_id)
            ->where('type', FeeLedgerEntry::PAYMENT)
            ->where(fn ($q) => $q
                ->where('reason', 'Receipt '.$receipt->receipt_no)
                ->orWhere(fn ($q) => $q->where('reference_type', 'FeeReceipt')->where('reference_id', $receipt->id)))
            ->max('id');

        if ($cutoff === null) {
            return $none;
        }

        $demands = FeeDemand::query()
            ->where('student_id', $receipt->student_id)
            ->where('academic_session_id', $receipt->academic_session_id)
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->with('head')
            ->withSum(['entries as owed_then' => fn ($q) => $q->where('id', '<=', $cutoff)], 'amount')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->filter(fn (FeeDemand $d) => Money::paise((float) $d->owed_then) > 0.004);

        $onReceipt = $receipt->lines->pluck('fee_demand_id')->filter()->map(fn ($id) => (int) $id)->all();
        $row = fn (FeeDemand $d) => [
            'name' => $this->name($d),
            'due_date' => $d->due_date,
            'amount' => Money::paise((float) $d->owed_then),
        ];

        $next = $demands->first(fn (FeeDemand $d) => ! in_array((int) $d->id, $onReceipt, true));

        return [
            'left' => $demands->filter(fn (FeeDemand $d) => in_array((int) $d->id, $onReceipt, true))->map($row)->values()->all(),
            'next' => $next ? $row($next) : null,
        ];
    }

    /** "Tuition Fee — instalment 3", or the month of a quarter paid month by month. */
    private function name(FeeDemand $demand): string
    {
        $head = $demand->head?->name ?? __('Fee');

        return match (true) {
            $demand->isSplitPart() => $head.' — '.$demand->instalmentLabel(),
            (bool) $demand->instalment_seq => $head.' — '.__('instalment :n', ['n' => $demand->instalment_seq]),
            default => $head,
        };
    }
}
