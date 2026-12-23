<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Models\FeeLedgerEntry;
use App\Models\Student;
use App\Support\Activity\ActivityContext;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\DB;

/**
 * Fee setup → Late fee → the two buttons under the rule (owner, 2026-11-24).
 *
 * removeUnpaid(): every late fee on every bill line comes off, except what
 * was paid - a receipt that took a late fee keeps it. A late fee waived goes
 * with its fine (nothing is left to waive). Then the school's late fee is
 * stopped (FeeFineRule::is_active false): no refresh, nightly run or Collect
 * fees adds one again until "Work out late fees now".
 *
 * applyAll(): turns the late fee back on and adds it by the rule for every
 * student with fees this session, in one go - also how a school that starts
 * the ERP mid-session gets its late fees worked out.
 *
 * Only the fee ledger moves (reversed, never deleted); a late fee is not in
 * the books until a receipt takes it, and receipts are not touched. A line
 * carried into a later year keeps its late fee - it is part of what was
 * carried.
 */
class FeeFineResetService
{
    public const REASON = 'Late fee removed by the school';

    public function __construct(
        private readonly FeeCalculationService $calculator,
        private readonly FeeLedgerService $ledger,
    ) {}

    /**
     * What removeUnpaid() would take off, for the confirm box.
     *
     * @return array{lines: int, students: int, amount: float}
     */
    public function preview(): array
    {
        $lines = 0;
        $students = [];
        $amount = 0.0;

        $this->eachLineWithFine(function (FeeDemand $demand, float $remove) use (&$lines, &$students, &$amount) {
            $lines++;
            $students[$demand->student_id] = true;
            $amount += $remove;
        });

        return ['lines' => $lines, 'students' => count($students), 'amount' => Money::paise($amount)];
    }

    /**
     * Take every unpaid late fee off and stop the late fee.
     *
     * @return array{lines: int, students: int, amount: float}
     */
    public function removeUnpaid(): array
    {
        set_time_limit(0);
        app(ActivityContext::class)->on('fees:late-fee-removed');

        // Stopped first, so a collect meanwhile does not add one back.
        $this->setActive(false);

        $lines = 0;
        $students = [];
        $amount = 0.0;

        $this->eachLineWithFine(function (FeeDemand $demand, float $remove, float $keep) use (&$lines, &$students, &$amount) {
            DB::transaction(function () use ($demand, $keep) {
                $entries = $demand->entries()
                    ->whereNull('reversal_of_id')
                    ->whereDoesntHave('reversedBy')
                    ->where(fn ($q) => $q->where('type', FeeLedgerEntry::FINE)
                        ->orWhere(fn ($w) => $w->where('type', FeeLedgerEntry::WAIVER)
                            ->where('reason', 'like', FeeCalculationService::FINE_WAIVED.'%')))
                    ->lockForUpdate()
                    ->get();

                foreach ($entries as $entry) {
                    $this->ledger->reverse($entry, self::REASON);
                }

                // The late fee paid stays on the line, as one entry.
                if ($keep > 0.004) {
                    $this->ledger->fine($demand, $keep, now(), 'Late fee paid, kept when the rest was removed');
                }
            });

            $lines++;
            $students[$demand->student_id] = true;
            $amount += $remove;
        });

        return ['lines' => $lines, 'students' => count($students), 'amount' => Money::paise($amount)];
    }

    /**
     * Turn the late fee on and add it by the rule for every student with
     * fees in the session. $onProgress($done, $total) is told after each
     * student, for the page's progress bar.
     *
     * @return array{students: int, amount: float}
     */
    public function applyAll(AcademicSession $session, ?callable $onProgress = null): array
    {
        set_time_limit(0);
        app(ActivityContext::class)->on('fees:late-fee-applied');

        $this->setActive(true);

        $students = 0;
        $amount = 0.0;
        $done = 0;

        $ids = FeeDemand::query()
            ->where('academic_session_id', $session->id)
            ->where('status', FeeDemand::OPEN)
            ->distinct()
            ->orderBy('student_id')
            ->pluck('student_id');
        $total = $ids->count();

        if ($onProgress !== null) {
            $onProgress(0, $total);
        }

        $ids->chunk(200)
            ->each(function ($ids) use ($session, $onProgress, $total, &$students, &$amount, &$done) {
                foreach (Student::query()->whereKey($ids->all())->get() as $student) {
                    $posted = $this->calculator->refresh($student, now(), (int) $session->id);

                    if ($posted['fine'] > 0.004) {
                        $students++;
                    }

                    $amount += $posted['fine'];

                    if ($onProgress !== null) {
                        $onProgress(++$done, $total);
                    }
                }
            });

        return ['students' => $students, 'amount' => Money::paise($amount)];
    }

    private function setActive(bool $active): void
    {
        $rule = FeeFineRule::current();

        if (! $rule->exists) {
            // The shipped rule, saved as it stands, so the switch has a row.
            $rule = FeeFineRule::query()->create($rule->getAttributes());
        }

        $rule->forceFill(['is_active' => $active])->save();
        FeeFineRule::forget();
    }

    /**
     * Each open bill line with a late fee to take off: what comes off, and
     * the late fee paid that stays.
     *
     * @param  callable(FeeDemand, float, float): void  $each
     */
    private function eachLineWithFine(callable $each): void
    {
        $withFine = FeeLedgerEntry::query()
            ->where('type', FeeLedgerEntry::FINE)
            ->whereNull('reversal_of_id')
            ->whereDoesntHave('reversedBy')
            ->select('fee_demand_id');

        FeeDemand::query()
            ->whereIn('id', $withFine)
            ->where('status', FeeDemand::OPEN)
            ->chunkById(200, function ($demands) use ($each) {
                foreach ($demands as $demand) {
                    // Carried into a later year: its late fee went with it.
                    if ($this->calculator->carriedOut($demand) > 0.004) {
                        continue;
                    }

                    $posted = $this->calculator->postedFine($demand);
                    $waived = min($posted, $this->calculator->fineWaivedSoFar($demand));
                    // As fineSettled(): a waiver wins, only the rest counts as paid.
                    $keep = Money::paise(min($this->calculator->finePaidSoFar($demand), max(0.0, $posted - $waived)));
                    $remove = Money::paise($posted - $keep);

                    if ($remove > 0.004 || $waived > 0.004) {
                        $each($demand, $remove, $keep);
                    }
                }
            });
    }
}
