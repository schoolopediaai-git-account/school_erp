<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\FeeChart;
use App\Services\FeeChartClassService;
use App\Services\FeeChartService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * "+ New fee chart" and "Change <chart>" on the class fee chart (owner,
 * 2026-10-31: "chhote class ka fees structure alag rakh sake, bade class ke
 * liye bhi alag").
 *
 * A fee chart is a name and the classes on it; it looks just like the first
 * one. The drawer takes the name and a tick list of every class, each saying
 * where it is now - this chart, another chart, or not on any chart yet:
 *
 *   - a ticked class from another chart moves here (FeeChartService::
 *     moveClasses - refused, naming the heads, while it has amounts for a
 *     head shown only on its old chart);
 *   - a ticked class on no chart yet is put on this one, with its own fee
 *     group (FeeChartClassService::add);
 *   - a class unticked from this chart goes to the chart picked under the
 *     list.
 *
 * All of it is one transaction: a refusal half-way leaves nothing changed,
 * and the refusal's own sentence is shown in the drawer. Delete asks first
 * in the app's modal; the service refuses the last chart and a chart that
 * still has classes or heads of its own.
 *
 * A class can also sit on a chart as an extra chart (owner, 2026-11-01),
 * put there with "Add class" on the chart itself. The ticks here keep
 * meaning a class's MAIN chart: a class on this chart as an extra is listed
 * without a tick ("also here - take it off with x on the chart"), and is
 * never moved or added by this drawer.
 *
 * Thin (ADR-002): FeeChartService and FeeChartClassService do the work.
 */
class FeeChartDrawer extends Component
{
    use InteractsWithToasts;

    #[Locked]
    public bool $open = false;

    /** The chart being changed; null while a new one is made. */
    #[Locked]
    public ?int $chartId = null;

    public string $name = '';

    /** @var list<int|string> the classes ticked to be on this chart */
    public array $picked = [];

    /** Where the classes unticked from this chart go: a chart id. */
    public string $goesTo = '';

    /** A refusal from the services, shown in the drawer as it was said. */
    #[Locked]
    public ?string $refusal = null;

    #[Locked]
    public bool $confirmingDelete = false;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);
    }

    #[On('open-fee-chart')]
    public function openChart(?int $id = null): void
    {
        $this->resetErrorBag();
        $this->refusal = null;
        $this->confirmingDelete = false;

        $charts = app(FeeChartService::class);

        if ($id === null) {
            if ($this->denies('fees.setup:add')) {
                return;
            }

            $this->chartId = null;
            $this->name = '';
            $this->picked = [];
        } else {
            $chart = $charts->charts()->firstWhere('id', $id);

            if ($chart === null) {
                $this->toastError(__('That fee chart is no longer there. Reload the page.'));

                return;
            }

            $this->chartId = (int) $chart->id;
            $this->name = (string) $chart->name;
            $this->picked = $this->onChart($chart);
        }

        $this->goesTo = '';
        $this->open = true;
    }

    public function close(): void
    {
        $this->open = false;
        $this->chartId = null;
        $this->name = '';
        $this->picked = [];
        $this->goesTo = '';
        $this->refusal = null;
        $this->confirmingDelete = false;
        $this->resetErrorBag();
    }

    public function updatedName(): void
    {
        $this->resetErrorBag('name');
    }

    public function save(FeeChartService $charts, FeeChartClassService $chartClasses): void
    {
        $this->refusal = null;
        $isNew = $this->chartId === null;

        if ($this->denies($isNew ? 'fees.setup:add' : 'fees.setup:edit')) {
            return;
        }

        $session = $this->session();

        if ($session === null || $session->isClosed()) {
            $this->refusal = __('This session is closed, so its fee charts cannot change.');

            return;
        }

        $this->name = trim($this->name);

        $this->validate(
            ['name' => ['required', 'string', 'max:60']],
            ['name.required' => __('Type a name for the chart, like Junior classes.')],
            ['name' => __('name')],
        );

        $chart = $isNew ? null : $charts->charts()->firstWhere('id', $this->chartId);

        if (! $isNew && $chart === null) {
            $this->refusal = __('That fee chart is no longer there. Reload the page.');

            return;
        }

        $picked = array_values(array_unique(array_filter(array_map('intval', $this->picked), fn (int $id) => $id > 0)));
        // A class here as an extra chart is not this drawer's to move: its tick is not offered.
        $picked = array_values(array_diff($picked, $chart === null ? [] : $charts->extraClassIds($chart)));
        $notYet = array_values(array_intersect($picked, $this->unplaced()));
        $before = $chart === null ? [] : $this->onChart($chart);
        $leaving = array_values(array_diff($before, $picked));
        $coming = array_values(array_diff($picked, $before, $notYet));

        // Putting a class on the fee chart for the first time gives it a fee group: an Add.
        if ($notYet !== [] && $this->denies('fees.setup:add')) {
            return;
        }

        $destination = null;

        if ($leaving !== []) {
            $destination = $this->destination($charts, $chart);

            if ($destination === null) {
                $this->addError('goesTo', __('Pick the chart the unticked classes go to.'));

                return;
            }
        }

        try {
            $saved = DB::transaction(function () use ($charts, $chartClasses, $chart, $session, $notYet, $leaving, $coming, $destination): FeeChart {
                if ($chart === null) {
                    $chart = $charts->create($this->name);
                } elseif ($chart->name !== $this->name) {
                    $charts->rename($chart, $this->name);
                }

                if ($leaving !== [] && $destination !== null) {
                    $charts->moveClasses($destination, $leaving);
                }

                if ($coming !== []) {
                    $charts->moveClasses($chart, $coming);
                }

                if ($notYet !== []) {
                    $chartClasses->add($notYet, $session, $chart);
                }

                return $chart;
            });
        } catch (DomainRefusal $refusal) {
            in_array($refusal->field, ['name', 'code'], true)
                ? $this->addError('name', $refusal->getMessage())
                : $this->refusal = $refusal->getMessage();

            return;
        }

        $this->close();
        $this->dispatch('fee-charts-changed', open: $isNew ? (int) $saved->id : null);
        $this->dispatch('fee-setup-changed');

        $this->toast($isNew
            ? __(':chart made. Type its fees on the chart and press Save fees.', ['chart' => $saved->name])
            : __(':chart saved.', ['chart' => $saved->name]));
    }

    public function askDelete(): void
    {
        if ($this->denies('fees.setup:delete')) {
            return;
        }

        $this->refusal = null;
        $this->confirmingDelete = $this->chartId !== null;
    }

    public function cancelDelete(): void
    {
        $this->confirmingDelete = false;
    }

    public function delete(FeeChartService $charts): void
    {
        $this->confirmingDelete = false;

        if ($this->denies('fees.setup:delete')) {
            return;
        }

        $chart = $this->chartId === null ? null : $charts->charts()->firstWhere('id', $this->chartId);

        if ($chart === null) {
            return;
        }

        $name = (string) $chart->name;

        try {
            $charts->delete($chart);
        } catch (DomainRefusal $refusal) {
            $this->refusal = $refusal->getMessage();

            return;
        }

        $this->close();
        $this->dispatch('fee-charts-changed');
        $this->dispatch('fee-setup-changed');
        $this->toast(__(':chart deleted.', ['chart' => $name]));
    }

    public function render(FeeChartService $charts, FeeChartClassService $chartClasses)
    {
        $all = $this->open ? $charts->charts() : collect();
        $chart = $this->chartId === null ? null : $all->firstWhere('id', $this->chartId);

        // Every class, in the school's order, with the chart it is on now.
        $classes = [];

        if ($this->open) {
            foreach ($all as $item) {
                $extras = $charts->extraClassIds($item);

                foreach ($chartClasses->classes($item) as $class) {
                    if (in_array((int) $class->id, $extras, true)) {
                        continue;
                    }

                    $classes[(int) $class->id] = [
                        'id' => (int) $class->id,
                        'name' => (string) $class->name,
                        'sequence' => (int) $class->sequence,
                        'chart_id' => (int) $item->id,
                        'where' => (int) $item->id === $this->chartId ? null : __('Now on :chart', ['chart' => $item->name]),
                        'extra' => false,
                    ];
                }
            }

            // In the school's class order across the charts.
            uasort($classes, fn (array $a, array $b) => [$a['sequence'], $a['name']] <=> [$b['sequence'], $b['name']]);

            // A class on this chart as an extra chart: shown, without a tick.
            if ($chart !== null) {
                foreach ($charts->extraClassIds($chart) as $id) {
                    if (isset($classes[(int) $id])) {
                        $classes[(int) $id]['extra'] = true;
                        $classes[(int) $id]['where'] = __('Also on this chart. Its first chart is :chart. To take it off this chart, press × on its row on the chart.', ['chart' => $charts->chartOf((int) $id)->name]);
                    }
                }
            }

            // The classes on no chart yet come last, already in class order.
            $names = $chartClasses->addable(null);

            foreach ($this->unplaced() as $id) {
                $classes[$id] ??= [
                    'id' => $id,
                    'name' => (string) ($names[$id] ?? ''),
                    'sequence' => PHP_INT_MAX,
                    'chart_id' => null,
                    'where' => __('Not on any chart yet'),
                    'extra' => false,
                ];
            }
        }

        $picked = array_map('intval', $this->picked);
        $before = $chart === null ? [] : $this->onChart($chart);
        $leaving = array_values(array_diff($before, $picked));
        $others = $all->reject(fn (FeeChart $c) => (int) $c->id === $this->chartId)
            ->mapWithKeys(fn (FeeChart $c) => [(string) $c->id => (string) $c->name])
            ->all();

        $closed = $this->session()?->isClosed() ?? true;

        return view('livewire.fees.fee-chart-drawer', [
            'chart' => $chart,
            'classes' => array_values($classes),
            'leaving' => array_values(array_intersect_key(array_column($classes, 'name', 'id'), array_flip($leaving))),
            'others' => $others,
            'closed' => $closed,
            'canSave' => Gate::allows($this->chartId === null ? 'fees.setup:add' : 'fees.setup:edit'),
            'canDelete' => $chart !== null && $all->count() > 1 && Gate::allows('fees.setup:delete'),
        ]);
    }

    /** The chart the unticked classes go to: the one picked, or the only other one. */
    private function destination(FeeChartService $charts, ?FeeChart $chart): ?FeeChart
    {
        $others = $charts->charts()->reject(fn (FeeChart $c) => $chart !== null && (int) $c->id === (int) $chart->id)->values();

        if ($others->count() === 1) {
            return $others->first();
        }

        return $this->goesTo === '' ? null : $others->firstWhere('id', (int) $this->goesTo);
    }

    /**
     * The classes on the class fee chart that sit on this chart - not the
     * classes on no chart yet, which FeeChartService counts as the first's.
     *
     * @return list<int>
     */
    private function onChart(FeeChart $chart): array
    {
        $extras = app(FeeChartService::class)->extraClassIds($chart);

        return app(FeeChartClassService::class)->classes($chart)
            ->map(fn ($class) => (int) $class->id)
            ->reject(fn (int $id) => in_array($id, $extras, true))
            ->values()
            ->all();
    }

    /**
     * The classes on no fee chart at all - not on the class fee chart yet.
     * Worked out from every chart's classes, so a class on another chart
     * (which "Add class" now offers) is never counted here.
     *
     * @return list<int>
     */
    private function unplaced(): array
    {
        $onSome = app(FeeChartService::class)->charts()
            ->flatMap(fn (FeeChart $chart) => app(FeeChartClassService::class)->classes($chart)->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_diff(array_map('intval', array_keys(app(FeeChartClassService::class)->addable(null))), $onSome));
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }
}
