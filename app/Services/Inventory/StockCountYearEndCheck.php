<?php

namespace App\Services\Inventory;

use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\Store;
use App\Support\License\LicenseModules;
use Carbon\CarbonImmutable;
use Insidedigit\ErpLicence\License;

/**
 * "Store count done" on the Accounts year-end checklist (M19-32,
 * inventory-module.md §5.6: count every store at least once a year, in
 * March).
 *
 * A store needs a count when it is active and has ever held stock (it has a
 * stock_balances row - a store set up and never used has nothing to count).
 * It has one when a stock count of it was **passed** (approved) on or after
 * the financial year's last day less DAYS_BEFORE_YEAR_END - a count from
 * mid-February onwards, or one made after 31 March for the year just gone,
 * both do. A count still being counted, waiting or refused does not.
 *
 * It only ever warns: the books close without it, and the stock figure in
 * them is whatever the movements say. Nothing is asked of a school without
 * the inventory licence, or one that has never stocked anything - check()
 * is then null and the checklist leaves the line out.
 *
 * Read only. Called by Accounts' YearEndService with plain dates, so it
 * knows nothing of financial years.
 */
class StockCountYearEndCheck
{
    /** How long before the year's last day a count still counts for it. */
    public const DAYS_BEFORE_YEAR_END = 45;

    /**
     * The stores not counted for the year ending on this day.
     *
     * @return array{since: string, missing: list<string>, stores: int}|null null when there is nothing to ask
     */
    public function check(string $yearEndsOn): ?array
    {
        if (LicenseModules::isOff('inventory.view', app(License::class)->current()->disabledModules())) {
            return null;
        }

        $stores = Store::query()
            ->where('is_active', true)
            ->whereIn('id', StockBalance::query()->select('store_id'))
            ->ordered()
            ->get(['id', 'name']);

        if ($stores->isEmpty()) {
            return null;
        }

        $since = CarbonImmutable::parse($yearEndsOn)->subDays(self::DAYS_BEFORE_YEAR_END)->toDateString();

        $counted = StockCount::query()
            ->where('status', StockCount::APPROVED)
            ->whereDate('counted_on', '>=', $since)
            ->pluck('store_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return [
            'since' => $since,
            'missing' => $stores->reject(fn (Store $s) => in_array($s->id, $counted, true))->map(fn (Store $s) => $s->name)->values()->all(),
            'stores' => $stores->count(),
        ];
    }
}
