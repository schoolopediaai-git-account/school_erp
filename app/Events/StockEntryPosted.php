<?php

namespace App\Events;

use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\Inventory\StockMovement;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * What every second-part stock event carries (M19-11, M19-27, M19-12,
 * M19-34) - StockSold, StockHandedOver, StockReturned, StockWrittenOff,
 * StockAdjusted - so the Accounts listener (M19-03) never reads an inventory
 * table: plain ids, codes and two-decimal strings.
 *
 * Money:
 *   saleAmount  what the student is charged (a sale), or refunded (a student
 *               return with money back); "0.00" otherwise
 *   costIn      value at cost that came INTO the stores (a return, a count
 *               found more)
 *   costOut     value at cost that went OUT (a sale's cost of goods, a
 *               write-off, a return to a vendor, a count found less)
 *
 * `lines` - one per entry line, quantities in the item's own unit:
 *   line_id, item_variant_id, item_id, category_id, category_ledger_id
 *   (the Accounts ledger the item's category posts to, or null),
 *   qty (signed: + into stock, - out), cost (signed like qty),
 *   sale_amount (the line's sale value; "0.00" when none),
 *   reason_code (a write-off's inventory_writeoff_reason, or null)
 *
 * Dispatched after the posting transaction commits.
 */
abstract class StockEntryPosted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<array{line_id: int, item_variant_id: int, item_id: int, category_id: int|null, category_ledger_id: int|null, qty: string, cost: string, sale_amount: string, reason_code: string|null}>  $lines
     */
    final public function __construct(
        public readonly int $schoolId,
        public readonly int $entryId,
        public readonly string $number,
        public readonly string $date,
        /** StockEntry::SALE, RETURN, WRITEOFF, ADJUSTMENT */
        public readonly string $type,
        /** now, fee_dues, fees_paid, exchange, refund - or null */
        public readonly ?string $payment,
        /** the payment_mode list's code (CASH, UPI...) when paid now or refunded */
        public readonly ?string $paymentModeCode,
        public readonly ?string $paymentRef,
        public readonly int $storeId,
        public readonly ?int $studentId,
        public readonly ?int $staffId,
        public readonly ?int $departmentId,
        public readonly ?int $vendorLedgerId,
        /** staff, department, student, vendor - a return's source */
        public readonly ?string $returnFrom,
        /** the fee bill line a fee_dues sale raised (Fees owns it) */
        public readonly ?int $feeDemandId,
        /** an exchange's sale -> its return, and the other way */
        public readonly ?int $linkedEntryId,
        public readonly string $saleAmount,
        public readonly string $costIn,
        public readonly string $costOut,
        public readonly array $lines,
        /** the accounts company it posts in (multi-company); null = the default company */
        public readonly ?int $accountCompanyId = null,
    ) {}

    public static function fromEntry(StockEntry $entry): static
    {
        $movements = StockMovement::query()->where('stock_entry_id', $entry->id)->get()->groupBy('stock_entry_line_id');
        $entryLines = StockEntryLine::query()->where('stock_entry_id', $entry->id)
            ->with(['variant' => fn ($q) => $q->with(['item' => fn ($i) => $i->withTrashed()->with('category')])])
            ->orderBy('sort_order')->orderBy('id')->get();
        $lookups = app(LookupCatalogue::class);

        $in = '0.00';
        $out = '0.00';
        $lines = [];

        foreach ($entryLines as $line) {
            $qty = '0.000';
            $cost = '0.00';
            foreach ($movements[$line->id] ?? [] as $m) {
                $qty = bcadd($qty, (string) $m->qty, 3);
                $cost = bcadd($cost, (string) $m->value, 2);
                if (bccomp((string) $m->value, '0', 2) >= 0) {
                    $in = bcadd($in, (string) $m->value, 2);
                } else {
                    $out = bcsub($out, (string) $m->value, 2);
                }
            }

            $item = $line->variant->item;
            $lines[] = [
                'line_id' => (int) $line->id,
                'item_variant_id' => (int) $line->item_variant_id,
                'item_id' => (int) $item->id,
                'category_id' => $item->category_id !== null ? (int) $item->category_id : null,
                'category_ledger_id' => $item->category?->ledger_id !== null ? (int) $item->category->ledger_id : null,
                'qty' => $qty,
                'cost' => $cost,
                'sale_amount' => in_array($entry->payment, [StockEntry::PAY_NOW, StockEntry::PAY_FEE_DUES, StockEntry::PAY_REFUND], true) ? (string) $line->amount : '0.00',
                'reason_code' => $line->reason_id !== null ? $lookups->code((int) $line->reason_id) : null,
            ];
        }

        return new static(
            schoolId: (int) $entry->school_id,
            entryId: (int) $entry->id,
            number: $entry->number,
            date: $entry->entry_date->toDateString(),
            type: $entry->type,
            payment: $entry->payment,
            paymentModeCode: $entry->payment_mode_id !== null ? $lookups->code((int) $entry->payment_mode_id) : null,
            paymentRef: $entry->payment_ref,
            storeId: (int) $entry->store_id,
            studentId: $entry->student_id !== null ? (int) $entry->student_id : null,
            staffId: $entry->staff_id !== null ? (int) $entry->staff_id : null,
            departmentId: $entry->department_id !== null ? (int) $entry->department_id : null,
            vendorLedgerId: $entry->vendor_ledger_id !== null ? (int) $entry->vendor_ledger_id : null,
            returnFrom: $entry->return_from,
            feeDemandId: $entry->fee_demand_id !== null ? (int) $entry->fee_demand_id : null,
            linkedEntryId: $entry->linked_entry_id !== null ? (int) $entry->linked_entry_id : null,
            saleAmount: in_array($entry->payment, [StockEntry::PAY_NOW, StockEntry::PAY_FEE_DUES, StockEntry::PAY_REFUND], true) ? (string) $entry->total_amount : '0.00',
            costIn: $in,
            costOut: $out,
            lines: $lines,
            accountCompanyId: $entry->account_company_id !== null ? (int) $entry->account_company_id : null,
        );
    }
}
