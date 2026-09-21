<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\FeeStructure;
use App\Models\FeeStructureLine;
use App\Models\FeeStructureScope;
use App\Models\FeeStructureVersion;
use App\Support\Context\SchoolContext;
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

    /** Create or rename a head. The code is how everything else names it. */
    public function saveHead(array $data, ?FeeHead $head = null): FeeHead
    {
        $kindCode = $data['kind_code'] ?? 'OTHER';

        // Membership first: the catalogue throws on an unknown code, and an
        // unknown code here is a caller's mistake, not a bug.
        if (! in_array($kindCode, $this->lookups->codes('fee_head_kind'), true)) {
            throw DomainRefusal::forField('kind_code', "There is no fee head kind called \"{$kindCode}\".");
        }

        // Who pays it. Left out, an admission fee is for new admissions and
        // everything else is for everybody - the answer in every school.
        $appliesTo = $data['applies_to_code'] ?? null;

        if ($appliesTo === null || $appliesTo === '') {
            $appliesTo = $head?->applies_to_code
                ?? $this->lookups->firstMappedTo(
                    'fee_applies_to',
                    $this->lookups->mapsTo('fee_head_kind', $kindCode) === 'ADMISSION' ? FeeHead::FOR_NEW_ADMISSIONS : FeeHead::FOR_EVERYONE,
                );
        }

        if (! in_array($appliesTo, $this->lookups->codes('fee_applies_to'), true)) {
            throw DomainRefusal::forField('applies_to_code', "There is no \"{$appliesTo}\" in the list of who a fee is for.");
        }

        $attributes = [
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'kind_id' => $this->lookups->id('fee_head_kind', $kindCode),
            'applies_to_code' => $appliesTo,
            'is_refundable' => (bool) ($data['is_refundable'] ?? false),
            'charge_once' => (bool) ($data['charge_once'] ?? false),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        if ($head) {
            $head->update($attributes);

            return $head->refresh();
        }

        return FeeHead::create($attributes);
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
            throw DomainRefusal::forField('instalment_count', 'A plan has between 1 and 24 instalments.');
        }

        $attributes = [
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'cycle' => $cycle,
            'instalment_count' => $count,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        if ($plan) {
            if ($plan->cycle !== $cycle && $this->planIsInUse($plan)) {
                throw DomainRefusal::forField(
                    'cycle',
                    'Students have already been billed on this plan, so its cycle cannot change. Make a new plan instead.',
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
                'Students have already been billed on this plan, so its dates cannot be regenerated. Edit a single due date instead.',
            );
        }

        $first = Carbon::parse($firstDueOn)->startOfDay();
        $step = $plan->monthStep();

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

    /** Move one due date without touching the rest. */
    public function moveInstalment(FeePlanInstalment $instalment, Carbon|string $dueOn, ?int $graceDays = null): FeePlanInstalment
    {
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

        if ($structure) {
            if ($structure->fee_plan_id !== $attributes['fee_plan_id'] && $structure->versions()->whereNotNull('locked_at')->exists()) {
                throw DomainRefusal::forField(
                    'fee_plan_id',
                    'Students have already been billed on this structure, so its plan cannot change.',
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
            throw new DomainRefusal('Pick an academic session before drafting a fee structure.');
        }

        $from = Carbon::parse($effectiveFrom)->toDateString();

        if (FeeStructureVersion::where('fee_structure_id', $structure->id)->where('effective_from', $from)->exists()) {
            throw DomainRefusal::forField('effective_from', "This structure already has a version effective {$from}.");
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
                throw DomainRefusal::forField('head_code', 'That fee head does not exist in this school.');
            }

            $amount = round((float) $line['amount'], 2);

            if ($amount < 0) {
                throw DomainRefusal::forField('amount', "A fee cannot be negative. Use a concession to reduce {$head->name}.");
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
                    throw DomainRefusal::forField('category_code', "There is no category called \"{$scope['category_code']}\".");
                }

                $categoryId = $this->lookups->id('category', $scope['category_code']);
            }

            $streamId = $scope['stream_id'] ?? null;

            if ($streamId === null && ! empty($scope['stream_code'])) {
                if (! in_array($scope['stream_code'], $this->lookups->codes('stream'), true)) {
                    throw DomainRefusal::forField('stream_code', "There is no stream called \"{$scope['stream_code']}\".");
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
            throw new DomainRefusal('This version has no amounts on it yet, so there is nothing to publish.');
        }

        // An add-on has no scope on purpose; everything else without one is a
        // price list nobody can reach, which is the mistake this catches.
        if ($version->scopes()->count() === 0 && ! $version->structure->is_addon) {
            throw new DomainRefusal('Say which classes this applies to before publishing it.');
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
            throw new DomainRefusal('This version has been published. Supersede it with a new version instead of deleting it.');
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
                        throw DomainRefusal::forField('amounts', 'That fee head does not exist in this school.');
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
                throw new DomainRefusal('Nothing to publish - no group has an amount on it yet.');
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
            throw new DomainRefusal(sprintf(
                'Two fee structures claim this student equally - "%s" and "%s". Narrow one of them before billing.',
                $best['version']->structure->name,
                $rival['version']->structure->name,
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

        foreach ($version->lines()->with('head')->get() as $line) {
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
                'Students have already been billed on this version, so it cannot change. Publish a new version from a later date instead.',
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
