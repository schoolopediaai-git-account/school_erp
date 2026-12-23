<?php

namespace App\Listeners\Accounts;

use App\Events\FeeRteTransferReversed;
use App\Exceptions\DomainRefusal;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\PostingService;

/**
 * The RTE claim in the books.
 *
 * Marking an instalment "Govt pays (RTE)" posts **nothing**: the claim is not
 * income until the government pays, and the accountant enters that receipt
 * in Accounts. An older version posted a JV per transfer (Dr RTE Receivable /
 * Cr RTE Fee Income, keyed `fee_rte:<entry id>`); those still standing are
 * cancelled here when their transfer is undone, so un-ticking never leaves
 * one behind.
 *
 * Reads only the event, never a fee table (ADR-008). Throws - a refusal here
 * must roll back the fee entry it came from.
 */
class RtePoster
{
    public function __construct(private readonly PostingService $posting) {}

    public static function transferKey(int $ledgerEntryId): string
    {
        return "fee_rte:{$ledgerEntryId}";
    }

    /**
     * The reversal voucher, or null when the transfer never reached the books.
     * Posted in the company the transfer's JV is in (PostingService::cancel()
     * runs in the voucher's own company).
     */
    public function reversal(FeeRteTransferReversed $event): ?Voucher
    {
        $voucher = $this->posting->bySourceKeyInAnyCompany(self::transferKey($event->ledgerEntryId));

        if ($voucher === null) {
            return null;
        }

        try {
            return $this->posting->cancel($voucher, mb_substr($event->reason, 0, 200));
        } catch (DomainRefusal $refusal) {
            throw new DomainRefusal('The RTE claim in Accounts could not be reversed: '.$refusal->getMessage());
        }
    }
}
