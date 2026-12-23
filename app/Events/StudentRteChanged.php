<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A student was marked RTE, or taken off it.
 *
 * Dispatched inside the student's save, so the fee module's listener moves
 * the covered fees to the government claim (or back to the parent) in the
 * same transaction - a save that cannot do that, because a month is locked in
 * accounts, is refused whole rather than leaving an RTE child owing.
 */
class StudentRteChanged
{
    use Dispatchable;

    public function __construct(
        public readonly int $studentId,
        public readonly bool $isRte,
    ) {}
}
