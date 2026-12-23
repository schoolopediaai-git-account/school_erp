<?php

namespace App\Console\Commands;

use App\Services\Inventory\StockService;
use Illuminate\Console\Command;

/**
 * Rebuild stock_balances from stock_movements (inventory-module.md §11.3).
 *
 * The balances are only a fast copy of the movements' sums, kept in step on
 * every entry. This puts them right if anything ever made them disagree, and
 * says how many rows it had to change - 0 is the answer it should give.
 */
class RebuildStockBalances extends Command
{
    protected $signature = 'inventory:rebuild-balances {--school= : One school id; every school when left out}';

    protected $description = 'Rebuild the stock balances of every store from the stock movements';

    public function handle(StockService $stock): int
    {
        $school = $this->option('school');
        $changed = $stock->rebuildBalances($school !== null ? (int) $school : null);

        $this->info($changed === 0
            ? 'Stock balances already match the movements.'
            : "Rebuilt {$changed} stock balance row(s) from the movements.");

        return self::SUCCESS;
    }
}
