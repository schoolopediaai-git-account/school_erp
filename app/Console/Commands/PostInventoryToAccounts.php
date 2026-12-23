<?php

namespace App\Console\Commands;

use App\Events\StockAdjusted;
use App\Events\StockHandedOver;
use App\Events\StockIssued;
use App\Events\StockReceived;
use App\Events\StockReturned;
use App\Events\StockReversed;
use App\Events\StockSold;
use App\Events\StockWrittenOff;
use App\Listeners\Accounts\StockPoster;
use App\Models\Accounts\Voucher;
use App\Models\Inventory\StockEntry;
use App\Services\Accounts\PostingService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Brings stock into accounts after the fact (M19-03).
 *
 * Walks every posted stock entry in date order and posts whichever has no
 * voucher yet - entries made before accounts went live, and any the listener
 * could not post (a locked month, say) - then cancels the voucher of every
 * entry since corrected. Each posting goes through the same StockPoster the
 * listener uses with the same source_key, so running this twice posts
 * nothing the second time.
 *
 * This is the inventory side replaying its own events: it reads stock
 * entries and hands accounts the plain-data event, exactly as the live path
 * does (ADR-008). Opening stock and store-to-store moves never post.
 */
class PostInventoryToAccounts extends Command
{
    protected $signature = 'accounts:post-inventory
        {--from= : Only entries dated on or after this date (YYYY-MM-DD)}
        {--dry-run : Count what would be posted, write nothing}';

    protected $description = 'Post stock entries (purchases, issues, sales, returns, losses, counts) that are missing from accounts';

    /** The entry types that reach the books. */
    private const POSTING = [StockEntry::RECEIVE, StockEntry::ISSUE, StockEntry::SALE, StockEntry::RETURN, StockEntry::WRITEOFF, StockEntry::ADJUSTMENT];

    public function handle(StockPoster $poster, PostingService $posting): int
    {
        if (! StockPoster::accountsOn()) {
            $this->warn('Accounts is switched off in the licence: there are no books to post to.');

            return self::SUCCESS;
        }

        $from = $this->option('from') ? Carbon::parse((string) $this->option('from'))->toDateString() : null;
        $dry = (bool) $this->option('dry-run');
        $counts = ['entry' => [0, 0, 0], 'correction' => [0, 0, 0]]; // [posted, already, failed]

        $entries = StockEntry::query()
            ->whereIn('type', self::POSTING)
            ->whereIn('status', [StockEntry::POSTED, StockEntry::REVERSED])
            ->when($from !== null, fn ($q) => $q->whereDate('entry_date', '>=', $from))
            ->orderBy('entry_date')->orderBy('id')
            ->get();

        foreach ($entries as $entry) {
            try {
                if ($posting->bySourceKeyInAnyCompany(StockPoster::key($entry->id)) !== null) {
                    $counts['entry'][1]++;
                } elseif ($dry || $this->post($poster, $entry) !== null) {
                    $counts['entry'][0]++;
                }
                // else: nothing to post (an entry worth ₹0).
            } catch (Throwable $e) {
                $counts['entry'][2]++;
                $this->error(sprintf('%s (%s): %s', $entry->number, $entry->entry_date->format('d/m/Y'), $e->getMessage()));
            }
        }

        foreach ($entries->where('status', StockEntry::REVERSED) as $original) {
            try {
                $voucher = $posting->bySourceKeyInAnyCompany(StockPoster::key($original->id));

                if ($voucher !== null && $voucher->status === Voucher::CANCELLED) {
                    $counts['correction'][1]++;

                    continue;
                }

                $reversal = $original->reversed_by_id !== null ? StockEntry::query()->find($original->reversed_by_id) : null;
                if ($reversal === null || ($voucher === null && ! $dry)) {
                    continue; // nothing in the books to cancel
                }

                if (! $dry) {
                    $poster->reversed(StockReversed::between($original, $reversal));
                }
                $counts['correction'][0]++;
            } catch (Throwable $e) {
                $counts['correction'][2]++;
                $this->error(sprintf('correction of %s: %s', $original->number, $e->getMessage()));
            }
        }

        $this->table(['', $dry ? 'To post' : 'Posted', 'Already in accounts', 'Failed'], [
            ['Stock entries', ...$counts['entry']],
            ['Corrections', ...$counts['correction']],
        ]);

        return $counts['entry'][2] + $counts['correction'][2] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function post(StockPoster $poster, StockEntry $entry): ?Voucher
    {
        return match ($entry->type) {
            StockEntry::RECEIVE => $poster->received(StockReceived::fromEntry($entry)),
            StockEntry::ISSUE => $poster->issued(StockIssued::fromEntry($entry)),
            StockEntry::SALE => $poster->posted($entry->payment === StockEntry::PAY_FEES_PAID ? StockHandedOver::fromEntry($entry) : StockSold::fromEntry($entry)),
            StockEntry::RETURN => $poster->posted(StockReturned::fromEntry($entry)),
            StockEntry::WRITEOFF => $poster->posted(StockWrittenOff::fromEntry($entry)),
            StockEntry::ADJUSTMENT => $poster->posted(StockAdjusted::fromEntry($entry)),
            default => null,
        };
    }
}
