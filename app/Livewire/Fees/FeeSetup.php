<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeeStructure;
use App\Models\FeeStructureScope;
use App\Models\FeeStructureVersion;
use App\Models\SchoolClass;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Set the school's fees up, in five steps (M08-22).
 *
 * The promise this screen keeps: a school that charges one tuition fee in four
 * quarters is collecting money ten minutes after first login, without ever
 * learning what a "fee structure version" is. The legacy ERP made the same
 * school fill four separate master screens in the right order, and gave no
 * indication of what any of it would cost anybody until parents rang.
 *
 * **Nothing is charged until the last step.** Up to then this component is
 * holding a form. Publish is the single moment anything is written, and it is
 * one transaction (FeeStructureService::publishSetup) - a school that loses
 * its connection half way through should find nothing published, not three
 * classes priced and four not.
 *
 * Built for the way private and convent schools actually price:
 *
 *   - **the dates lay themselves out.** Pick a cycle and a first due date; a
 *     month can be taken out (no fee in June) or added, and any date moved.
 *   - **classes, not empty groups.** Step 3 starts with every class in one
 *     group and splits it where the price changes - fee bands are runs of
 *     classes, so a class cannot be left out by forgetting to tick it.
 *     Exceptions (EWS pays less, XI Science pays a lab fee) sit apart.
 *   - **amounts the way the school says them** - a year's fee, or "₹2,500 a
 *     month".
 *   - **who pays a head** - an admission fee falls on new admissions only.
 *
 * The component stays thin (ADR-002): it holds the answers and hands them to
 * the service. The one thing it works out is the preview.
 */
class FeeSetup extends Component
{
    use InteractsWithToasts;

    /** Step 4: amounts typed as a year's fee. */
    public const PER_YEAR = 'year';

    /** Step 4: amounts typed per instalment - "a month's fee". */
    public const PER_INSTALMENT = 'instalment';

    #[Url]
    public int $step = 1;

    /** @var list<array{label: string, caption: string, fields: list<string>}> */
    public array $steps = [];

    /** Step 1: a head being typed. The saved ones are read on every render. */
    public array $newHead = [];

    /** Step 2. */
    public array $plan = [
        'name' => 'Quarterly',
        'cycle' => FeePlan::QUARTERLY,
        'instalment_count' => 4,
        'first_due_on' => '',
        'grace_days' => 7,
    ];

    /** Step 2, once laid out: seq => ['name' =>, 'due_date' =>]. */
    public array $instalments = [];

    /** The saved plan these dates came from, when there is one. */
    public ?int $planId = null;

    /**
     * Steps 3 and 4. One row per price band - "Junior school: I to V" - and
     * one per exception - "Class V, EWS".
     *
     * `structure_id` is the live price list a row came from, so publishing
     * adds a version to it rather than a rival beside it. `auto_name` is true
     * while the name is still the class range the ladder gave it.
     *
     * @var list<array{name: string, class_ids: list<int>, category_code: ?string, stream_code: ?string, structure_id: ?int, auto_name: bool, exception: bool, amounts: array<int, string>}>
     */
    public array $groups = [];

    /** Step 4: how the amounts are typed. Published as yearly either way. */
    public string $amountBasis = self::PER_YEAR;

    public string $effectiveFrom = '';

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->steps = [
            ['label' => __('Fee heads'), 'caption' => __('What the school charges for'), 'fields' => []],
            ['label' => __('Instalments'), 'caption' => __('How the year is split'), 'fields' => []],
            ['label' => __('Who pays what'), 'caption' => __('Classes grouped by price'), 'fields' => []],
            ['label' => __('Amounts'), 'caption' => __('What each group pays'), 'fields' => []],
            ['label' => __('Review'), 'caption' => __('Check it, then publish'), 'fields' => []],
        ];

        $this->newHead = $this->blankHead();

        $session = app(SchoolContext::class)->session();
        $opens = $session?->starts_on ?? Carbon::parse(now());

        $this->effectiveFrom = $opens->toDateString();

        // The 10th of the first month. No school's first fee falls due on the
        // day the session opens, and a default nobody would choose is one
        // everybody has to change.
        $this->plan['first_due_on'] = ($opens->day <= 10 ? $opens->copy()->day(10) : $opens->copy())->toDateString();

        $this->step = max(1, min($this->step, count($this->steps)));

