<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeChart;
use App\Models\FeeChartHead;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeGroupHead;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptLine;
use App\Models\FeeStructure;
use App\Models\FeeStructureLine;
use App\Models\FeeStructureScope;
use App\Models\FeeStructureVersion;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The fee price list (M08-02) - heads, plans, structures and their dated
 * versions. Designed in docs/design/fees-module.md.
 *
 * Nothing here moves money. It answers one question: **what does this student
 * owe, and on which days**. Raising the charges, taking the payment and
 * keeping the ledger are M08-03 onward, and they read the schedule this
 * service produces.
 *
 * Two rules run through all of it:
 *
 *   - **A version somebody has been billed on is never edited.** `lock()` is
 *     called the first time a demand is raised; after that an increase is a
 *     new version. This is ADR-011, and it is the whole reason last year's
 *     receipt regenerates to the same rupee.
 *   - **The most specific scope wins.** "Class V" and "Class V, EWS" coexist;
 *     a student in Class V who is EWS gets the second. Two scopes equally
 *     specific on the same student is a setup mistake, and it is refused out
 *     loud rather than resolved by whichever row was inserted first.
 */
class FeeStructureService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
    ) {}

    // ---------------------------------------------------------------- heads

    /**
     * Create or rename a head. The code is how everything else names it.
     *
     * `fee_chart_id` (optional): the fee chart it is on (fee_chart_heads,
     * FeeChartService), null for every chart there is now - refused when a
     * class on another chart is priced on it (FeeChartService::refuseHeadChart).
     * Left out, a saved head keeps its charts and a new one goes on every
     * chart there is (a head for picked students on none). The drawer then
     * sets the charts ticked on it (FeeChartService::setHeadCharts).
     */
    public function saveHead(array $data, ?FeeHead $head = null): FeeHead
    {
        $kindCode = $data['kind_code'] ?? 'OTHER';

        // Membership first: the catalogue throws on an unknown code, and an
        // unknown code here is a caller's mistake, not a bug.
        if (! in_array($kindCode, $this->lookups->codes('fee_head_kind'), true)) {
            throw DomainRefusal::forField('kind_code', __('There is no fee head kind called ":kind".', ['kind' => $kindCode]));
        }

        // Who pays it, from the kind: an admission fee is for new admissions
        // and everything else is for everybody - the answer in every school.
        // Fee setup no longer asks, so a saved head follows its kind too.
        $appliesTo = $data['applies_to_code'] ?? null;

        // Fee setup asks again (owner, 2026-10-13): a saved head whose kind
        // is not changing keeps the answer it was given.
        if (($appliesTo === null || $appliesTo === '') && $head !== null && $head->kind_code === $kindCode) {
            $appliesTo = $head->applies_to_code;
        }

        if ($appliesTo === null || $appliesTo === '') {
            $appliesTo = $this->lookups->firstMappedTo(
                'fee_applies_to',
                $this->lookups->mapsTo('fee_head_kind', $kindCode) === 'ADMISSION' ? FeeHead::FOR_NEW_ADMISSIONS : FeeHead::FOR_EVERYONE,
            );
        }

        if (! in_array($appliesTo, $this->lookups->codes('fee_applies_to'), true)) {
            throw DomainRefusal::forField('applies_to_code', __('There is no ":applies_to" in the list of who a fee is for.', ['applies_to' => $appliesTo]));
        }

        $attributes = [
            'code' => strtoupper(trim($data['code'])),
            // One space between words: the fee sheet import matches by name.
            'name' => preg_replace('/\s+/u', ' ', trim((string) $data['name'])) ?? '',
            'kind_id' => $this->lookups->id('fee_head_kind', $kindCode),
            'applies_to_code' => $appliesTo,
            // Left out, a saved head keeps the amount it has.
            'amount' => array_key_exists('amount', $data) ? $this->headAmount($data['amount'], trim($data['name'])) : $head?->amount,
            // The plan it falls due on - a charge-once head too, whose charge
            // falls on that plan's first instalment. Left out, it keeps its own.
            'fee_plan_id' => array_key_exists('fee_plan_id', $data) ? $this->headPlan($data['fee_plan_id']) : $head?->fee_plan_id,
            'is_refundable' => (bool) ($data['is_refundable'] ?? false),
            'charge_once' => (bool) ($data['charge_once'] ?? false),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        // For one board's students only (owner, 2026-12-08); '' = every
        // board. Left out, a saved head keeps its own.
        if (array_key_exists('board_code', $data)) {
            $board = trim((string) $data['board_code']);

            if ($board !== '' && ! in_array($board, $this->lookups->codes('board'), true)) {
                throw DomainRefusal::forField('board_code', __('There is no board called ":board".', ['board' => $board]));
            }

            $attributes['board_code'] = $board === '' ? null : $board;
        }

        if ($attributes['code'] === '') {
            throw DomainRefusal::forField('code', __('Give the fee head a name with letters or numbers in it.'));
        }

        // Another head on the list with this code, or with this name under
        // another code ("Tuition fee" beside the suggested TUITION): say
        // which, and how to go on.
        $others = FeeHead::query()->when($head, fn ($q) => $q->whereKeyNot($head->id));

        // The name is compared without case or extra spaces - "tuition  fee"
        // is "Tuition Fee" - in PHP, since a name saved before may carry
        // spaces SQL would not see past. A school has a few dozen heads.
        $wanted = FeeHead::matchName($attributes['name']);
        $clash = (clone $others)->where('is_active', true)
            ->get()
            ->first(fn (FeeHead $other) => $other->code === $attributes['code'] || FeeHead::matchName((string) $other->name) === $wanted);

        if ($clash !== null) {
            throw DomainRefusal::forField('code', __(
                '“:clash” is already on the list, with the short code :code. Change its amount in the list above, or give this head a different name - add the class or the year, e.g. “:name 2026”.',
                [
                    'clash' => $clash->name,
                    'code' => $clash->code,
                    'name' => $attributes['name'],
                ],
            ));
        }

        // Billed on, a head keeps its plan (owner, 2026-10-13): moving it
        // would re-split instalments parents hold receipts against. The name
        // can still change - receipts read it from the head.
        if ($head !== null && (int) $head->fee_plan_id !== (int) $attributes['fee_plan_id'] && $head->fee_plan_id !== null && $head->isBilled()) {
            throw DomainRefusal::forField('fee_plan_id', __(
                'Students have already been billed for :head, so its instalment plan cannot change. Its name can. To charge it on other dates, add a new fee head.',
                [
                    'head' => $head->name,
                ],
            ));
        }

        // Taken off the list but kept for fees billed on it: bring it back
        // with these answers rather than make a second one.
        $head ??= (clone $others)->where('code', $attributes['code'])->first();

        // Chosen students only is never given by class (owner, 2026-10-13):
        // a head inside a group linked to classes has to leave it first.
        if ($head !== null && $this->lookups->mapsTo('fee_applies_to', $appliesTo) === FeeHead::FOR_CHOSEN && ! $head->isForChosen()) {
            $this->refuseIfClassGiven($head);
        }

        // The fee chart it is drawn on (FeeChartService, 2026-10-31): null =
        // every chart. Left out, a saved head keeps its own. Moved onto one
        // chart only while no class on another chart is priced on it.
        if (array_key_exists('fee_chart_id', $data)) {
            $chart = $this->headChart($data['fee_chart_id']);

            if ($head !== null && (int) ($head->fee_chart_id ?? 0) !== (int) ($chart?->id ?? 0)) {
                app(FeeChartService::class)->refuseHeadChart($head, $chart);
            }

            $attributes['fee_chart_id'] = $chart?->id;
        }

        $saved = $head !== null ? tap($head)->update($attributes)->refresh() : FeeHead::create($attributes);

        // Its charts, by foreign key (owner, 2026-11-18): named, that chart;
        // a new head with none named, every chart there is now.
        if (! $saved->isForChosen() && $saved->system_key === null) {
            if (array_key_exists('fee_chart_id', $data)) {
                app(FeeChartService::class)->setHeadChart($saved, $this->headChart($data['fee_chart_id']));
            } elseif ($head === null && FeeChart::query()->exists() && app(FeeChartService::class)->linkedChartIds($saved) === []) {
                // With no chart yet, the first one made takes every head (FeeChartService::charts).
                app(FeeChartService::class)->setHeadChart($saved, null);
            }

            $saved->refresh();
        }

        return $saved;
    }

    /** The fee chart a head is to be drawn on, by id; null = every chart. */
    private function headChart(mixed $id): ?FeeChart
    {
        if ($id === null || $id === '' || $id === 0 || $id === '0') {
            return null;
        }

        $chart = filter_var($id, FILTER_VALIDATE_INT) === false ? null : FeeChart::query()->find((int) $id);

        if ($chart === null) {
            throw DomainRefusal::forField('fee_chart_id', __('That fee chart is no longer there. Reload the page.'));
        }

        return $chart;
    }

    /**
     * Take a head off the list (Fee setup, the head's Remove).
     *
     * It comes out of every fee group first, and off those groups' students
     * who paid nothing on it (FeeGroupService::spreadHeadChange); students who
     * paid on it keep that bill exactly as it is. Then it is deleted when nothing
     * was ever priced or billed on it, and retired otherwise - kept, out of
     * every list, so the price lists and bills that name it still resolve
     * (the rule the lookups follow, ADR-017).
     *
     * @return bool true when deleted, false when retired
     */
    public function removeHead(FeeHead $head): bool
    {
        return DB::transaction(function () use ($head) {
            $head = FeeHead::query()->lockForUpdate()->findOrFail($head->id);

            $groupIds = FeeGroupHead::query()->where('fee_head_id', $head->id)->pluck('fee_group_id')->all();
            FeeGroupHead::query()->where('fee_head_id', $head->id)->delete();
            // Off every chart too.
            FeeChartHead::query()->where('fee_head_id', $head->id)->delete();

            // Its groups' students who paid nothing on it lose it too (owner, 2026-11-18).
            foreach (FeeGroup::query()->whereIn('id', $groupIds ?: [0])->where('is_active', true)->get() as $group) {
                app(FeeGroupService::class)->spreadHeadChange($group, (int) $head->id, FeeGroupService::CHANGE_REMOVE);
            }

            if ($head->lines()->exists() || $head->isBilled()) {
                $head->update(['is_active' => false]);

                return false;
            }

            $head->delete();

            return true;
        });
    }

    /**
     * Refuse making a head "Assign to students" (chosen students only) while a fee group linked to
     * classes holds it - that group would give it to the whole class.
     */
    private function refuseIfClassGiven(FeeHead $head): void
    {
        $group = FeeGroup::query()
            ->active()
            ->whereHas('heads', fn ($q) => $q->where('fee_heads.id', $head->id))
            ->whereHas('classes')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->first();

        if ($group !== null) {
            throw DomainRefusal::forField('applies_to_code', __(
                ':head is in the fee group ":group", which is given by class. Take :head out of that group first (type 0 for it on the class fee chart and save), then choose "Assign to students".',
                [
                    'head' => $head->name,
                    'group' => $group->name,
                ],
            ));
        }
    }

    // ---------------------------------------------------------------- plans

    /** A plan is a cycle. How many instalments that makes is the cycle's job. */
    public function savePlan(array $data, ?FeePlan $plan = null): FeePlan
    {
        $cycle = strtoupper($data['cycle']);

        if ($cycle !== FeePlan::CUSTOM && ! isset(FeePlan::COUNTS[$cycle])) {
            throw DomainRefusal::forField('cycle', "\"{$cycle}\" is not a cycle this system knows.");
        }

        $count = $cycle === FeePlan::CUSTOM
            ? (int) ($data['instalment_count'] ?? 0)
            : FeePlan::COUNTS[$cycle];

        if ($count < 1 || $count > 24) {
            throw DomainRefusal::forField('instalment_count', __('A plan has between 1 and 24 instalments.'));
        }

        $attributes = [
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'cycle' => $cycle,
            'instalment_count' => $count,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        if ($plan) {
            $this->refuseIfPaid($plan);

            if ($plan->cycle !== $cycle && $this->planIsInUse($plan)) {
                throw DomainRefusal::forField(
                    'cycle',
                    __('Students have already been billed on this plan, so its cycle cannot change. Make a new plan instead.'),
                );
            }

            $plan->update($attributes);

            return $plan->refresh();
        }

        return FeePlan::create($attributes);
    }

    /**
     * Lay the plan's due dates across a session, starting from one date.
     *
     * The school gives a first due date and the rest follow the cycle; every
     * date stays editable afterwards, because a school that moves the third
     * quarter for the board exams should not have to rebuild its plan.
     *
     * @param  array<int, string>  $names  seq => name, to override the defaults
     * @return Collection<int, FeePlanInstalment>
     */
    public function generateInstalments(
        FeePlan $plan,
        AcademicSession $session,
        Carbon|string $firstDueOn,
        int $graceDays = 0,
        array $names = [],
    ): Collection {
        if ($this->planIsInUse($plan)) {
            throw new DomainRefusal(
                __('Students have already been billed on this plan, so its dates cannot be regenerated. Edit a single due date instead.'),
            );
        }

        $first = Carbon::parse($firstDueOn)->startOfDay();
        $step = $plan->monthStep();

        $this->refuseIfPaid($plan);

        return DB::transaction(function () use ($plan, $session, $first, $step, $graceDays, $names) {
            FeePlanInstalment::where('fee_plan_id', $plan->id)
                ->where('academic_session_id', $session->id)
                ->delete();

            $made = collect();

            for ($seq = 1; $seq <= $plan->instalment_count; $seq++) {
                // addMonthsNoOverflow: a 31st due date must not walk into the
                // next month when it lands on a 30-day one.
                $due = $step === null
                    ? $first->copy()
                    : $first->copy()->addMonthsNoOverflow($step * ($seq - 1));

                $made->push(FeePlanInstalment::create([
                    'school_id' => $plan->school_id,
                    'academic_session_id' => $session->id,
                    'fee_plan_id' => $plan->id,
                    'seq' => $seq,
                    'name' => $names[$seq] ?? $this->instalmentName($plan, $seq, $due),
                    'due_date' => $due->toDateString(),
                    'grace_days' => $graceDays,
                ]));
            }

            return $made;
        });
    }

    /**
     * Lay out a billed plan's instalments in one session again, from the
     * instalment drawer's rows (owner, 2026-10-15): renamed, moved, and one
     * added or taken out. generateInstalments refuses a billed plan, because
     * it deletes every row; this one keeps them.
     *
     *   - a row whose seq is still wanted is **updated in place** - its id
     *     stays, so every bill line pointing at it still does
     *   - a row past the new count is deleted. fee_demands.fee_plan_instalment_id
     *     is nullOnDelete, and a cancelled bill line keeps its own seq, due
     *     date and amount, so nothing it printed is lost. A line still
     *     standing on it is refused: the caller cancels those first
     *     (FeePlanDatesService::saveInstalments)
     *   - a new seq gets a new row
     *
     * The plan's count follows the rows, and so does its cycle (Custom when
     * the count no longer fits). savePlan refuses a cycle change on a billed
     * plan; this is the one path that makes it, with every bill on the plan
     * worked out again by the caller in the same transaction. Locked while a
     * receipt on the plan stands, like every other change.
     *
     * @param  list<array{name: string, due_date: string, grace_days: int}>  $rows
     */
    public function relayInstalments(FeePlan $plan, AcademicSession $session, array $rows, string $cycle): FeePlan
    {
        $this->refuseIfPaid($plan);

        $count = count($rows);

        if ($count < 1 || $count > 24) {
            throw DomainRefusal::forField('rows', __('A plan has between 1 and 24 instalments.'));
        }

        if ($cycle !== FeePlan::CUSTOM && ! isset(FeePlan::COUNTS[$cycle])) {
            throw DomainRefusal::forField('cycle', "\"{$cycle}\" is not a cycle this system knows.");
        }

        return DB::transaction(function () use ($plan, $session, $rows, $count, $cycle) {
            $current = FeePlanInstalment::query()
                ->where('fee_plan_id', $plan->id)
                ->where('academic_session_id', $session->id)
                ->get()
                ->keyBy('seq');

            foreach ($current as $seq => $instalment) {
                if ((int) $seq <= $count) {
                    continue;
                }

                $standing = FeeDemand::query()
                    ->where('fee_plan_instalment_id', $instalment->id)
                    ->where('status', '!=', FeeDemand::CANCELLED)
                    ->exists();

                if ($standing) {
                    throw new DomainRefusal(__('Students are still billed on :instalment, so it cannot be taken out.', ['instalment' => $instalment->name]));
                }

                $instalment->delete();
            }

            foreach (array_values($rows) as $i => $row) {
                $seq = $i + 1;
                $attributes = [
                    'name' => $row['name'],
                    'due_date' => Carbon::parse($row['due_date'])->toDateString(),
                    'grace_days' => (int) $row['grace_days'],
                ];

                $instalment = $current->get($seq);

                if ($instalment !== null) {
                    $instalment->update($attributes);

                    continue;
                }

                FeePlanInstalment::create([
                    'school_id' => $plan->school_id,
                    'academic_session_id' => $session->id,
                    'fee_plan_id' => $plan->id,
                    'seq' => $seq,
                    ...$attributes,
                ]);
            }

            if ((int) $plan->instalment_count !== $count || $plan->cycle !== $cycle) {
                $plan->update(['instalment_count' => $count, 'cycle' => $cycle]);
            }

            return $plan->refresh();
        });
    }

    /** Move one due date without touching the rest. */
    public function moveInstalment(FeePlanInstalment $instalment, Carbon|string $dueOn, ?int $graceDays = null): FeePlanInstalment
    {
        $this->refuseIfPaid($instalment->plan);

        $instalment->update([
            'due_date' => Carbon::parse($dueOn)->toDateString(),
            'grace_days' => $graceDays ?? $instalment->grace_days,
        ]);

        return $instalment->refresh();
    }

    // ----------------------------------------------------------- structures

    public function saveStructure(array $data, ?FeeStructure $structure = null): FeeStructure
    {
        $attributes = [
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'fee_plan_id' => (int) $data['fee_plan_id'],
            // An add-on is never matched by class or category - it is given to
            // a student by hand. The bus fee is the obvious one.
            'is_addon' => (bool) ($data['is_addon'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        // Where it came from is said once, when it is made; an edit that does
        // not mention it leaves it alone.
        if (isset($data['origin'])) {
            if (! in_array($data['origin'], [FeeStructure::ORIGIN_SETUP, FeeStructure::ORIGIN_HEAD], true)) {
                throw DomainRefusal::forField('origin', "\"{$data['origin']}\" is not where a fee structure can come from.");
            }

            $attributes['origin'] = $data['origin'];
        }

        if ($structure) {
            if ($structure->fee_plan_id !== $attributes['fee_plan_id'] && $structure->versions()->whereNotNull('locked_at')->exists()) {
                throw DomainRefusal::forField(
                    'fee_plan_id',
                    __('Students have already been billed on this structure, so its plan cannot change.'),
                );
            }

            $structure->update($attributes);

            return $structure->refresh();
        }

        return FeeStructure::create($attributes);
    }

    /**
     * Start a draft of the price list, effective from a date.
     *
     * A draft charges nobody. It is the thing the setup wizard fills in and
     * the thing "copy last year + 8%" produces, and it can be thrown away
     * until somebody publishes it.
     */
    public function draftVersion(
        FeeStructure $structure,
        Carbon|string $effectiveFrom,
        ?AcademicSession $session = null,
        ?string $note = null,
    ): FeeStructureVersion {
        $session ??= $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session before drafting a fee structure.'));
        }

        $from = Carbon::parse($effectiveFrom)->toDateString();

        if (FeeStructureVersion::where('fee_structure_id', $structure->id)->where('effective_from', $from)->exists()) {
            throw DomainRefusal::forField('effective_from', __('This structure already has a version effective :from.', ['from' => $from]));
        }

        return FeeStructureVersion::create([
            'school_id' => $structure->school_id,
            'fee_structure_id' => $structure->id,
            'academic_session_id' => $session->id,
            'effective_from' => $from,
            'note' => $note,
            'created_by' => auth()->id(),
        ]);
    }

    /**
     * Replace the version's amounts.
     *
     * Each row is `['head_code' => 'TUITION', 'amount' => 45496]` for a yearly
     * amount that splits across the plan, or the same with
     * `'instalment_seq' => 1` for a head charged on one instalment only.
     *
     * @param  list<array{head_code?: string, fee_head_id?: int, amount: numeric, instalment_seq?: int|null}>  $lines
     */
    public function setLines(FeeStructureVersion $version, array $lines): FeeStructureVersion
    {
        $this->assertEditable($version);

        $plan = $version->structure->plan;
        $heads = FeeHead::where('school_id', $version->school_id)->get();

        $rows = [];

        foreach ($lines as $line) {
            $head = isset($line['fee_head_id'])
                ? $heads->firstWhere('id', (int) $line['fee_head_id'])
                : $heads->firstWhere('code', strtoupper((string) ($line['head_code'] ?? '')));

            if ($head === null) {
                throw DomainRefusal::forField('head_code', __('That fee head does not exist in this school.'));
            }

            $amount = round((float) $line['amount'], 2);

            if ($amount < 0) {
                throw DomainRefusal::forField('amount', __('A fee cannot be negative. Use a concession to reduce :head.', ['head' => $head->name]));
            }

            $seq = $line['instalment_seq'] ?? null;

            if ($seq !== null && ((int) $seq < 1 || (int) $seq > $plan->instalment_count)) {
                throw DomainRefusal::forField(
                    'instalment_seq',
                    "{$plan->name} has {$plan->instalment_count} instalments, so there is no instalment {$seq}.",
                );
            }

            $rows[] = [
                'school_id' => $version->school_id,
                'fee_structure_version_id' => $version->id,
                'fee_head_id' => $head->id,
                'instalment_seq' => $seq === null ? null : (int) $seq,
                'amount' => $amount,
            ];
        }

        DB::transaction(function () use ($version, $rows) {
            $version->lines()->delete();

            foreach ($rows as $row) {
                FeeStructureLine::create($row);
            }
        });

        return $version->load('lines');
    }

    /**
     * Replace who the version applies to.
     *
     * Each row is `['school_class_id' => 3, 'category_id' => null]`; null on
     * any side means "any", and all null is the school's catch-all. A stream
     * narrows a class the way a category does - "Class XI, Science".
     *
     * @param  list<array{school_class_id?: int|null, category_id?: int|null, category_code?: string|null, stream_id?: int|null, stream_code?: string|null}>  $scopes
     */
    public function setScopes(FeeStructureVersion $version, array $scopes): FeeStructureVersion
    {
        $this->assertEditable($version);

        $rows = [];

        foreach ($scopes as $scope) {
            $classId = $scope['school_class_id'] ?? null;
            $categoryId = $scope['category_id'] ?? null;

            if ($categoryId === null && ! empty($scope['category_code'])) {
                if (! in_array($scope['category_code'], $this->lookups->codes('category'), true)) {
                    throw DomainRefusal::forField('category_code', __('There is no category called ":category".', ['category' => $scope['category_code']]));
                }

                $categoryId = $this->lookups->id('category', $scope['category_code']);
            }

            $streamId = $scope['stream_id'] ?? null;

            if ($streamId === null && ! empty($scope['stream_code'])) {
                if (! in_array($scope['stream_code'], $this->lookups->codes('stream'), true)) {
                    throw DomainRefusal::forField('stream_code', __('There is no stream called ":stream".', ['stream' => $scope['stream_code']]));
                }

                $streamId = $this->lookups->id('stream', $scope['stream_code']);
            }

            $classId = $classId === null ? null : (int) $classId;
            $categoryId = $categoryId === null ? null : (int) $categoryId;
            $streamId = $streamId === null ? null : (int) $streamId;

            $rows[] = [
                'school_id' => $version->school_id,
                'fee_structure_version_id' => $version->id,
                'school_class_id' => $classId,
                'stream_id' => $streamId,
                'category_id' => $categoryId,
                'specificity' => FeeStructureScope::specificityOf($classId, $categoryId, $streamId),
            ];
        }

        DB::transaction(function () use ($version, $rows) {
            $version->scopes()->delete();

            foreach ($rows as $row) {
                FeeStructureScope::create($row);
            }
        });

        return $version->load('scopes');
    }

    /**
     * Publish the draft. From here it can be resolved and billed on.
     *
     * Publishing is deliberately the only irreversible-feeling step in setup:
     * before it nothing is charged, after it the school has told its parents
     * a number.
     */
    public function publish(FeeStructureVersion $version): FeeStructureVersion
    {
        if (! $version->isDraft()) {
            return $version;
        }

        if ($version->lines()->count() === 0) {
            throw new DomainRefusal(__('This version has no amounts on it yet, so there is nothing to publish.'));
        }

        // An add-on has no scope on purpose; everything else without one is a
        // price list nobody can reach, which is the mistake this catches.
        if ($version->scopes()->count() === 0 && ! $version->structure->is_addon) {
            throw new DomainRefusal(__('Say which classes this applies to before publishing it.'));
        }

        $version->update([
            'published_at' => now(),
            'published_by' => auth()->id(),
        ]);

        return $version->refresh();
    }

    /** Throw a draft away. A published version is never deleted. */
    public function discardDraft(FeeStructureVersion $version): void
    {
        if (! $version->isDraft()) {
            throw new DomainRefusal(__('This version has been published. Supersede it with a new version instead of deleting it.'));
        }

        $version->delete();
    }

    /**
     * Close a version to editing, because a demand has been raised on it.
     *
     * Called by M08-03 the first time it bills anybody. Idempotent: the lock
     * keeps the moment it was first set, because that is the fact.
     */
    public function lock(FeeStructureVersion $version): FeeStructureVersion
    {
        if (! $version->isLocked()) {
            $version->update(['locked_at' => now()]);
        }

        return $version;
    }

    /**
     * Build and publish a whole setup in one go - what the wizard's last step
     * calls (M08-22).
     *
     * One group becomes one structure: a name, the classes it covers, an
     * optional stream and category, and an amount per head. A head marked
     * `charge_once` lands on the first instalment; the rest spread across the
     * plan.
     *
     * A group that came from a live structure carries its `structure_id`, and
     * publishing adds a version to **that** structure - renaming "Junior" to
     * "Primary" must not leave the old one live beside the new, both claiming
     * Class III. With `$retireTheRest`, a structure that was live in this
     * session and is not in the set any more (merged into its neighbour on the
     * ladder, say) is retired, for the same reason: two price lists covering
     * one class is a student the billing refuses to price. Retired, never
     * deleted - what was billed on it stays billed on it.
     *
     * All of it in one transaction. A school that loses its connection half
     * way through a setup should find nothing published, not three classes
     * priced and four not.
     *
     * @param  list<array{code: string, name: string, class_ids: list<int>, category_code?: string|null, stream_code?: string|null, structure_id?: int|null, amounts: array<int, numeric>}>  $groups
     * @return Collection<int, FeeStructureVersion>
     */
    public function publishSetup(
        FeePlan $plan,
        AcademicSession $session,
        array $groups,
        Carbon|string $effectiveFrom,
        bool $retireTheRest = false,
    ): Collection {
        $heads = FeeHead::whereIn('id', collect($groups)->flatMap(fn (array $g) => array_keys($g['amounts']))->unique())
            ->get()
            ->keyBy('id');

        return DB::transaction(function () use ($plan, $session, $groups, $effectiveFrom, $heads, $retireTheRest) {
            $published = collect();

            foreach ($groups as $group) {
                $lines = [];

                foreach ($group['amounts'] as $headId => $amount) {
                    if ((float) $amount <= 0) {
                        continue;
                    }

                    $head = $heads->get((int) $headId);

                    if ($head === null) {
                        throw DomainRefusal::forField('amounts', __('That fee head does not exist in this school.'));
                    }

                    $lines[] = [
                        'fee_head_id' => $head->id,
                        'amount' => $amount,
                        'instalment_seq' => $head->charge_once ? 1 : null,
                    ];
                }

                if ($lines === []) {
                    continue;
                }

                if ($group['class_ids'] === []) {
                    throw DomainRefusal::forField(
                        'class_ids',
                        "\"{$group['name']}\" has amounts on it but no classes. Say who pays them.",
                    );
                }

                $existing = ! empty($group['structure_id'])
                    ? FeeStructure::find($group['structure_id'])
                    : FeeStructure::where('code', strtoupper(trim($group['code'])))->first();

                $structure = $this->saveStructure([
                    // A structure keeps its code for life; a rename is a name.
                    'code' => $existing?->code ?? $group['code'],
                    'name' => $group['name'],
                    'fee_plan_id' => $plan->id,
                ], $existing);

                $version = $this->draftVersion($structure, $effectiveFrom, $session);

                $this->setLines($version, $lines);
                $this->setScopes($version, array_map(
                    fn (int $classId) => [
                        'school_class_id' => $classId,
                        'stream_code' => $group['stream_code'] ?? null,
                        'category_code' => $group['category_code'] ?? null,
                    ],
                    $group['class_ids'],
                ));

                $published->push($this->publish($version));
            }

            if ($published->isEmpty()) {
                throw new DomainRefusal(__('Nothing to publish - no group has an amount on it yet.'));
            }

            if ($retireTheRest) {
                FeeStructure::query()
                    ->where('is_active', true)
                    ->where('is_addon', false)
                    ->whereNotIn('id', $published->pluck('fee_structure_id'))
                    ->whereHas('versions', fn ($q) => $q->whereNotNull('published_at')->where('academic_session_id', $session->id))
                    ->get()
                    ->each(fn (FeeStructure $gone) => $gone->update(['is_active' => false]));
            }

            return $published;
        });
    }

    /** Has anybody been billed on a price list that uses this plan? */
    public function planIsBilled(FeePlan $plan): bool
    {
        return $this->planIsInUse($plan);
    }

    /**
     * The receipts that took money on this plan's instalments and still
     * stand - a cancelled receipt's payment has been reversed and no longer
     * counts. While there is one, the plan is locked (owner, 2026-10-03:
     * "jab tak paid fees ko cancel nehi hota hai with reason tab tak
     * instalment plan main kuch change nehi ho sakta").
     *
     * @return Collection<int, FeeReceipt>
     */
    public function receiptsOnPlan(FeePlan $plan): Collection
    {
        $demands = FeeDemand::query()
            ->whereIn('fee_plan_instalment_id', $plan->instalments()->select('id'))
            ->select('id');

        // Every receipt names the bill lines it paid. Cancelling one reverses
        // its payments and marks it cancelled, so only an issued one counts.
        return FeeReceipt::query()
            ->whereIn('id', FeeReceiptLine::query()->whereIn('fee_demand_id', $demands)->select('fee_receipt_id'))
            ->where('status', FeeReceipt::ISSUED)
            ->with('student')
            ->orderBy('id')
            ->get();
    }

    /** Has money been taken on this plan, and not given back by cancelling the receipt? */
    public function planHasPayments(FeePlan $plan): bool
    {
        return $this->receiptsOnPlan($plan)->isNotEmpty();
    }

    /** Refused while a receipt on the plan stands: say which, and how to unlock it. */
    private function refuseIfPaid(FeePlan $plan): void
    {
        $receipts = $this->receiptsOnPlan($plan);

        if ($receipts->isEmpty()) {
            return;
        }

        throw new DomainRefusal(__(
            'Fees have been collected on “:plan” (:receipts), so the plan is locked. To change it, cancel :which with a reason on the student\'s fee record first.',
            [
                'plan' => $plan->name,
                'receipts' => trans_choice('{1}receipt :list|[2,*]receipts :list', $receipts->count(), [
                    'list' => $receipts->take(5)->pluck('receipt_no')->implode(', ').($receipts->count() > 5 ? ' '.__('and :count more', ['count' => $receipts->count() - 5]) : ''),
                ]),
                'which' => $receipts->count() === 1 ? __('that receipt') : __('those receipts'),
            ],
        ));
    }

    // ------------------------------------------------------------- resolving

    /**
     * The version that prices this student on this day.
     *
     * Most specific scope wins; between two versions of the same structure the
     * later `effective_from` wins. Two different structures claiming the same
     * student with equal specificity is a setup mistake, and it is said so.
     */
    public function versionFor(
        ?int $classId,
        ?int $categoryId,
        Carbon|string|null $on = null,
        ?int $sessionId = null,
        ?int $streamId = null,
    ): ?FeeStructureVersion {
        $on = Carbon::parse($on ?? now())->toDateString();
        $sessionId ??= $this->context->sessionId();

        $live = FeeStructureVersion::query()
            ->published()
            ->where('academic_session_id', $sessionId)
            ->whereDate('effective_from', '<=', $on)
            ->whereHas('structure', fn ($q) => $q->where('is_active', true))
            ->with(['scopes', 'structure.plan'])
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get()
            // Of each structure's versions, only the one in force that day.
            ->unique('fee_structure_id');

        $matches = $live
            ->flatMap(fn (FeeStructureVersion $version) => $version->scopes
                ->filter(fn (FeeStructureScope $scope) => $scope->covers($classId, $categoryId, $streamId))
                ->map(fn (FeeStructureScope $scope) => ['scope' => $scope, 'version' => $version]))
            ->sortByDesc(fn (array $hit) => [
                $hit['scope']->specificity,
                $hit['version']->effective_from->timestamp,
            ])
            ->values();

        if ($matches->isEmpty()) {
            return null;
        }

        $best = $matches->first();
        $rival = $matches->skip(1)->first();

        if ($rival !== null
            && $rival['scope']->specificity === $best['scope']->specificity
            && $rival['version']->fee_structure_id !== $best['version']->fee_structure_id) {
            throw new DomainRefusal(__(
                'Two fee structures claim this student equally - ":first" and ":second". Narrow one of them before billing.',
                [
                    'first' => $best['version']->structure->name,
                    'second' => $rival['version']->structure->name,
                ],
            ));
        }

        return $best['version'];
    }

    /**
     * What a version charges, instalment by instalment.
     *
     * Yearly amounts are split across the plan's instalments in whole paise;
     * anything that will not divide is added to the **first** instalment, so
     * the school collects the odd rupee earliest and every later instalment is
     * a round, repeatable figure.
     *
     * > This split is a money rule and it is question 14 of the design's
     * > section 7. It is written here so that it is testable and in one place,
     * > not so that it is settled.
     *
     * @return array<int, array{instalment: FeePlanInstalment|null, seq: int, lines: list<array{head: FeeHead, amount: float, once: bool}>, total: float}>
     */
    public function scheduleFor(FeeStructureVersion $version, ?int $sessionId = null): array
    {
        $plan = $version->structure->plan;
        $sessionId ??= $version->academic_session_id;

        $instalments = FeePlanInstalment::where('fee_plan_id', $plan->id)
            ->where('academic_session_id', $sessionId)
            ->orderBy('seq')
            ->get()
            ->keyBy('seq');

        $schedule = [];

        for ($seq = 1; $seq <= $plan->instalment_count; $seq++) {
            $schedule[$seq] = [
                'seq' => $seq,
                'instalment' => $instalments->get($seq),
                'lines' => [],
                'total' => 0.0,
            ];
        }

        // A version not yet saved is a question - "what would this bill?" - and
        // its lines are the ones set on it in memory (HeadAssignmentService's
        // preview). A saved one is always read fresh from the table.
        $lines = $version->exists
            ? $version->lines()->with('head')->get()
            : $version->lines;

        foreach ($lines as $line) {
            if (! $line->isAnnual()) {
                // Pinned to one instalment: a once-a-year charge, owed by
                // whoever is on the roll that year - see raiseDemands.
                $this->addToSchedule($schedule, (int) $line->instalment_seq, $line->head, (float) $line->amount, once: true);

                continue;
            }

            foreach ($this->split((float) $line->amount, $plan->instalment_count) as $seq => $share) {
                $this->addToSchedule($schedule, $seq, $line->head, $share);
            }
        }

        return $schedule;
    }

    /** What the whole year comes to on this version. */
    public function annualTotal(FeeStructureVersion $version): float
    {
        return round(array_sum(array_column($this->scheduleFor($version), 'total')), 2);
    }

    // -------------------------------------------------------------- internal

    /**
     * A head's amount as typed - "12,000", "₹12000" - or null to clear it.
     * Above ₹0 and within what any school charges.
     */
    private function headAmount(mixed $typed, string $headName): ?float
    {
        if ($typed === null || (is_string($typed) && trim($typed) === '')) {
            return null;
        }

        $value = Money::parse($typed);

        if ($value === null) {
            throw DomainRefusal::forField('amount', __('Type the amount for :head in rupees.', ['head' => $headName]));
        }

        if ($value <= 0) {
            throw DomainRefusal::forField('amount', __('Type an amount above ₹0 for :head.', ['head' => $headName]));
        }

        if ($value > Money::MAX_FEE) {
            throw DomainRefusal::forField('amount', __(':amount for :head is more than any school fee. Check the amount.', ['amount' => Money::rupees($value), 'head' => $headName]));
        }

        return $value;
    }

    /**
     * The plan a head falls due on: an active plan of this school, or null to
     * leave it unchosen. The school scope on FeePlan keeps another school's
     * plan out.
     */
    private function headPlan(mixed $planId): ?int
    {
        if ($planId === null || $planId === '' || $planId === 0 || $planId === '0') {
            return null;
        }

        $plan = is_numeric($planId) ? FeePlan::query()->where('is_active', true)->find((int) $planId) : null;

        if ($plan === null) {
            throw DomainRefusal::forField('fee_plan_id', __('Pick one of the school\'s instalment plans.'));
        }

        return (int) $plan->id;
    }

    /**
     * Divide an amount into n whole-paise shares, the remainder on the first.
     *
     * @return array<int, float> seq => share
     */
    private function split(float $amount, int $parts): array
    {
        $paise = (int) round($amount * 100);
        $each = intdiv($paise, $parts);
        $remainder = $paise - ($each * $parts);

        $shares = [];

        for ($seq = 1; $seq <= $parts; $seq++) {
            $shares[$seq] = ($each + ($seq === 1 ? $remainder : 0)) / 100;
        }

        return $shares;
    }

    private function addToSchedule(array &$schedule, int $seq, FeeHead $head, float $amount, bool $once = false): void
    {
        $schedule[$seq]['lines'][] = ['head' => $head, 'amount' => $amount, 'once' => $once];
        $schedule[$seq]['total'] = round($schedule[$seq]['total'] + $amount, 2);
    }

    private function assertEditable(FeeStructureVersion $version): void
    {
        if ($version->isLocked()) {
            throw new DomainRefusal(
                __('Students have already been billed on this version, so it cannot change. Publish a new version from a later date instead.'),
            );
        }
    }

    /** Has anybody been billed on this plan yet? */
    private function planIsInUse(FeePlan $plan): bool
    {
        return FeeStructureVersion::whereNotNull('locked_at')
            ->whereHas('structure', fn ($q) => $q->where('fee_plan_id', $plan->id))
            ->exists();
    }

    private function instalmentName(FeePlan $plan, int $seq, Carbon $due): string
    {
        return match ($plan->cycle) {
            FeePlan::ONE_TIME => 'One-time',
            FeePlan::ANNUAL => 'Annual',
            FeePlan::TERMLY => "Term {$seq}",
            FeePlan::QUARTERLY => "Quarter {$seq}",
            FeePlan::MONTHLY => $due->format('F'),
            default => "Instalment {$seq}",
        };
    }
}
