<?php

namespace App\Services\Reports\Breakdowns;

use App\Models\GradeScale;
use App\Models\Result;
use App\Models\Student;
use App\Models\User;
use App\Services\IncompleteDataService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Students split by their result in one result setup ("Term 1", "Annual"):
 * by overall grade, or by passed / not passed.
 *
 * Everything comes from the stored `results` row (ResultService made it), so
 * the split is SQL on two columns - `grade` and `status` - grouped by class or
 * section, and agrees with the tabulation sheet:
 *
 *   - grade: the stored overall grade. The order is the grade scale tables'
 *     own - the bands of every active marks scale that applies to the setup's
 *     classes (the overall grade is always on a marks scale, that of the
 *     first marked subject) - and any grade a stored result holds that those
 *     no longer list (a band since renamed) after them, best marks first.
 *   - pass: the domain's own statuses (Result, ResultService::summarise):
 *     PASS is passed; COMPARTMENT is its own value when the setup allows one;
 *     FAIL and NOT_ELIGIBLE (attendance) are not passed - as the class
 *     summary counts them.
 *   - none: no stored result, or INCOMPLETE (a mark still missing), which
 *     has no grade and no pass yet.
 *
 * Results are counted whether published or not: this is the office's own
 * report, the same rows the Results screen shows before publishing.
 */
class ResultBreakdown implements Breakdown
{
    use ReadsResults;

    public const NONE = 'none';

    public function __construct(private readonly IncompleteDataService $incomplete) {}

    public function key(): string
    {
        return 'result';
    }

    public function label(): string
    {
        return __('Exam result');
    }

    public function filters(): array
    {
        return [
            'exam' => ['label' => __('Exam'), 'type' => 'select', 'options' => $this->examOptions()],
            'by' => ['label' => __('By'), 'type' => 'select', 'options' => [
                'grade' => __('Grade'),
                'pass' => __('Pass or fail'),
            ]],
        ];
    }

    public function defaults(): array
    {
        return ['exam' => $this->defaultExam(), 'by' => 'grade'];
    }

    public function values(array $filters): array
    {
        $setup = $this->setup($filters);

        if (self::byPass($filters)) {
            $labels = Result::statusLabels();
            $values = ['pass' => $labels[Result::PASS]];

            // Offered when the setup allows one, or a stored result has one
            // from before the limit was taken off.
            if ($setup !== null && ($setup->compartment_limit !== null
                || Result::query()->where('result_setup_id', $setup->id)->where('status', Result::COMPARTMENT)->exists())) {
                $values['compartment'] = $labels[Result::COMPARTMENT];
            }

            return $values + ['fail' => $labels[Result::FAIL], self::NONE => __('No result yet')];
        }

        if ($setup === null) {
            return [self::NONE => __('No result yet')];
        }

        $classIds = $setup->classes()->pluck('school_classes.id')->map(fn ($id) => (int) $id)->all();

        // The marks scales that could have graded these classes: a use for
        // every class, or for one of them (GradeScaleService::scaleFor).
        $scales = GradeScale::query()
            ->where('is_active', true)
            ->where('kind', GradeScale::MARKS)
            ->with(['uses', 'versions.bands'])
            ->ordered()
            ->get()
            ->filter(fn (GradeScale $scale) => $scale->uses->contains(
                fn ($use) => $use->school_class_id === null || in_array((int) $use->school_class_id, $classIds, true),
            ));

        $values = $this->gradesOf($scales);

        // A grade stored on a result that the scales no longer list.
        $stored = Result::query()
            ->where('result_setup_id', $setup->id)
            ->whereNotNull('grade')->where('grade', '!=', '')
            ->toBase()
            ->selectRaw('grade, avg(percent) as pct')
            ->groupBy('grade')
            ->orderByDesc('pct')
            ->pluck('grade');

        foreach ($stored as $grade) {
            $values[(string) $grade] ??= (string) $grade;
        }

        unset($values[self::NONE]);

        return $values + [self::NONE => __('No result yet')];
    }

