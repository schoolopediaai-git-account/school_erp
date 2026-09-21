<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A student was billed - demands raised on a fee assignment (M08-03).
 *
 * One of the plan's core domain events. Nothing listens yet; the welcome-and-
 * first-due message (M08-14) and the accounts posting (M10-04) will, queued
 * and idempotent, so admitting a student never waits on an SMS gateway or a
 * ledger in another module.
 */
class FeeDemandsRaised
{
    use Dispatchable;

    /**
     * @param  list<int>  $demandIds
     */
    public function __construct(
        public readonly int $studentId,
        public readonly int $feeAssignmentId,
        public readonly int $academicSessionId,
        public readonly array $demandIds,
        public readonly float $totalAmount,
    ) {}
}
