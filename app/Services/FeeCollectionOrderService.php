<?php

namespace App\Services;

use App\Models\FeeBillingRule;
use App\Models\FeeDemand;
use App\Models\FeePreviousYearDue;
use App\Support\Fees\Money;

/**
 * "Collect fees in order" (owner, 2026-10-24): fees are taken previous year
 * first, then instalment by instalment - the 4th instalment cannot be taken
 * while the 1st is unpaid. A school setting on Fee setup -> Settings, on by
 * default (FeeBillingRule::collect_in_order); off, the cashier picks freely
 * as before.
 *
 * **The order.** Only lines that still owe something take part (a paid,
 * concession- or RTE-covered, waived, written-off or carried line is not in
 * the quote, so it never blocks):
 *
 *   1. "Previous year pending fees" lines (system head previous_year_dues),
 *      oldest year first (the year as typed, compared naturally), then the
 *      day added;
 *   2. the session's instalment lines - every line from a fee assignment -
 *      by due date, then instalment number, then the month of a quarter
 *      paid month by month (split_part).
 *
 * Lines with the same place in the order (Tuition and Bus, both Instalment 1,
 * same due date) are peers: neither waits for the other. A late fee is part
 * of its instalment's line - the line is cleared only when its fee and its
 * fine are paid (or the fine is waived).
 *
 * Other one-off lines - a library fine, a store sale added to the fees, any
 * other system head raised through FeeOneOffChargeService - are not in the
 * order: payable any time, and they block nothing.
 *
 * The rule is enforced in FeeCollectionService::collect, for every caller;
 * the counter's ticks follow it too (ticks()). A payment brought over from
 * the old ERP (OldErpReceiptImportService) is history, not a choice, and is
 * left out (`in_order` false).
 */
class FeeCollectionOrderService
{
    /** Said after every refusal, so the cashier knows why. */
    public const WHY = 'Fees are collected in order — previous year first, then instalment by instalment.';

    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    /** Is the school collecting fees in order? */
    public function enabled(): bool
    {
        return FeeBillingRule::current()->collectsInOrder();
    }

    /** Switch the rule on or off. Logged when it changes. */
    public function save(bool $on): FeeBillingRule
    {
        $before = $this->enabled();

        $rule = FeeBillingRule::query()->updateOrCreate([], ['collect_in_order' => $on]);

        if ($before !== $on) {
            $this->activity->log(
                'fee.collect_in_order',
                $on
                    ? 'Fees are now collected in order: previous year first, then instalment by instalment'
                    : 'Fees are no longer collected in order: any fee line can be paid first',
                $rule,
                ['collect_in_order' => ['from' => $before, 'to' => $on]],
            );
        }

        return $rule;
    }

    /** A "Previous year pending fees" line. */
    public function isPreviousYear(FeeDemand $demand): bool
    {
        return $demand->isOneOff() && $demand->head?->system_key === FeePreviousYearDue::HEAD_KEY;
    }

    /** Does the line take part in the order? Previous year lines and instalments do; other one-offs do not. */
    public function isOrdered(FeeDemand $demand): bool
    {
        return ! $demand->isOneOff() || $this->isPreviousYear($demand);
    }

    /**
     * Fee lines (quote() or sheet() lines, each with a `demand`) in the order
     * fees are taken: previous year first, then by due date, instalment
     * number and month. A one-off line keeps its place by due date.
     *
     * @template T of array{demand: FeeDemand}
     *
     * @param  list<T>  $lines
     * @return list<T>
     */
    public function sort(array $lines): array
    {
        $years = $this->years($lines);

        usort($lines, function (array $a, array $b) use ($years) {
            return $this->compare($a['demand'], $b['demand'], $years)
                ?: ((int) $a['demand']->id <=> (int) $b['demand']->id);
        });

        return $lines;
    }

    /**
     * The ticks after a tick changed at the counter: ticking a later line
     * ticks every earlier owing line too; unticking a line unticks every
     * line after it. Lines not in the order are left as ticked.
     *
     * @param  list<array{demand: FeeDemand, balance: float}>  $owing  quote() lines - what still owes
     * @param  list<int>  $before
     * @param  list<int>  $after
     * @return list<int>
     */
    public function ticks(array $owing, array $before, array $after): array
    {
        $ordered = array_values(array_filter($this->sort($owing), fn (array $line) => $this->isOrdered($line['demand'])));
        $years = $this->years($ordered);
        $owingIds = array_map(fn (array $line) => (int) $line['demand']->id, $owing);

        $ticked = array_values(array_intersect(array_unique(array_map('intval', $after)), $owingIds));
        $removed = array_diff(array_map('intval', $before), $ticked);

        // Unticked: every line after the earliest one unticked goes too.
        $earliest = null;

        foreach ($ordered as $line) {
            if (in_array((int) $line['demand']->id, $removed, true)) {
                $earliest = $line['demand'];

                break;
            }
        }

        if ($earliest !== null) {
            $ticked = array_values(array_filter($ticked, function (int $id) use ($ordered, $earliest, $years) {
                $line = $this->find($ordered, $id);

                return $line === null || $this->compare($line['demand'], $earliest, $years) <= 0;
            }));
        }

        // Ticked: every line before the latest one ticked comes too.
        $latest = null;

        foreach ($ordered as $line) {
            if (in_array((int) $line['demand']->id, $ticked, true)) {
                $latest = $line['demand'];
            }
        }

        if ($latest !== null) {
            foreach ($ordered as $line) {
                if ($this->compare($line['demand'], $latest, $years) < 0 && ! in_array((int) $line['demand']->id, $ticked, true)) {
                    $ticked[] = (int) $line['demand']->id;
                }
            }
        }

        // In the order they are listed, so the state reads plainly.
        $position = array_flip(array_map(fn (array $line) => (int) $line['demand']->id, $this->sort($owing)));
        usort($ticked, fn (int $a, int $b) => ($position[$a] ?? PHP_INT_MAX) <=> ($position[$b] ?? PHP_INT_MAX));

        return $ticked;
    }

