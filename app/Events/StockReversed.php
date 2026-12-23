<?php

namespace App\Events;

use App\Models\Inventory\StockEntry;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A stock entry was put right by its reversal ("Correct a mistake",
 * inventory-module.md §2.8). Both entries stay; this names them.
 *
 * Plain data, dispatched after the reversing transaction commits. The
 * Accounts listener (M19-03) will cancel whatever the original posted.
 */
class StockReversed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $originalId,
        public readonly string $originalType,
        public readonly string $originalNumber,
        public readonly int $reversalId,
        public readonly string $reversalNumber,
        public readonly string $date,
        public readonly string $reason,
    ) {}

    public static function between(StockEntry $original, StockEntry $reversal): self
    {
        return new self(
            schoolId: (int) $original->school_id,
            originalId: (int) $original->id,
            originalType: $original->type,
            originalNumber: $original->number,
            reversalId: (int) $reversal->id,
            reversalNumber: $reversal->number,
            date: $reversal->entry_date->toDateString(),
            reason: (string) $original->reversal_reason,
        );
    }
}
