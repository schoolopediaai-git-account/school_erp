<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;

/**
 * "Start like most schools" on the class fee chart: a school with no fee
 * heads and no instalment plans gets, in one step, what most Indian schools
 * charge - Tuition Fee in four quarters and Admission Fee once, for new
 * admissions only - so the chart has columns to type into.
 *
 *   - plan "Quarterly": April-June, July-Sept, Oct-Dec, Jan-Mar, due on the
 *     10th of each quarter's first month (the session's first month and on);
 *   - plan "One time": one instalment, due on the day the session starts;
 *   - head "Tuition Fee": Tuition kind, Quarterly, every student;
 *   - head "Admission Fee": Admission kind, One time, charged once, new
 *     admissions only.
 *
 * Everything goes through FeeStructureService (the plans through
 * FeePlanDatesService::makePlan, the same "+ Fee head" uses); the kinds and who pays come from the school's own lists
 * (ADR-017). It runs only on an empty setup, so a second press makes nothing.
 */
class FeeQuickStartService
{
    public function __construct(
        private readonly FeeStructureService $fees,
        private readonly LookupCatalogue $lookups,
        private readonly FeeAssignmentService $assignments,
        private readonly ActivityLogger $activity,
        private readonly FeePlanDatesService $plans,
    ) {}

    /** Is the setup empty enough to start from: no fee head the school charges, no plan? */
    public function available(): bool
    {
        return ! FeeHead::query()->chargeable()->where('is_active', true)->exists()
            && ! FeePlan::query()->where('is_active', true)->exists();
    }

    /**
     * Make the two plans and two heads.
     *
     * @return array{plans: list<string>, heads: list<string>}
     */
    public function start(AcademicSession $session): array
    {
        $this->assignments->refuseIfClosed($session);

        return DB::transaction(function () use ($session) {
            // Two presses at once: the second waits, then finds the plans.
            FeePlan::query()->lockForUpdate()->get(['id']);

            if (! $this->available()) {
                throw new DomainRefusal(__('Fee heads or instalment plans are already set up. Change them on the class fee chart.'));
            }

            $quarterly = $this->plans->makePlan($session, FeePlan::QUARTERLY);
            $once = $this->plans->makePlan($session, FeePlan::ONE_TIME);

            $tuition = $this->fees->saveHead([
                'code' => FeeHead::codeFor('Tuition Fee'),
                'name' => 'Tuition Fee',
                'kind_code' => 'TUITION',
                'applies_to_code' => $this->lookups->firstMappedTo('fee_applies_to', FeeHead::FOR_EVERYONE),
                'fee_plan_id' => $quarterly->id,
                'charge_once' => false,
                'sort_order' => 20,
            ]);

            $admission = $this->fees->saveHead([
                'code' => FeeHead::codeFor('Admission Fee'),
                'name' => 'Admission Fee',
                'kind_code' => 'ADMISSION',
                'applies_to_code' => $this->lookups->firstMappedTo('fee_applies_to', FeeHead::FOR_NEW_ADMISSIONS),
                'fee_plan_id' => $once->id,
                'charge_once' => true,
                // First on the chart, as on a school's paper chart.
                'sort_order' => 10,
            ]);

            $this->activity->log(
                'fee.quick_start',
                sprintf('Started the fee setup for %s: plans %s and %s, heads %s and %s', $session->name, $quarterly->name, $once->name, $tuition->name, $admission->name),
            );

            return [
                'plans' => [(string) $quarterly->name, (string) $once->name],
                'heads' => [(string) $tuition->name, (string) $admission->name],
            ];
        });
    }
}
