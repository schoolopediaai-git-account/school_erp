<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Two monthly sheets a class teacher fills by hand (owner, 2026-12-09), each
 * a page a section: the students down, and across
 *
 *   - academic: each subject taught in the section, a "Learning outcome" box
 *     under it, then Remarks - "Academics for the month of ...";
 *   - activity: each activity area (Master lists -> Exams -> Activity
 *     areas), a "Life skills" box under it, then Remarks - "Co-scholastic
 *     activities for life skills, ...".
 *
 * A blank "Name of activity" row sits under the headings for what was done
 * that month. Nothing is stored; the sheet is laid out as a worksheet that
 * print-sheet.blade.php prints framed and ToolsheetExportService writes to
 * Excel.
 *
 * The subjects: the class's Exam subjects list of the session (its order),
 * marked ones with a theory paper - a practical or internal-assessment
 * subject (ACC-PR, English IA) is the same subject's other half - each
 * taught in the section, an optional one only when somebody on the sheet
 * takes it.
 */
class MonthlySheetService
{
    public const KINDS = ['academic', 'activity'];

    /** The type of the activity areas list. */
    public const AREAS = 'activity_area';

    public function __construct(
        private readonly AcademicStructureService $structure,
        private readonly LookupCatalogue $lookups,
    ) {}

