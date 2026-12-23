<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\FeeChart;
use App\Models\FeeHead;
use App\Services\FeeChartClassService;
use App\Services\FeeChartHeadService;
use App\Services\FeeChartService;
use App\Services\FeeQuickStartService;
use App\Services\FeeSheetService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The class fee chart: the school's paper fee chart on screen, and editable
 * (owner, 2026-10-13) - the first screen of Fee setup. A row per class put on
 * the chart, a column per instalment of every fee head, and what an existing
 * and a new student pay in the year.
 *
 * The cells live in the browser (Alpine, resources/js/fee-chart.js) - typing
 * costs no request and the totals follow at once. Save sends the grid once;
 * only the classes that changed go on to FeeSheetService::checkGrid(), the
 * same rules the Excel import runs. Errors come back to their cells; a clean
 * grid is shown as a summary behind the app's own confirm, then saved by
 * FeeSheetService::apply() - which works the plan out again inside its
 * transaction.
 *
 * Its toolbar adds classes ("Add class", several at once) and takes one off
 * (the row's ×) through FeeChartClassService; "+ Fee head" and "+ Instalment"
 * open their own drawers by event. Any of those changing the shape of the
 * chart says so with `fee-setup-changed`, and the chart reads itself again.
 *
 * One of the school's fee charts (owner, 2026-10-31): FeeSetup mounts it
 * with the chart's id and mounts it afresh for another chart, so every
 * read, check, save and "Add class" here is that chart's only - its classes
 * as rows, the heads shown on it as columns. A save sends only this chart's
 * rows, so another chart's amounts are never touched.
 *
 * A class on two fee charts (owner, 2026-11-01: "class ke student wise
 * assign ka option do"): "Add class" also offers the classes already on
 * another chart, named "<Class> (also on <chart>)". Adding one puts it on
 * this chart as an extra chart, with its own empty fee group; its students
 * stay on their main chart until they are moved on Give fees. The × of an
 * extra class takes it off this chart only (its confirm names the other
 * chart); the row itself no longer says "Also on …" (owner, 2026-11-01).
 *
 * Thin (ADR-002): reading, checking and saving are the services'.
 */
class ClassFeeChart extends Component
{
    use InteractsWithToasts;

    /**
     * The amounts as last read from the database: class id => column key =>
     * amount. What "changed" is measured against.
     *
     * @var array<int, array<string, float>>
     */
    #[Locked]
    public array $original = [];

    /** @var list<array{row: ?int, column: ?string, message: string, fix: string, class_id: ?int, head_id: ?int, key: ?string}> */
    #[Locked]
    public array $problems = [];

    /** @var array<string, mixed>|null the checked grid, waiting on the confirm */
    #[Locked]
    public ?array $preview = null;

    #[Locked]
    public bool $confirmingStart = false;

    /** @var list<int|string> classes ticked in "Add class", not added yet */
    public array $adding = [];

    /** The class whose × is waiting on a yes. */
    #[Locked]
    public ?int $confirmingRemove = null;

    /** The fee head whose column × is waiting on a yes. */
    #[Locked]
    public ?int $confirmingRemoveHead = null;

    /** The fee chart on screen; null is the school's first (FeeChartService::find). */
    #[Locked]
    public ?int $chartId = null;

    public function mount(?int $chartId = null): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        $this->chartId = $chartId;

        $this->original = $this->readOriginal();
    }

    /** A head, an instalment or a class changed elsewhere on the page: read the chart again. */
    #[On('fee-setup-changed')]
    public function refreshChart(): void
    {
        $this->original = $this->readOriginal();
        $this->problems = [];
    }

    /**
     * Check the grid as typed. Returns the problems for the cells to show;
     * a clean grid opens the confirm. Nothing is saved here.
     *
     * @param  array<int|string, array<string, mixed>>  $grid  class id => column key => amount as typed
     * @return list<array<string, mixed>>
     */
    public function check(array $grid, FeeSheetService $sheets): array
    {
        if ($this->denies('fees.setup:edit')) {
            return [];
        }

        $session = $this->session();

        if ($session === null || $session->isClosed()) {
            $this->toastError(__('This session is closed, so its fees cannot change.'));

            return [];
        }

        $changed = $this->changedRows($grid);

        if ($changed === []) {
            $this->problems = [];
            $this->toastInfo(__('Nothing has changed. These fees are already saved.'));

            return [];
        }

        $result = $sheets->checkGrid($changed, $session, $this->chart());
        $this->problems = $result['errors'];

        if ($result['errors'] !== []) {
            return $result['errors'];
        }

        $preview = (array) $result['preview'];

        if ((int) $preview['changes'] === 0) {
            $this->toastInfo(__('Nothing has changed. These fees are already saved.'));

            return [];
        }

        // A new fee group is an Add, like adding a class.
        if ((int) $preview['creates'] > 0 && $this->denies('fees.setup:add')) {
            return [];
        }

        $this->preview = $preview;

        return [];
    }

    /** The confirm's Save fees. */
    public function save(FeeSheetService $sheets): void
    {
        $session = $this->session();
        $preview = $this->preview;
        $this->preview = null;

        if ($preview === null || $session === null || $this->denies('fees.setup:edit')) {
            return;
        }

        if ((int) $preview['creates'] > 0 && $this->denies('fees.setup:add')) {
            return;
        }

        try {
            $saved = $sheets->apply($preview, $session, $this->chart());
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->original = $this->readOriginal();
        $this->problems = [];
        $this->dispatch('fee-chart-saved', values: $this->original);

        $this->toast(trim(
            trans_choice('{0}|{1}1 fee group made.|[2,*]:count fee groups made.', $saved['created'], ['count' => $saved['created']]).' '
            .trans_choice('{0}|{1}1 fee group changed.|[2,*]:count fee groups changed.', $saved['updated'], ['count' => $saved['updated']]).' '
            .__('Class fees saved.').' '
            .trans_choice('{0}|{1}The bill of 1 student changed.|[2,*]The bills of :count students changed.', $saved['spread']['changed'] ?? 0, ['count' => $saved['spread']['changed'] ?? 0]).' '
            .trans_choice('{0}|{1}1 student who already paid kept their bill.|[2,*]:count students who already paid kept their bill.', $saved['spread']['kept'] ?? 0, ['count' => $saved['spread']['kept'] ?? 0]),
        ));
    }

    public function cancelSave(): void
    {
        $this->preview = null;
    }

    // ---------------------------------------------------------------- classes

    /** "Add class": put the ticked classes on the chart, each with its own fee group. */
    #[Can('fees.setup:add')]
    public function addClasses(FeeChartClassService $chartClasses): void
    {
        $session = $this->session();

        if ($session === null) {
            return;
        }

        if ($this->adding === []) {
            $this->toastInfo(__('Tick one or more classes in the list first.'));

            return;
        }

        // Classes already on another chart come here as an extra chart: said in the toast.
        $wasElsewhere = array_intersect_key($chartClasses->elsewhere($this->chart()), array_flip(array_map('intval', $this->adding)));

        try {
            $added = $chartClasses->add($this->adding, $session, $this->chart());
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->adding = [];
        $this->refreshChart();
        // The switcher names each chart's classes.
        $this->dispatch('fee-charts-changed');

        $added === []
            ? $this->toastInfo(__('Those classes are already on the chart.'))
            : $this->toast(trans_choice(
                '{1}:list added to the chart. Type its fees and press Save fees.|[2,*]:list added to the chart. Type their fees and press Save fees.',
                count($added),
                ['list' => implode(', ', $added)],
            ));

        if ($added !== [] && $wasElsewhere !== []) {
            $this->toastInfo(__('A class on two charts: its students stay on their first chart. To move some of them to this chart, use Give fees to students.'));
        }
    }

    /** A row's ×: ask first, naming what goes with it. */
    #[Can('fees.setup:delete')]
    public function askRemoveClass(int $classId): void
    {
        $this->confirmingRemove = isset($this->original[$classId]) ? $classId : null;
    }

    public function cancelRemoveClass(): void
    {
        $this->confirmingRemove = null;
    }

    #[Can('fees.setup:delete')]
    public function removeClass(FeeChartClassService $chartClasses): void
    {
        $classId = $this->confirmingRemove;
        $this->confirmingRemove = null;
        $session = $this->session();

        if ($classId === null || $session === null) {
            return;
        }

        $name = $chartClasses->classes($this->chart())->firstWhere('id', $classId)?->name;

        try {
            // This chart only: an extra chart's × leaves the class on its main chart.
            $chartClasses->remove($classId, $session, $this->chart());
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->refreshChart();
        $this->dispatch('fee-charts-changed');
        $this->toast(__(':class taken off the chart.', ['class' => $name ?? __('The class')]));
    }

    // ------------------------------------------------------- take a head off

    /** A head's × on the chart (owner, 2026-11-09): ask first. */
    #[Can('fees.setup:delete')]
    public function askRemoveHead(int $headId): void
    {
        $this->confirmingRemoveHead = in_array($headId, app(FeeChartService::class)->headIdsFor($this->chart()), true) ? $headId : null;
    }

    public function cancelRemoveHead(): void
    {
        $this->confirmingRemoveHead = null;
    }

    /** Off this chart only - FeeChartHeadService decides where else it stays. */
    #[Can('fees.setup:delete')]
    public function removeHead(FeeChartHeadService $chartHeads): void
    {
        $headId = $this->confirmingRemoveHead;
        $this->confirmingRemoveHead = null;
        $session = $this->session();
        $head = $headId === null ? null : FeeHead::query()->find($headId);

        if ($head === null || $session === null) {
            return;
        }

        $chart = $this->chart();

        try {
            $done = $chartHeads->removeFromChart($head, $chart, $session);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->refreshChart();
        $this->dispatch('fee-setup-changed');

        $this->toast(match ($done['outcome']) {
            FeeChartHeadService::MOVED => __(':head taken off :chart. It now shows on :other only.', ['head' => $head->name, 'chart' => $chart->name, 'other' => $done['chart']?->name]),
            default => __(':head taken off :chart.', ['head' => $head->name, 'chart' => $chart->name]),
        });
    }

    // ------------------------------------------------------------ quick start

    #[Can('fees.setup:add')]
    public function askQuickStart(): void
    {
        $this->confirmingStart = true;
    }

    public function cancelQuickStart(): void
    {
        $this->confirmingStart = false;
    }

    /** "Start like most schools": two plans and two heads, then the chart. */
    #[Can('fees.setup:add')]
    public function quickStart(FeeQuickStartService $start): void
    {
        $this->confirmingStart = false;
        $session = $this->session();

        if ($session === null) {
            return;
        }

        try {
            $start->start($session);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->refreshChart();
        $this->dispatch('fee-setup-changed');
        $this->toast(__('Tuition Fee and Admission Fee are ready. Add your classes, then type each class\'s fees.'));
    }

    public function render(FeeSheetService $sheets, FeeQuickStartService $start, FeeChartClassService $chartClasses)
    {
        $session = $this->session();
        $feeChart = $this->chart();
        $chart = $session === null ? ['columns' => [], 'rows' => []] : $sheets->chart($session, $feeChart);

        // The heads across the top: one cell over all of a head's instalments.
        $heads = [];
        foreach ($chart['columns'] as $column) {
            $last = array_key_last($heads);

            if ($last !== null && $heads[$last]['head_id'] === $column['head_id']) {
                $heads[$last]['span']++;
            } else {
                $heads[] = ['head_id' => $column['head_id'], 'head' => $column['head'], 'span' => 1, 'single' => $column['seq'] === null, 'applies_to' => $column['applies_to']];
            }
        }

        $closed = $session === null || $session->isClosed();
        $charts = app(FeeChartService::class);

        // The rows on this chart as an extra chart: class id => its main chart's name.
        $alsoOn = [];
        foreach ($charts->extraClassIds($feeChart) as $classId) {
            $alsoOn[(int) $classId] = (string) $charts->chartOf((int) $classId)->name;
        }

        return view('livewire.fees.class-fee-chart', [
            'session' => $session,
            'school' => app(SchoolContext::class)->school(),
            'feeChart' => $feeChart,
            'manyCharts' => app(FeeChartService::class)->charts()->count() > 1,
            'closed' => $closed,
            'columns' => $chart['columns'],
            'rows' => $chart['rows'],
            'heads' => $heads,
            'canSave' => Gate::allows('fees.setup:edit'),
            'canAdd' => Gate::allows('fees.setup:add'),
            'canDelete' => Gate::allows('fees.setup:delete'),
            'canStart' => $start->available(),
            // Any head this chart could show, dated or not: none means "start here".
            'hasHeads' => FeeHead::query()->chargeable()->where('is_active', true)->whereIn('id', app(FeeChartService::class)->headIdsFor($feeChart) ?: [0])->exists(),
            'addable' => $closed ? [] : $this->addableLabels($chartClasses, $feeChart),
            'alsoOn' => $alsoOn,
            'removingHead' => $this->confirmingRemoveHead === null ? null : collect($heads)->firstWhere('head_id', $this->confirmingRemoveHead),
            'removing' => $this->confirmingRemove === null ? null : collect($chart['rows'])->firstWhere('class_id', $this->confirmingRemove),
        ]);
    }

    /**
     * The rows that differ from what was read - a cell typed "7,500" where
     * 7500 was saved is no change. Text that is not an amount is a change,
     * so the check can say what is wrong with it.
     *
     * @param  array<int|string, array<string, mixed>>  $grid
     * @return array<int, array<string, mixed>>
     */
    private function changedRows(array $grid): array
    {
        $changed = [];

        foreach ($grid as $classId => $cells) {
            $classId = (int) $classId;
            $before = $this->original[$classId] ?? null;
            $cells = is_array($cells) ? $cells : [];

            if ($before === null) {
                // A class the screen did not have: the check refuses it by name.
                $changed[$classId] = $cells;

                continue;
            }

            foreach ($cells as $key => $typed) {
                $text = trim((string) (is_scalar($typed) ? $typed : ''));
                $amount = $text === '' ? 0.0 : Money::parse($text);

                if (! array_key_exists($key, $before) || $amount === null || ! Money::same($amount, (float) $before[$key])) {
                    $changed[$classId] = $cells;

                    break;
                }
            }
        }

        return $changed;
    }

    /**
     * "Add class": the classes not on this chart, a class already on another
     * chart named with it - "Class I (also on Junior classes)".
     *
     * @return array<int, string> class id => label
     */
    private function addableLabels(FeeChartClassService $chartClasses, FeeChart $chart): array
    {
        $elsewhere = $chartClasses->elsewhere($chart);
        $labels = [];

        foreach ($chartClasses->addable($chart) as $id => $name) {
            $labels[$id] = isset($elsewhere[$id])
                ? __(':class (also on :chart)', ['class' => $name, 'chart' => $elsewhere[$id]])
                : $name;
        }

        return $labels;
    }

    /** @return array<int, array<string, float>> */
    private function readOriginal(): array
    {
        $session = $this->session();

        if ($session === null) {
            return [];
        }

        $original = [];
        foreach (app(FeeSheetService::class)->chart($session, $this->chart())['rows'] as $row) {
            $original[$row['class_id']] = $row['values'];
        }

        return $original;
    }

    /** The chart on screen - the first one when its id is gone (deleted elsewhere). */
    private function chart(): FeeChart
    {
        return app(FeeChartService::class)->find($this->chartId);
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }
}
