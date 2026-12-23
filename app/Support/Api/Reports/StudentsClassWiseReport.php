<?php

namespace App\Support\Api\Reports;

use App\Models\Student;
use App\Models\User;
use App\Services\Reports\Breakdowns\Breakdown;
use App\Services\Reports\Breakdowns\Breakdowns;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use Illuminate\Http\Request;

/**
 * Student class-wise report: Reports -> Students class-wise on the web
 * (Livewire\Reports\StudentClassWiseReport) - the session's roll split by one
 * Report (student details, attendance, result ...), a row a class, or a row a
 * section once a class is picked. Counts are the chosen Breakdown's, for the
 * classes this login may see; the columns, groups and totals are laid out the
 * way the page's table() does, through the same Breakdowns::columns() and describe().
 *
 * The Report's own filters (Detail, From/To, Exam ...) hang on `report`: when
 * the Report changes, the app empties them and the server fills the new
 * Report's defaults, as the page does.
 */
final class StudentsClassWiseReport extends ReportBuilder
{
    public function key(): string
    {
        return 'students-class-wise';
    }

    public function title(): string
    {
        return __('Student class-wise report');
    }

    public function group(): string
    {
        return __('Students');
    }

    /** Never a parent's, like the page (and the Incomplete data page it rides on). */
    public function opensFor(User $user): bool
    {
        // IncompleteData::isParent(), for this login.
        return ! (app(ParentScope::class)->isParent($user) && ! app(TeachingScope::class)->seesEverything($user));
    }

    public function build(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($this->opensFor($user), 403);
        $reports = array_map(fn (Breakdown $kind) => $kind->label(), Breakdowns::all());
        $key = (string) $this->choice($request, 'report', $reports, Breakdowns::DEFAULT);
        $kind = Breakdowns::get($key) ?? throw new \LogicException('The Student details breakdown is missing.');

        $given = [];
        foreach (array_keys($kind->filters()) as $name) {
            $given[$name] = $request->query($name);
        }
        $filters = Breakdowns::clean($kind, $given);

        // The classes and sections this login may open (a teacher: their own).
        [$class, $section, $classFilters] = $this->classAndSection($request, $user);
        $options = app(ClassSectionOptions::class);
        $classes = $options->classes($user);
        $sections = $options->sections($class, $user);

        $counts = $kind->counts($user, $filters, $class, $section, $class ? 'section' : 'class');
        $columns = Breakdowns::columns($kind, $filters, $counts);
        $groups = $class
            ? array_intersect_key($sections, $counts) + (isset($counts[0]) ? [0 => __('No section')] : [])
            : array_intersect_key($classes, $counts);

        // A column a value: v1, v2 ... (value keys are the Report's own words).
        $keys = [];
        $i = 0;
        foreach (array_keys($columns) as $value) {
            $keys[(string) $value] = 'v'.(++$i);
        }

        // The value opened (the web's openValue): one the Report has, else none.
        $asked = $request->query('value');
        $value = is_scalar($asked) && array_key_exists((string) $asked, $keys) ? (string) $asked : null;

        $totals = array_fill_keys(array_values($keys), 0);
        $table = [];
        foreach ($groups as $id => $label) {
            $row = ['group' => (string) $label];
            $sum = 0;
            foreach ($keys as $valueKey => $column) {
                $n = (int) ($counts[$id][$valueKey] ?? 0);
                $row[$column] = $n;
                $totals[$column] += $n;
                $sum += $n;
            }
            $row['total'] = $sum;
            $table[(int) $id] = $row;
        }

        $grand = array_sum($totals);
        $what = Breakdowns::describe($kind, $filters);

        $kindFilters = [];
        foreach ($kind->filters() as $name => $filter) {
            $kindFilters[] = [
                'name' => $name,
                'label' => (string) $filter['label'],
                'type' => $filter['type'] === 'date' ? 'date' : 'select',
                'value' => $filters[$name] ?? null,
                'required' => true,
                'options' => $filter['type'] === 'date' ? null : $this->options($filter['options'] ?? []),
                'depends_on' => 'report',
            ];
        }

        $place = $class !== null
            ? trim(($classes[$class] ?? '').($section !== null ? ' '.($sections[$section] ?? '') : ''))
            : null;
        $allFilters = [
            $this->filter('report', __('Report'), 'select', $key, true, $reports),
            ...$kindFilters,
            ...$classFilters,
            // Set by a drill (a value card or a value row); its options are the Report's values.
            $this->filter('value', __('Group'), 'select', $value, false, $columns, 'report'),
        ];
        $subtitle = implode(' · ', array_filter([$what, $place, $value !== null ? ($columns[$value] ?? null) : null]));

        // Level 4: the students holding the value - the last level.
        if ($value !== null) {
            return $this->students($request, $user, $kind, $filters, $value, $class, $section, $subtitle, $allFilters);
        }

        // The value cards (the web's donut slices): each opens its students
        // in the class and section chosen.
        $stats = [$this->stat(__('Students'), $grand, 'number')];
        foreach ($keys as $valueKey => $column) {
            $n = $totals[$column];
            $stats[] = $this->stat((string) $columns[$valueKey], $n, 'number', $n > 0 ? $this->drill((string) $columns[$valueKey], ['value' => $valueKey]) : null);
        }

        // Level 3: one section - a row a value, each opening its students.
        if ($section !== null) {
            $row = $table[$section] ?? ['total' => 0];
            $rows = [];
            foreach ($keys as $valueKey => $column) {
                $n = (int) ($row[$column] ?? 0);
                $rows[] = ['group' => (string) $columns[$valueKey], 'students' => $n]
                    + ($n > 0 ? ['drill' => $this->drill((string) $columns[$valueKey], ['value' => $valueKey])] : []);
            }

            return $this->respond(
                $subtitle,
                $allFilters,
                $stats,
                [$this->column('group', __('Group'), 'text', true), $this->column('students', __('Students'), 'number')],
                $rows,
                ['students' => (int) $row['total']],
                __('No students on the roll for these filters.'),
                $this->onePage(count($rows)),
            );
        }

        // Levels 1 and 2: a row a class (opening its sections), or a row a
        // section of the class (opening its values). "No section" has no
        // section to open: its students are under the value cards.
        $rows = [];
        foreach ($table as $id => $row) {
            if ($class === null) {
                $row['drill'] = $this->drill($row['group'], ['class_id' => $id, 'section_id' => null]);
            } elseif ($id > 0) {
                $row['drill'] = $this->drill($row['group'], ['section_id' => $id]);
            }
            $rows[] = $row;
        }

        $columnList = [$this->column('group', $class ? __('Section') : __('Class'), 'text', true)];
        foreach ($columns as $valueKey => $label) {
            $columnList[] = ['key' => $keys[(string) $valueKey], 'label' => (string) $label, 'kind' => 'number', 'primary' => false];
        }
        $columnList[] = $this->column('total', __('Total'), 'number');

        return $this->respond(
            $subtitle,
            $allFilters,
            $stats,
            $columnList,
            $rows,
            $totals + ['total' => $grand],
            __('No students on the roll for these filters.'),
            $this->onePage(count($rows)),
        );
    }

