<?php

namespace App\Support\Demo;

use App\Models\AcademicSession;
use App\Models\FeeDemand;
use App\Models\FeeReceipt;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Fee receipts for the demands that have fallen due, taken through
 * FeeCollectionService::collect() - the counter's own path - so the fee
 * ledger, the receipt numbers and the accounts vouchers all follow exactly as
 * they would for real money (demo data only).
 *
 * Each student falls in one bucket, the same every run: about 60% have paid
 * everything due till today, 25% part of it, 15% nothing. Every due date is
 * one receipt, paid around that date (mostly a few days early, sometimes
 * late - the late fee then comes in as the counter would charge it), in
 * order, oldest first. Modes are mixed: cash, UPI, bank transfer, cheque.
 *
 * The clock is wound back to each receipt's day while it is taken, so the
 * receipt, its ledger entries and its voucher all carry that day.
 *
 * A student who already has a receipt this session is left alone.
 */
final class DemoFees
{
    /** No remark is written on the receipts (they print it): the ids are in the manifest. */
    public const KEY = 'fee_receipt_ids';

    public function __construct(
        private readonly FeeCollectionService $collection,
        private readonly FeeCalculationService $calculator,
        private readonly LookupCatalogue $lookups,
    ) {}

    /** @return array{created: int, skipped: int, note: string} */
    public function fill(AcademicSession $session, DemoManifest $manifest, callable $warn): array
    {
        $today = Carbon::today();
        $start = Carbon::parse($session->starts_on)->startOfDay();
        $clock = Carbon::getTestNow();

        $studentIds = FeeDemand::query()
            ->where('academic_session_id', $session->id)
            ->where('status', FeeDemand::OPEN)
            ->whereDate('due_date', '<=', $today)
            ->distinct()
            ->orderBy('student_id')
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id);

        $paying = FeeReceipt::query()
            ->where('academic_session_id', $session->id)
            ->where('status', FeeReceipt::ISSUED)
            ->whereIn('student_id', $studentIds)
            ->distinct()
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $modes = $this->modes();
        $banks = $this->lookups->codes('bank');
        $created = [];
        $buckets = ['full' => 0, 'part' => 0, 'none' => 0];
        $amount = 0.0;
        $skipped = 0;

        try {
            foreach ($studentIds as $sid) {
                if (in_array($sid, $paying, true)) {
                    $skipped++;

                    continue;
                }

                $student = Student::query()->find($sid);

                if ($student === null) {
                    continue;
                }

                mt_srand(crc32('fees-'.$sid));
                $roll = crc32('fee-bucket-'.$sid) % 100;
                $bucket = $roll < 60 ? 'full' : ($roll < 85 ? 'part' : 'none');
                $buckets[$bucket]++;

                if ($bucket === 'none') {
                    continue;
                }

                $groups = $this->dueGroups($sid, $session->id, $today);
                $last = $groups->keys()->last();
                $previous = $start->copy();

                foreach ($groups as $due => $demandIds) {
                    $dueOn = Carbon::parse($due);
                    $late = mt_rand(1, 100) <= 15;
                    $payOn = $late ? $dueOn->copy()->addDays(mt_rand(3, 25)) : $dueOn->copy()->subDays(mt_rand(0, 10));
                    $payOn = $payOn->max($start)->max($previous)->min($today);
                    $previous = $payOn->copy();

                    Carbon::setTestNow($payOn->copy()->setTime(mt_rand(9, 13), mt_rand(0, 59)));

                    $balance = $this->balance($student, $demandIds, $payOn, $session->id);

                    if ($balance <= 0.004) {
                        continue;
                    }

                    // The part payers pay the last instalment that has fallen due only in part.
                    if ($bucket === 'part' && $due === $last) {
                        $balance = min($balance, max(100.0, round($balance * mt_rand(30, 70) / 100 / 100) * 100));
                    }

                    try {
                        $receipt = $this->collection->collect($student, $balance, $this->details($payOn, $demandIds, $modes, $banks));
                        $created[] = $receipt->id;
                        $amount += (float) $receipt->total_amount;
                    } catch (Throwable $e) {
                        $warn("Fees for {$student->fullName()} ({$due}): {$e->getMessage()}");

                        break;
                    }
                }
            }
        } finally {
            Carbon::setTestNow($clock);
        }

