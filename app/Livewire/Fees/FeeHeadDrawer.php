<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\FeeChart;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Services\FeeChartService;
use App\Services\FeeHeadBoardService;
use App\Services\FeePlanDatesService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * "+ Fee head" on the class fee chart, and a head's own drawer when its name
 * on the chart is clicked (owner, 2026-10-13).
 *
 * Four answers: the name, its kind, the instalment plan it falls due on and
 * who pays it - each from the school's own lists (ADR-017). The plan is one
 * of the school's, or a ready-made one made on Save (Once, Four quarters,
 * Every month, Two terms - FeePlanDatesService::makePlan) when the school has
 * none of that kind. A head for picked students only ("Assign to students")
 * also takes its amount, never goes on the chart, and opens Pick students
 * the moment it is saved.
 *
 * Opened from "+ Fee head", it also lists the heads already made, each with
 * Edit and Delete (owner, 2026-10-15), so changing or removing one does not
 * depend on finding its name on the chart.
 *
 * Billed on, a head keeps its plan - the service refuses, and the drawer
 * says why before anybody tries. Remove takes it out of every group and
 * deletes it, or retires it once anything was priced on it.
 *
 * With more than one fee chart it also asks which charts the head is on -
 * ticks, one row each in fee_chart_heads (owner, 2026-11-18: no "every
 * chart"); a new head starts ticked on the chart it was opened from. With one
 * chart that is not asked and a new head is on it.
 *
 * Thin (ADR-002): FeeStructureService saves; this holds the answers.
 */
class FeeHeadDrawer extends Component
{
    use InteractsWithToasts;

    /** A plan picked from the quick choices: "new:QUARTERLY". */
    private const NEW_PLAN = 'new:';

    #[Locked]
    public bool $open = false;

    /** The head being changed; null while a new one is typed. */
    #[Locked]
    public ?int $headId = null;

    /** @var array{name: string, kind_code: string, plan: string, applies_to_code: string, board_code: string, charge_once: bool, amount: string, chart: string} */
    public array $form = [];

    /** The fee chart the drawer was opened from; null is the first. */
    #[Locked]
    public ?int $fromChart = null;

    #[Locked]
    public bool $confirmingRemove = false;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        $this->form = $this->blank();
    }

    #[On('open-fee-head')]
    public function openHead(?int $id = null, ?int $chart = null): void
    {
        if ($chart !== null) {
            $this->fromChart = $chart;
        }

        $this->resetErrorBag();
        $this->confirmingRemove = false;

        $head = $id === null ? null : FeeHead::query()->chargeable()->where('is_active', true)->find($id);

        if ($id !== null && $head === null) {
            $this->toastError(__('That fee head is no longer on the list. Reload the page.'));

            return;
        }

        $this->headId = $head?->id;
        $this->form = $head === null ? $this->blank() : [
            'name' => (string) $head->name,
            'kind_code' => (string) $head->kind_code,
            'plan' => $head->fee_plan_id === null ? '' : (string) $head->fee_plan_id,
            'applies_to_code' => (string) $head->applies_to_code,
            'board_code' => (string) $head->board_code,
            'charge_once' => (bool) $head->charge_once,
            'amount' => $head->amount === null ? '' : FeeSetup::figure((float) $head->amount),
            'charts' => array_map('strval', $this->chartIdsOf($head)),
        ];
        $this->open = true;
    }

    public function close(): void
    {
        $this->open = false;
        $this->confirmingRemove = false;
        $this->headId = null;
        $this->form = $this->blank();
        $this->resetErrorBag();
    }

    /** Who pays follows the kind on a new head until somebody picks it. */
    public function updatedForm(mixed $value, string $key): void
    {
        if ($key === 'kind_code' && $this->headId === null) {
            $this->form['applies_to_code'] = $this->whoPaysFor((string) $value);
        }

        if ($key === 'name') {
            $this->resetErrorBag('form.name');
        }
    }

    /** A quick choice: the plan made on Save, of that cycle. */
    public function pickQuick(string $cycle): void
    {
        if (isset(FeePlanDatesService::quickCycles()[$cycle])) {
            $this->form['plan'] = self::NEW_PLAN.$cycle;
            $this->resetErrorBag('form.plan');
        }
    }

    public function save(): void
    {
        $session = $this->session();

        if (! $this->may($this->headId === null ? 'fees.setup:add' : 'fees.setup:edit')) {
            return;
        }

        if ($session === null || $session->isClosed()) {
            $this->toastError(__('This session is closed, so its fees cannot change.'));

            return;
        }

        $this->form['name'] = trim((string) $this->form['name']);

        $this->validate([
            'form.name' => ['required', 'string', 'max:80'],
            'form.kind_code' => ['required', 'string'],
            'form.plan' => ['required', 'string'],
            'form.applies_to_code' => ['required', 'string'],
            'form.board_code' => ['nullable', 'string'],
            'form.amount' => ['nullable', 'string', 'max:20'],
        ], [
            'form.plan.required' => __('Pick when it falls due: one of your plans, or a new one below.'),
        ], [
            'form.name' => __('name'),
            'form.kind_code' => __('kind'),
            'form.plan' => __('instalment plan'),
            'form.applies_to_code' => __('who pays'),
            'form.board_code' => __('board'),
            'form.amount' => __('amount'),
        ]);

        $quick = str_starts_with($this->form['plan'], self::NEW_PLAN) ? substr($this->form['plan'], strlen(self::NEW_PLAN)) : null;

        // A new plan is an Add, whoever's head it is for.
        if ($quick !== null && $this->headId !== null && ! $this->may('fees.setup:add')) {
            return;
        }

        $head = $this->headId === null ? null : FeeHead::query()->where('is_active', true)->find($this->headId);

        if ($this->headId !== null && $head === null) {
            $this->toastError(__('That fee head is no longer on the list. Reload the page.'));

            return;
        }

        $chosen = $this->isChosen($this->form['applies_to_code']);
        // Read before saving: saveHead() refreshes this same model.
        $wasChosen = $head?->isForChosen() ?? false;
        $boardBefore = $head?->board_id;
        $retired = $head === null && FeeHead::query()->where('code', FeeHead::codeFor($this->form['name']))->where('is_active', false)->exists();

        try {
            $saved = DB::transaction(function () use ($quick, $head, $chosen, $session) {
                $planId = $quick !== null
                    ? (int) app(FeePlanDatesService::class)->makePlan($session, $quick)->id
                    : (int) $this->form['plan'];

                $plan = FeePlan::query()->where('is_active', true)->find($planId);

                if ($plan === null) {
                    throw DomainRefusal::forField('fee_plan_id', __('Pick one of the school\'s instalment plans.'));
                }

                // Charged once only means something on a plan with more than one date.
                $chargeOnce = (bool) $this->form['charge_once'] && (int) $plan->instalment_count > 1;

                $data = [
                    'code' => $head?->code ?? FeeHead::codeFor($this->form['name']),
                    'name' => $this->form['name'],
                    'kind_code' => $this->form['kind_code'],
                    'applies_to_code' => $this->form['applies_to_code'],
                    'board_code' => (string) ($this->form['board_code'] ?? ''),
                    'fee_plan_id' => $planId,
                    'charge_once' => $chargeOnce,
                    'is_refundable' => (bool) ($head?->is_refundable ?? false),
                    'sort_order' => $head?->sort_order ?? ((int) FeeHead::query()->max('sort_order') + 10),
                ];

                // The amount is a picked-students head's own; a chart head's is per class.
                if ($chosen) {
                    $data['amount'] = $this->form['amount'];
                }

                $saved = app(FeeStructureService::class)->saveHead($data, $head);

                // The charts ticked (owner, 2026-11-18: no "every chart"; by
                // foreign key, fee_chart_heads). With one chart there is nothing
                // to tick: a new head is on it.
                if (! $chosen && $this->manyCharts()) {
                    app(FeeChartService::class)->setHeadCharts($saved, (array) ($this->form['charts'] ?? []));
                }

                return $saved;
            });
        } catch (DomainRefusal $refusal) {
            match ($refusal->field) {
                'amount' => $this->addError('form.amount', $refusal->getMessage()),
                'code', 'name' => $this->addError('form.name', $refusal->getMessage()),
                'fee_plan_id', 'cycle' => $this->addError('form.plan', $refusal->getMessage()),
                'applies_to_code' => $this->addError('form.applies_to_code', $refusal->getMessage()),
                'board_code' => $this->addError('form.board_code', $refusal->getMessage()),
                'kind_code' => $this->addError('form.kind_code', $refusal->getMessage()),
                'fee_chart_id', 'chart' => $this->addError('form.charts', $refusal->getMessage()),
                default => $this->toastError($refusal->getMessage()),
            };

            return;
        }

        $isNew = $this->headId === null;
        // Kept to a board: students on another board lose its unpaid lines,
        // and ones on it get back lines taken off before (FeeHeadBoardService).
        $rebilled = $isNew ? null : app(FeeHeadBoardService::class)->applyBoard($saved, $boardBefore !== $saved->board_id);
        $this->close();
        $this->dispatch('fee-setup-changed');

        // For picked students: straight on to picking them.
        if ($saved->isForChosen() && ($isNew || ! $wasChosen)) {
            $this->dispatch('open-pick-students', id: (int) $saved->id);
            $this->toast(__(':head added. Now pick the students who pay it.', ['head' => $saved->name]));

            return;
        }

        if ($rebilled !== null && $rebilled['students'] + $rebilled['left'] > 0) {
            $this->toast($this->rebilledMessage($saved, $rebilled));

            return;
        }

        $this->toast(match (true) {
            $retired => __('This head had been removed earlier, so it is back on the list with these answers.'),
            $isNew => __(':head added. Type its amount for each class on the chart.', ['head' => $saved->name]),
            default => __(':head saved. Changes apply to fees given from now on.', ['head' => $saved->name]),
        });
    }

    /**
     * "Add to <chart>" on the Other fee heads list: a head already made for
     * another chart (or taken off this one) is drawn on this chart too.
     */
    #[Can('fees.setup:edit')]
    public function addToChart(int $id): void
    {
        $head = FeeHead::query()->chargeable()->where('is_active', true)->find($id);

        if ($head === null || ($this->session()?->isClosed() ?? true)) {
            return;
        }

        $chart = app(FeeChartService::class)->find($this->fromChart);
        app(FeeChartService::class)->addHeadToChart($head, $chart);

        $this->dispatch('fee-setup-changed');
        $this->toast(__(':head added to :chart. Type its amount for each class on the chart.', ['head' => $head->name, 'chart' => $chart->name]));
    }

    /** Delete on the list of heads: open that head, then ask. */
    #[Can('fees.setup:delete')]
    public function askRemoveFor(int $id): void
    {
        $this->openHead($id);

        if ($this->headId === $id) {
            $this->confirmingRemove = true;
        }
    }

    #[Can('fees.setup:delete')]
    public function askRemove(): void
    {
        $this->confirmingRemove = $this->headId !== null;
    }

    public function cancelRemove(): void
    {
        $this->confirmingRemove = false;
    }

    /** Remove: out of every group, then deleted - or retired once priced or billed. */
    #[Can('fees.setup:delete')]
    public function remove(): void
    {
        $this->confirmingRemove = false;
        $session = $this->session();
        $head = $this->headId === null ? null : FeeHead::query()->find($this->headId);

        if ($head === null) {
            return;
        }

        if ($session === null || $session->isClosed()) {
            $this->toastError(__('This session is closed, so its fees cannot change.'));

            return;
        }

        try {
            $deleted = app(FeeStructureService::class)->removeHead($head);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->close();
        $this->dispatch('fee-setup-changed');

        $deleted
            ? $this->toast(__(':head removed.', ['head' => $head->name]))
            : $this->toast(__(':head removed from the list. Fees already given for it stand.', ['head' => $head->name]));
    }

    public function render()
    {
        $catalogue = app(LookupCatalogue::class);
        $sessionId = app(SchoolContext::class)->sessionId();
        $head = $this->open && $this->headId !== null ? FeeHead::query()->find($this->headId) : null;

        $plans = ! $this->open ? collect() : FeePlan::query()
            ->where('is_active', true)
            ->withCount(['instalments' => fn ($q) => $q->where('academic_session_id', $sessionId)])
            ->orderBy('id')
            ->get();

        $quick = str_starts_with((string) ($this->form['plan'] ?? ''), self::NEW_PLAN)
            ? substr((string) $this->form['plan'], strlen(self::NEW_PLAN))
            : null;
        $picked = $quick === null ? $plans->firstWhere('id', (int) ($this->form['plan'] ?? 0)) : null;
        $dates = $quick !== null ? (FeePlanDatesService::quickCycles()[$quick]['dates'] ?? 1) : (int) ($picked?->instalments_count ?: $picked?->instalment_count ?? 0);

        $readOnly = $this->session()?->isClosed() ?? true;
        $canSave = Gate::allows($this->headId === null ? 'fees.setup:add' : 'fees.setup:edit');
        $canDelete = Gate::allows('fees.setup:delete');

        return view('livewire.fees.fee-head-drawer', [
            'head' => $head,
            // The heads already made, under a new one: each to edit or delete.
            // Only the heads of the chart it was opened from (its own and the
            // every-chart ones) - the same heads that chart shows (owner, 2026-11-09).
            'existing' => $this->open && $this->headId === null
                ? FeeHead::query()->chargeable()->where('is_active', true)
                    ->whereIn('id', app(FeeChartService::class)->headIdsFor(app(FeeChartService::class)->find($this->fromChart)) ?: [0])
                    ->with('plan')->orderBy('sort_order')->orderBy('name')->get()
                : collect(),
            // Heads made for other charts (or taken off this one): each can be added here too.
            'otherHeads' => $this->open && $this->headId === null && $this->manyCharts()
                ? FeeHead::query()->chargeable()->where('is_active', true)
                    ->whereNotIn('id', app(FeeChartService::class)->headIdsFor(app(FeeChartService::class)->find($this->fromChart)) ?: [0])
                    ->with('chart')->orderBy('sort_order')->orderBy('name')->get()
                : collect(),
            // The chart a new head is made for - shown always (owner, 2026-11-18).
            'existingChart' => $this->open && $this->headId === null
                ? app(FeeChartService::class)->find($this->fromChart)->name
                : null,
            // The charts an existing head is linked to (owner, 2026-11-18: "konsa
            // fees head konsa chart se link hai wo fees head drawer main show"):
            // the charts that draw it - by fee_heads.fee_chart_id, the hides and
            // each chart's fee groups, all foreign keys (FeeChartService::headIdsFor).
            'linkedCharts' => $head === null ? [] : $this->linkedCharts($head),
            'kinds' => $this->open ? $catalogue->options('fee_head_kind') : [],
            'whoPays' => $this->open ? $catalogue->options('fee_applies_to') : [],
            // The boards the school offers; a retired one a head still holds stays listed.
            'boards' => $this->open ? $this->boardChoices() : [],
            'planOptions' => $plans->mapWithKeys(fn (FeePlan $p) => [
                (string) $p->id => $p->name.' · '.trans_choice('{0}no dates this session|{1}1 date|[2,*]:count dates', $p->instalments_count, ['count' => $p->instalments_count]),
            ])->all() + ($quick !== null ? [self::NEW_PLAN.$quick => __('New: :plan', ['plan' => FeePlanDatesService::quickCycles()[$quick]['label']])] : []),
            'quickCycles' => $this->open ? app(FeePlanDatesService::class)->missingQuickCycles() : [],
            'quick' => $quick,
            'billed' => $head !== null && $head->isBilled(),
            'chosen' => $this->isChosen((string) ($this->form['applies_to_code'] ?? '')),
            'manyDates' => $dates > 1,
            'shared' => $picked === null ? [] : app(FeePlanDatesService::class)->sharedWith($picked, $this->headId),
            'readOnly' => $readOnly,
            'canSave' => $canSave,
            'canDelete' => $canDelete,
            'chartChoices' => $this->open && $this->manyCharts() ? app(FeeChartService::class)->charts()->pluck('name', 'id')->all() : [],
            'guide' => $this->open ? $this->guideSteps(! $readOnly && $canSave, $this->headId !== null && $canDelete && ! $readOnly) : [],
        ]);
    }

    /**
     * The drawer's walk-through, started by its own "Show me how" (the
     * page's walk-through never runs it). Save and Remove are steps only for
     * whoever can press them.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $canSave, bool $canRemove): array
    {
        $editing = $this->headId !== null;

        $steps = [
            [
                'target' => '[data-guide="head-name"]',
                'title' => __('Name'),
                'body' => __('Type the fee\'s name, like Computer Fee. It is printed on receipts.'),
            ],
            [
                'target' => '[data-guide="head-kind"]',
                'title' => __('Kind'),
                'body' => __('Pick what sort of fee it is: tuition, admission, exam and so on.'),
            ],
            [
                'target' => '[data-guide="head-who-pays"]',
                'title' => __('Who pays'),
                'body' => __('Everybody, only new students, only old students, or only the students you pick. For picked students you tick them next.'),
            ],
            [
                'target' => '[data-guide="head-plan"]',
                'title' => __('When it falls due'),
                'body' => __('Pick an instalment plan, like monthly or quarterly. Or press a ready-made plan below it to make a new one.'),
            ],
        ];

        if ($this->manyCharts() && ! $this->isChosen((string) ($this->form['applies_to_code'] ?? ''))) {
            $steps[] = [
                'target' => '[data-guide="head-show-on"]',
                'title' => __('Fee charts'),
                'body' => __('Your school has more than one fee chart. Tick each chart this fee is on; type each class\'s amount on that chart.'),
            ];
        }

        if ($canSave) {
            $steps[] = [
                'target' => '[data-guide="head-save"]',
                'title' => $editing ? __('Save') : __('Add the fee head'),
                'body' => $editing
                    ? __('Press Save. Fees given from now on follow the change. Students already billed keep their bill.')
                    : __('Press Add fee head. It shows on the chart as new columns, where you type each class\'s amount.'),
            ];
        }

        if (! $editing) {
            $steps[] = [
                'target' => '[data-guide="head-existing"]',
                'title' => __('Fee heads already made'),
                'body' => __('Every fee head the school has. Press Edit to change one, or Delete to take it off the chart. You are asked before anything is deleted.'),
            ];
        }

        if ($canRemove) {
            $steps[] = [
                'target' => '[data-guide="head-remove"]',
                'title' => __('Remove'),
                'body' => __('Takes this fee head off the chart. You are asked first. Bills already made stay as they are.'),
            ];
        }

        return $steps;
    }

    /**
     * The charts a head is on - linked (fee_chart_heads) or priced by a class
     * there, which keeps it on that chart (FeeChartService::headIdsFor).
     *
     * @return list<int>
     */
    private function chartIdsOf(FeeHead $head): array
    {
        $charts = app(FeeChartService::class);

        return $charts->charts()
            ->filter(fn (FeeChart $chart) => in_array((int) $head->id, $charts->headIdsFor($chart), true))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * The names of the fee charts this head shows on, in their order.
     *
     * @return list<string>
     */
    private function linkedCharts(FeeHead $head): array
    {
        $charts = app(FeeChartService::class);

        return $charts->charts()
            ->filter(fn (FeeChart $chart) => in_array((int) $head->id, $charts->headIdsFor($chart), true))
            ->map(fn (FeeChart $chart) => (string) $chart->name)
            ->values()
            ->all();
    }

    private function manyCharts(): bool
    {
        return app(FeeChartService::class)->charts()->count() > 1;
    }

    private function isChosen(string $code): bool
    {
        return $code !== '' && app(LookupCatalogue::class)->mapsTo('fee_applies_to', $code) === FeeHead::FOR_CHOSEN;
    }

    /** @return array{name: string, kind_code: string, plan: string, applies_to_code: string, board_code: string, charge_once: bool, amount: string, chart: string} */
    private function blank(): array
    {
        // A new head is on the chart it was added from; more can be ticked.
        $chart = (string) app(FeeChartService::class)->find($this->fromChart)->id;

        return [
            'name' => '',
            'kind_code' => 'TUITION',
            'plan' => '',
            'applies_to_code' => $this->whoPaysFor('TUITION'),
            'board_code' => '',
            'charge_once' => false,
            'amount' => '',
            'charts' => [$chart],
        ];
    }

    /**
     * The boards a head can be kept to: the ones the school offers, and the
     * one the head already holds if the list has since dropped it.
     *
     * @return array<string, string>
     */
    private function boardChoices(): array
    {
        $boards = app(SchoolContext::class)->school()?->offeredBoards() ?? [];
        $held = (string) ($this->form['board_code'] ?? '');

        if ($held !== '' && ! isset($boards[$held])) {
            $boards[$held] = (string) app(LookupCatalogue::class)->labelFor('board', $held);
        }

        return $boards;
    }

    /**
     * What saving the head's board did to bills already given.
     *
     * @param  array{students: int, removed: float, removed_lines: int, added: float, added_lines: int, kept_paid: list<string>, left: int}  $result
     */
    private function rebilledMessage(FeeHead $head, array $result): string
    {
        $parts = [__(':head saved.', ['head' => $head->name])];

        if ($result['removed_lines'] > 0) {
            $parts[] = trans_choice('{1}Taken off one unpaid line (₹:amount) of a student on another board.|[2,*]Taken off :count unpaid lines (₹:amount) of students on another board.', $result['removed_lines'], ['count' => $result['removed_lines'], 'amount' => FeeSetup::figure($result['removed'])]);
        }

        if ($result['added_lines'] > 0) {
            $parts[] = trans_choice('{1}Added one line (₹:amount) for a student on this board.|[2,*]Added :count lines (₹:amount) for students on this board.', $result['added_lines'], ['count' => $result['added_lines'], 'amount' => FeeSetup::figure($result['added'])]);
        }

        if ($result['kept_paid'] !== []) {
            $parts[] = trans_choice('{1}One line already paid is kept: refund it if it should go.|[2,*]:count lines already paid are kept: refund them if they should go.', count($result['kept_paid']), ['count' => count($result['kept_paid'])]);
        }

        if ($result['left'] > 0) {
            $parts[] = trans_choice('{1}One more student is still to be done: press Save again.|[2,*]:count more students are still to be done: press Save again.', $result['left'], ['count' => $result['left']]);
        }

        return implode(' ', $parts);
    }

    /** Who pays a head of this kind, until somebody picks: new admissions for an admission fee, else everybody. */
    private function whoPaysFor(string $kindCode): string
    {
        $lookups = app(LookupCatalogue::class);
        $behaviour = $lookups->mapsTo('fee_head_kind', $kindCode) === 'ADMISSION' ? FeeHead::FOR_NEW_ADMISSIONS : FeeHead::FOR_EVERYONE;

        return (string) $lookups->firstMappedTo('fee_applies_to', $behaviour);
    }

    private function may(string $ability): bool
    {
        return ! $this->denies($ability);
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }
}
