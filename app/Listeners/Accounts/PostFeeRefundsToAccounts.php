<?php

namespace App\Listeners\Accounts;

use App\Events\FeeInstalmentRefundCancelled;
use App\Events\FeeInstalmentsRefunded;

/**
 * Posts instalment refunds to accounts as they happen (FeeRefundPoster).
 *
 * Synchronous and inside the refund's transaction (the events are not
 * ShouldDispatchAfterCommit). It does **not** swallow a failure: a locked
 * month refuses the refund or its cancel with it, so a refund is never left
 * out of the books.
 *
 * Found by Laravel's event discovery (the handle* methods); not registered by
 * hand as well, or every event would be heard twice.
 */
class PostFeeRefundsToAccounts
{
    public function __construct(private readonly FeeRefundPoster $poster) {}

    public function handleFeeInstalmentsRefunded(FeeInstalmentsRefunded $event): void
    {
        $this->poster->refund($event);
    }

    public function handleFeeInstalmentRefundCancelled(FeeInstalmentRefundCancelled $event): void
    {
        $this->poster->cancellation($event);
    }
}