    /**
     * The students in one value (the web's level 3 list), 50 a page, with
     * the Report's own list columns after name, admission no., class and roll.
     *
     * @param  array<string, string|null>  $filters
     * @param  list<array<string, mixed>>  $allFilters
     * @return array{data: array<string, mixed>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    private function students(Request $request, User $user, Breakdown $kind, array $filters, string $value, ?int $class, ?int $section, string $subtitle, array $allFilters): array
    {
        $students = $kind->students($user, $filters, $value, $class, $section)
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])
            ->paginate(self::PER_PAGE, ['*'], 'page', $this->page($request));
        $extra = $kind->listColumns($filters, $students->items());

        $columns = [
            $this->column('student', __('Student'), 'text', true),
            $this->column('admission_no', __('Admission no.')),
            $this->column('class', __('Class')),
            $this->column('roll_no', __('Roll no.')),
        ];
        $i = 0;
        $extraKeys = [];
        foreach (array_keys($extra) as $heading) {
            $extraKeys[$heading] = 'c'.(++$i);
            $columns[] = ['key' => 'c'.$i, 'label' => (string) $heading, 'kind' => 'text', 'primary' => false];
        }

        $rows = [];
        foreach ($students->items() as $student) {
            /** @var Student $student */
            $enrollment = $student->currentEnrollment;
            $row = [
                'student' => $this->student($student->fullName(), $student->isRte()),
                'admission_no' => $student->admission_no !== null && $student->admission_no !== '' ? (string) $student->admission_no : null,
                'class' => $enrollment !== null ? $enrollment->classLabel() : null,
                'roll_no' => $enrollment?->roll_no !== null ? (string) $enrollment->roll_no : null,
            ];
            foreach ($extra as $heading => $cells) {
                $row[$extraKeys[$heading]] = isset($cells[$student->id]) ? (string) $cells[$student->id] : null;
            }
            $rows[] = $row;
        }

        return $this->respond(
            $subtitle,
            $allFilters,
            [$this->stat(__('Students'), $students->total(), 'number')],
            $columns,
            $rows,
            null,
            __('No student here is in this group.'),
            $this->meta($students->currentPage(), $students->lastPage(), $students->total()),
        );
    }
}
