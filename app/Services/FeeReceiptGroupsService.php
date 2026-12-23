<?php

namespace App\Services;

use App\Models\FeePreviousYearDue;
use App\Models\FeeReceipt;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A student's receipts grouped by the fee they paid (owner, 2026-11-17): one
 * item per instalment - or previous year line - oldest due first, with what
 * came in on it receipt by receipt, newest first. The receipt list on Collect
 * fees and on the student's fee record both read from here, so they agree.
 *
 * A receipt that paid two lines is under both, each with that line's share.
 * A cancelled receipt is listed but not counted. Advance-only receipts come
 * last.
 */
class FeeReceiptGroupsService
{
    /**
     * @param  iterable<FeeReceipt>  $receipts  with lines.demand loaded
     * @return list<array{demand_id: ?int, what: string, due: ?Carbon, paid: float, fine: float, rows: list<array{receipt: FeeReceipt, amount: float, fine: float}>}>
     */
    public function groups(iterable $receipts): array
    {
        $receipts = collect($receipts);
        $names = $this->names($receipts);
        $groups = [];
        $advance = ['demand_id' => null, 'what' => __('Advance — no fee was due'), 'due' => null, 'paid' => 0.0, 'fine' => 0.0, 'rows' => []];

        foreach ($receipts as $receipt) {
            $counted = ! $receipt->isCancelled();

            if ($receipt->lines->isEmpty()) {
                $advance['rows'][] = ['receipt' => $receipt, 'line_id' => null, 'amount' => (float) $receipt->total_amount, 'fine' => 0.0];
                $advance['paid'] = Money::paise($advance['paid'] + ($counted ? (float) $receipt->total_amount : 0.0));

                continue;
            }

            foreach ($receipt->lines as $line) {
                $key = (int) $line->fee_demand_id ?: 'line-'.$line->id;

                $groups[$key] ??= [
                    // The bill line, for its own print (fees.instalment.print).
                    'demand_id' => $line->fee_demand_id ? (int) $line->fee_demand_id : null,
                    'what' => $names[$line->id] ?? (string) $line->head_name,
                    'due' => $line->demand?->due_date ?? $line->due_date,
                    'paid' => 0.0,
                    'fine' => 0.0,
                    'rows' => [],
                ];
                $groups[$key]['rows'][] = ['receipt' => $receipt, 'line_id' => (int) $line->id, 'amount' => (float) $line->principal_amount, 'fine' => (float) $line->fine_amount];

                if ($counted) {
                    $groups[$key]['paid'] = Money::paise($groups[$key]['paid'] + (float) $line->principal_amount + (float) $line->fine_amount);
                    $groups[$key]['fine'] = Money::paise($groups[$key]['fine'] + (float) $line->fine_amount);
                }
            }
        }

        $groups = array_values($groups);
        usort($groups, fn (array $a, array $b) => [$a['due']?->format('Y-m-d') ?? '9999', $a['what']] <=> [$b['due']?->format('Y-m-d') ?? '9999', $b['what']]);

        if ($advance['rows'] !== []) {
            $groups[] = $advance;
        }

        return $groups;
    }

    /**
     * Each receipt line's fee, named as the printed receipt names it:
     * "Tuition — Instalment 2", a month of a quarter paid monthly, or the
     * previous year line.
     *
     * @param  Collection<int, FeeReceipt>  $receipts
     * @return array<int, string> receipt line id => name
     */
    public function names($receipts): array
    {
        $demandIds = $receipts->flatMap(fn (FeeReceipt $r) => $r->lines->pluck('fee_demand_id'))->filter()->map(fn ($id) => (int) $id)->all();
        $years = FeePreviousYearDue::query()->whereIn('fee_demand_id', $demandIds)->pluck('for_year', 'fee_demand_id');
        $out = [];

        foreach ($receipts as $receipt) {
            foreach ($receipt->lines as $line) {
                $out[$line->id] = match (true) {
                    isset($years[$line->fee_demand_id]) => PreviousYearDuesService::label((string) $years[$line->fee_demand_id]),
                    // A fee charged once is named by its plan ("One time"), never
                    // "Instalment 1" - known by its plan instalment's id, not by name.
                    (bool) $line->demand?->isSplitPart(), (bool) $line->demand?->isOneTimeFee() => $line->head_name.' — '.$line->demand->instalmentLabel(),
                    (bool) $line->instalment_seq => $line->head_name.' — '.__('Instalment :n', ['n' => $line->instalment_seq]),
                    default => (string) $line->head_name,
                };
            }
        }

        return $out;
    }
}
