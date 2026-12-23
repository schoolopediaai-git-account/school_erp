<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\FeeChart;
use App\Models\FeeChartClass;
use App\Models\FeeChartHead;
use App\Models\FeeGroup;
use App\Models\FeeGroupClass;
use App\Models\FeeHead;
use App\Models\SchoolClass;
use App\Support\Fees\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The school's fee charts on Fee setup (owner, 2026-10-31: "agar school
 * chhote class ka fees structure kuch rakhna chahe to rakh sake, same bade
 * class ke liye bhi").
 *
 * A chart is a partition of the class fee chart, nothing more: which
 * classes are drawn together (fee_chart_classes) and which heads are
 * columns on it (fee_heads.fee_chart_id - null = every chart). Amounts still
 * live in each class's fee group, and billing never reads a chart.
 *
 * Two rules keep a chart from hiding money:
 *
 *   - a class on no chart belongs to the first one (lowest sort_order, then
 *     id), so a school with one chart sees exactly what it saw before;
 *   - a head a class of the chart is priced on (amount above 0 in a group
 *     linked to the class) is always a column of that chart - and moving a
 *     class, or giving a head its own chart, is refused when it would leave
 *     a priced head off its class's chart.
 *
 * A chart per student (owner, 2026-11-01: "class I main kisi student ko ek
 * chart type ka fees assign kar pau and kuch student ko dusre type ka"): a
 * class can be on several charts. The one it was on first is its **main
 * chart** (fee_chart_classes.is_main = 1; a class with no chart row has the
 * first chart as main, as before). The others are **extra charts** for the
 * class, each with its own fee group(s) (fee_groups.fee_chart_id). A group
 * belongs to chart(G, C) = its own fee_chart_id, or the class's main chart
 * when that is empty; a student follows chart(S) = enrollments.fee_chart_id,
 * or the main chart when that is empty (or no longer one of the class's
 * charts). A group bills a student only when the two match - so a school
 * with one chart per class bills exactly as before.
 */
class FeeChartService
{
    /** The name of the chart every school starts with. */
    public const DEFAULT_NAME = 'All classes';

    /** The longest name a chart can have. */
    public const NAME_MAX = 60;

    public function __construct(
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * The school's charts in order. A school with none gets "All classes"
     * first, so there is always one.
     *
     * @return Collection<int, FeeChart>
     */
    public function charts(): Collection
    {
        $charts = $this->ordered();

        if ($charts->isNotEmpty()) {
            return $charts;
        }

        try {
            $made = FeeChart::create(['name' => self::DEFAULT_NAME, 'sort_order' => 1]);

            // The school's first chart: every head made so far is on it.
            foreach (FeeHead::query()->chargeable()->where('is_active', true)->whereNull('system_key')->get() as $head) {
                if (! $head->isForChosen()) {
                    FeeChartHead::query()->firstOrCreate(['fee_chart_id' => $made->id, 'fee_head_id' => $head->id], ['school_id' => $head->school_id]);
                }
            }
        } catch (UniqueConstraintViolationException) {
            // Another request made it a moment ago.
        }

        return $this->ordered();
    }

    /** The first chart: the one a class on no chart belongs to. */
    public function first(): FeeChart
    {
        /** @var FeeChart */
        return $this->charts()->first();
    }

    /** That chart, or the first one when the id is null or not one of the school's. */
    public function find(?int $id): FeeChart
    {
        $charts = $this->charts();

        /** @var FeeChart */
        return ($id === null ? null : $charts->firstWhere('id', $id)) ?? $charts->first();
    }

    /** A new chart, last in the order. */
    public function create(string $name): FeeChart
    {
        // The first chart exists before a second one does - otherwise the
        // new chart would become the first and take every class.
        $charts = $this->charts();
        $name = $this->cleanName($name);
        $this->refuseTaken($name, null);

        $chart = FeeChart::create([
            'name' => $name,
            'sort_order' => (int) $charts->max('sort_order') + 1,
        ]);

        $this->activity->log('fee.chart_created', sprintf('Added the fee chart "%s"', $chart->name), $chart);

        return $chart;
    }

    public function rename(FeeChart $chart, string $name): FeeChart
    {
        $name = $this->cleanName($name);

        if ($name === $chart->name) {
            return $chart;
        }

        $this->refuseTaken($name, (int) $chart->id);

        $old = (string) $chart->name;
        $chart->update(['name' => $name]);

        $this->activity->log('fee.chart_renamed', sprintf('Renamed the fee chart "%s" to "%s"', $old, $name), $chart);

        return $chart;
    }

    /**
     * Remove a chart. Refused for the last one, and while it still holds
     * classes or fee heads of its own.
     */
    public function delete(FeeChart $chart): void
    {
        DB::transaction(function () use ($chart) {
            $charts = $this->charts();

            if ($charts->count() <= 1) {
                throw DomainRefusal::forField('chart', __('A school needs at least one fee chart, so the last one cannot be removed. Rename it instead.'));
            }

            // Any row: classes whose main chart it is, and classes on it as an extra.
            $explicit = FeeChartClass::query()->where('fee_chart_id', $chart->id)->exists();
            // The first chart also holds the classes on no chart that are on the fee chart.
            $implicit = (int) $charts->first()->id === (int) $chart->id
                && array_intersect($this->unplacedClassIds(), $this->linkedClassIds()) !== [];
            // A head on this chart and no other would be left on none.
            $heads = FeeHead::query()->where('is_active', true)
                ->whereIn('id', FeeChartHead::query()->where('fee_chart_id', $chart->id)->select('fee_head_id'))
                ->whereNotIn('id', FeeChartHead::query()->where('fee_chart_id', '!=', $chart->id)->select('fee_head_id'))
                ->exists();

            if ($explicit || $implicit || $heads) {
                throw DomainRefusal::forField('chart', __(
                    '":chart" still has classes or fee heads on it. Move its classes and fee heads to another chart first.',
                    ['chart' => $chart->name],
                ));
            }

            // Its links go with it (fee_chart_heads cascades); a retired head
            // that named it names none.
            FeeChartHead::query()->where('fee_chart_id', $chart->id)->delete();
            FeeHead::withTrashed()->where('fee_chart_id', $chart->id)->update(['fee_chart_id' => null]);
            FeeChartClass::query()->where('fee_chart_id', $chart->id)->delete();

            $chart->delete();

            $this->activity->log('fee.chart_deleted', sprintf('Removed the fee chart "%s"', $chart->name), $chart);
        });
    }

    /**
     * The classes of a chart: those put on it (as their main chart or as an
     * extra one), and - for the first chart - every class with no main chart
     * row. Retired classes included; callers keep the ones they draw.
     *
     * @return list<int>
     */
    public function classIds(FeeChart $chart): array
    {
        $ids = FeeChartClass::query()
            ->where('fee_chart_id', $chart->id)
            ->pluck('school_class_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ((int) $this->first()->id === (int) $chart->id) {
            $ids = [...$ids, ...$this->unplacedClassIds()];
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * The classes on a chart as an extra chart only - some of their
     * students follow it, the rest their main chart.
     *
     * @return list<int>
     */
    public function extraClassIds(FeeChart $chart): array
    {
        $ids = FeeChartClass::query()
            ->where('fee_chart_id', $chart->id)
            ->whereNull('is_main')
            ->pluck('school_class_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        sort($ids);

        return $ids;
    }

    /** The class's main chart: the one it was put on first (the first chart when none). */
    public function chartOf(int $classId): FeeChart
    {
        return $this->find($this->mainChartIds([$classId])[$classId]);
    }

    /**
     * Every chart the class is on: its main chart first, then its extra
     * charts in the school's chart order.
     *
     * @return Collection<int, FeeChart>
     */
    public function chartsOf(int $classId): Collection
    {
        $charts = $this->charts()->keyBy('id');

        return collect($this->classChartIds($classId))
            ->map(fn (int $id) => $charts->get($id))
            ->filter()
            ->values();
    }

    /** Whether this chart is the class's main chart. */
    public function isMain(FeeChart $chart, int $classId): bool
    {
        return (int) $chart->id === $this->mainChartIds([$classId])[$classId];
    }

    /**
     * The charts a student of the class can follow, main first - what
     * "Move to fee chart" offers.
     *
     * @return list<array{id: int, name: string, main: bool}>
     */
    public function chartChoices(int $classId): array
    {
        $main = $this->mainChartIds([$classId])[$classId];

        return $this->chartsOf($classId)
            ->map(fn (FeeChart $c) => ['id' => (int) $c->id, 'name' => (string) $c->name, 'main' => (int) $c->id === $main])
            ->values()
            ->all();
    }

    /**
     * Each class's main chart id: its main row when that chart is still
     * there, otherwise the first chart.
     *
     * @param  list<int>  $classIds
     * @return array<int, int> class id => chart id
     */
    public function mainChartIds(array $classIds): array
    {
        // Read, never made here: billing asks this, and a school that has
        // not opened Fee setup has no chart yet - then every class is on
        // "chart 0", the one first chart to come.
        $charts = $this->ordered();
        $live = $charts->pluck('id')->map(fn ($id) => (int) $id)->all();
        $first = (int) ($charts->first()->id ?? 0);

        $rows = $classIds === [] ? collect() : FeeChartClass::query()
            ->where('is_main', 1)
            ->whereIn('school_class_id', $classIds)
            ->pluck('fee_chart_id', 'school_class_id');

        $out = [];

        foreach ($classIds as $classId) {
            $id = $rows->get($classId);
            $out[(int) $classId] = $id !== null && in_array((int) $id, $live, true) ? (int) $id : $first;
        }

        return $out;
    }

    /**
     * The ids of every chart the class is on: main first, then its extra
     * charts in chart order.
     *
     * @return non-empty-list<int>
     */
    public function classChartIds(int $classId): array
    {
        $main = $this->mainChartIds([$classId])[$classId];
        $order = $this->ordered()->pluck('id')->map(fn ($id) => (int) $id)->all();

        $extras = FeeChartClass::query()
            ->where('school_class_id', $classId)
            ->whereNull('is_main')
            ->pluck('fee_chart_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id !== $main && in_array($id, $order, true))
            ->sortBy(fn (int $id) => array_search($id, $order, true))
            ->values()
            ->all();

        return [$main, ...$extras];
    }

    /**
     * The chart a fee group belongs to for a class - chart(G, C): its own
     * chart, or the class's main chart when it has none.
     *
     * @param  array<int, int>|null  $mains  mainChartIds() already read, to save a query
     */
    public function groupChartId(FeeGroup $group, int $classId, ?array $mains = null): int
    {
        if ($group->fee_chart_id !== null) {
            return (int) $group->fee_chart_id;
        }

        return $mains[$classId] ?? $this->mainChartIds([$classId])[$classId];
    }

    /**
     * The chart a student of the class follows - chart(S): the one on their
     * enrollment when it is still one of the class's charts, otherwise the
     * main chart.
     *
     * @param  list<int>|null  $classChartIds  classChartIds() already read, to save a query
     */
    public function studentChartId(int $classId, ?int $enrollmentChartId, ?array $classChartIds = null): int
    {
        $ids = $classChartIds ?? $this->classChartIds($classId);

        return $enrollmentChartId !== null && in_array($enrollmentChartId, $ids, true) ? $enrollmentChartId : (int) $ids[0];
    }

    /**
     * The fee chart each student follows, by name, for a list of their
     * enrollments - shown against the student on Collect fees (owner,
     * 2026-11-01: "student ke against show karna hai kisko konsa fees chart
     * assign hai"). Empty while the school has one chart: there is nothing to
     * tell apart. Never makes a chart.
     *
     * @param  iterable<Enrollment|null>  $enrollments
     * @return array<int, string> student id => chart name
     */
    public function chartNames(iterable $enrollments): array
    {
        $names = $this->ordered()->pluck('name', 'id');

        if ($names->count() < 2) {
            return [];
        }

        $classCharts = [];
        $out = [];

        foreach ($enrollments as $enrollment) {
            if ($enrollment === null || $enrollment->school_class_id === null) {
                continue;
            }

            $classId = (int) $enrollment->school_class_id;
            $classCharts[$classId] ??= $this->classChartIds($classId);
            $chartId = $this->studentChartId($classId, $enrollment->fee_chart_id === null ? null : (int) $enrollment->fee_chart_id, $classCharts[$classId]);

            if ($names->has($chartId)) {
                $out[(int) $enrollment->student_id] = (string) $names->get($chartId);
            }
        }

        return $out;
    }

    /**
     * Put classes on a chart as their MAIN chart; their extra charts stay as
     * they are. Refused, naming the class, head and amount, when a class is
     * priced (in its main-chart groups) on a head kept on another chart - the
     * head would vanish from the class's chart while its students still pay
     * it. Refused too when a class is already on that chart as an extra one:
     * its two sets of fees would land on one chart.
     *
     * @param  list<int|string>  $classIds
     */
    public function moveClasses(FeeChart $to, array $classIds): void
    {
        $wanted = array_values(array_unique(array_filter(array_map('intval', $classIds), fn (int $id) => $id > 0)));

        if ($wanted === []) {
            throw DomainRefusal::forField('classes', __('Choose at least one class to move.'));
        }

        DB::transaction(function () use ($to, $wanted) {
            // Two desks moving classes take turns.
            FeeChart::query()->lockForUpdate()->get(['id']);

            $to = FeeChart::query()->find($to->id);

            if ($to === null) {
                throw DomainRefusal::forField('chart', __('That fee chart is no longer there. Reload the page.'));
            }

            $classes = SchoolClass::query()->whereIn('id', $wanted)->ordered()->get();

            if ($classes->count() !== count($wanted)) {
                throw DomainRefusal::forField('classes', __('That class is not in this school. Reload the page and choose again.'));
            }

            $asExtra = FeeChartClass::query()
                ->where('fee_chart_id', $to->id)
                ->whereNull('is_main')
                ->whereIn('school_class_id', $wanted)
                ->pluck('school_class_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if ($asExtra !== []) {
                throw DomainRefusal::forField('classes', __(
                    ':classes is already on ":chart" for some of its students. Take it off ":chart" first (the × on its row there), then move it.',
                    ['classes' => $classes->whereIn('id', $asExtra)->pluck('name')->implode(', '), 'chart' => $to->name],
                ));
            }

            foreach ($this->pricedHeads($wanted) as $priced) {
                // Only the main chart moves; an extra chart's fees stay where they are.
                if (! $priced['main']) {
                    continue;
                }

                // The fee goes with the class: its head is put on the new chart too.
                $this->link($priced['head'], $to);
            }

            foreach ($classes as $class) {
                FeeChartClass::query()->updateOrCreate(
                    ['school_class_id' => (int) $class->id, 'is_main' => 1],
                    ['fee_chart_id' => (int) $to->id],
                );
            }

            $this->activity->log('fee.chart_classes_moved', sprintf(
                'Moved to the fee chart "%s": %s',
                $to->name,
                $classes->pluck('name')->implode(', '),
            ), $to);
        });
    }

    // ===================================================== heads on charts

    /**
     * The charts a head is on - its rows in fee_chart_heads, by foreign key
     * (owner, 2026-11-18: no "every chart" - a head is on the charts ticked
     * on its drawer).
     *
     * @return list<int>
     */
    public function linkedChartIds(FeeHead $head): array
    {
        return FeeChartHead::query()
            ->where('fee_head_id', $head->id)
            ->orderBy('fee_chart_id')
            ->pluck('fee_chart_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Put a head on exactly these charts (its drawer's ticks). Refused, with
     * nothing written, when it would leave a chart whose classes are priced
     * on it - type 0 for it there first. A head must be on at least one chart.
     *
     * @param  list<int|string>  $chartIds
     */
    public function setHeadCharts(FeeHead $head, array $chartIds): void
    {
        $wanted = array_values(array_unique(array_filter(array_map('intval', $chartIds), fn (int $id) => $id > 0)));
        $charts = $this->charts()->keyBy('id');

        foreach ($wanted as $id) {
            if (! $charts->has($id)) {
                throw DomainRefusal::forField('fee_chart_id', __('That fee chart is no longer there. Reload the page.'));
            }
        }

        if ($wanted === []) {
            throw DomainRefusal::forField('fee_chart_id', __('Tick at least one fee chart for :head.', ['head' => $head->name]));
        }

        // Classes priced on it keep their chart: it cannot leave that chart.
        $kept = [];
        foreach ($this->pricedOn((int) $head->id) as $priced) {
            if (! in_array($priced['chart_id'], $wanted, true)) {
                $kept[$priced['chart_id']][] = sprintf('%s (%s)', $priced['class'], $this->rupees($priced['amount']));
            }
        }

        if ($kept !== []) {
            $chartId = array_key_first($kept);

            throw DomainRefusal::forField('fee_chart_id', __(
                ':head cannot come off ":chart": classes there pay it - :classes. Type 0 for it on those classes first.',
                ['head' => $head->name, 'chart' => $charts->get($chartId)?->name ?? '?', 'classes' => implode(', ', $kept[$chartId])],
            ));
        }

        DB::transaction(function () use ($head, $wanted) {
            $before = $this->linkedChartIds($head);

            FeeChartHead::query()->where('fee_head_id', $head->id)->whereNotIn('fee_chart_id', $wanted)->delete();

            foreach (array_diff($wanted, $before) as $id) {
                FeeChartHead::query()->firstOrCreate(['fee_chart_id' => $id, 'fee_head_id' => $head->id], ['school_id' => $head->school_id]);
            }

            // The old column names the head's chart when it is on one only.
            $head->forceFill(['fee_chart_id' => count($wanted) === 1 ? $wanted[0] : null])->save();

            // A change of charts, not a new head's first one.
            if ($before !== [] && $before !== $wanted) {
                $names = $this->charts()->whereIn('id', $wanted)->pluck('name')->implode(', ');
                $this->activity->log('fee.head_chart_set', sprintf('%s is now on the fee chart(s): %s', $head->name, $names), $head);
            }
        });
    }

    /**
     * Put a head on one chart only - or, null, on every chart there is now
     * (a head made with no chart named: the quick start, a single-chart school).
     */
    public function setHeadChart(FeeHead $head, ?FeeChart $chart): void
    {
        $this->setHeadCharts($head, $chart === null
            ? $this->charts()->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [(int) $chart->id]);
    }

    /**
     * Why a head cannot go on that chart only, as a refusal - nothing is
     * written. FeeStructureService::saveHead asks before it saves.
     */
    public function refuseHeadChart(FeeHead $head, ?FeeChart $chart): void
    {
        if ($chart === null || ! $head->exists) {
            return;
        }

        if (FeeChart::query()->whereKey($chart->id)->doesntExist()) {
            throw DomainRefusal::forField('fee_chart_id', __('That fee chart is no longer there. Reload the page.'));
        }

        $outside = [];

        foreach ($this->pricedOn((int) $head->id) as $priced) {
            if ($priced['chart_id'] !== (int) $chart->id) {
                $outside[] = sprintf('%s (%s)', $priced['class'], $this->rupees($priced['amount']));
            }
        }

        if ($outside !== []) {
            throw DomainRefusal::forField('fee_chart_id', __(
                ':head cannot show on ":chart" only: classes on another chart pay it - :classes. Type 0 for it on those classes first, or tick those charts too.',
                ['head' => $head->name, 'chart' => $chart->name, 'classes' => implode(', ', $outside)],
            ));
        }
    }

    /**
     * The heads a chart draws: those linked to it, and any head a class of
     * this chart is priced on - nothing billed is ever hidden.
     *
     * @return list<int>
     */
    public function headIdsFor(FeeChart $chart): array
    {
        $ids = FeeChartHead::query()
            ->where('fee_chart_id', $chart->id)
            ->pluck('fee_head_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // Only a price in a group of THIS chart: a class here as an extra does
        // not bring its main chart's heads along, nor the other way round.
        foreach ($this->pricedHeads($this->classIds($chart)) as $priced) {
            if ($priced['chart_id'] === (int) $chart->id) {
                $ids[] = (int) $priced['head']->id;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /** Take a head off one chart - its column's × (FeeChartHeadService), after its amounts there went to 0. */
    public function hideHead(FeeHead $head, FeeChart $chart): void
    {
        FeeChartHead::query()->where('fee_head_id', $head->id)->where('fee_chart_id', $chart->id)->delete();

        $left = $this->linkedChartIds($head);
        $head->forceFill(['fee_chart_id' => count($left) === 1 ? $left[0] : null])->save();

        $this->activity->log('fee.head_chart_hidden', sprintf('%s taken off the fee chart "%s"', $head->name, $chart->name), $head);
    }

    /**
     * Put an existing head on this chart too (the "Other fee heads" list
     * under + Fee head). No other chart changes.
     */
    public function addHeadToChart(FeeHead $head, FeeChart $chart): void
    {
        DB::transaction(function () use ($head, $chart) {
            $head = FeeHead::query()->lockForUpdate()->findOrFail($head->id);

            if (in_array((int) $chart->id, $this->linkedChartIds($head), true)) {
                return;
            }

            $this->link($head, $chart);

            $this->activity->log('fee.head_chart_added', sprintf('%s added to the fee chart "%s"', $head->name, $chart->name), $head);
        });
    }

    /** Put a head taken off a chart back on it. */
    public function unhideHead(FeeHead $head, FeeChart $chart): void
    {
        $this->link($head, $chart);

        $this->activity->log('fee.head_chart_shown', sprintf('%s put back on the fee chart "%s"', $head->name, $chart->name), $head);
    }

    /** Nothing to clear any more: a head is on the charts it is linked to (kept for older callers). */
    public function clearHides(FeeHead $head): void {}

    /** One more chart for a head; the old column follows (its chart when it is on one only). */
    private function link(FeeHead $head, FeeChart $chart): void
    {
        FeeChartHead::query()->firstOrCreate(['fee_chart_id' => $chart->id, 'fee_head_id' => $head->id], ['school_id' => $head->school_id]);

        $left = $this->linkedChartIds($head);
        $head->forceFill(['fee_chart_id' => count($left) === 1 ? $left[0] : null])->save();
    }

    // ============================================================= internal

    /** @return Collection<int, FeeChart> */
    private function ordered(): Collection
    {
        return FeeChart::query()->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * Every head priced (above 0) on these classes, through their active
     * groups - with the chart the price is on (chart(G, C)), and whether the
     * group is a main-chart group (no chart of its own).
     *
     * @param  list<int>  $classIds
     * @return list<array{class_id: int, chart_id: int, main: bool, head: FeeHead, amount: float}>
     */
    private function pricedHeads(array $classIds): array
    {
        if ($classIds === []) {
            return [];
        }

        $out = [];
        $mains = $this->mainChartIds($classIds);
        $groups = FeeGroup::query()
            ->active()
            ->whereHas('classes', fn ($q) => $q->whereIn('school_classes.id', $classIds))
            ->with(['heads', 'classes'])
            ->get();

        foreach ($groups as $group) {
            foreach ($group->classes as $class) {
                if (! in_array((int) $class->id, $classIds, true)) {
                    continue;
                }

                foreach ($group->heads as $head) {
                    $amount = Money::paise((float) $head->pivot->amount);

                    if ($amount > 0) {
                        $out[] = [
                            'class_id' => (int) $class->id,
                            'chart_id' => $this->groupChartId($group, (int) $class->id, $mains),
                            'main' => $group->fee_chart_id === null,
                            'head' => $head,
                            'amount' => $amount,
                        ];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Every class priced (above 0) on a head, through active groups - with
     * the chart the price is on (chart(G, C)).
     *
     * @return list<array{class_id: int, class: string, chart_id: int, amount: float}>
     */
    private function pricedOn(int $headId): array
    {
        $out = [];
        $groups = FeeGroup::query()
            ->active()
            ->whereHas('heads', fn ($q) => $q->where('fee_heads.id', $headId))
            ->with(['heads', 'classes'])
            ->get();

        foreach ($groups as $group) {
            $amount = Money::paise((float) ($group->heads->firstWhere('id', $headId)?->pivot->amount ?? 0));

            if ($amount <= 0) {
                continue;
            }

            foreach ($group->classes as $class) {
                $out[] = [
                    'class_id' => (int) $class->id,
                    'class' => (string) $class->name,
                    'chart_id' => $this->groupChartId($group, (int) $class->id),
                    'amount' => $amount,
                ];
            }
        }

        return $out;
    }

    /** @return list<int> the school's classes with no main chart row (or one on a removed chart) */
    private function unplacedClassIds(): array
    {
        $placed = FeeChartClass::query()
            ->where('is_main', 1)
            ->whereIn('fee_chart_id', FeeChart::query()->select('id'))
            ->pluck('school_class_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return SchoolClass::query()
            ->whereNotIn('id', $placed ?: [0])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return list<int> classes an active fee group is linked to (on the class fee chart) */
    private function linkedClassIds(): array
    {
        return FeeGroupClass::query()
            ->whereHas('group', fn ($q) => $q->where('is_active', true))
            ->pluck('school_class_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** "₹12,000", or "₹12,000.50" when there are paise. */
    private function rupees(float $amount): string
    {
        return Money::rupees($amount, paise: fmod(round($amount * 100), 100.0) !== 0.0);
    }

    /** One space between words; refused when blank or too long. */
    private function cleanName(string $name): string
    {
        $name = preg_replace('/\s+/u', ' ', trim($name)) ?? '';

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Give the fee chart a name, like "Junior classes".'));
        }

        if (mb_strlen($name) > self::NAME_MAX) {
            throw DomainRefusal::forField('name', __('Keep the fee chart name to :max letters or fewer.', ['max' => self::NAME_MAX]));
        }

        return $name;
    }

    /** Refused when another chart already has the name - case and spaces do not count. */
    private function refuseTaken(string $name, ?int $exceptId): void
    {
        $wanted = mb_strtolower($name);

        $clash = FeeChart::query()
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->get(['id', 'name'])
            ->first(fn (FeeChart $c) => mb_strtolower((string) $c->name) === $wanted);

        if ($clash !== null) {
            throw DomainRefusal::forField('name', __('There is already a fee chart called ":name". Give this one a different name.', ['name' => $clash->name]));
        }
    }
}