    public function mutedValues(): array
    {
        return [self::NONE];
    }

    public function counts(?User $for, array $filters, ?int $classId, ?int $sectionId, string $by): array
    {
        $setup = $this->setup($filters);
        $group = $by === 'section' ? 'enrollments.section_id' : 'enrollments.school_class_id';
        $query = $this->incomplete->roll($for, $classId, $sectionId);
        $counts = [];

        if ($setup === null) {
            $rows = $query->toBase()
                ->selectRaw("{$group} as grp, '".self::NONE."' as val, count(*) as students")
                ->groupBy($group)
                ->get();
        } else {
            $value = self::valueSql($filters);
            $rows = self::joinResult($query, $setup->id)->toBase()
                ->selectRaw("{$group} as grp, {$value} as val, count(*) as students")
                ->groupBy($group, 'val')
                ->get();
        }

        foreach ($rows as $row) {
            $counts[(int) $row->grp][(string) $row->val] = ($counts[(int) $row->grp][(string) $row->val] ?? 0) + (int) $row->students;
        }

        return $counts;
    }

    public function students(?User $for, array $filters, string $value, ?int $classId, ?int $sectionId): Builder
    {
        $setup = $this->setup($filters);
        $query = $this->incomplete->roll($for, $classId, $sectionId);

        if ($setup === null) {
            if ($value !== self::NONE) {
                $query->whereRaw('1 = 0');
            }
        } else {
            self::joinResult($query, $setup->id)->whereRaw(self::valueSql($filters).' = ?', [$value]);
        }

        return $this->ordered($query);
    }

    public function listColumns(array $filters, iterable $students): array
    {
        $ids = collect($students)->map(fn (Student $s) => (int) $s->id)->all();
        $setup = $this->setup($filters);
        $results = $setup === null || $ids === [] ? collect() : Result::query()
            ->where('result_setup_id', $setup->id)
            ->whereIn('student_id', $ids)
            ->get(['student_id', 'obtained', 'max', 'percent', 'grade', 'status'])
            ->keyBy('student_id');

        $columns = [__('Total') => [], '%' => [], __('Grade') => []];
        $pass = self::byPass($filters);

        if ($pass) {
            $columns[__('Result')] = [];
        }

        foreach ($ids as $id) {
            /** @var Result|null $r */
            $r = $results->get($id);
            $columns[__('Total')][$id] = $r === null ? '—' : self::number($r->obtained).' / '.self::number($r->max);
            $columns['%'][$id] = self::number($r?->percent);
            $columns[__('Grade')][$id] = $r?->grade ?: '—';

            if ($pass) {
                $columns[__('Result')][$id] = $r === null ? __('No result yet') : $r->statusLabel();
            }
        }

        return $columns;
    }

    /** @param  array<string, string|null>  $filters */
    private static function byPass(array $filters): bool
    {
        return ($filters['by'] ?? 'grade') === 'pass';
    }

    /**
     * The value a student's stored result falls in, as SQL over the joined
     * `results` row - constants only, nothing from the request.
     *
     * @param  array<string, string|null>  $filters
     */
    private static function valueSql(array $filters): string
    {
        $none = "'".self::NONE."'";

        if (self::byPass($filters)) {
            return "(CASE results.status WHEN '".Result::PASS."' THEN 'pass'"
                ." WHEN '".Result::COMPARTMENT."' THEN 'compartment'"
                ." WHEN '".Result::FAIL."' THEN 'fail'"
                ." WHEN '".Result::NOT_ELIGIBLE."' THEN 'fail'"
                ." ELSE {$none} END)";
        }

        return "(CASE WHEN results.grade IS NULL OR results.grade = '' OR results.status = '".Result::INCOMPLETE."'"
            ." THEN {$none} ELSE results.grade END)";
    }
}
