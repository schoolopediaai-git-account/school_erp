<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeChart;
use App\Models\FeeChartClass;
use App\Models\FeeGroup;
use App\Models\FeeGroupClass;
use App\Models\SchoolClass;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which classes are on the class fee chart (owner, 2026-10-13: "class add
 * karne ka dropdown type se add karne").
 *
 * A class is on the chart when an active fee group is linked to it
 * (FeeGroupClass) - nothing else is stored. Adding a class gives it its own
 * empty group, "<Class> Fee", linked to it; its amounts are then typed on the
 * chart. Taking a class off unlinks it, and a group no other class uses goes
 * with it (FeeGroupService::deleteGroup - deleted, or retired once anybody
 * has had it). A class whose students were given fees through its group this
 * session is refused: those bills name the group.
 *
 * Nothing here bills anybody; "Give fees to students" does that.
 *
 * Fee charts (FeeChartService, 2026-10-31): given a fee chart, classes()
 * is that chart's classes only, and add() puts the classes on it. A class
 * on the fee chart has one main chart, and changing it is a move
 * (FeeChartService::moveClasses).
 *
 * A chart per student (owner, 2026-11-01): a class already on one chart can
 * be added to another as an **extra** chart for some of its students. It
 * gets its own empty group there, "<Class> Fee - <Chart>" (fee_chart_id =
 * that chart), so its amounts on that chart are its own. Taking it off that
 * chart takes those groups away and sends its students on that chart back
 * to the main chart - refused while anybody was billed through them.
 */
class FeeChartClassService
{
    public function __construct(
        private readonly FeeGroupService $groups,
        private readonly FeeAssignmentService $assignments,
        private readonly ActivityLogger $activity,
        private readonly FeeChartService $charts,
    ) {}

    /**
     * The classes on the chart, in the school's class order - given a fee
     * chart, only that chart's.
     *
     * @return Collection<int, SchoolClass>
     */
    public function classes(?FeeChart $chart = null): Collection
    {
        return SchoolClass::query()
            ->where('is_active', true)
            ->whereIn('id', $this->linkedClassIds() ?: [0])
            ->when($chart !== null, fn ($q) => $q->whereIn('id', $this->charts->classIds($chart) ?: [0]))
            ->ordered()
            ->get();
    }

    /**
     * The school's classes not on this chart - what "Add class" offers: the
     * classes on no chart at all, and (given a chart) the classes on another
     * chart, which are added here as an extra chart. Without a chart, only
     * the classes on no chart.
     *
     * @return array<int, string> class id => name
     */
    public function addable(?FeeChart $chart = null): array
    {
        $linked = $this->linkedClassIds();
        $onThis = $chart === null ? [] : $this->onChart($chart);

        return SchoolClass::query()
            ->where('is_active', true)
            ->when(
                $chart === null,
                fn ($q) => $q->whereNotIn('id', $linked ?: [0]),
                fn ($q) => $q->whereNotIn('id', $onThis ?: [0]),
            )
            ->ordered()
            ->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])
            ->all();
    }

    /**
     * The addable classes that are already on another chart, with the name
     * of their main chart - "Class I (also on Junior classes)".
     *
     * @return array<int, string> class id => main chart name
     */
    public function elsewhere(FeeChart $chart): array
    {
        $linked = $this->linkedClassIds();
        $out = [];

        foreach (array_keys($this->addable($chart)) as $classId) {
            if (in_array($classId, $linked, true)) {
                $out[$classId] = (string) $this->charts->chartOf($classId)->name;
            }
        }

        return $out;
    }

    /**
     * Put classes on the chart: each one without a linked group gets its own,
     * "<Class> Fee" ("<Class> Fee 2" when that name is taken by a group given
     * by ticks). A class already on the chart is left as it is.
     *
     * Given a fee chart, the classes added go on it. A class already on
     * another chart goes on this one as an extra chart, with its own empty
     * group "<Class> Fee - <Chart>" belonging to this chart.
     *
     * @param  list<int|string>  $classIds
     * @return list<string> the names of the classes added
     */
    public function add(array $classIds, AcademicSession $session, ?FeeChart $chart = null): array
    {
        $this->assignments->refuseIfClosed($session);

        $wanted = array_values(array_unique(array_filter(array_map('intval', $classIds), fn (int $id) => $id > 0)));

        if ($wanted === []) {
            throw DomainRefusal::forField('classes', __('Choose at least one class to add.'));
        }

        return DB::transaction(function () use ($wanted, $chart) {
            // Two desks adding the same class take turns; the second finds it linked.
            FeeGroup::query()->lockForUpdate()->get(['id']);

            $classes = SchoolClass::query()->where('is_active', true)->whereIn('id', $wanted)->ordered()->get();

            if ($classes->count() !== count($wanted)) {
                throw DomainRefusal::forField('classes', __('That class is not in use in this school. Reload the page and choose again.'));
            }

            $linked = $this->linkedClassIds();
            $onThis = $chart === null ? [] : $this->onChart($chart);
            $added = [];
            $addedIds = [];
            $extras = [];

            foreach ($classes as $class) {
                if (in_array((int) $class->id, $linked, true)) {
                    // On another chart already: an extra chart for some of its students.
                    if ($chart !== null && ! in_array((int) $class->id, $onThis, true)) {
                        $this->addExtra($class, $chart);
                        $added[] = (string) $class->name;
                        $extras[] = (string) $class->name;
                    }

                    continue;
                }

                $group = $this->groups->saveGroup(['name' => $this->freeName((string) $class->name)]);
                $this->groups->setClasses($group, [(int) $class->id]);
                $added[] = (string) $class->name;
                $addedIds[] = (int) $class->id;
            }

            // Their groups are empty, so nothing priced can refuse the move.
            if ($chart !== null && $addedIds !== []) {
                $this->charts->moveClasses($chart, $addedIds);
            }

            if ($added !== []) {
                $this->activity->log('fee.chart_classes_added', $extras === []
                    ? sprintf('Added to the class fee chart: %s', implode(', ', $added))
                    : sprintf('Added to the class fee chart: %s (also on another chart: %s)', implode(', ', $added), implode(', ', $extras)));
            }

            return $added;
        });
    }

    /**
     * Put a class already on another chart on this one as an extra chart,
     * with its own empty group belonging to this chart.
     */
    private function addExtra(SchoolClass $class, FeeChart $chart): void
    {
        $group = $this->groups->saveGroup(['name' => $this->freeName((string) $class->name, (string) $chart->name)]);
        $group->forceFill(['fee_chart_id' => (int) $chart->id])->save();
        $this->groups->setClasses($group, [(int) $class->id]);

        try {
            FeeChartClass::query()->create([
                'fee_chart_id' => (int) $chart->id,
                'school_class_id' => (int) $class->id,
                'is_main' => null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Put there by another desk a moment ago - the same answer.
        }
    }

    /**
     * Take a class off the chart. Refused, naming the group and how many
     * students, while any student of the class this session was given fees
     * through one of its groups.
     *
     * Given a chart the class is on as an extra chart, only that chart is
     * taken away: its groups for the class, and the class's students on it
     * this session go back to the main chart. Otherwise (its main chart, or
     * no chart given) the class comes off the fee chart altogether - refused
     * while it is still on an extra chart.
     */
    public function remove(int $classId, AcademicSession $session, ?FeeChart $chart = null): void
    {
        $this->assignments->refuseIfClosed($session);

        DB::transaction(function () use ($classId, $session, $chart) {
            FeeGroup::query()->lockForUpdate()->get(['id']);

            $class = SchoolClass::query()->find($classId);

            if ($class === null) {
                throw DomainRefusal::forField('classes', __('That class is not in this school. Reload the page.'));
            }

            $extra = $chart !== null && FeeChartClass::query()
                ->where('fee_chart_id', $chart->id)
                ->where('school_class_id', $classId)
                ->whereNull('is_main')
                ->exists();

            if ($extra) {
                /** @var FeeChart $chart */
                $this->removeExtra($class, $chart, $session);

                return;
            }

            $otherCharts = array_slice($this->charts->classChartIds($classId), 1);

            if ($otherCharts !== []) {
                $names = $this->charts->charts()->whereIn('id', $otherCharts)->pluck('name')->implode('", "');

                throw DomainRefusal::forField('classes', __(
                    ':class is also on the ":charts" fee chart. Take it off there first.',
                    ['class' => $class->name, 'charts' => $names],
                ));
            }

            $groups = FeeGroup::query()
                ->active()
                ->whereHas('classes', fn ($q) => $q->where('school_classes.id', $classId))
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();

            foreach ($groups as $group) {
                $billed = $this->billedThrough($group, $classId, $session);

                if ($billed > 0) {
                    throw DomainRefusal::forField('classes', __(
                        ':class cannot come off the chart: :students given fees through ":group" this session. Take the fees off them on Who pays what (Unassign) first, or keep the class on the chart.',
                        [
                            'class' => $class->name,
                            'students' => trans_choice('{1}1 student was|[2,*]:count students were', $billed, ['count' => $billed]),
                            'group' => $group->name,
                        ],
                    ));
                }
            }

            foreach ($groups as $group) {
                FeeGroupClass::query()->where('fee_group_id', $group->id)->where('school_class_id', $classId)->delete();

                // Used by no other class: it was this class's, and it goes too.
                if (! FeeGroupClass::query()->where('fee_group_id', $group->id)->exists()) {
                    $this->groups->deleteGroup($group);
                }
            }

            // Off the fee chart, it is on no fee chart either.
            FeeChartClass::query()->where('school_class_id', $classId)->delete();

            $this->activity->log('fee.chart_class_removed', sprintf('Took %s off the class fee chart', $class->name));
        });
    }

    /**
     * Take a class off one of its extra charts, inside the caller's
     * transaction: that chart's groups for the class are unlinked (and go
     * when no other class uses them), its students on that chart this
     * session follow the main chart again, and the extra row goes.
     */
    private function removeExtra(SchoolClass $class, FeeChart $chart, AcademicSession $session): void
    {
        $classId = (int) $class->id;

        $groups = FeeGroup::query()
            ->active()
            ->where('fee_chart_id', $chart->id)
            ->whereHas('classes', fn ($q) => $q->where('school_classes.id', $classId))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        foreach ($groups as $group) {
            $billed = $this->billedThrough($group, $classId, $session);

            if ($billed > 0) {
                throw DomainRefusal::forField('classes', __(
                    ':class cannot come off ":chart": :students given fees through ":group" this session. Move them to another fee chart on Give fees first, or keep the class on this chart.',
                    [
                        'class' => $class->name,
                        'chart' => $chart->name,
                        'students' => trans_choice('{1}1 student was|[2,*]:count students were', $billed, ['count' => $billed]),
                        'group' => $group->name,
                    ],
                ));
            }
        }

        foreach ($groups as $group) {
            FeeGroupClass::query()->where('fee_group_id', $group->id)->where('school_class_id', $classId)->delete();

            if (! FeeGroupClass::query()->where('fee_group_id', $group->id)->exists()) {
                $this->groups->deleteGroup($group);
            }
        }

        $moved = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('school_class_id', $classId)
            ->where('fee_chart_id', $chart->id)
            ->update(['fee_chart_id' => null]);

        FeeChartClass::query()
            ->where('fee_chart_id', $chart->id)
            ->where('school_class_id', $classId)
            ->whereNull('is_main')
            ->delete();

        $this->activity->log('fee.chart_class_removed', sprintf(
            'Took %s off the fee chart "%s"%s',
            $class->name,
            $chart->name,
            $moved > 0 ? sprintf(' (%d student(s) back on the main chart)', $moved) : '',
        ));
    }

    /**
     * The classes on this chart - main or extra, and for the first chart the
     * classes with no chart - that are on the class fee chart at all.
     *
     * @return list<int>
     */
    private function onChart(FeeChart $chart): array
    {
        return array_values(array_intersect($this->charts->classIds($chart), $this->linkedClassIds()));
    }

    /** Students of the class this session given fees through the group, and not taken off. */
    private function billedThrough(FeeGroup $group, int $classId, AcademicSession $session): int
    {
        return FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->where('fee_group_id', $group->id)
            ->active()
            ->whereIn('student_id', Enrollment::query()
                ->where('academic_session_id', $session->id)
                ->where('school_class_id', $classId)
                ->select('student_id'))
            ->distinct()
            ->count('student_id');
    }

    /** @return list<int> classes an active group is linked to */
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

    /**
     * "Class I Fee", or "Class I Fee 2" when an active group already has that
     * name. With a chart (an extra chart for the class): "Class I Fee - Akashwani".
     */
    private function freeName(string $className, ?string $chartName = null): string
    {
        $base = mb_substr($chartName === null
            ? sprintf('%s Fee', $className)
            : sprintf('%s Fee - %s', $className, $chartName), 0, 76);
        $name = $base;
        $n = 2;

        while (FeeGroup::query()->active()->where('name', $name)->exists()) {
            $name = $base.' '.$n++;
        }

        return $name;
    }
}
