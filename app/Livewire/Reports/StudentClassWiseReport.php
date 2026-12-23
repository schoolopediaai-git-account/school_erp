<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Livewire\Students\Concerns\FiltersClassAndSection;
use App\Livewire\Students\IncompleteData;
use App\Models\SchoolClass;
use App\Services\Reports\Breakdowns\Breakdown;
use App\Services\Reports\Breakdowns\Breakdowns;
use App\Services\Reports\StudentClassWiseExport;
use App\Support\Access\TeachingScope;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports -> Students · class-wise: the students on this session's roll split
 * by one Report - a student detail (gender, house ...), attendance, exam
 * result, subject marks, fees or library - drilled down a level at a time:
 *
 *   all classes (a bar per class)  ->  one class (a donut, a bar per section)
 *   ->  the students in one value (a list).
 *
 * Every level is in the URL (report, f[...], class, section, value), so the
 * back button and a bookmark land on the same view. An old link's
 * `detail=gender` still opens Student details by that detail.
 *
 * Thin (ADR-002): what a student falls in, the counts and the list are the
 * chosen Breakdown's (App\Services\Reports\Breakdowns). It rides on the
 * Incomplete data ability, and like that page it is never a parent's.
 */
class StudentClassWiseReport extends Component
{
    use FiltersClassAndSection;
    use WithPagination;

    public const LAYOUTS = ['both', 'chart', 'table'];

    /** The Breakdown key: details, attendance, result ... */
    #[Url]
    public string $report = Breakdowns::DEFAULT;

    /**
     * The report's own filters, by the names its filters() declares.
     *
     * @var array<string, string|null>
     */
    #[Url]
    public array $f = [];

    /** Old links only (?detail=gender): read once into f[detail], then emptied. */
    #[Url(except: '')]
    public string $detail = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** A value key of the report; '' until one is opened. */
    #[Url]
    public string $value = '';

    #[Url]
    public string $layout = 'both';

    public function mount(): void
    {
        abort_unless(Gate::allows('students.incomplete'), 403);
        abort_if(IncompleteData::isParent(), 403);

        if (Breakdowns::get($this->report) === null) {
            $this->report = Breakdowns::DEFAULT;
        }

        if ($this->detail !== '') {
            if ($this->report === Breakdowns::DEFAULT && ! isset($this->f['detail'])) {
                $this->f['detail'] = $this->detail;
            }
            $this->detail = '';
        }

        $this->f = Breakdowns::clean($this->kind(), $this->f);

        if (! in_array($this->layout, self::LAYOUTS, true)) {
            $this->layout = 'both';
        }

        $this->keepFiltersInScope();
        $this->keepValueKnown();
    }

    /** A new report keeps the class and section but starts from its own defaults, no value. */
    public function updatedReport(): void
    {
        if (Breakdowns::get($this->report) === null) {
            $this->report = Breakdowns::DEFAULT;
        }

        $this->f = Breakdowns::clean($this->kind(), []);
        $this->value = '';
        $this->resetPage();
    }

    /** A changed report filter (a detail, a date ...) starts with no value. */
    public function updatedF(): void
    {
        $this->f = Breakdowns::clean($this->kind(), $this->f);
        $this->value = '';
        $this->resetPage();
    }

    /** A new class empties the section (as everywhere) and the value. */
    public function updatedClass(): void
    {
        $this->section = null;
        $this->value = '';
        $this->keepFiltersInScope();
        $this->resetPage();
    }

    public function updatedSection(): void
    {
        $this->keepFiltersInScope();
        $this->resetPage();
    }

    public function updatedLayout(): void
    {
        if (! in_array($this->layout, self::LAYOUTS, true)) {
            $this->layout = 'both';
        }
    }

    /** A click on a chart: bar per class, bar per section, or a donut slice. */
    public function chartClick(string $chart, mixed $id = null, mixed $seriesId = null): void
    {
        match ($chart) {
            'by-class' => $this->openClass((int) $id, is_scalar($seriesId) ? (string) $seriesId : null),
            'by-section' => $this->openSection((int) $id, is_scalar($seriesId) ? (string) $seriesId : null),
            'breakup' => is_scalar($id) ? $this->openValue((string) $id) : null,
            default => null,
        };
    }

    /** Down to one class - and to one value of it, when one is given. */
    public function openClass(int $classId, ?string $value = null): void
    {
        if (! array_key_exists($classId, $this->classOptions())) {
            return;
        }

        $this->class = $classId;
        $this->section = null;
        $this->value = '';
        $this->openValue($value);
    }

    /** Down to one section of the class (0 is "no section": the class only). */
    public function openSection(int $sectionId, ?string $value = null): void
    {
        if ($sectionId > 0 && array_key_exists($sectionId, $this->sectionOptions())) {
            $this->section = $sectionId;
        }

        $this->value = '';
        $this->openValue($value);
    }

    /** The students in one value, in the class and section chosen. */
    public function openValue(?string $value): void
    {
        $this->resetPage();

        if ($value === null || $value === '' || ! array_key_exists($value, $this->knownValues())) {
            return;
        }

        $this->value = $value;
    }

