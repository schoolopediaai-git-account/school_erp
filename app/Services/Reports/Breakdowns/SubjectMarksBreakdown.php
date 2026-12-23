<?php

namespace App\Services\Reports\Breakdowns;

use App\Models\ExamSubject;
use App\Models\GradeScale;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\ResultSetupExam;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\GradeScaleService;
use App\Services\IncompleteDataService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Students split by how they did in one subject of one result setup.
 *
 * The subject's line is read from the stored result (`results.subjects`,
 * written by ResultService::subjectLine): its weighted marks, "out of",
 * grade, absent and complete flags, exactly as the report card prints them.
 * The grade there is the result engine's own - the marks scale that applies
 * to the subject in the class, or the grade given for a graded subject - so
 * nothing is graded again here.
 *
 *   - Grade bands: the grades of the scales that grade this subject in the
 *     setup's classes (GradeScaleService::scaleFor, best first), then any
 *     grade a stored line holds that those no longer list.
 *   - Percentage bands (90+, 75-89, 60-74, 33-59, below 33): only when no
 *     scale grades the subject in any of the setup's classes and no stored
 *     line has a grade - a school that has set up no grade scale still gets
 *     a useful split. 33 is the pass percentage the boards' templates use;
 *     it is a display band only, it decides nobody's pass.
 *   - Absent: absent in every paper of the subject (the stored flag - an
 *     absent is never a 0, ADR-019). Its own value, because the engine
 *     grades an absent as 0% and the lowest band would hide it.
 *   - none ("No marks yet"): no stored result, the subject not on the
 *     student's result (an optional subject not taken), or a mark still
 *     missing in it. A student of a section the subject is limited away
 *     from (subject-sections-plan) is not counted at all. In grade mode, a complete line without a grade (its
 *     class has no scale) also lands here.
 *
 * The line sits inside a JSON list, so it cannot be grouped in SQL without
 * JSON_TABLE (absent from older MariaDB on the school's host). So: one query
 * over the roll - JSON_CONTAINS narrows it to results that hold the subject,
 * only those carry their JSON - and the banding in PHP. ExamReportService
 * reads the same lines the same way.
 *
 * Subject options: filters() cannot see the chosen exam, so it offers every
 * subject with a paper in any of this session's result setups' exams; the
 * default is the first of those, in the subject list's order, with a mark or
 * grade entered for the default setup's exams. A subject the chosen setup
 * does not have shows everybody as "No marks yet".
 */
class SubjectMarksBreakdown implements Breakdown
{
    use ReadsResults;

    public const NONE = 'none';

    public const ABSENT = 'absent';

    /** Lowest percentage => key, highest first: used only when no grade scale applies. */
    private const PERCENT_BANDS = ['p90' => 90, 'p75' => 75, 'p60' => 60, 'p33' => 33, 'p0' => 0];

    /** @var array<string, array<string, string>> "setup:subject" => grade => label */
    private array $grades = [];

    public function __construct(
        private readonly IncompleteDataService $incomplete,
        private readonly GradeScaleService $scales,
        private readonly AcademicStructureService $structure,
    ) {}

    public function key(): string
    {
        return 'subject';
    }

    public function label(): string
    {
        return __('Subject marks');
    }

    public function filters(): array
    {
        return [
            'exam' => ['label' => __('Exam'), 'type' => 'select', 'options' => $this->examOptions()],
            'subject' => ['label' => __('Subject'), 'type' => 'select', 'options' => $this->subjects()
                ->mapWithKeys(fn (Subject $s) => [(string) $s->id => $s->fullLabel()])
                ->all()],
        ];
    }

    public function defaults(): array
    {
        $exam = $this->defaultExam();
        $subjects = $this->subjects();
        $subject = null;

        if ($exam !== null && $subjects->isNotEmpty()) {
            $examIds = ResultSetupExam::query()->where('result_setup_id', (int) $exam)->pluck('exam_id');
            $marked = DB::table('exam_marks')->whereIn('exam_id', $examIds)->distinct()->pluck('subject_id')
                ->merge(DB::table('exam_grades')->whereIn('exam_id', $examIds)->whereNotNull('grade_band_id')->distinct()->pluck('subject_id'))
                ->map(fn ($id) => (int) $id)
                ->all();
            $subject = $subjects->first(fn (Subject $s) => in_array($s->id, $marked, true))?->id;
        }

        $subject ??= $subjects->first()?->id;

        return ['exam' => $exam, 'subject' => $subject === null ? null : (string) $subject];
    }

    public function values(array $filters): array
    {
        if ($this->gradeMode($filters)) {
            $values = $this->gradeOrder($filters);
        } else {
            $values = [
                'p90' => __('90% and above'),
                'p75' => __('75–89%'),
                'p60' => __('60–74%'),
                'p33' => __('33–59%'),
                'p0' => __('Below 33%'),
            ];
        }

        unset($values[self::ABSENT], $values[self::NONE]);

        return $values + [self::ABSENT => __('Absent'), self::NONE => __('No marks yet')];
    }

    public function mutedValues(): array
    {
        return [self::NONE];
    }

    public function counts(?User $for, array $filters, ?int $classId, ?int $sectionId, string $by): array
    {
        $counts = [];

        foreach ($this->lines($for, $filters, $classId, $sectionId) as $row) {
            $group = $by === 'section' ? (int) $row['section'] : (int) $row['class'];
            $counts[$group][$row['value']] = ($counts[$group][$row['value']] ?? 0) + 1;
        }

        return $counts;
    }

    public function students(?User $for, array $filters, string $value, ?int $classId, ?int $sectionId): Builder
    {
        $ids = $this->lines($for, $filters, $classId, $sectionId)
            ->where('value', $value)
            ->pluck('student')
            ->all();

        return $this->ordered($this->incomplete->roll($for, $classId, $sectionId)
            ->whereIn('students.id', $ids === [] ? [0] : $ids));
    }

    public function listColumns(array $filters, iterable $students): array
    {
        $ids = collect($students)->map(fn (Student $s) => (int) $s->id)->all();
        $setup = $this->setup($filters);
        $subjectId = (int) ($filters['subject'] ?? 0);
        $results = $setup === null || $ids === [] ? collect() : Result::query()
            ->where('result_setup_id', $setup->id)
            ->whereIn('student_id', $ids)
            ->get(['student_id', 'subjects'])
            ->keyBy('student_id');

        $columns = [__('Marks') => [], __('Out of') => [], __('Grade') => []];

        foreach ($ids as $id) {
            $line = self::lineOf($results->get($id)?->subjects, $subjectId);
            $complete = $line !== null && ($line['complete'] ?? false);
            $graded = (bool) ($line['graded'] ?? false);

            $columns[__('Marks')][$id] = match (true) {
                $line === null || ! $complete => '—',
                (bool) ($line['absent'] ?? false) => __('Absent'),
                $graded => '—',
                default => self::number($line['obtained'] ?? null),
            };
            $columns[__('Out of')][$id] = $line === null || $graded ? '—' : self::number($line['max'] ?? null);
            $columns[__('Grade')][$id] = $complete && ($line['grade'] ?? null) ? (string) $line['grade'] : '—';
        }

        return $columns;
    }

    /**
     * Every subject with a paper in one of this session's result setups'
     * exams, in the subject list's order.
     *
     * @return Collection<int, Subject>
     */
    private function subjects(): Collection
    {
        $examIds = ResultSetupExam::query()
            ->whereIn('result_setup_id', ResultSetup::query()
                ->where('academic_session_id', $this->resultSessionId())
                ->select('id'))
            ->select('exam_id');

        return Subject::query()
            ->whereIn('id', ExamSubject::query()->whereIn('exam_id', $examIds)->select('subject_id'))
            ->ordered()
            ->get();
    }

    /**
     * Each student on the roll with the value they fall in - one query, the
     * banding in PHP (see the class note).
     *
     * @param  array<string, string|null>  $filters
     * @return Collection<int, array{student: int, class: int, section: int, value: string}>
     */
    private function lines(?User $for, array $filters, ?int $classId, ?int $sectionId): Collection
    {
        $setup = $this->setup($filters);
        $subjectId = (int) ($filters['subject'] ?? 0);
        $query = $this->incomplete->roll($for, $classId, $sectionId);

        if ($setup === null || $subjectId <= 0) {
            $rows = $query->toBase()
                ->selectRaw('students.id as sid, enrollments.school_class_id as cls, enrollments.section_id as sec, NULL as subjects')
                ->get();
        } else {
            // An integer, so it is safe in the SQL; a bound value would be
            // compared as the string "5", which the JSON's 5 never equals.
            $holds = "JSON_CONTAINS(results.subjects, '{\"id\": {$subjectId}}')";
            $rows = self::joinResult($query, $setup->id)->toBase()
                ->selectRaw("students.id as sid, enrollments.school_class_id as cls, enrollments.section_id as sec, CASE WHEN {$holds} THEN results.subjects END as subjects")
                ->get();
        }

        $gradeMode = $this->gradeMode($filters);

        // A subject limited to some sections of a class: the students of its
        // other sections are not counted at all - not as "No marks yet".
        if ($subjectId > 0) {
            $rows = $rows->filter(function ($row) use ($subjectId) {
                $limits = $this->structure->sectionIdsFor((int) $row->cls, $subjectId);

                return $limits === null || ! $row->sec || in_array((int) $row->sec, $limits, true);
            });
        }

        return $rows->map(fn ($row) => [
            'student' => (int) $row->sid,
            'class' => (int) $row->cls,
            'section' => (int) $row->sec,
            'value' => self::valueOf(self::lineOf($row->subjects, $subjectId), $gradeMode),
        ]);
    }

    /**
     * The subject's line in a stored result's subjects, or null.
     *
     * @return array<string, mixed>|null
     */
    private static function lineOf(mixed $subjects, int $subjectId): ?array
    {
        if (is_string($subjects)) {
            $subjects = json_decode($subjects, true);
        }

        if (! is_array($subjects)) {
            return null;
        }

        foreach ($subjects as $line) {
            if (is_array($line) && (int) ($line['id'] ?? 0) === $subjectId) {
                return $line;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>|null  $line */
    private static function valueOf(?array $line, bool $gradeMode): string
    {
        if ($line === null || ! ($line['complete'] ?? false)) {
            return self::NONE;
        }

        if ($line['absent'] ?? false) {
            return self::ABSENT;
        }

        if ($gradeMode) {
            $grade = (string) ($line['grade'] ?? '');

            return $grade === '' || $grade === self::ABSENT || $grade === self::NONE ? self::NONE : $grade;
        }

        $percent = $line['percent'] ?? null;

        if ($percent === null) {
            return self::NONE;
        }

        foreach (self::PERCENT_BANDS as $key => $min) {
            if ((float) $percent >= $min) {
                return $key;
            }
        }

        return 'p0';
    }

    /** @param  array<string, string|null>  $filters */
    private function gradeMode(array $filters): bool
    {
        return $this->gradeOrder($filters) !== [];
    }

    /**
     * The grades this subject is given in the setup's classes, best first,
     * then the stored ones the scales no longer list.
     *
     * @param  array<string, string|null>  $filters
     * @return array<string, string>
     */
    private function gradeOrder(array $filters): array
    {
        $setup = $this->setup($filters);
        $subject = Subject::query()->find((int) ($filters['subject'] ?? 0));

        if ($setup === null || $subject === null) {
            return [];
        }

        return $this->grades["{$setup->id}:{$subject->id}"] ??= $this->workOutGrades($setup, $subject);
    }

    /** @return array<string, string> */
    private function workOutGrades(ResultSetup $setup, Subject $subject): array
    {
        // A marked subject is graded on a marks scale, a graded one on the
        // scale its grades are given from - as ResultService does it. A
        // marks-or-grade subject's grades are only ever picked (its marks
        // turn into none), so it reads the scale its grades are picked from.
        $marks = match (true) {
            $subject->isGraded() => null,
            $subject->marksOrGrade() => false,
            default => true,
        };
        $scales = $setup->classes()->ordered()->get()
            ->map(fn (SchoolClass $class) => $this->scales->scaleFor($subject, $class, $marks))
            ->filter()
            ->unique('id')
            ->values();

        /** @var Collection<int, GradeScale> $scales */
        $grades = $this->gradesOf($scales);

        // Grades stored on a line that the scales no longer list, best marks first.
        $stored = [];
        $rows = Result::query()
            ->where('result_setup_id', $setup->id)
            ->whereRaw("JSON_CONTAINS(subjects, '{\"id\": ".(int) $subject->id."}')")
            ->pluck('subjects');

        foreach ($rows as $subjects) {
            $line = self::lineOf($subjects, $subject->id);
            $grade = (string) ($line['grade'] ?? '');

            if ($grade !== '' && ! isset($grades[$grade])) {
                $stored[$grade][] = (float) ($line['percent'] ?? 0);
            }
        }

        uksort($stored, fn ($a, $b) => [array_sum($stored[$b]) / count($stored[$b]), $a] <=> [array_sum($stored[$a]) / count($stored[$a]), $b]);

        foreach (array_keys($stored) as $grade) {
            $grades[(string) $grade] = (string) $grade;
        }

        return $grades;
    }
}
