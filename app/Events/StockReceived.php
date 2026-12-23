<?php

namespace App\Events;

use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Stock came in on a purchase - Stock in (inventory-module.md §5.1).
 *
 * Plain data, dispatched after the posting transaction commits. The Accounts
 * listener (M19-03, PostStockToAccounts) turns it into the vendor's bill.
 * Opening stock does not raise it: nothing was bought.
 *
 * `byLedger` splits the amount by the Accounts ledger each item's category
 * posts to (item_categories.ledger_id; key 0 = none set), so the listener
 * never reads an inventory table. `billDate` is the date printed on the
 * bill - the vendor's bill is aged from it.
 */
class StockReceived implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  array<int, string>  $byLedger  category ledger id (0: none) => two-decimal amount
     */
    public function __construct(
        public readonly int $schoolId,
        public readonly int $entryId,
        public readonly string $number,
        public readonly string $date,
        public readonly int $storeId,
        public readonly ?int $vendorLedgerId,
        public readonly ?string $billNo,
        /** decimal string, two places */
        public readonly string $amount,
        public readonly ?string $billDate = null,
        public readonly array $byLedger = [],
        /** the accounts company it posts in (multi-company); null = the default company */
        public readonly ?int $accountCompanyId = null,
    ) {}

    public static function fromEntry(StockEntry $entry): self
    {
        return new self(
            schoolId: (int) $entry->school_id,
            entryId: (int) $entry->id,
            number: $entry->number,
            date: $entry->entry_date->toDateString(),
            storeId: (int) $entry->store_id,
            vendorLedgerId: $entry->vendor_ledger_id !== null ? (int) $entry->vendor_ledger_id : null,
            billNo: $entry->bill_no,
            amount: (string) $entry->total_amount,
            billDate: $entry->bill_date?->toDateString(),
            byLedger: self::splitByLedger($entry),
            accountCompanyId: $entry->account_company_id !== null ? (int) $entry->account_company_id : null,
        );
    }

    /** @return array<int, string> */
    private static function splitByLedger(StockEntry $entry): array
    {
        $out = [];
        $lines = StockEntryLine::query()->where('stock_entry_id', $entry->id)
            ->with(['variant' => fn ($q) => $q->withTrashed()->with(['item' => fn ($i) => $i->withTrashed()->with(['category' => fn ($c) => $c->withTrashed()])])])
            ->get();

        foreach ($lines as $line) {
            $key = (int) ($line->variant?->item?->category?->ledger_id ?? 0);
            $out[$key] = bcadd($out[$key] ?? '0.00', (string) $line->amount, 2);
        }

        return $out;
    }
}