    /**
     * @param  list<array{demand: FeeDemand}>  $lines
     * @return array{demand: FeeDemand}|null
     */
    private function find(array $lines, int $id): ?array
    {
        foreach ($lines as $line) {
            if ((int) $line['demand']->id === $id) {
                return $line;
            }
        }

        return null;
    }

    /**
     * The first owing line a payment would leave unpaid while paying a line
     * after it - null when the payment keeps the order.
     *
     * @param  list<array{demand: FeeDemand, balance: float}>  $owing  quote() lines - what still owes
     * @param  array<int, float>  $paying  demand id => what this payment (and any waiver with it) puts on the line
     * @return array{demand: FeeDemand, balance: float}|null
     */
    public function blocking(array $owing, array $paying): ?array
    {
        $ordered = array_values(array_filter($this->sort($owing), fn (array $line) => $this->isOrdered($line['demand'])));
        $years = $this->years($ordered);

        $latest = null;

        foreach ($ordered as $line) {
            if (($paying[(int) $line['demand']->id] ?? 0.0) > 0.004) {
                $latest = $line['demand'];
            }
        }

        if ($latest === null) {
            return null;
        }

        foreach ($ordered as $line) {
            if ($this->compare($line['demand'], $latest, $years) >= 0) {
                break;
            }

            $left = Money::paise($line['balance'] - ($paying[(int) $line['demand']->id] ?? 0.0));

            if ($left > 0.004) {
                return $line;
            }
        }

        return null;
    }

    /**
     * What the cashier is told: "Take Tuition, Instalment 1 (₹2,500.00)
     * first. Fees are collected in order - ...".
     *
     * @param  array{demand: FeeDemand, balance: float}  $line
     */
    public function refusal(array $line): string
    {
        return sprintf('Take %s (%s) first. %s', $this->name($line['demand']), Money::rupees($line['balance']), self::WHY);
    }

    /** "Previous year pending fees (2025-26)", or "Tuition, Instalment 1". */
    public function name(FeeDemand $demand): string
    {
        if ($this->isPreviousYear($demand)) {
            $year = FeePreviousYearDue::query()->where('fee_demand_id', $demand->id)->value('for_year');

            return $year !== null ? PreviousYearDuesService::label((string) $year) : (string) ($demand->head?->name ?? FeePreviousYearDue::HEAD_NAME);
        }

        return trim(($demand->head?->name ?? '').', '.$demand->instalmentLabel(), ', ');
    }

    // -------------------------------------------------------------- internal

    /**
     * Which comes first. Equal is a peer: same group, year, due date,
     * instalment and month.
     *
     * @param  array<int, string>  $years
     */
    private function compare(FeeDemand $a, FeeDemand $b, array $years): int
    {
        $prevA = $this->isPreviousYear($a);
        $prevB = $this->isPreviousYear($b);

        if ($prevA !== $prevB) {
            return $prevA ? -1 : 1;
        }

        if ($prevA) {
            $byYear = strnatcasecmp($years[(int) $a->id] ?? '', $years[(int) $b->id] ?? '');

            if ($byYear !== 0) {
                return $byYear;
            }
        }

        return [(string) $a->due_date?->toDateString(), (int) $a->instalment_seq, (int) $a->split_part]
            <=> [(string) $b->due_date?->toDateString(), (int) $b->instalment_seq, (int) $b->split_part];
    }

    /**
     * The year each previous-year line is for - one query.
     *
     * @param  list<array{demand: FeeDemand}>  $lines
     * @return array<int, string>
     */
    private function years(array $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            if ($this->isPreviousYear($line['demand'])) {
                $ids[] = (int) $line['demand']->id;
            }
        }

        if ($ids === []) {
            return [];
        }

        return FeePreviousYearDue::query()
            ->whereIn('fee_demand_id', $ids)
            ->pluck('for_year', 'fee_demand_id')
            ->mapWithKeys(fn ($year, $id) => [(int) $id => (string) $year])
            ->all();
    }
}
