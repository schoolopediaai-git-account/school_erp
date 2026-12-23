<?php

namespace App\Listeners\Accounts;

use App\Events\FeeRteTransferReversed;

/**
 * Marking a fee "Govt pays (RTE)" posts nothing to accounts: the claim is not
 * income until the government pays, and the accountant enters that receipt
 * in Accounts. This listener only cancels a claim voucher that an older
 * version posted, when its transfer is undone.
 *
 * It does **not** swallow a failure: if accounts refuse the cancellation
 * (a locked month, a closed year) the undo is refused with it.
 *
 * Found by Laravel's event discovery (the handle* methods).
 */
class PostRteToAccounts
{
    public function __construct(private readonly RtePoster $poster) {}

    public function handleFeeRteTransferReversed(FeeRteTransferReversed $event): void
    {
        $this->poster->reversal($event);
    }
}
