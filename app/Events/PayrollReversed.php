<?php

namespace App\Events;

use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A paid salary sheet was reversed (payroll design §3, §8 "Galti sudhaar").
 *
 * Plain data, dispatched after the reversing transaction commits. The
 * accounts listener cancels the voucher the payment posted, and the voucher
 * of every held salary paid later (`releasedLineIds`, §17 Phase 2A). An
 * approved sheet that was never paid posted nothing, so it raises no event.
 */
class PayrollReversed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $runId,
        public readonly string $label,
        public readonly string $reason,
        public readonly string $reversedOn,
        /** @var list<int> lines whose held salary was paid after the sheet */
        public readonly array $releasedLineIds = [],
    ) {}

    public static function fromRun(PayrollRun $run): self
    {
        return new self(
            schoolId: (int) $run->school_id,
            runId: (int) $run->id,
            label: $run->label(),
            reason: (string) ($run->reversal_reason ?? 'Salary sheet reversed'),
            reversedOn: ($run->reversed_at ?? now())->toDateString(),
            releasedLineIds: PayrollLine::query()->where('run_id', $run->id)->whereNotNull('release_voucher_id')
                ->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        );
    }
}
