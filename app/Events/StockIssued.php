<?php

namespace App\Events;

use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\Inventory\StockMovement;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Stock went out to a department or a member of staff - Stock out
 * (inventory-module.md §5.2). `amount` is its value at average cost: what the
 * department used.
 *
 * Plain data, dispatched after the posting transaction commits. The Accounts
 * listener (M19-03, PostStockToAccounts) books it as the department's use;
 * `byLedger` splits the value at cost by the Accounts ledger each item's
 * category posts to (key 0 = none set).
 */
class StockIssued implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  array<int, string>  $byLedger  category ledger id (0: none) => two-decimal cost, positive
     */
    public function __construct(
        public readonly int $schoolId,
        public readonly int $entryId,
        public readonly string $number,
        public readonly string $date,
        public readonly int $storeId,
        public readonly ?int $departmentId,
        public readonly ?int $staffId,
        /** decimal string, two places */
        public readonly string $amount,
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
            departmentId: $entry->department_id !== null ? (int) $entry->department_id : null,
            staffId: $entry->staff_id !== null ? (int) $entry->staff_id : null,
            amount: (string) $entry->total_amount,
            byLedger: self::splitByLedger($entry),
            accountCompanyId: $entry->account_company_id !== null ? (int) $entry->account_company_id : null,
        );
    }

    /** @return array<int, string> */
    private static function splitByLedger(StockEntry $entry): array
    {
        $values = StockMovement::query()->where('stock_entry_id', $entry->id)
            ->selectRaw('stock_entry_line_id, SUM(value) AS value')->groupBy('stock_entry_line_id')
            ->pluck('value', 'stock_entry_line_id');
        $lines = StockEntryLine::query()->where('stock_entry_id', $entry->id)
            ->with(['variant' => fn ($q) => $q->withTrashed()->with(['item' => fn ($i) => $i->withTrashed()->with(['category' => fn ($c) => $c->withTrashed()])])])
            ->get();
        $out = [];

        foreach ($lines as $line) {
            $key = (int) ($line->variant?->item?->category?->ledger_id ?? 0);
            $value = ltrim(bcadd((string) ($values[$line->id] ?? '0'), '0', 2), '-');
            $out[$key] = bcadd($out[$key] ?? '0.00', $value, 2);
        }

        return $out;
    }
}
