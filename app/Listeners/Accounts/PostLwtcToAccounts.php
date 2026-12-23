<?php

namespace App\Listeners\Accounts;

use App\Events\LwtcPaymentRecorded;
use App\Events\LwtcReceiptCancelled;

/**
 * Posts LWTC money to accounts as it is received (LwtcPoster).
 *
 * Synchronous - the live host has no queue worker - and inside the
 * transaction of the receive or the cancel (the events are not
 * ShouldDispatchAfterCommit). It does **not** swallow a failure: a locked
 * month or a closed year refuses the receive or the cancel with it, so an
 * LWTC receipt is never left out of the books and there is nothing to post
 * later.
 *
 * Found by Laravel's event discovery (the handle* methods); not registered by
 * hand as well, or every event would be heard twice.
 */
class PostLwtcToAccounts
{
    public function __construct(private readonly LwtcPoster $poster) {}

    public function handleLwtcPaymentRecorded(LwtcPaymentRecorded $event): void
    {
        $this->poster->receipt($event);
    }

    public function handleLwtcReceiptCancelled(LwtcReceiptCancelled $event): void
    {
        $this->poster->cancellation($event);
    }
}
