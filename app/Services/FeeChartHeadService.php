<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeChart;
use App\Models\FeeHead;
use Illuminate\Support\Facades\DB;

/**
 * The × on a fee head's column of the class fee chart (owner, 2026-11-09:
 * "plus sign ke badle remove ka X sign do, to easy fees head remove kar sake
 * user as per fees chart ke hisab se").
 *
 * It takes the head off THIS chart only:
 *
 *   1. every class of the chart stops paying it - the same as typing 0 in
 *      each of its boxes and saving (FeeSheetService::checkGrid + apply), so
 *      students already billed keep their bill;
 *   2. then it comes off this chart (its fee_chart_heads row) and stays on
 *      its other charts; on no chart left, it is removed as the head
 *      drawer's Delete does (retired instead once used).
 */
class FeeChartHeadService
{
    /** The head was removed (or retired) - it had no other chart. */
    public const REMOVED = 'removed';

    /** The head now shows on one other chart only. */
    public const MOVED = 'moved';

    /** An every-chart head now left off this chart; the other charts keep it. */
    public const HIDDEN = 'hidden';

    /** Only this chart's amounts went; the head shows where it did (it was here only because classes paid it). */
    public const CLEARED = 'cleared';

    public function __construct(
        private readonly FeeChartService $charts,
        private readonly FeeSheetService $sheets,
        private readonly FeeStructureService $fees,
    ) {}

    /**
     * Take the head off the chart. Returns what happened and, when it moved,
     * the chart it now shows on.
     *
     * @return array{outcome: string, chart: ?FeeChart}
     */
    public function removeFromChart(FeeHead $head, FeeChart $chart, AcademicSession $session): array
    {
        if ($session->isClosed()) {
            throw new DomainRefusal('This session is closed, so its fees cannot change.');
        }

        return DB::transaction(function () use ($head, $chart, $session) {
            $head = FeeHead::query()->lockForUpdate()->findOrFail($head->id);

            if (! in_array((int) $head->id, $this->charts->headIdsFor($chart), true)) {
                throw new DomainRefusal(sprintf('%s is no longer on "%s". Reload the page.', $head->name, $chart->name));
            }

            $this->clearAmounts($head, $chart, $session);

            // Off this chart (fee_chart_heads); on no chart left, it is removed
            // as the drawer's Delete does (retired instead once billed).
            $this->charts->hideHead($head, $chart);

            if ($this->charts->linkedChartIds($head->refresh()) === []) {
                $this->fees->removeHead($head);

                return ['outcome' => self::REMOVED, 'chart' => null];
            }

            return ['outcome' => self::HIDDEN, 'chart' => null];
        });
    }

    /** Every class of the chart: 0 in each of the head's boxes, saved the chart's way. */
    private function clearAmounts(FeeHead $head, FeeChart $chart, AcademicSession $session): void
    {
        $sheet = $this->sheets->chart($session, $chart);
        $keys = collect($sheet['columns'])->where('head_id', (int) $head->id)->pluck('key')->all();
        $grid = [];

        foreach ($sheet['rows'] as $row) {
            $values = $row['values'];
            $paid = false;

            foreach ($keys as $key) {
                if ((float) ($values[$key] ?? 0) > 0) {
                    $paid = true;
                }

                $values[$key] = 0;
            }

            if ($paid) {
                $grid[(int) $row['class_id']] = $values;
            }
        }

        if ($grid === []) {
            return;
        }

        $result = $this->sheets->checkGrid($grid, $session, $chart);

        if ($result['errors'] !== []) {
            throw new DomainRefusal($result['errors'][0]['message'].' '.($result['errors'][0]['fix'] ?? ''));
        }

        $this->sheets->apply((array) $result['preview'], $session, $chart);
    }
}
