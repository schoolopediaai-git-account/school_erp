<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\FeeBillingRule;
use App\Models\FeeGroup;
use App\Models\FeeHead;
use App\Services\FeeChartClassService;
use App\Services\FeeChartService;
use App\Services\FeeGroupService;
use App\Services\MidYearBillingService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\PageActions;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * "Assign fees to students" (owner, 2026-10-13; a page of its own since
 * 2026-10-14; made as simple as possible on 2026-11-01 - "is page ka pura
 * view sahi karo, avi bohot complicated lag raha hai").
 *
 * One class at a time, one list, one Save - like the school's old ERP
 * (docs/reference/sophia-fees-module.md §3):
 *
 *   - the filters on top: Class, Section, Category, House, Search. The chart
 *     sends its ticked classes as `?classes=4,5`; the first one opens;
 *   - the page works on ONE fee chart (owner, 2026-11-01: "perticular class
 *     ki students main sirf is chart ka student ko hi assign and unassign ka
 *     option hoga, charts wala dropdown hata do"): the chart it was opened
 *     from (`?chart=`), or the class's first chart. Its fees are shown;
 *   - every student of the class. The tick says who has THIS chart's fees.
 *     A student on another chart with no fees there can be ticked: Save puts
 *     them on this chart (FeeGroupService::changeStudentChart) and gives its
 *     fees. A student with another chart's fees is shown, not tickable - take
 *     those off on that chart's page first;
 *   - Save gives the fees to the newly ticked (giveToStudents, Add) and takes
 *     them off the unticked (takeFromStudents, Delete). A student who has
 *     paid any of their fees is locked.
 *
 * Each chart counts its class's first fee group (the "<Class> Fee" the chart
 * makes); a second group linked to the same class and chart is given by the
 * class-wide paths, not here.
 *
 * Thin (ADR-002): every number and every write is FeeGroupService's. The class
 * id is checked, not trusted: a whole number, a class on this school's fee
 * chart.
 */
class GiveFees extends Component
{
    use InteractsWithToasts;

    /**
     * The classes as the chart sent them: "4,5" - the first one is shown. An
     * array from a hand-made URL (?classes[]=4) is read the same way.
     *
     * @var string|array<mixed>
     */
    #[Url(as: 'classes', except: '')]
    public string|array $classes = '';

    /**
     * The fee chart the page was opened from (owner, 2026-11-01: "jis fees
     * chart se yea page open huya hai wo yha dikha") - the chart the page
     * works on, when the class is on it (pageChart()).
     */
    #[Url(as: 'chart', except: null)]
    public ?int $fromChart = null;

    /** The class on screen, checked; null until one is picked. */
    #[Locked]
    public ?int $classId = null;

    /** Why the class in the URL was refused - said instead of the list. */
    #[Locked]
    public ?string $problem = null;

    /** The Class dropdown (a class id, '' for none). */
    public string $pickClass = '';

    #[Url(except: null)]
    public ?int $section = null;

    /** A category code (General, OBC...); '' for all. */
    #[Url(except: '')]
    public string $category = '';

    /** A house code; '' for all. */
    #[Url(except: '')]
    public string $house = '';

    #[Url(except: '')]
    public string $search = '';

    /** @var list<int|string> students ticked: those who should have their chart's fees */
    public array $ticked = [];

    /** @var array<string, mixed>|null classInfo() for this request */
    private ?array $info = null;

    /** @var Collection<int, array<string, mixed>>|null rows() for this request */
    private ?Collection $listed = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        $raw = is_array($this->classes) ? $this->classes : ($this->classes === '' ? [] : explode(',', $this->classes));

        if ($raw !== []) {
            [$id, $this->problem] = $this->checkedClass($raw[0]);
            $this->classId = $id;
            $this->pickClass = $id === null ? '' : (string) $id;
        }

        $this->seed();
    }

    // ------------------------------------------------------------ filters

    /** The Class dropdown: that class's students, every filter cleared. */
    public function updatedPickClass(): void
    {
        if ($this->pickClass === '') {
            $this->pickClass = $this->classId === null ? '' : (string) $this->classId;

            return;
        }

        [$id, $problem] = $this->checkedClass($this->pickClass);

        if ($id === null) {
            $this->pickClass = $this->classId === null ? '' : (string) $this->classId;
            $this->toastError((string) $problem);

            return;
        }

        $this->classId = $id;
        $this->classes = (string) $id;
        $this->problem = null;
        $this->reset(['section', 'category', 'house', 'search']);
        $this->seed();
    }

    public function updatedSection(): void
    {
        $this->seed();
    }

    public function updatedCategory(): void
    {
        $this->seed();
    }

    public function updatedHouse(): void
    {
        $this->seed();
    }

    public function updatedSearch(): void
    {
        $this->seed();
    }

    // ------------------------------------------------------------- ticks

    /**
     * The All box: tick everyone who has the fees or can get them - or, when
     * they all are, untick everyone whose fees can come off (a student who
     * has paid, or whose fees this person may not take off, stays ticked).
     */
    public function tickAll(): void
    {
        $rows = $this->rows();
        $canAdd = Gate::allows('fees.setup:add');
        $canTake = Gate::allows('fees.setup:delete');

        $on = $rows->filter(fn (array $r) => $r['here']
            ? $r['has'] || ($canAdd && $r['can_give'])
            : $canAdd && ! $r['has'])->keys()->all();
        $stays = $rows->filter(fn (array $r) => $r['here'] && $r['has'] && ($r['locked'] || ! $canTake))->keys()->all();

        $this->ticked = array_diff($on, $this->tickedIds()) === [] ? array_values($stays) : array_values($on);
    }

    // -------------------------------------------------------------- save

    /**
     * Make the class match the list: fee charts first, then fees. Each part
     * needs its own permission, asked before anything is written; a student
     * who has paid is never changed.
     */
    public function save(): void
    {
        $session = $this->openSession();

        if ($session === null || $this->classId === null) {
            return;
        }

        $plan = $this->changes($this->rows());

        if ($plan['move'] === [] && $plan['give'] === [] && $plan['take'] === []) {
            $this->toastInfo(__('Nothing has changed. Tick a student to give the fees, or untick one to take them off.'));

            return;
        }

        foreach ([[$plan['give'], 'fees.setup:add'], [$plan['take'], 'fees.setup:delete']] as [$ids, $ability]) {
            if ($ids !== [] && ! Gate::allows($ability)) {
                $this->toastError(__('You do not have permission to :action here. Ask the admin to give it on Settings → Permissions.', [
                    'action' => mb_strtolower(PageActions::actionLabel($ability)),
                ]));

                return;
            }
        }

        $groups = app(FeeGroupService::class);
        $ticked = $this->tickedIds();
        $done = ['moved' => 0, 'added' => 0, 'removed' => 0];
        $refused = [];

        try {
            // 1. Students of another chart, with no fees there, ticked here:
            //    onto this chart first.
            if ($plan['move'] !== []) {
                $moved = $groups->changeStudentChart($session, $this->classId, $plan['move'], (int) $this->pageChart());
                $done['moved'] += $moved['moved'];
                array_push($refused, ...$moved['refused']);
            }

            // 2. Fees, read again after the moves: the list ends as ticked.
            $this->forget();
            $give = [];
            $take = [];

            foreach ($this->rows() as $id => $r) {
                if (! $r['here']) {
                    continue;
                }

                $on = in_array($id, $ticked, true);

                // A fee added to the group since they got it (owner, 2026-11-18).
                if ($on && $r['has'] && ($r['partial'] ?? false)) {
                    $give[$r['group_id']][] = $id;

                    continue;
                }

                if ($r['locked']) {
                    continue;
                }

                if ($on && ! $r['has'] && $r['can_give']) {
                    $give[$r['group_id']][] = $id;
                } elseif (! $on && $r['has']) {
                    $take[$r['group_id']][] = $id;
                }
            }

            foreach ($give as $groupId => $ids) {
                $given = $groups->giveToStudents($session, $groupId, $ids, $this->classId);
                $done['added'] += $given['added'];
                array_push($refused, ...$given['refused']);
            }

            foreach ($take as $groupId => $ids) {
                $taken = $groups->takeFromStudents($session, $groupId, $ids, $this->classId);
                $done['removed'] += $taken['removed'];
                array_push($refused, ...$taken['refused']);
            }
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
            $this->seed();

            return;
        }

        $said = array_filter([
            $done['added'] > 0 ? trans_choice('{1}Fees given to 1 student.|[2,*]Fees given to :count students.', $done['added'], ['count' => $done['added']]) : null,
            $done['removed'] > 0 ? trans_choice('{1}Fees taken off 1 student.|[2,*]Fees taken off :count students.', $done['removed'], ['count' => $done['removed']]) : null,
            $done['moved'] > 0 ? trans_choice('{1}1 student moved to this fee chart.|[2,*]:count students moved to this fee chart.', $done['moved'], ['count' => $done['moved']]) : null,
        ]);

        $said !== []
            ? $this->toast(implode(' ', $said).' '.__('See them on Collect fees.'))
            : $this->toastInfo(__('Nothing has changed.'));

        $this->reportRefusals($refused);
        $this->seed();
    }

    // ------------------------------------------------------------ render

    #[Layout('components.layouts.app')]
    public function render()
    {
        $session = $this->session();
        $closed = $session === null || $session->isClosed();
        $class = $this->classId === null ? null : $this->classInfo();
        $rows = $this->rows();

        return view('livewire.fees.give-fees', [
            'session' => $session,
            'closed' => $closed,
            'canAdd' => ! $closed && Gate::allows('fees.setup:add'),
            'canTake' => ! $closed && Gate::allows('fees.setup:delete'),
            'classOptions' => app(FeeChartClassService::class)->classes()
                ->mapWithKeys(fn ($c) => [(int) $c->id => (string) $c->name])
                ->all(),
            'sections' => $this->classId !== null ? app(ClassSectionOptions::class)->sections($this->classId) : [],
            'categories' => app(LookupCatalogue::class)->options('category'),
            'houses' => app(LookupCatalogue::class)->options('house'),
            'class' => $class,
            'pageChart' => $this->pageChart(),
            'fromChartName' => $this->fromChartName($class),
            'rows' => $rows,
            'plan' => $this->changes($rows),
            'tickedNow' => $this->tickedIds(),
            'ruleLabel' => MidYearBillingService::options()[(string) FeeBillingRule::current()->mid_year_from] ?? '',
            'guide' => $class !== null && $rows->isNotEmpty()
                ? $this->guideSteps(! $closed && (Gate::allows('fees.setup:add') || Gate::allows('fees.setup:delete')))
                : [],
        ]);
    }

    // ------------------------------------------------------------ guides

    /**
     * The walk-through for the list on screen. Save is a step only for
     * whoever can change something.
     *
     * @return list<array{target: string, title: string, body: string}>
     */
    private function guideSteps(bool $canChange): array
    {
        $steps = [
            [
                'target' => '[data-guide="give-filters"]',
                'title' => __('Pick the class'),
                'body' => __('Pick a class to see its students. Section, Category, House and Search make the list shorter.'),
            ],
            [
                'target' => '[data-guide="give-fees"]',
                'title' => __('The fees of the class'),
                'body' => __('These are the fees the ticked students get - the fee chart this page was opened from.'),
            ],
            [
                'target' => '[data-guide="give-students"]',
                'title' => __('Tick who pays'),
                'body' => __('A ticked student has these fees. Tick to give them, untick to take them off. A student who has paid cannot change.'),
            ],
        ];

        if ($canChange) {
            $steps[] = [
                'target' => '[data-guide="give-save"]',
                'title' => __('Save'),
                'body' => __('The bar says what will change. Press Save and say yes.'),
            ];
        }

        return $steps;
    }

    // ---------------------------------------------------------- internal

    /** Ticks as the class stands now: on everyone with this chart's fees. */
    private function seed(): void
    {
        $this->forget();
        $rows = $this->rows();

        $this->ticked = $rows->filter(fn (array $r) => $r['here'] && $r['has'])->keys()->values()->all();
    }

    /** Read the class and its students again - after a write or a filter change. */
    private function forget(): void
    {
        $this->info = null;
        $this->listed = null;
    }

    /**
     * What Save would do, from the list as ticked: students of another chart
     * to move here, students to give this chart's fees to, and to take them
     * off.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array{move: list<int>, give: list<int>, take: list<int>, give_total: float}
     */
    private function changes(Collection $rows): array
    {
        $ticked = $this->tickedIds();
        $plan = ['move' => [], 'give' => [], 'take' => [], 'give_total' => 0.0];

        foreach ($rows as $id => $r) {
            $on = in_array($id, $ticked, true);

            // Has the group but not a fee added to it since (owner,
            // 2026-11-18): Save gives that fee - even when they paid on others.
            if ($r['here'] && $r['has'] && ($r['partial'] ?? false) && $on) {
                $plan['give'][] = $id;

                continue;
            }

            if ($r['locked']) {
                continue;
            }

            if (! $r['here']) {
                // Free on their own chart, and ticked here: moved, then given.
                if ($on && ! $r['has']) {
                    $plan['move'][] = $id;
                    $plan['give'][] = $id;
                }

                continue;
            }

            if ($on && ! $r['has'] && $r['can_give']) {
                $plan['give'][] = $id;
                $plan['give_total'] += (float) $r['will_pay'];
            } elseif (! $on && $r['has']) {
                $plan['take'][] = $id;
            }
        }

        $plan['give_total'] = Money::paise($plan['give_total']);

        return $plan;
    }

    /**
     * The fee chart the page works on: the one it was opened from, when the
     * class is on it - otherwise the class's first chart.
     */
    private function pageChart(): ?int
    {
        $charts = $this->classId === null ? [] : array_keys($this->classInfo()['charts']);

        if ($charts === []) {
            return null;
        }

        return $this->fromChart !== null && in_array($this->fromChart, $charts, true) ? $this->fromChart : (int) $charts[0];
    }

    /**
     * Every student of the class on screen, keyed by student id - each with
     * the chart they are on (`chart_id`), that chart's fee group
     * (`group_id`) and what it bills them (FeeGroupService::classStudents:
     * `has`, `amount`, `paid`, `can_give`, `will_pay`...), and `locked` -
     * money taken, so nothing changes here. Narrowed by the filters.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(): Collection
    {
        $session = $this->session();

        if ($session === null || $this->classId === null) {
            return collect();
        }

        if ($this->listed !== null) {
            return $this->listed;
        }

        $groups = app(FeeGroupService::class);
        $rows = collect();

        foreach ($this->classInfo()['groups'] as $chartId => $groupId) {
            try {
                $students = $groups->classStudents($session, $groupId, $this->classId, $this->section, $this->search);
            } catch (DomainRefusal) {
                continue;
            }

            foreach ($students as $r) {
                $rows->put((int) $r['student']->id, $r + [
                    'chart_id' => (int) $chartId,
                    'group_id' => (int) $groupId,
                    'locked' => $r['has'] && (float) $r['paid'] > 0,
                ]);
            }
        }

        $here = $this->pageChart();
        $rows = $rows->map(fn (array $r) => $r + ['here' => (int) $r['chart_id'] === $here]);

        return $this->listed = $rows
            ->when($this->category !== '', fn (Collection $c) => $c->filter(fn (array $r) => (string) $r['student']->category_code === $this->category))
            ->when($this->house !== '', fn (Collection $c) => $c->filter(fn (array $r) => (string) $r['enrollment']->house_code === $this->house))
            ->sortBy(fn (array $r) => [
                $r['enrollment']->section === null ? 1 : 0,
                (string) ($r['enrollment']->section?->name ?? ''),
                is_numeric($r['enrollment']->roll_no) ? (int) $r['enrollment']->roll_no : PHP_INT_MAX,
                $r['student']->fullName(),
            ]);
    }

    /**
     * The class on screen: its name, its fee charts (id => name, in order),
     * each chart's fee group, and each chart's fees as lines to read.
     *
     * @return array{name: string, charts: array<int, string>, groups: array<int, int>, fees: array<int, list<string>>, not_ready: array<int, string>}
     */
    private function classInfo(): array
    {
        $session = $this->session();
        $info = ['name' => '', 'charts' => [], 'groups' => [], 'fees' => [], 'not_ready' => []];

        if ($session === null || $this->classId === null) {
            return $info;
        }

        if ($this->info !== null) {
            return $this->info;
        }

        $preview = app(FeeGroupService::class)->classPreview($session, $this->classId);

        foreach ($preview['rows'] as $row) {
            $info['name'] = (string) $row['class'];
            $chartId = (int) ($row['chart_id'] ?? 0);

            // The class's first group on each chart.
            if (isset($info['groups'][$chartId])) {
                continue;
            }

            $info['charts'][$chartId] = (string) ($row['chart'] ?? '');
            $info['groups'][$chartId] = (int) $row['group_id'];

            if (! $row['ready']) {
                $info['not_ready'][$chartId] = (string) $row['not_ready_reason'];
            }
        }

        $models = FeeGroup::query()->with('heads')->whereIn('id', array_values($info['groups']) ?: [0])->get()->keyBy('id');

        foreach ($info['groups'] as $chartId => $groupId) {
            $info['fees'][$chartId] = ($models->get($groupId)?->heads ?? collect())
                ->filter(fn (FeeHead $h) => (float) $h->pivot->amount > 0)
                ->map(fn (FeeHead $h) => __(':head :amount a year', ['head' => $h->name, 'amount' => Money::rupees((float) $h->pivot->amount, paise: fmod(round((float) $h->pivot->amount * 100), 100.0) !== 0.0)])
                    .($h->forWhomLabel() !== null ? ' ('.$h->forWhomLabel().')' : ''))
                ->values()
                ->all();
        }

        return $this->info = $info;
    }

    /**
     * The name over the title: the fee chart the page works on.
     *
     * @param  array<string, mixed>|null  $class
     */
    private function fromChartName(?array $class): ?string
    {
        $chart = $this->pageChart();

        if ($class !== null && $chart !== null) {
            return $class['charts'][$chart] ?? null;
        }

        // No class yet: the chart the page was opened from, when it is one.
        return $this->fromChart === null ? null
            : app(FeeChartService::class)->charts()->firstWhere('id', $this->fromChart)?->name;
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }

    /** The current session when it is open; otherwise null, said in a toast. */
    private function openSession(): ?AcademicSession
    {
        $session = $this->session();

        if ($session === null || $session->isClosed()) {
            $this->toastError(__('This session is closed, so no fees can be given in it.'));

            return null;
        }

        return $session;
    }

    /** @return list<int> */
    private function tickedIds(): array
    {
        return array_values(array_unique(array_map('intval', array_filter($this->ticked, fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id))))));
    }

    /** @param list<array{student: string, reason: string}> $refused */
    private function reportRefusals(array $refused): void
    {
        if ($refused === []) {
            return;
        }

        $this->toastError(__('Some students were left as they were: :list', [
            'list' => collect($refused)->take(5)->map(fn (array $r) => $r['student'].' - '.$r['reason'])->implode('; ')
                .(count($refused) > 5 ? ' '.__('and :count more.', ['count' => count($refused) - 5]) : ''),
        ]));
    }

    /**
     * A class id from the URL or the dropdown, checked: a whole number, a
     * class on this school's fee chart. [id, null], or [null, why].
     *
     * @return array{0: int|null, 1: string|null}
     */
    private function checkedClass(mixed $id): array
    {
        $notOnChart = __('That class is not on the fee chart. Go back to Fee setup and pick it again.');

        if (! is_int($id) && ! (is_string($id) && ctype_digit(trim($id)))) {
            return [null, $notOnChart];
        }

        $id = (int) $id;
        $onChart = app(FeeChartClassService::class)->classes()->pluck('id')->map(fn ($c) => (int) $c)->all();

        return in_array($id, $onChart, true) ? [$id, null] : [null, $notOnChart];
    }
}