    /** A crumb: back to every class, the class, or its section. */
    public function back(string $to): void
    {
        $this->resetPage();
        $this->value = '';

        if ($to === 'all') {
            $this->class = null;
            $this->section = null;
        } elseif ($to === 'class') {
            $this->section = null;
        }
    }

    /** Back to every class and the report's own defaults; the report stays. */
    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'value']);
        $this->f = Breakdowns::clean($this->kind(), []);
        $this->resetPage();
    }

    /**
     * The table as shown - every class (or the class's sections) with the
     * current filters - and, when a number's students are open, all of them
     * (not only the page shown), as one workbook.
     */
    #[Can('students.incomplete')]
    public function export(): ?StreamedResponse
    {
        abort_if(IncompleteData::isParent(), 403);

        $table = $this->table();

        if ($table['grand'] === 0) {
            return null;
        }

        $list = null;
        if ($this->value !== '') {
            $students = $table['kind']->students(auth()->user(), $table['filters'], $this->value, $this->class, $this->section)->get();
            $list = [
                'label' => $table['columns'][$this->value] ?? '',
                'students' => $students,
                'columns' => $table['kind']->listColumns($table['filters'], $students),
            ];
        }

        $place = $this->class
            ? ($table['classes'][$this->class] ?? '').($this->section ? ' '.($table['sections'][$this->section] ?? '') : '')
            : __('All classes');

        return app(StudentClassWiseExport::class)->download([
            'what' => $table['what'],
            'group_word' => $this->class ? __('Section') : __('Class'),
            'place' => $place,
            'columns' => $table['columns'],
            'groups' => $table['groups'],
            'counts' => $table['counts'],
            'totals' => $table['totals'],
            'grand' => $table['grand'],
        ], $list, 'students-class-wise-'.(Str::slug($table['what'].' '.$place) ?: 'report').'-'.now()->format('Y-m-d').'.xlsx');
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $user = auth()->user();
        $table = $this->table();
        $kind = $table['kind'];
        $filters = $table['filters'];
        $classes = $table['classes'];
        $sections = $table['sections'];
        $columns = $table['columns'];
        $counts = $table['counts'];
        $groups = $table['groups'];
        $totals = $table['totals'];
        $muted = $kind->mutedValues();
        $what = $table['what'];

        $codes = SchoolClass::query()->whereKey(array_keys($classes))->pluck('code', 'id')->all();

        $students = $this->value !== ''
            ? $kind->students($user, $filters, $this->value, $this->class, $this->section)->paginate(25)
            : null;

        return view('livewire.reports.student-class-wise-report', [
            'classes' => $classes,
            'sections' => $sections,
            'reports' => array_map(fn (Breakdown $k) => $k->label(), Breakdowns::all()),
            'kindFilters' => $kind->filters(),
            'kindLabel' => $kind->label(),
            'what' => $what,
            'muted' => $muted,
            'columns' => $columns,
            'groups' => $groups,
            'counts' => $counts,
            'totals' => $totals,
            'grand' => $table['grand'],
            'codes' => $codes,
            'barSpec' => $this->barSpec($groups, $columns, $counts, $this->class ? [] : $codes, $muted),
            'donutSpec' => $this->class ? $this->donutSpec($columns, $totals, $what, $muted) : null,
            'students' => $students,
            'listColumns' => $students !== null ? $kind->listColumns($filters, $students->items()) : [],
            'valueLabel' => $columns[$this->value] ?? null,
            'filtered' => $this->class !== null || $this->value !== '' || $filters !== Breakdowns::clean($kind, []),
            'teachesOnly' => ! app(TeachingScope::class)->seesEverything($user),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The table both the screen and the Excel file show: the groups (classes,
     * or the class's sections) with somebody on the roll, in school order,
     * "no section" last when anybody has none; each value's count per group,
     * the value totals and the grand total.
     *
     * @return array{kind: Breakdown, filters: array<string, string|null>, classes: array<int, string>, sections: array<int, string>, columns: array<string, string>, groups: array<int, string>, counts: array<int, array<string, int>>, totals: array<string, int>, grand: int, what: string}
     */
    private function table(): array
    {
        $kind = $this->kind();
        $filters = Breakdowns::clean($kind, $this->f);
        $classes = $this->classOptions();
        $sections = $this->sectionOptions();

        $counts = $kind->counts(auth()->user(), $filters, $this->class, $this->section, $this->class ? 'section' : 'class');
        $columns = $this->columns($kind, $filters, $counts);

        $groups = $this->class
            ? array_intersect_key($sections, $counts) + (isset($counts[0]) ? [0 => __('No section')] : [])
            : array_intersect_key($classes, $counts);

        $totals = [];
        foreach ($columns as $key => $label) {
            $totals[$key] = array_sum(array_map(fn ($row) => $row[$key] ?? 0, array_intersect_key($counts, $groups)));
        }

        return [
            'kind' => $kind,
            'filters' => $filters,
            'classes' => $classes,
            'sections' => $sections,
            'columns' => $columns,
            'groups' => $groups,
            'counts' => $counts,
            'totals' => $totals,
            'grand' => array_sum($totals),
            'what' => $this->what($kind, $filters),
        ];
    }

    private function kind(): Breakdown
    {
        return Breakdowns::get($this->report) ?? Breakdowns::get(Breakdowns::DEFAULT)
            ?? throw new \LogicException('The Student details breakdown is missing.');
    }

    /**
     * The report's values, plus any key the counts hold that it does not
     * name (a count never vanishes), the muted ones last.
     *
     * @param  array<string, string|null>  $filters
     * @param  array<int, array<string, int>>  $counts
     * @return array<string, string>
     */
    private function columns(Breakdown $kind, array $filters, array $counts): array
    {
        return Breakdowns::columns($kind, $filters, $counts);
    }

    /**
     * What the counts are of, for titles and the crumb: the report and its
     * chosen filters - "Attendance, 01/04/2026 – 31/10/2026",
     * "Student details, Gender".
     *
     * @param  array<string, string|null>  $filters
     */
    private function what(Breakdown $kind, array $filters): string
    {
        return Breakdowns::describe($kind, $filters);
    }

    /**
     * A stacked bar per class (or section), a band per value. A value nobody
     * is in is left out of the chart (not the table); muted values stay, grey.
     *
     * @param  array<int, string>  $groups
     * @param  array<string, string>  $columns
     * @param  array<int, array<string, int>>  $counts
     * @param  array<int, string>  $codes
     * @param  list<string>  $muted
     * @return array<string, mixed>
     */
    private function barSpec(array $groups, array $columns, array $counts, array $codes, array $muted): array
    {
        $series = [];

        foreach ($columns as $key => $name) {
            $data = array_map(fn ($id) => $counts[$id][$key] ?? 0, array_keys($groups));
            $isMuted = in_array((string) $key, $muted, true);

            if (array_sum($data) === 0 && ! $isMuted) {
                continue;
            }

            $series[] = [
                'id' => (string) $key, 'name' => $name, 'data' => $data,
                'stack' => 'all', 'color' => 'auto', 'muted' => $isMuted,
            ];
        }

        return [
            'unit' => 'count',
            'palette' => 'categorical',
            // Short codes (VI, NUR) so twelve classes fit across a phone.
            'categories' => array_values(array_map(fn ($id) => $codes[$id] ?? $groups[$id], array_keys($groups))),
            'ids' => array_keys($groups),
            'series' => $series,
        ];
    }

    /**
     * @param  array<string, string>  $columns
     * @param  array<string, int>  $totals
     * @param  list<string>  $muted
     * @return array<string, mixed>
     */
    private function donutSpec(array $columns, array $totals, string $label, array $muted): array
    {
        $keys = array_values(array_filter(array_map('strval', array_keys($columns)), fn ($k) => ($totals[$k] ?? 0) > 0));

        return [
            'unit' => 'count',
            'palette' => 'categorical',
            'categories' => array_map(fn ($k) => $columns[$k], $keys),
            'ids' => $keys,
            'series' => [[
                'name' => $label,
                'data' => array_map(fn ($k) => $totals[$k], $keys),
                'colors' => array_map(fn () => 'auto', $keys),
                'muted' => array_map(fn ($k) => in_array($k, $muted, true), $keys),
            ]],
        ];
    }

    /** A value in the URL the report does not have is dropped. */
    private function keepValueKnown(): void
    {
        if ($this->value !== '' && ! array_key_exists($this->value, $this->knownValues())) {
            $this->value = '';
        }
    }

    /** @return array<string, string> */
    private function knownValues(): array
    {
        $kind = $this->kind();
        $filters = Breakdowns::clean($kind, $this->f);

        return $this->columns($kind, $filters, $kind->counts(auth()->user(), $filters, $this->class, $this->section, 'class'));
    }

    /**
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'title' => __('Students, class by class'),
                'body' => __('This page splits the students of this session into groups, like boys and girls, or good and low attendance, so you can see how many of each there are in every class.'),
            ],
            [
                'target' => '[data-guide="breakdown-filters"]',
                'title' => __('Pick a report'),
                'body' => __('First pick a Report, like Student details, Attendance or Fees. Then fill in the boxes that come next to it, like a Detail or the dates. Pick a Class and a Section to look at only those students.'),
            ],
            [
                'target' => '[data-guide="breakdown-chart"]',
                'title' => __('Click the chart'),
                'body' => __('Click a bar to open that class. In a class, click a slice to see the students in it.'),
            ],
            [
                'target' => '[data-guide="breakdown-table"]',
                'title' => __('Or click a number'),
                'body' => __('Every number in the table opens the students it counts. Click a class name to open the class.'),
            ],
            [
                'target' => '[data-guide="breakdown-crumbs"]',
                'title' => __('Go back a step'),
                'body' => __('The path at the top shows where you are. Click any part of it to go back.'),
            ],
        ];
    }
}