        $this->restore();
        $this->arrive($this->step);
    }

    // ------------------------------------------------------------------ step 1

    /** The heads most schools want, offered rather than typed. */
    public function suggestHeads(): void
    {
        $suggestions = [
            ['code' => 'TUITION', 'name' => __('Tuition fee'), 'kind_code' => 'TUITION', 'charge_once' => false],
            ['code' => 'ADMISSION', 'name' => __('Admission fee'), 'kind_code' => 'ADMISSION', 'charge_once' => true],
            ['code' => 'EXAM', 'name' => __('Examination fee'), 'kind_code' => 'EXAM', 'charge_once' => false],
        ];

        $order = 0;
        $added = 0;

        foreach ($suggestions as $suggestion) {
            $order += 10;

            if (FeeHead::where('code', $suggestion['code'])->exists()) {
                continue;
            }

            app(FeeStructureService::class)->saveHead($suggestion + ['sort_order' => $order]);
            $added++;
        }

        $this->syncAmountColumns();

        $added > 0
            ? $this->toast(__('Added the usual fee heads. Change or remove any of them.'))
            : $this->toastInfo(__('Those heads are already here.'));
    }

    public function addHead(): void
    {
        $this->validate([
            'newHead.code' => ['required', 'string', 'max:20'],
            'newHead.name' => ['required', 'string', 'max:80'],
            'newHead.kind_code' => ['required', 'string'],
        ], attributes: [
            'newHead.code' => __('code'),
            'newHead.name' => __('name'),
            'newHead.kind_code' => __('kind'),
        ]);

        $this->guard(function () {
            app(FeeStructureService::class)->saveHead(
                $this->newHead + ['sort_order' => (int) FeeHead::max('sort_order') + 10],
            );

            $this->newHead = $this->blankHead();

            $this->syncAmountColumns();
            $this->toast(__('Fee head added.'));
        });
    }

    /** Change who a saved head is charged to, straight from the list. */
    public function setHeadAppliesTo(int $id, string $code): void
    {
        $head = FeeHead::find($id);

        if ($head === null) {
            return;
        }

        $this->guard(function () use ($head, $code) {
            app(FeeStructureService::class)->saveHead([
                'code' => $head->code,
                'name' => $head->name,
                'kind_code' => $head->kind_code,
                'applies_to_code' => $code,
                'charge_once' => $head->charge_once,
                'is_refundable' => $head->is_refundable,
                'sort_order' => $head->sort_order,
            ], $head);
        });
    }

    /**
     * Take a head off the list.
     *
     * Retired, not deleted, the moment anything has been priced on it - the
     * same rule the lookups follow (ADR-017). A structure that already names
     * it has to keep resolving.
     */
    public function removeHead(int $id): void
    {
        $head = FeeHead::find($id);

        if ($head === null) {
            return;
        }

        $head->lines()->exists()
            ? $head->update(['is_active' => false])
            : $head->delete();

        $this->syncAmountColumns();
    }

    // ------------------------------------------------------------------ step 2

    /**
     * The dates follow the answers - there is no button to press.
     *
     * A change of cycle, first due date or count lays the dates out again. A
     * date moved by hand stays moved until one of those three changes, which
     * is the school asking for a different calendar.
     */
    public function updatedPlan(mixed $value, string $key): void
    {
        if ($this->planIsBilled()) {
            return;
        }

        if ($key === 'cycle') {
            $this->plan['instalment_count'] = FeePlan::COUNTS[$value] ?? $this->plan['instalment_count'];
            $this->plan['name'] = self::cycles()[$value] ?? $this->plan['name'];
        }

        if (in_array($key, ['cycle', 'first_due_on', 'instalment_count'], true)) {
            $this->layOutInstalments();
        }
    }

    /** Lay the dates out from the first one. Editable afterwards, one by one. */
    public function layOutInstalments(): void
    {
        $this->validate([
            'plan.first_due_on' => ['required', 'date'],
            'plan.instalment_count' => ['required', 'integer', 'min:1', 'max:24'],
            'plan.grace_days' => ['required', 'integer', 'min:0', 'max:180'],
        ], attributes: [
            'plan.first_due_on' => __('first due date'),
            'plan.instalment_count' => __('number of instalments'),
            'plan.grace_days' => __('grace days'),
        ]);

        $first = Carbon::parse($this->plan['first_due_on'])->startOfDay();
        $step = $this->monthStep();

        $this->instalments = [];

        for ($seq = 1; $seq <= (int) $this->plan['instalment_count']; $seq++) {
            // addMonthsNoOverflow: a 31st must not walk into the next month.
            $due = $step === null ? $first->copy() : $first->copy()->addMonthsNoOverflow($step * ($seq - 1));

            $this->instalments[$seq] = [
                'name' => $this->instalmentName($seq, $due),
                'due_date' => $due->toDateString(),
            ];
        }
    }

    /**
     * Take one instalment out - the month a school charges nothing, usually
     * June. The rest keep their dates; the year's fee now splits one fewer way.
     */
    public function removeInstalment(int $seq): void
    {
        if ($this->planIsBilled() || count($this->instalments) <= 1 || ! isset($this->instalments[$seq])) {
            return;
        }

        unset($this->instalments[$seq]);

        $this->instalments = $this->renumber($this->instalments);
        $this->plan['instalment_count'] = count($this->instalments);
    }

    /** One more instalment, a cycle after the last. */
    public function addInstalment(): void
    {
        if ($this->planIsBilled() || count($this->instalments) >= 24) {
            return;
        }

        $last = end($this->instalments) ?: ['due_date' => $this->plan['first_due_on']];
        $seq = count($this->instalments) + 1;
        $due = Carbon::parse($last['due_date'])->addMonthsNoOverflow($this->monthStep() ?? 1);

        $this->instalments[$seq] = [
            'name' => $this->instalmentName($seq, $due),
            'due_date' => $due->toDateString(),
        ];

        $this->plan['instalment_count'] = count($this->instalments);
    }

    // ------------------------------------------------------------------ step 3

    /** An empty price band. Tests and "start again" use it; the ladder splits. */
    public function addGroup(): void
    {
        $this->groups[] = $this->blankGroup();
    }

    /** Some students pay differently: a category, a stream, or both. */
    public function addException(): void
    {
        $this->groups[] = $this->blankGroup(['exception' => true]);
    }

    public function removeGroup(int $index): void
    {
        unset($this->groups[$index]);
        $this->groups = array_values($this->groups);
    }

    /**
     * Every class in one group, when there is no group yet.
     *
     * The simplest school - one fee for everybody - is then done with this step
     * by pressing Next, and every other school starts from a ladder with no
     * class missing from it.
     */
    public function ensureLadder(): void
    {
        if (collect($this->groups)->contains(fn (array $g) => ! $this->isException($g))) {
            return;
        }

        $all = SchoolClass::ordered()->pluck('id')->map('intval')->all();

        if ($all === []) {
            return;
        }

        $this->groups[] = $this->blankGroup(['class_ids' => $all, 'auto_name' => true]);
        $this->renameAuto();
    }

    /**
     * Split a group after one of its classes: the classes above stay, the ones
     * below become a new group with the same amounts to start from.
     */
    public function splitGroup(int $index, int $afterClassId): void
    {
        $group = $this->groups[$index] ?? null;

        if ($group === null || $this->isException($group)) {
            return;
        }

        $ordered = $this->inClassOrder($group['class_ids']);
        $at = array_search($afterClassId, $ordered, true);

        if ($at === false || $at === count($ordered) - 1) {
            return;
        }

        $this->groups[$index]['class_ids'] = array_slice($ordered, 0, $at + 1);

        array_splice($this->groups, $index + 1, 0, [array_merge($group, [
            'name' => '',
            'class_ids' => array_slice($ordered, $at + 1),
            'structure_id' => null,
            'auto_name' => true,
        ])]);

        $this->renameAuto();
    }

    /** Undo a split: fold a group into the one above it on the ladder. */
    public function mergeUp(int $index): void
    {
        $ladder = $this->ladderOrder();
        $position = array_search($index, $ladder, true);

        if ($position === false || $position === 0) {
            return;
        }

        $above = $ladder[$position - 1];

        $this->groups[$above]['class_ids'] = $this->inClassOrder(array_merge(
            $this->groups[$above]['class_ids'],
            $this->groups[$index]['class_ids'],
        ));

        unset($this->groups[$index]);
        $this->groups = array_values($this->groups);

        $this->renameAuto();
    }

    /**
     * Put a class in this group, wherever it is now.
     *
     * Split and join move a whole boundary, which is the common case - but not
     * every school's bands are tidy runs, a class added in June belongs to no
     * band at all, and the boundary class that should sit with the band below
     * cannot be moved by splitting alone. This is the plain answer: pick the
     * class, it moves here and leaves wherever it was.
     *
     * A band left with no classes is dropped; a price group covering nobody
     * publishes nothing and would only fail validation on the last step. If it
     * came from a live price list, that list is retired on Publish - which is
     * what folding it into another band means.
     */
    public function addClassTo(int $index, int $classId): void
    {
        $group = $this->groups[$index] ?? null;

        if ($group === null || $this->isException($group) || $classId <= 0) {
            return;
        }

        foreach ($this->groups as $at => $other) {
            if ($at === $index || $this->isException($other)) {
                continue;
            }

            $this->groups[$at]['class_ids'] = array_values(array_filter(
                array_map('intval', $other['class_ids']),
                fn (int $id) => $id !== $classId,
            ));
        }

        $this->groups[$index]['class_ids'] = $this->inClassOrder(
            array_merge($this->groups[$index]['class_ids'], [$classId]),
        );

        // Drop a band nothing is left in - but never the last one standing.
        $bands = $this->ladderOrder();

        if (count($bands) > 1) {
            foreach ($bands as $at) {
                if ($at !== $index && $this->groups[$at]['class_ids'] === []) {
                    unset($this->groups[$at]);
                }
            }

            $this->groups = array_values($this->groups);
        }

        $this->renameAuto();
    }

    /** Put every class that nobody has claimed into one group. */
    public function claimRest(int $index): void
    {
        if (! isset($this->groups[$index])) {
            return;
        }

        $this->groups[$index]['class_ids'] = array_values(array_unique(array_merge(
            array_map('intval', $this->groups[$index]['class_ids']),
            $this->unclaimedClasses()->pluck('id')->all(),
        )));

        $this->renameAuto();
    }

    /** The classes nobody covers - a class added after publishing - as a group of their own. */
    public function claimUnclaimed(): void
    {
        $ids = $this->unclaimedClasses()->pluck('id')->map('intval')->all();

        if ($ids === []) {
            return;
        }

        $this->groups[] = $this->blankGroup(['class_ids' => $ids, 'auto_name' => true]);
        $this->renameAuto();
    }

    /** A name typed by hand stays; the ladder stops renaming that group. */
    public function updatedGroups(mixed $value, string $key): void
    {
        if (preg_match('/^(\d+)\.name$/', $key, $match)) {
            $this->groups[(int) $match[1]]['auto_name'] = false;
        }
    }

    // ------------------------------------------------------------------ step 4

    /** Put one head's amount on every group - the usual case, typed once. */
    public function fillDown(int $headId, string $amount): void
    {
        foreach (array_keys($this->groups) as $index) {
            $this->groups[$index]['amounts'][$headId] = $amount;
        }
    }

    /** Raise or lower a whole column by a percentage. */
    public function applyPercent(int $headId, float $percent): void
    {
        foreach (array_keys($this->groups) as $index) {
            $current = (float) ($this->groups[$index]['amounts'][$headId] ?? 0);

            if ($current > 0) {
                $this->groups[$index]['amounts'][$headId] = (string) round($current * (1 + $percent / 100), 2);
            }
        }
    }

    /**
     * Type amounts per year or per instalment. What is already typed converts,
     * so switching does not wipe the grid. A head charged once is the same
     * figure either way.
     */
    public function setBasis(string $basis): void
    {
        if (! in_array($basis, [self::PER_YEAR, self::PER_INSTALMENT], true) || $basis === $this->amountBasis) {
            return;
        }

        $parts = max(1, count($this->instalments));
        $once = $this->onceHeadIds();

        foreach ($this->groups as $index => $group) {
            foreach ($group['amounts'] as $headId => $value) {
                if ($value === '' || $value === null || in_array((int) $headId, $once, true)) {
                    continue;
                }

                $this->groups[$index]['amounts'][$headId] = $this->plain(
                    $basis === self::PER_INSTALMENT ? (float) $value / $parts : (float) $value * $parts,
                );
            }
        }

        $this->amountBasis = $basis;
    }

    // ------------------------------------------------------------------ step 5

    /** Write it. One transaction; before this, nothing has been charged. */
    public function publish(): void
    {
        abort_unless(auth()->user()?->can('fees.setup'), 403);

        $this->validate([
            'groups' => ['required', 'array', 'min:1'],
            'groups.*.name' => ['required', 'string', 'max:80'],
            'groups.*.class_ids' => ['required', 'array', 'min:1'],
            'effectiveFrom' => ['required', 'date'],
        ], messages: [
            'groups.*.name.required' => __('Every price group needs a name.'),
            'groups.*.class_ids.required' => __('Every price group needs at least one class.'),
        ]);

        foreach ($this->groups as $index => $group) {
            if (! empty($group['exception']) && empty($group['category_code']) && empty($group['stream_code'])) {
                $this->addError("groups.{$index}.category_code", __('Say which students this exception is for - a category, a stream, or both.'));
                $this->step = 3;

                return;
            }
        }

        if ($this->instalments === []) {
            $this->toastError(__('Lay the instalment dates out first.'));
            $this->step = 2;

            return;
        }

        $this->guard(function () {
            $fees = app(FeeStructureService::class);
            $session = app(SchoolContext::class)->session();

            $plan = $this->savePlanAndDates($fees, $session);

            $used = [];

            $published = $fees->publishSetup(
                $plan,
                $session,
                array_map(function (array $group) use (&$used) {
                    $code = $this->codeFor($group, $used);
                    $used[] = $code;

                    return [
                        'code' => $code,
                        'name' => $group['name'],
                        'class_ids' => array_map('intval', $group['class_ids']),
                        'category_code' => $group['category_code'] ?: null,
                        'stream_code' => ($group['stream_code'] ?? null) ?: null,
                        'structure_id' => $group['structure_id'] ?? null,
                        'amounts' => $this->yearlyAmounts($group['amounts']),
                    ];
                }, $this->groups),
                $this->effectiveFrom,
                retireTheRest: true,
            );

            $this->toast(trans_choice(
                '{1}Fees published. 1 price group is live.|[2,*]Fees published. :count price groups are live.',
                $published->count(),
                ['count' => $published->count()],
            ));

            // Read back what is live now, so a second Publish lands on these
            // structures and on a date none of them holds yet.
            $this->groups = [];
            $this->instalments = [];
            $this->amountBasis = self::PER_YEAR;
            $this->restore();
        });
    }

    // ----------------------------------------------------------- moving about

    public function goToStep(int $step): void
    {
        $this->step = max(1, min($step, count($this->steps)));
        $this->arrive($this->step);
    }

    public function next(): void
    {
        $this->goToStep($this->step + 1);
    }

    public function back(): void
    {
        $this->goToStep($this->step - 1);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $heads = FeeHead::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        $classes = SchoolClass::ordered()->get();
        $catalogue = app(LookupCatalogue::class);

        return view('livewire.fees.fee-setup', [
            'heads' => $heads,
            'classes' => $classes,
            'kinds' => $catalogue->options('fee_head_kind'),
            'whoPays' => $catalogue->options('fee_applies_to'),
            'categories' => $catalogue->options('category'),
            'streams' => $catalogue->options('stream'),
            'cycles' => self::cycles(),
            'unclaimed' => $this->unclaimedClasses(),
            'ladder' => $this->ladder($classes),
            'elsewhere' => $this->classesElsewhere($classes),
            'exceptions' => collect($this->groups)->filter(fn (array $g) => $this->isException($g))->keys()->all(),
            'preview' => $this->step >= 4 ? $this->preview($heads) : ['rows' => [], 'students' => 0, 'annual' => 0.0, 'first' => 0.0, 'firstDue' => null, 'newAdmissions' => 0],
            'passed' => $this->passedSteps($heads),
            'planBilled' => $this->planIsBilled(),
            'perLabel' => $this->perLabel(),
            'guide' => $this->guideSteps(),
            'alreadyLive' => FeeStructureVersion::query()
                ->published()
                ->where('academic_session_id', app(SchoolContext::class)->sessionId())
                ->exists(),
            // Named rather than hidden: an add-on is priced here but given to
            // a student by hand, so it will not appear as a group and that is
            // not a thing anybody should have to work out (design §3.5).
            'addons' => FeeStructure::where('is_active', true)->where('is_addon', true)->pluck('name'),
        ]);
    }

    // -------------------------------------------------------------- internal

    /** @return array<string, string> */
    public static function cycles(): array
    {
        return [
            FeePlan::ONE_TIME => __('Once only'),
            FeePlan::ANNUAL => __('Once a year'),
            FeePlan::TERMLY => __('Two terms'),
            FeePlan::QUARTERLY => __('Four quarters'),
            FeePlan::MONTHLY => __('Every month'),
            FeePlan::CUSTOM => __('Something else'),
        ];
    }

    /**
     * The walk-through balloons for the step somebody is standing on.
     *
     * Five steps with a stepper down the side tell a school how far it has to
     * go and nothing about what any of it wants. These say what to do here,
     * and the last one on each step says what the next step is for - so the
     * first fee setup a school ever does is not a guessing game.
     *
     * Each balloon names a real thing on the page (`data-guide`). One whose
     * thing is not on screen - an empty table, a button a role cannot see - is
     * skipped rather than pointed at.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return match ($this->step) {
            1 => [
                [
                    'target' => '[data-guide="heads"]',
                    'title' => __('Step 1 · What the school charges for'),
                    'body' => __('Each row here is one thing on the bill — tuition, an admission fee, a bus fee. Two or three is usual. Nothing is charged by listing it; the amounts come in step 4.'),
                ],
                [
                    'target' => '[data-guide="heads-who"]',
                    'title' => __('Who pays it'),
                    'body' => __('An admission fee is charged to new admissions only, so a child who has been here since Nursery is not charged it again. Change that here if your school charges it to everybody, or add a fee only continuing students pay.'),
                ],
                [
                    'target' => '[data-guide="add-head"]',
                    'title' => __('Anything else'),
                    'body' => __('A bus fee, a lab fee, a development fee — add it here. Tick “charged once a year” for anything that is not spread across the instalments.'),
                ],
                [
                    'target' => '[data-guide="continue"]',
                    'title' => __('Next: when it falls due'),
                    'body' => __('Step 2 asks how the year is split — four quarters, every month — and when the first fee is due.'),
                ],
            ],
            2 => [
                [
                    'target' => '[data-guide="cycle"]',
                    'title' => __('Step 2 · How the year is split'),
                    'body' => __('Pick how often parents pay. Four quarters is what most schools use; a convent school charging monthly picks Every month.'),
                ],
                [
                    'target' => '[data-guide="dates"]',
                    'title' => __('The dates lay themselves out'),
                    'body' => __('Give the first due date and the rest follow — there is no button to press. Any date can be moved, and “Take out” drops a month the school charges nothing for.'),
                ],
                [
                    'target' => '[data-guide="grace"]',
                    'title' => __('The late fee'),
                    'body' => __('How many days after a due date a late fee may start. Leave it at seven unless your school says otherwise.'),
                ],
                [
                    'target' => '[data-guide="continue"]',
                    'title' => __('Next: who pays what'),
                    'body' => __('Step 3 groups the classes that pay the same amount.'),
                ],
            ],
            3 => [
                [
                    'target' => '[data-guide="ladder"]',
                    'title' => __('Step 3 · Who pays what'),
                    'body' => __('Every class starts in one group, so none can be left out by accident. Give the group a name — “Junior school”.'),
                ],
                [
                    'target' => '[data-guide="split"]',
                    'title' => __('Split where the fee changes'),
                    'body' => __('Press ✂ between two classes and everything below it starts a new group. Most schools end up with three or four. “Join the group above” undoes a split.'),
                ],
                [
                    'target' => '[data-guide="add-class"]',
                    'title' => __('Moving one class'),
                    'body' => __('“Add a class” puts any class into this group — it leaves whichever group it was in. Use it for a class added after the fees were set, or when one class belongs with the band below.'),
                ],
                [
                    'target' => '[data-guide="exceptions"]',
                    'title' => __('Students who pay differently'),
                    'body' => __('EWS and RTE students, or a stream in Class XI–XII. An exception takes the place of the class’s group for those students only — everybody else in the class is unaffected.'),
                ],
                [
                    'target' => '[data-guide="continue"]',
                    'title' => __('Next: the amounts'),
                    'body' => __('Step 4 is one grid — a row per group, a column per fee head.'),
                ],
            ],
            4 => [
                [
                    'target' => '[data-guide="basis"]',
                    'title' => __('Step 4 · How much'),
                    'body' => __('Type a year’s fee, or what one instalment costs — whichever way your school says it. Switching converts what you have already typed.'),
                ],
                [
                    'target' => '[data-guide="grid"]',
                    'title' => __('One row per group'),
                    'body' => __('A row for each price group, a column for each fee head. Leave a cell empty where a group is not charged that head at all.'),
                ],
                [
                    'target' => '[data-guide="fill-down"]',
                    'title' => __('Type it once'),
                    'body' => __('“Same for all” copies the first row’s amount down that whole column.'),
                ],
                [
                    'target' => '[data-guide="continue"]',
                    'title' => __('Next: check it'),
                    'body' => __('Step 5 shows what this will cost every student before anything is charged.'),
                ],
            ],
            default => [
                [
                    'target' => '[data-guide="totals"]',
                    'title' => __('Step 5 · Check it'),
                    'body' => __('How many students this bills, what it comes to for the year, and what the first instalment collects. Read it against what the school expects before going further.'),
                ],
                [
                    'target' => '[data-guide="effective"]',
                    'title' => __('From when'),
                    'body' => __('The day this price list starts. Raising fees later is a new version from a later date — a bill already raised is never rewritten.'),
                ],
                [
                    'target' => '[data-guide="publish"]',
                    'title' => __('Publishing'),
                    'body' => __('Until you press this, nothing here has charged anybody. Publishing writes the price list; students are billed on it from the date above. After it, Finance → Collect fees can take money.'),
                ],
            ],
        };
    }

    /** What arriving on a step needs ready - laid out lazily, so no tick is unearned. */
    private function arrive(int $step): void
    {
        // Past step 1 with no dates - arrived by the stepper, not by Continue -
        // the default calendar is laid out, so Publish never meets an empty one.
        if ($step >= 2 && $this->instalments === []) {
            $this->layOutInstalments();
        }

        if ($step >= 3) {
            $this->ensureLadder();
        }

        // A school on a monthly cycle thinks in a month's fee. Offer that,
        // before anything has been typed.
        if ($step === 4 && $this->plan['cycle'] === FeePlan::MONTHLY && $this->nothingTyped()) {
            $this->amountBasis = self::PER_INSTALMENT;
        }
    }

    /**
     * Which steps are actually done - not merely behind you.
     *
     * The stepper falls back to "behind the current step" when it is not told,
     * and that reads as progress the school has not made: four ticks on a
     * wizard nobody has typed into.
     *
     * @param  Collection<int, FeeHead>  $heads
     * @return list<int>
     */
    private function passedSteps(Collection $heads): array
    {
        $withClasses = collect($this->groups)->filter(
            fn (array $g) => trim($g['name']) !== '' && $g['class_ids'] !== [],
        );

        $priced = $withClasses->filter(
            fn (array $g) => collect($g['amounts'])->contains(fn ($amount) => (float) $amount > 0),
        );

        return array_values(array_filter([
            $heads->isNotEmpty() ? 1 : null,
            $this->instalments !== [] ? 2 : null,
            $withClasses->isNotEmpty() ? 3 : null,
            $priced->isNotEmpty() ? 4 : null,
        ]));
    }

    /**
     * Classes no price band covers - what step 3 used to be easiest to get
     * wrong. Exceptions do not count: "Class V, EWS" prices some of Class V,
     * and the rest of the class still needs a band.
     */
    private function unclaimedClasses(): Collection
    {
        $claimed = collect($this->groups)
            ->reject(fn (array $g) => $this->isException($g))
            ->flatMap(fn (array $g) => $g['class_ids'])
            ->map('intval')
            ->unique();

        return SchoolClass::ordered()->get()->reject(fn (SchoolClass $c) => $claimed->contains($c->id))->values();
    }

    /**
     * The bands, top of the school to the bottom, each with its classes in
     * order - what step 3 draws.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @return list<array{index: int, classes: Collection<int, SchoolClass>}>
     */
    private function ladder(Collection $classes): array
    {
        $byId = $classes->keyBy('id');

        return array_map(fn (int $index) => [
            'index' => $index,
            'classes' => collect($this->inClassOrder($this->groups[$index]['class_ids']))
                ->map(fn (int $id) => $byId->get($id))
                ->filter()
                ->values(),
        ], $this->ladderOrder());
    }

    /**
     * For each band, the classes it does not have and where they are now -
     * what its "Add a class" list offers.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @return array<int, array<int, string>> band index => class id => label
     */
    private function classesElsewhere(Collection $classes): array
    {
        $bands = $this->ladderOrder();
        $holder = [];

        foreach ($bands as $at) {
            foreach ($this->groups[$at]['class_ids'] as $id) {
                $holder[(int) $id] = $this->groups[$at]['name'];
            }
        }

        $offers = [];

        foreach ($bands as $at) {
            $mine = array_map('intval', $this->groups[$at]['class_ids']);
            $offers[$at] = $classes
                ->reject(fn (SchoolClass $class) => in_array($class->id, $mine, true))
                ->mapWithKeys(fn (SchoolClass $class) => [
                    $class->id => isset($holder[$class->id])
                        ? __(':class — now in :group', ['class' => $class->name, 'group' => $holder[$class->id] ?: __('an unnamed group')])
                        : __(':class — in no group', ['class' => $class->name]),
                ])
                ->all();
        }

        return $offers;
    }

    /** @return list<int> indexes of the price bands, ordered by their first class */
    private function ladderOrder(): array
    {
        $position = SchoolClass::ordered()->pluck('id')->map('intval')->flip();

        return collect($this->groups)
            ->reject(fn (array $g) => $this->isException($g))
            ->map(fn (array $g) => collect($g['class_ids'])->map(fn ($id) => $position[(int) $id] ?? PHP_INT_MAX)->min() ?? PHP_INT_MAX)
            ->sort()
            ->keys()
            ->all();
    }

    /**
     * @param  list<int|string>  $classIds
     * @return list<int>
     */
    private function inClassOrder(array $classIds): array
    {
        $wanted = array_map('intval', $classIds);

        return SchoolClass::ordered()->pluck('id')->map('intval')
            ->filter(fn (int $id) => in_array($id, $wanted, true))
            ->values()
            ->all();
    }

    /** Give every still-automatic band its class range as a name: "Class I – Class V". */
    private function renameAuto(): void
    {
        $names = SchoolClass::ordered()->pluck('name', 'id');

        foreach ($this->groups as $index => $group) {
            if (empty($group['auto_name'])) {
                continue;
            }

            $ordered = $this->inClassOrder($group['class_ids']);

            $this->groups[$index]['name'] = match (count($ordered)) {
                0 => '',
                1 => (string) $names[$ordered[0]],
                default => $names[$ordered[0]].' – '.$names[end($ordered)],
            };
        }
    }

    private function isException(array $group): bool
    {
        return ! empty($group['exception']) || ! empty($group['category_code']) || ! empty($group['stream_code']);
    }

    private function blankGroup(array $with = []): array
    {
        return array_merge([
            'name' => '',
            'class_ids' => [],
            'category_code' => null,
            'stream_code' => null,
            'structure_id' => null,
            'auto_name' => false,
            'exception' => false,
            'amounts' => FeeHead::where('is_active', true)->pluck('id')->mapWithKeys(fn ($id) => [$id => ''])->all(),
        ], $with);
    }

    private function blankHead(): array
    {
        return [
            'code' => '', 'name' => '', 'kind_code' => 'TUITION',
            // Blank: the service answers from the kind - an admission fee is
            // for new admissions, everything else for everybody.
            'applies_to_code' => '',
            'charge_once' => false, 'is_refundable' => false,
        ];
    }

    /**
     * What Publish would do, before it does it.
     *
     * Every student on the roll is placed the way billing will place them - in
     * the most specific group that covers them - so an EWS child in Class V is
     * counted once, under the exception, and not again under the band. A head
     * for new admissions is counted only against the children who are new.
     *
     * @param  Collection<int, FeeHead>  $heads
     * @return array{rows: array<int, array<string, mixed>>, students: int, annual: float, first: float, firstDue: ?string, newAdmissions: int}
     */
    private function preview(Collection $heads): array
    {
        $parts = max(1, count($this->instalments));
        $session = app(SchoolContext::class)->session();
        $placed = $this->placeStudents($session);
        $classNames = SchoolClass::ordered()->get()->keyBy('id');
        $catalogue = app(LookupCatalogue::class);

        $rows = [];
        $students = 0;
        $newAdmissions = 0;
        $annual = 0.0;
        $first = 0.0;

        foreach ($this->groups as $index => $group) {
            $count = $placed[$index]['all'] ?? 0;
            $new = $placed[$index]['new'] ?? 0;
            $old = $count - $new;

            // What a continuing student pays, and what a new admission pays.
            $yearOld = $yearNew = $firstOld = $firstNew = 0.0;

            foreach ($this->yearlyAmounts($group['amounts']) as $headId => $amount) {
                $amount = (float) $amount;
                $head = $heads->firstWhere('id', (int) $headId);

                if ($amount <= 0 || $head === null) {
                    continue;
                }

                // Matches FeeStructureService::split - the remainder rides on
                // the first instalment.
                $share = $head->charge_once ? $amount : $this->firstShareOf($amount, $parts);

                if ($head->appliesTo(false)) {
                    $yearOld += $amount;
                    $firstOld += $share;
                }

                if ($head->appliesTo(true)) {
                    $yearNew += $amount;
                    $firstNew += $share;
                }
            }

            $rows[$index] = [
                'name' => $group['name'] ?: __('Untitled group'),
                'classes' => collect($this->inClassOrder($group['class_ids']))->map(fn (int $id) => $classNames->get($id)?->name)->filter()->implode(', '),
                'category' => $group['category_code'] ? $catalogue->labelFor('category', $group['category_code']) : null,
                'stream' => ($group['stream_code'] ?? null) ? $catalogue->labelFor('stream', $group['stream_code']) : null,
                'students' => $count,
                'newAdmissions' => $new,
                'perYear' => round($yearOld, 2),
                'perYearNew' => round($yearNew, 2),
                'perFirst' => round($firstOld, 2),
                'total' => round($yearOld * $old + $yearNew * $new, 2),
            ];

            $students += $count;
            $newAdmissions += $new;
            $annual += $yearOld * $old + $yearNew * $new;
            $first += $firstOld * $old + $firstNew * $new;
        }

        return [
            'rows' => $rows,
            'students' => $students,
            'newAdmissions' => $newAdmissions,
            'annual' => round($annual, 2),
            'first' => round($first, 2),
            'firstDue' => $this->instalments[1]['due_date'] ?? null,
        ];
    }

    /**
     * Put each student on the roll in the group billing would put them in.
     *
     * Two queries, however large the school: the roll, and who was enrolled in
     * an earlier session.
     *
     * @return array<int, array{all: int, new: int}>
     */
    private function placeStudents(?AcademicSession $session): array
    {
        if ($session === null || $this->groups === []) {
            return [];
        }

        $catalogue = app(LookupCatalogue::class);

        $groups = collect($this->groups)->map(fn (array $g) => [
            'classes' => array_map('intval', $g['class_ids']),
            'category' => $g['category_code'] ? $catalogue->find('category', $g['category_code']) : null,
            'stream' => ($g['stream_code'] ?? null) ? $catalogue->find('stream', $g['stream_code']) : null,
        ]);

        $roll = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->with('student:id,category_id,admission_date')
            ->get(['id', 'student_id', 'school_class_id', 'stream_id']);

        $returning = Enrollment::query()
            ->whereIn('student_id', $roll->pluck('student_id'))
            ->whereHas('academicSession', fn ($q) => $q->where('starts_on', '<', $session->starts_on))
            ->pluck('student_id')
            ->flip();

        $opens = $session->starts_on->copy()->subMonthsNoOverflow(FeeRules::NEW_ADMISSION_WINDOW_MONTHS);
        $placed = [];

        foreach ($roll as $enrollment) {
            $categoryId = $enrollment->student?->category_id;
            $best = null;
            $bestRank = -1;

            foreach ($groups as $index => $g) {
                if (! in_array((int) $enrollment->school_class_id, $g['classes'], true)
                    || ($g['stream'] !== null && $g['stream'] !== $enrollment->stream_id)
                    || ($g['category'] !== null && $g['category'] !== $categoryId)) {
                    continue;
                }

                $rank = FeeStructureScope::specificityOf((int) $enrollment->school_class_id, $g['category'], $g['stream']);

                if ($rank > $bestRank) {
                    [$best, $bestRank] = [$index, $rank];
                }
            }

            if ($best === null) {
                continue;
            }

            $admitted = $enrollment->student?->admission_date;
            $isNew = $admitted !== null && $admitted->gte($opens) && $admitted->lte($session->ends_on)
                && ! $returning->has($enrollment->student_id);

            $placed[$best]['all'] = ($placed[$best]['all'] ?? 0) + 1;
            $placed[$best]['new'] = ($placed[$best]['new'] ?? 0) + ($isNew ? 1 : 0);
        }

        return $placed;
    }

    /**
     * Re-open where the school left off.
     *
     * An unfinished draft is deliberately not stored - a half-typed setup must
     * not be able to charge anybody. What has been **published** is a different
     * thing, and it comes back: the plan and its dates, and the price groups
     * and amounts the school is charging today.
     *
     * Without that second half, a school with a full price list opened this
     * wizard on an empty step 3 and an empty step 4, under a header saying
     * "Fees already published for this session" - which reads as *nothing is
     * set up* when the opposite is true, and invites somebody to type it all
     * again.
     */
    private function restore(): void
    {
        // The plan the live price lists are on, not merely the newest one: a
        // school that tried a monthly plan and went back to quarters must
        // re-open on quarters.
        $livePlan = FeeStructureVersion::query()
            ->published()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->whereHas('structure', fn ($q) => $q->where('is_active', true)->where('is_addon', false))
            ->with('structure:id,fee_plan_id')
            ->get()
            ->countBy(fn (FeeStructureVersion $v) => $v->structure->fee_plan_id)
            ->sortDesc()
            ->keys()
            ->first();

        $plan = ($livePlan ? FeePlan::find($livePlan) : null)
            ?? FeePlan::where('is_active', true)->latest('id')->first();

        if ($plan === null) {
            return;
        }

        $this->planId = $plan->id;
        $this->plan['name'] = $plan->name;
        $this->plan['cycle'] = $plan->cycle;
        $this->plan['instalment_count'] = $plan->instalment_count;

        $saved = $plan->instalments()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->orderBy('seq')
            ->get();

        foreach ($saved as $instalment) {
            $this->instalments[$instalment->seq] = [
                'name' => $instalment->name,
                'due_date' => $instalment->due_date->toDateString(),
            ];
            $this->plan['grace_days'] = $instalment->grace_days;
        }

        if ($saved->isNotEmpty()) {
            $this->plan['first_due_on'] = $saved->first()->due_date->toDateString();
        }

        $this->restoreGroups();
    }

    /**
     * Bring back what the school is charging today.
     *
     * One group per structure, reading the version **in force now** - the
     * latest published one, since that is what a parent is being billed on.
     * Add-ons are left out on purpose: a bus fee has no classes scoped to it
     * (design §3.5), and this wizard's whole model is "these classes pay
     * this", so it would have nowhere to put one and Publish would refuse it
     * for having no classes.
     */
    private function restoreGroups(): void
    {
        if ($this->groups !== []) {
            return;
        }

        $live = FeeStructureVersion::query()
            ->published()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->whereHas('structure', fn ($q) => $q->where('is_active', true)->where('is_addon', false))
            ->with(['structure', 'scopes.category', 'scopes.stream', 'lines'])
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get()
            ->groupBy('fee_structure_id')
            ->map(fn (Collection $versions) => $versions->last());

        if ($live->isEmpty()) {
            return;
        }

        $blank = FeeHead::where('is_active', true)->pluck('id')->mapWithKeys(fn ($id) => [$id => ''])->all();

        foreach ($live->sortBy(fn (FeeStructureVersion $v) => $v->structure->name) as $version) {
            $amounts = $blank;

            foreach ($version->lines as $line) {
                $amounts[$line->fee_head_id] = (string) (float) $line->amount;
            }

            $category = $version->scopes->pluck('category.code')->filter()->first();
            $stream = $version->scopes->pluck('stream.code')->filter()->first();

            $this->groups[] = $this->blankGroup([
                'name' => $version->structure->name,
                'class_ids' => $version->scopes->pluck('school_class_id')->filter()->map('intval')->unique()->values()->all(),
                'category_code' => $category,
                'stream_code' => $stream,
                'structure_id' => $version->fee_structure_id,
                'exception' => $category !== null || $stream !== null,
                'amounts' => $amounts,
            ]);
        }

        // A change to a live price list takes effect from the day it is made,
        // not from the first of April (ADR-011). And a structure can hold only
        // one version per date, so land on the first day that is free for all
        // of them - otherwise Publish refuses with a date clash the school did
        // not choose and cannot see.
        $latest = $live->map(fn (FeeStructureVersion $v) => $v->effective_from)->max();
        $today = Carbon::parse(now())->startOfDay();

        $this->effectiveFrom = $latest->lt($today)
            ? $today->toDateString()
            : $latest->copy()->addDay()->toDateString();
    }

    /**
     * Save the plan and its dates, the way its history allows.
     *
     * A plan nobody has been billed on is laid out afresh. One that has been
     * billed on keeps its instalments - adding or removing one would re-split
     * a year that parents already hold receipts against - but a date can still
     * move, which is what a school needs when the board moves an exam.
     */
    private function savePlanAndDates(FeeStructureService $fees, AcademicSession $session): FeePlan
    {
        $existing = $this->planId
            ? FeePlan::find($this->planId)
            : FeePlan::where('name', $this->plan['name'])->first();

        $count = count($this->instalments);
        $cycle = $this->plan['cycle'];

        // Four quarters with one taken out is not "quarterly" any more.
        if ($cycle !== FeePlan::CUSTOM && (FeePlan::COUNTS[$cycle] ?? null) !== $count) {
            $cycle = FeePlan::CUSTOM;
        }

        $grace = (int) $this->plan['grace_days'];

        if ($existing !== null && $fees->planIsBilled($existing)) {
            if ($existing->instalment_count !== $count || $existing->cycle !== $cycle) {
                throw new DomainRefusal(__('Students have already been billed on these instalments, so one cannot be added or taken away and the cycle cannot change. A date can still be moved.'));
            }
        } else {
            $existing = $fees->savePlan([
                'code' => $existing?->code ?? $this->codeFrom($this->plan['name'], 'PLAN'),
                'name' => $this->plan['name'],
                'cycle' => $cycle,
                'instalment_count' => $count,
            ], $existing);

            $fees->generateInstalments(
                $existing,
                $session,
                $this->instalments[1]['due_date'],
                $grace,
                array_map(fn (array $row) => $row['name'], $this->instalments),
            );
        }

        // Any date the school moved by hand, put back - the generator lays
        // them out evenly, and a school that shifts one for the board exams
        // means it.
        foreach ($existing->instalments()->where('academic_session_id', $session->id)->get() as $instalment) {
            $wanted = $this->instalments[$instalment->seq]['due_date'] ?? null;

            if (($wanted && $wanted !== $instalment->due_date->toDateString()) || $instalment->grace_days !== $grace) {
                $fees->moveInstalment($instalment, $wanted ?: $instalment->due_date, $grace);
            }
        }

        return $existing;
    }

    private function planIsBilled(): bool
    {
        if ($this->planId === null) {
            return false;
        }

        $plan = FeePlan::find($this->planId);

        return $plan !== null && app(FeeStructureService::class)->planIsBilled($plan);
    }

    /** Keep every group's amount row in step with the heads that exist. */
    private function syncAmountColumns(): void
    {
        $ids = FeeHead::where('is_active', true)->pluck('id');

        foreach (array_keys($this->groups) as $index) {
            $amounts = [];

            foreach ($ids as $id) {
                $amounts[$id] = $this->groups[$index]['amounts'][$id] ?? '';
            }

            $this->groups[$index]['amounts'] = $amounts;
        }
    }

    /**
     * The amounts as a year's fee, whichever way they were typed.
     *
     * @param  array<int, string>  $amounts
     * @return array<int, string>
     */
    private function yearlyAmounts(array $amounts): array
    {
        if ($this->amountBasis === self::PER_YEAR) {
            return $amounts;
        }

        $parts = max(1, count($this->instalments));
        $once = $this->onceHeadIds();

        foreach ($amounts as $headId => $value) {
            if ($value !== '' && $value !== null && ! in_array((int) $headId, $once, true)) {
                $amounts[$headId] = $this->plain((float) $value * $parts);
            }
        }

        return $amounts;
    }

    /** @return list<int> */
    private function onceHeadIds(): array
    {
        return FeeHead::where('charge_once', true)->pluck('id')->map('intval')->all();
    }

    private function nothingTyped(): bool
    {
        return collect($this->groups)->every(
            fn (array $g) => collect($g['amounts'])->every(fn ($v) => $v === '' || $v === null),
        );
    }

    /** "a month", "a quarter" - what one instalment is called on step 4. */
    private function perLabel(): string
    {
        return match ($this->plan['cycle']) {
            FeePlan::MONTHLY => __('a month'),
            FeePlan::QUARTERLY => __('a quarter'),
            FeePlan::TERMLY => __('a term'),
            default => __('an instalment'),
        };
    }

    private function monthStep(): ?int
    {
        // Same months as FeePlan::monthStep(); the plan itself does not exist
        // until Publish, so the step is read from the cycle being chosen.
        return match ($this->plan['cycle']) {
            FeePlan::TERMLY => 6,
            FeePlan::QUARTERLY => 3,
            FeePlan::MONTHLY, FeePlan::CUSTOM => 1,
            default => null,
        };
    }

    /**
     * @param  array<int, array{name: string, due_date: string}>  $rows
     * @return array<int, array{name: string, due_date: string}>
     */
    private function renumber(array $rows): array
    {
        $rows = array_values($rows);

        return $rows === [] ? [] : array_combine(range(1, count($rows)), $rows);
    }

    /** A number as a person would type it: 2500, not 2500.00; 3791.33 stays. */
    private function plain(float $value): string
    {
        $value = round($value, 2);

        return $value == floor($value) ? (string) (int) $value : number_format($value, 2, '.', '');
    }

    /** The first instalment's share of a yearly amount, remainder included. */
    private function firstShareOf(float $amount, int $parts): float
    {
        $paise = (int) round($amount * 100);
        $each = intdiv($paise, $parts);

        return ($each + ($paise - $each * $parts)) / 100;
    }

    /**
     * A code for a group's structure. A live one keeps its own (the service
     * sees to that); a new one gets one no other structure holds, so a band
     * named like an old one cannot quietly take its place.
     *
     * @param  list<string>  $used
     */
    private function codeFor(array $group, array $used): string
    {
        if (! empty($group['structure_id'])) {
            return (string) FeeStructure::whereKey($group['structure_id'])->value('code');
        }

        $base = $this->codeFrom($group['name'], 'GROUP');
        $code = $base;
        $n = 2;

        while (in_array($code, $used, true) || FeeStructure::where('code', $code)->exists()) {
            $code = substr($base, 0, 14).$n++;
        }

        return $code;
    }

    private function codeFrom(string $name, string $fallback): string
    {
        return strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name) ?: $fallback, 0, 16));
    }

    private function instalmentName(int $seq, Carbon $due): string
    {
        return match ($this->plan['cycle']) {
            FeePlan::ONE_TIME => __('One-time'),
            FeePlan::ANNUAL => __('Annual'),
            FeePlan::TERMLY => __('Term :n', ['n' => $seq]),
            FeePlan::QUARTERLY => __('Quarter :n', ['n' => $seq]),
            FeePlan::MONTHLY => $due->format('F'),
            default => __('Instalment :n', ['n' => $seq]),
        };
    }

    /** A rule of the school said no - that belongs on screen, not in the log. */
    private function guard(callable $work): void
    {
        try {
            $work();
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }
}
