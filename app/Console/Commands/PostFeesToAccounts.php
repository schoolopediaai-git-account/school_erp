<?php

namespace App\Console\Commands;

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Events\FeeRefunded;
use App\Listeners\Accounts\FeePoster;
use App\Models\Accounts\Voucher;
use App\Models\FeeLedgerEntry;
use App\Models\FeeReceipt;
use App\Services\Accounts\PostingService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Brings fee money into accounts after the fact (M10-04).
 *
 * Walks every fee receipt, receipt cancellation and refund in date order and
 * posts whichever has no voucher yet - receipts taken before accounts went
 * live, and any the listener could not post (a locked month, say). Each
 * posting goes through the same FeePoster the listener uses and carries the
 * same source_key, so running this twice posts nothing the second time.
 *
 * This is the fee side replaying its own events: it reads fee tables and hands
 * accounts the plain-data event, exactly as the live path does (ADR-008).
 */
class PostFeesToAccounts extends Command
{
    protected $signature = 'accounts:post-fees
        {--from= : Only receipts, cancellations and refunds on or after this date (YYYY-MM-DD)}
        {--dry-run : Count what would be posted, write nothing}';

    protected $description = 'Post fee receipts, cancellations and refunds that are missing from accounts';

    public function handle(FeePoster $poster, PostingService $posting): int
    {
        $from = $this->option('from') ? Carbon::parse((string) $this->option('from'))->toDateString() : null;
        $dry = (bool) $this->option('dry-run');

        $items = $this->items($from);

        $counts = ['receipt' => [0, 0, 0], 'cancel' => [0, 0, 0], 'refund' => [0, 0, 0]]; // [posted, already, failed]
        $skippedCancels = 0;

        foreach ($items as [$date, $order, $kind, $id]) {
            try {
                if ($kind === 'receipt') {
                    if ($posting->bySourceKeyInAnyCompany(FeePoster::receiptKey($id)) !== null) {
                        $counts[$kind][1]++;

                        continue;
                    }

                    if (! $dry) {
                        $poster->receipt(FeePaymentRecorded::fromReceipt(FeeReceipt::query()->withoutGlobalScope(FeeReceipt::NOT_REMOVED)->with('lines', 'student')->findOrFail($id)));
                    }
                } elseif ($kind === 'cancel') {
                    $voucher = $posting->bySourceKeyInAnyCompany(FeePoster::receiptKey($id));

                    if ($voucher !== null && $voucher->status === Voucher::CANCELLED) {
                        $counts[$kind][1]++;

                        continue;
                    }

                    // In a dry run the receipt itself is only counted, not
                    // posted, so its cancellation would follow it.
                    if ($voucher === null && ! $dry) {
                        $skippedCancels++;

                        continue;
                    }

                    if (! $dry) {
                        $poster->cancellation(FeeReceiptCancelled::fromReceipt(FeeReceipt::query()->withoutGlobalScope(FeeReceipt::NOT_REMOVED)->findOrFail($id)));
                    }
                } else {
                    if ($posting->bySourceKeyInAnyCompany(FeePoster::refundKey($id)) !== null) {
                        $counts[$kind][1]++;

                        continue;
                    }

                    if (! $dry) {
                        $poster->refund(FeeRefunded::fromEntry(FeeLedgerEntry::query()->findOrFail($id)));
                    }
                }

                $counts[$kind][0]++;
            } catch (Throwable $e) {
                $counts[$kind][2]++;
                $this->error(sprintf('%s %s #%d (%s): %s', $kind, $kind === 'refund' ? 'entry' : 'receipt', $id, $date, $e->getMessage()));
            }
        }

        $verb = $dry ? 'To post' : 'Posted';
        $this->table(['', $verb, 'Already in accounts', 'Failed'], [
            ['Receipts', ...$counts['receipt']],
            ['Cancellations', ...$counts['cancel']],
            ['Refunds', ...$counts['refund']],
        ]);

        if ($skippedCancels > 0) {
            $this->line("{$skippedCancels} cancellation(s) skipped: the receipt is not in accounts (dated before --from, or it failed above).");
        }

        $failed = $counts['receipt'][2] + $counts['cancel'][2] + $counts['refund'][2];

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Everything to replay, in the order it happened: by date, a receipt
     * before its own cancellation on the same day.
     *
     * @return list<array{0: string, 1: int, 2: string, 3: int}> [date, order, kind, id]
     */
    private function items(?string $from): array
    {
        $items = [];

        $receipts = FeeReceipt::query()->withoutGlobalScope(FeeReceipt::NOT_REMOVED)
            ->when($from !== null, fn ($q) => $q->where(fn ($w) => $w->whereDate('receipt_date', '>=', $from)->orWhere('cancelled_at', '>=', $from)))
            ->get(['id', 'receipt_date', 'status', 'cancelled_at']);

        foreach ($receipts as $receipt) {
            $paidOn = $receipt->receipt_date->toDateString();

            if ($from === null || $paidOn >= $from) {
                $items[] = [$paidOn, 0, 'receipt', (int) $receipt->id];
            }

            if ($receipt->isCancelled()) {
                $cancelledOn = ($receipt->cancelled_at ?? $receipt->receipt_date)->toDateString();

                if ($from === null || $cancelledOn >= $from) {
                    $items[] = [max($cancelledOn, $paidOn), 1, 'cancel', (int) $receipt->id];
                }
            }
        }

        $refunds = FeeLedgerEntry::query()
            ->where('type', FeeLedgerEntry::REFUND)
            ->when($from !== null, fn ($q) => $q->whereDate('value_date', '>=', $from))
            ->get(['id', 'value_date']);

        foreach ($refunds as $refund) {
            $items[] = [$refund->value_date->toDateString(), 2, 'refund', (int) $refund->id];
        }

        usort($items, fn (array $a, array $b) => [$a[0], $a[1], $a[3]] <=> [$b[0], $b[1], $b[3]]);

        return $items;
    }
}