        $manifest->add(self::KEY, $created);

        return [
            'created' => count($created),
            'skipped' => $skipped,
            'note' => sprintf('%d paid in full, %d part paid, %d nothing; %s collected', $buckets['full'], $buckets['part'], $buckets['none'], Money::rupees($amount)),
        ];
    }

    /**
     * Cancel the receipts this command took - a reversal through the
     * collection service, never a delete (ADR-009): the ledger and the
     * accounts get their reversing entries.
     */
    public function remove(DemoManifest $manifest): int
    {
        $cancelled = 0;

        foreach (FeeReceipt::query()->whereKey($manifest->get(self::KEY))->where('status', FeeReceipt::ISSUED)->get() as $receipt) {
            $this->collection->cancel($receipt, 'Demo data removed (demo:report-data --fresh)');
            $cancelled++;
        }

        $manifest->forget(self::KEY);

        return $cancelled;
    }

    /**
     * The student's open bill lines that have fallen due, by due date.
     *
     * @return Collection<string, list<int>>
     */
    private function dueGroups(int $studentId, int $sessionId, Carbon $today): Collection
    {
        return FeeDemand::query()
            ->where('academic_session_id', $sessionId)
            ->where('student_id', $studentId)
            ->where('status', FeeDemand::OPEN)
            ->whereDate('due_date', '<=', $today)
            ->orderBy('due_date')
            ->orderBy('id')
            ->get(['id', 'due_date'])
            ->groupBy(fn (FeeDemand $d) => $d->due_date->toDateString())
            ->map(fn (Collection $rows) => $rows->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    /** What those lines owe on the day, late fee included - as the counter would quote it. @param list<int> $demandIds */
    private function balance(Student $student, array $demandIds, Carbon $on, int $sessionId): float
    {
        $quote = $this->calculator->quote($student, $on, $sessionId);

        return Money::paise(array_sum(array_map(
            fn (array $line) => in_array((int) $line['demand']->id, $demandIds, true) ? (float) $line['balance'] : 0.0,
            $quote['lines'],
        )));
    }

    /**
     * @param  list<int>  $demandIds
     * @param  list<string>  $modes
     * @param  list<string>  $banks
     * @return array<string, mixed>
     */
    private function details(Carbon $on, array $demandIds, array $modes, array $banks): array
    {
        $mode = $modes[array_rand($modes)];
        $details = ['mode_code' => $mode, 'on' => $on->toDateString(), 'demand_ids' => $demandIds];

        return match ($mode) {
            'CHEQUE' => $details + [
                'instrument_no' => (string) mt_rand(100000, 999999),
                'instrument_date' => $on->toDateString(),
                'bank_code' => $banks !== [] ? $banks[mt_rand(0, min(count($banks), 15) - 1)] : null,
            ],
            'UPI' => $details + ['instrument_no' => (string) mt_rand(100000, 999999).mt_rand(100000, 999999)],
            'BANK' => $details + ['instrument_no' => 'NEFT'.mt_rand(10000000, 99999999)],
            default => $details,
        };
    }

    /**
     * Cash half the time, then UPI, bank transfer and cheque - only modes the
     * school's list has.
     *
     * @return list<string>
     */
    private function modes(): array
    {
        $have = $this->lookups->codes('payment_mode');
        $weights = ['CASH' => 10, 'UPI' => 6, 'BANK' => 2, 'CHEQUE' => 2];
        $modes = [];

        foreach ($weights as $code => $weight) {
            if (in_array($code, $have, true)) {
                array_push($modes, ...array_fill(0, $weight, $code));
            }
        }

        return $modes !== [] ? $modes : ['CASH'];
    }
}