    /**
     * @param  array{stream?: ?int, picked?: list<int>}  $options  picked: subject or area ids; none is all
     * @return array{file: string, title: string, worksheets: list<array<string, mixed>>}
     */
    public function workbook(string $kind, AcademicSession $session, SchoolClass $class, ?Section $section, string $month, array $options = []): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new DomainRefusal(__('There is no :kind sheet.', ['kind' => $kind]));
        }

        $day = $this->month($session, $month);
        $picked = array_map('intval', $options['picked'] ?? []);
        $stream = $options['stream'] ?? null;

        $enrolments = Enrollment::query()
            ->onRoll($session->id)
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id))
            ->when($stream, fn ($q) => $q->where('stream_id', $stream))
            ->with(['student', 'section'])
            ->get()
            ->sortBy(fn (Enrollment $e) => [(string) ($e->section?->name ?? ''), (int) $e->roll_no ?: PHP_INT_MAX, $e->student->fullName()])
            ->values();

        if ($enrolments->isEmpty()) {
            throw new DomainRefusal(__('Nobody is enrolled in :where this session.', ['where' => $class->name.($section ? ' '.$section->name : '')]));
        }

        // A page a section - the whole class picked is every section.
        $worksheets = [];

        foreach ($enrolments->groupBy(fn (Enrollment $e) => (int) $e->section_id) as $sectionId => $rows) {
            $columns = $kind === 'academic'
                ? $this->subjects($session, $class, $sectionId ?: null, $rows, $picked)
                : $this->areas($picked);

            if ($columns === []) {
                continue;
            }

            $worksheets[] = $this->worksheet($kind, $session, $class, $rows->first()->section, $day, $columns, $rows);
        }

        if ($worksheets === []) {
            throw new DomainRefusal($kind === 'academic'
                ? __('The class has no marked subject on its Exam subjects list for this session.')
                : __('No activity area is switched on. Add them on Master lists → Exams → Activity areas.'));
        }

        $title = $kind === 'academic' ? __('Academic sheet') : __('Activity sheet');

        return [
            'file' => trim(preg_replace('/[^A-Za-z0-9 ()\-]+/', ' ', $title.' '.($class->code ?: $class->name).($section ? '-'.$section->name : '').' '.$day->format('M Y'))).'.xlsx',
            'title' => $title,
            'worksheets' => $worksheets,
        ];
    }

    /**
     * The subjects the academic sheet can show for a class: id => label, in
     * the class's list order. For the page's ticks.
     *
     * @return array<int, string>
     */
    public function subjectOptions(AcademicSession $session, SchoolClass $class, ?int $sectionId): array
    {
        return collect($this->classSubjects($session, $class))
            ->filter(fn (Subject $s) => $this->structure->teaches($class->id, $sectionId, $s->id, $session->id))
            ->mapWithKeys(fn (Subject $s) => [$s->id => $s->name])
            ->all();
    }

    /** @return array<int, string> area id => name, active, in list order */
    public function areaOptions(): array
    {
        $out = [];

        foreach ($this->lookups->options(self::AREAS) as $code => $name) {
            $id = $this->lookups->id(self::AREAS, (string) $code);

            if ($id !== null) {
                $out[$id] = $name;
            }
        }

        return $out;
    }

    /**
     * The months of the session, first day => "April 2026".
     *
     * @return array<string, string>
     */
    public static function months(AcademicSession $session): array
    {
        $out = [];
        $day = Carbon::parse($session->starts_on)->startOfMonth();
        $end = Carbon::parse($session->ends_on)->startOfMonth();

        while ($day->lte($end) && count($out) < 24) {
            $out[$day->format('Y-m')] = $day->format('F Y');
            $day = $day->copy()->addMonth();
        }

        return $out;
    }

    // ============================================================ internals

    private function month(AcademicSession $session, string $month): Carbon
    {
        if (! array_key_exists($month, self::months($session))) {
            throw new DomainRefusal(__('Pick a month of the session.'));
        }

        return Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
    }

    /**
     * The class's marked subjects with a theory paper, in its list's order.
     *
     * @return list<Subject>
     */
    private function classSubjects(AcademicSession $session, SchoolClass $class): array
    {
        $listed = DB::table('exam_class_subjects')
            ->where('academic_session_id', $session->id)
            ->where('school_class_id', $class->id)
            ->orderByRaw('sort_order IS NULL, sort_order')
            ->orderBy('id')
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // No list set up for the session yet: the class's own subjects.
        if ($listed === []) {
            $listed = DB::table('class_subject')
                ->where('school_class_id', $class->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->pluck('subject_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $subjects = Subject::query()->whereKey($listed)->get()->keyBy('id');

        return collect($listed)
            ->map(fn (int $id) => $subjects[$id] ?? null)
            ->filter(fn (?Subject $s) => $s !== null && ! $s->isGraded() && $s->hasTheory())
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Enrollment>  $rows
     * @param  list<int>  $picked
     * @return list<string>
     */
    private function subjects(AcademicSession $session, SchoolClass $class, ?int $sectionId, Collection $rows, array $picked): array
    {
        $optional = DB::table('class_subject')
            ->where('school_class_id', $class->id)
            ->where('is_optional', true)
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $chosen = StudentSubject::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('student_id', $rows->pluck('student_id'))
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        // A normal subject nobody on the sheet takes has no column either.
        $dropped = app(StudentSubjectService::class)->dropped((int) $session->id, $rows->pluck('student_id'));

        return collect($this->classSubjects($session, $class))
            ->reject(fn (Subject $s) => $rows->isNotEmpty() && count($dropped[$s->id] ?? []) >= $rows->count())
            ->filter(fn (Subject $s) => $picked === [] || in_array($s->id, $picked, true))
            ->filter(fn (Subject $s) => $this->structure->teaches($class->id, $sectionId, $s->id, $session->id))
            ->filter(fn (Subject $s) => ! in_array($s->id, $optional, true) || in_array($s->id, $chosen, true))
            ->map(fn (Subject $s) => $s->name)
            // A subject in the list twice under one name is one column.
            ->unique(fn (string $name) => mb_strtolower(trim($name)))
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $picked
     * @return list<string>
     */
    private function areas(array $picked): array
    {
        return array_values(array_filter(
            $this->areaOptions(),
            fn (int $id) => $picked === [] || in_array($id, $picked, true),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * @param  list<string>  $columns
     * @param  Collection<int, Enrollment>  $rows
     * @return array<string, mixed>
     */
    private function worksheet(string $kind, AcademicSession $session, SchoolClass $class, ?Section $section, Carbon $day, array $columns, Collection $rows): array
    {
        $under = $kind === 'academic' ? __('Learning outcome') : __('Life skills');
        $where = $class->name.($section ? ' - '.$section->name : '');

        $groups = [
            ...array_map(fn (string $c) => ['label' => $c, 'span' => 1], $columns),
            ['label' => __('Remarks'), 'span' => 1],
        ];

        $heads = [...array_fill(0, count($columns), $under), ''];

        return [
            'name' => $section?->name ?? $class->name,
            'titles' => [
                __('Class : :class', ['class' => $where]).'    '.__('Session : :session', ['session' => $session->name]),
                $kind === 'academic'
                    ? __('Academics for the month of :month', ['month' => $day->format('F Y')])
                    : __('Co-scholastic activities for life skills : :month', ['month' => $day->format('F Y')]),
            ],
            'headings' => [
                __('Sr. No.'), __('Name of students'),
                ...array_map(fn (string $c) => $c.' - '.$under, $columns),
                __('Remarks'),
            ],
            'columns' => $heads,
            'groups' => $groups,
            'tall' => true,
            'widths' => [7, 30, ...array_fill(0, count($columns), 16), 20],
            'rows' => [
                // The row a teacher writes what was done that month in.
                ['', __('Name of activity'), ...array_fill(0, count($columns) + 1, '')],
                ...$rows->values()->map(fn (Enrollment $e, int $i) => [$i + 1, $e->student->fullName(), ...array_fill(0, count($columns) + 1, '')])->all(),
            ],
            'notes' => [],
            'footer' => [],
        ];
    }
}
