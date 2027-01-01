<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamAttendance;
use App\Models\ExamComponent;
use App\Models\ExamGrade;
use App\Models\ExamMark;
use App\Models\ExamMarkChange;
use App\Models\ExamMarkSheet;
use App\Models\ExamSubject;
use App\Models\GradeBand;
use App\Models\GradeScaleVersion;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\TeachingScope;
use App\Support\Exams\ExamSubjectOrder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Marks entry (M11-06, M11-07): every student's marks in every subject of an
 * exam, one subject list at a time.
 *
 * The one writer of `exam_marks` and `exam_mark_sheets` (G-3). The rules that
 * live here and nowhere else:
 *
 *   - **which exams.** Only one whose date sheet is out - by then its marks
 *     distribution is fixed, so a box's "out of" cannot move under a teacher;
 *   - **which lists a person gets.** The subjects and sections they teach
 *     (Timetable setup → subject teachers), and every subject of the section
 *     they are class teacher of; everything for anyone allowed
 *     `exam.marks.all`. A graded subject's list takes one grade a student,
 *     from the grade scale in force on the exam's first day (M11-05);
 *   - **which students.** The section's active students - for an optional
 *     subject, only those who chose it (StudentSubjectService's choices),
 *     for a normal one everybody but those who do not take it;
 *   - **what a box takes.** Marks up to that part's "out of" for this subject,
 *     in halves or hundredths, or A for absent - or, for a graded subject, a
 *     grade on its scale, or AB for absent. Blank clears it. A part
 *     brought in from earlier tests is never typed: it is worked out here from
 *     those tests' marks, the best N averaged and scaled;
 *   - **when a list is done.** Every student has every box filled; submitting
 *     locks it until someone allowed `exam.marks.reopen` opens it again, with
 *     a reason;
 *   - **closing an exam.** Once every list is submitted, the whole exam's
 *     marks entry can be closed: nothing in it changes, not even a reopen,
 *     until it is opened again with a reason;
 *   - **what is remembered.** A mark or grade changed or cleared after it had
 *     a value, and every submit, reopen, close and open, go in the change log
 *     (M11-07).
 *
 * Pass and fail are shown against the subject's pass percentage of the paper's
 * total. How a result is finally made - grades, absent rules, weightage across
 * terms - is the result engine's (M12-01), read from the board profile.
 */
class MarkEntryService
{
    public const ALL = 'exam.marks.all';

    public const REOPEN = 'exam.marks.reopen';

    public const ABSENT = 'AB';

    /** The one box of a graded subject's row. */
    public const GRADE = 'grade';

    /**
     * The one box of a marks-or-grade row (simple-grades-plan.md rule 5): what
     * is typed in it is read by readTyped() - marks, a grade, a percentage or
     * AB. Empty clears the row's marks and grade.
     */
    public const VALUE = 'value';

    public function __construct(
        private readonly ExamService $exams,
        private readonly MarkDistributionService $marks,
        private readonly AttendanceService $attendance,
        private readonly GradeScaleService $grades,
        private readonly AcademicStructureService $structure,
    ) {}

    /**
     * This session's exams that have their subjects set, latest first. There
     * is no date sheet to put out first (owner, 2026-09-23): an exam is open
     * for marks as soon as it has something to mark.
     *
     * @return Collection<int, Exam>
     */
    public function exams(): Collection
    {
        // A test typed in another exam's part is not listed on its own.
        return $this->exams->listedExams()
            ->filter(fn (Exam $exam) => $this->exams->papers($exam)->exists())
            ->sortByDesc(fn (Exam $exam) => $exam->starts_on?->toDateString() ?? '9999-12-31')
            ->values();
    }

    /**
     * Whether this person has a list in this exam at all: a paper of a class,
     * section and subject they teach, or of a section they are class teacher
     * of - sheets()'s rule, without counting students or marks. The app's
     * Marks screen asks it once per exam, so it must stay light (2026-12-09).
     */
    public function hasSheets(Exam $exam, User $user): bool
    {
        $typedElsewhere = [];
        $papers = $this->exams->papers($exam)->get(['school_class_id', 'subject_id'])
            ->reject(function (ExamSubject $paper) use ($exam, &$typedElsewhere) {
                $class = (int) $paper->school_class_id;

                return $typedElsewhere[$class] ??= $this->exams->isTypedElsewhere($exam, $class);
            });

        if ($papers->isEmpty()) {
            return false;
        }

        $teaches = $this->teaching($user, $exam);

        // Whoever may enter every class: every exam with papers.
        if ($teaches === null) {
            return true;
        }

        $sat = $papers->mapWithKeys(fn (ExamSubject $paper) => [$paper->school_class_id.'-'.$paper->subject_id => true]);

        foreach ($teaches as $key) {
            [$classId, $sectionId, $subjectId] = array_map('intval', explode('-', $key));

            if (! isset($sat[$classId.'-'.$subjectId])) {
                continue;
            }

            // A subject limited to some sections has no list in the others.
            if ($sectionId === 0 || $this->structure->teaches($classId, $sectionId, $subjectId, (int) $exam->academic_session_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every subject list this person can fill in for an exam, in school order,
     * with how far each has got.
     *
     * @return Collection<int, array{key: string, class: SchoolClass, section: ?Section, subject: Subject, graded: bool, parts: list<int>, students: int, done: int, status: string}>
     */
    public function sheets(Exam $exam, User $user): Collection
    {
        // A class that types this test in another exam's part has no list here.
        $papers = $this->exams->papers($exam)->with('subject')->get()
            ->filter(fn (ExamSubject $paper) => $paper->subject !== null)
            ->reject(fn (ExamSubject $paper) => $this->exams->isTypedElsewhere($exam, (int) $paper->school_class_id));

        if ($papers->isEmpty()) {
            return collect();
        }

        $teaches = $this->teaching($user, $exam);
        $classIds = $papers->pluck('school_class_id')->unique()->values();

        $enrollments = Enrollment::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('status', 'ACTIVE')
            ->whereIn('school_class_id', $classIds)
            ->get(['student_id', 'school_class_id', 'section_id']);

        $chosen = StudentSubject::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->whereIn('student_id', $enrollments->pluck('student_id'))
            ->get(['student_id', 'subject_id'])
            ->groupBy('subject_id')
            ->map(fn (Collection $rows) => $rows->pluck('student_id'));

        $optional = DB::table('class_subject')
            ->whereIn('school_class_id', $classIds)
            ->where('is_optional', true)
            ->get(['school_class_id', 'subject_id'])
            ->mapWithKeys(fn ($row) => [$row->school_class_id.'-'.$row->subject_id => true]);

        // A normal subject some students do not take: they are not on its list.
        $dropped = app(StudentSubjectService::class)->dropped((int) $exam->academic_session_id, $enrollments->pluck('student_id'));

        $classes = SchoolClass::query()->whereIn('id', $classIds)->get()->keyBy('id');
        $sections = Section::query()->whereIn('id', $enrollments->pluck('section_id')->filter()->unique())->get()->keyBy('id');
        $distributions = $this->marks->forExam($exam);

        // subject-student => the parts that have something in them.
        $filled = ExamMark::query()
            ->where('exam_id', $exam->id)
            ->where(fn ($q) => $q->whereNotNull('marks')->orWhere('is_absent', true))
            ->get(['student_id', 'subject_id', 'exam_component_id'])
            ->groupBy(fn (ExamMark $mark) => $mark->subject_id.'-'.$mark->student_id)
            ->map(fn (Collection $rows) => $rows->pluck('exam_component_id')->all());

        // A graded subject's one box.
        ExamGrade::query()
            ->where('exam_id', $exam->id)
            ->where(fn ($q) => $q->whereNotNull('grade_band_id')->orWhere('is_absent', true))
            ->get(['student_id', 'subject_id'])
            ->each(fn (ExamGrade $grade) => $filled->put($grade->subject_id.'-'.$grade->student_id, [self::GRADE]));

        $records = ExamMarkSheet::query()->where('exam_id', $exam->id)->get()
            ->keyBy(fn (ExamMarkSheet $sheet) => self::key($sheet->school_class_id, $sheet->section_id, $sheet->subject_id));

        // Each class's subjects in its Exam subjects list's order.
        $places = $classIds->mapWithKeys(fn ($id) => [(int) $id => app(ExamSubjectOrder::class)->places((int) $id, (int) $exam->academic_session_id, $exam)]);
        $ordered = $papers->sortBy(fn (ExamSubject $paper) => [
            $classes[$paper->school_class_id]->sequence ?? 0,
            ...ExamSubjectOrder::key($places[(int) $paper->school_class_id], $paper, $paper->subject),
        ]);

        $sheets = collect();

        foreach ($ordered as $paper) {
            $entry = $paper->subject->isGraded()
                ? collect([self::GRADE])
                : $this->entryParts($paper, $distributions->get($paper->school_class_id, collect()))->pluck('id');

            // A part whose tests are typed here is filled in on this list too.
            $components = $distributions->get($paper->school_class_id, collect());
            $marksOf = $paper->subject->isGraded() ? [] : $paper->marksFor($components);
            $typed = $paper->subject->isGraded() ? collect() : $components
                ->filter(fn (ExamComponent $p) => $p->typesTestsHere() && ($marksOf[$p->id] ?? 0) > 0)
                ->values();

            if ($entry->isEmpty() && $typed->isEmpty()) {
                continue;
            }

            $bySection = $enrollments
                ->where('school_class_id', $paper->school_class_id)
                ->groupBy(fn ($enrollment) => (int) $enrollment->section_id)
                ->sortBy(fn ($group, $sectionId) => $sectionId ? ($sections[$sectionId]->name ?? '') : '');

            foreach ($bySection as $sectionId => $group) {
                $sectionId = ((int) $sectionId) ?: null;

                // A subject limited to some sections of the class has no list
                // in the others (subject-sections-plan §4).
                if (! $this->structure->teaches((int) $paper->school_class_id, $sectionId, (int) $paper->subject_id, (int) $exam->academic_session_id)) {
                    continue;
                }

                if ($teaches !== null && ! $this->covers($teaches, $paper->school_class_id, $sectionId, $paper->subject_id)) {
                    continue;
                }

                $ids = $group->pluck('student_id');

                if (isset($optional[$paper->school_class_id.'-'.$paper->subject_id])) {
                    $ids = $ids->intersect($chosen->get($paper->subject_id, collect()))->values();
                }

                if ($not = $dropped[(int) $paper->subject_id] ?? []) {
                    $ids = $ids->reject(fn ($id) => isset($not[(int) $id]))->values();
                }

                if ($ids->isEmpty()) {
                    continue;
                }

                // Marks or a grade picked instead: a grade alone completes the row.
                $either = $paper->subject->takesEitherMarksOrGrade();

                // student id => true once every typed-in part works out to a value.
                $worked = $ids->mapWithKeys(fn ($id) => [(int) $id => true])->all();

                foreach ($typed as $part) {
                    $values = $this->carriedDetail($paper, $part, (int) $marksOf[$part->id], $ids)['rows'];

                    foreach ($ids as $id) {
                        if ($values[(int) $id]['value'] === null) {
                            $worked[(int) $id] = false;
                        }
                    }
                }

                $done = $ids->filter(fn ($id) => ($entry->diff($filled->get($paper->subject_id.'-'.$id, []))->isEmpty() && $worked[(int) $id])
                    || ($either && in_array(self::GRADE, $filled->get($paper->subject_id.'-'.$id, []), true)))->count();
                $started = $ids->contains(fn ($id) => $filled->has($paper->subject_id.'-'.$id))
                    || ($typed->isNotEmpty() && in_array(true, $worked, true));
                $key = self::key($paper->school_class_id, $sectionId, $paper->subject_id);

                $sheets->push([
                    'key' => $key,
                    'class' => $classes[$paper->school_class_id],
                    'section' => $sectionId ? $sections->get($sectionId) : null,
                    'subject' => $paper->subject,
                    // The parts this subject is marked in (typed or worked
                    // out) - what a "Marks of" filter picks it by; none for a
                    // graded subject, which goes with the grades part.
                    'graded' => $paper->subject->isGraded(),
                    'parts' => collect($marksOf)->filter(fn ($marks) => $marks > 0)->keys()->map(fn ($id) => (int) $id)->values()->all(),
                    'students' => $ids->count(),
                    'done' => $done,
                    'status' => match (true) {
                        (bool) $records->get($key)?->isSubmitted() => 'SUBMITTED',
                        $done === $ids->count() => 'COMPLETE',
                        $started => 'STARTED',
                        default => 'NOT_STARTED',
                    },
                ]);
            }
        }

        return $sheets->values();
    }

    /**
     * One subject list: the parts typed in and the parts worked out, and each
     * student's row.
     *
     * `graded` is a subject given a grade directly; `bands` is its scale -
     * or, for marks shown as a grade, the scale the total is read on.
     *
     * @return array{paper: ExamSubject, graded: bool, either: bool, one_box: bool, percent: bool, bands: Collection<int, GradeBand>, scale: ?GradeScaleVersion, entry: Collection<int, ExamComponent>, carried: Collection<int, ExamComponent>, tests: array<int, list<array{key: string, exam: Exam, out_of: int, entry: ?int}>>, sources: array<int, string>, max: array<int, int>, total: int, pass: ?int, rows: Collection<int, array<string, mixed>>, record: ?ExamMarkSheet, done: int, label: string}
     */
    public function sheet(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, User $user): array
    {
        $c = $this->context($exam, $class, $section, $subject, $user);
        $ids = $c['roster']->pluck('student_id');
        $tests = $this->typedTests($c, $ids);
        $rows = $this->withTests($c, $this->rows($exam, $c, $ids), $tests['cells']);

        $sources = $c['carried']->mapWithKeys(fn (ExamComponent $part) => [
            $part->id => Exam::query()->whereKey($part->carried_from ?? [])->ordered()->pluck('name')->join(', '),
        ])->all();

        return [
            'paper' => $c['paper'],
            'graded' => $c['graded'],
            // Marks, or a grade picked instead, per student (marks-or-grade-plan.md).
            'either' => $c['either'],
            // One box a student reads marks, a grade, a percentage or AB
            // (`value`, readTyped()): a marks-or-grade paper of one part.
            'one_box' => $c['either'] && $c['entry']->count() === 1,
            // "62%" is taken: the scale says where each grade starts.
            'percent' => (bool) $c['version']?->convertsMarks(),
            'bands' => $c['version']?->bands ?? collect(),
            'scale' => $c['version'],
            'entry' => $c['entry'],
            'carried' => $c['carried'],
            // part id => the boxes of its tests, typed here (typesTestsHere()).
            'tests' => $tests['boxes'],
            'sources' => $sources,
            'max' => $c['values'],
            'total' => array_sum($c['values']),
            'pass' => $c['paper']->passMarksFor($c['parts']),
            'rows' => $c['roster']->map(fn (Enrollment $enrollment) => [
                'enrollment' => $enrollment,
                'student' => $enrollment->student,
            ] + $rows[$enrollment->student_id] + ['value' => self::boxValue($c, $rows[$enrollment->student_id])])->values(),
            'record' => $this->record($exam, $class, $section, $subject),
            // Recorded absent on Exam attendance, and the boxes sat in the hall.
            'missed' => ExamAttendance::query()
                ->where('exam_subject_id', $c['paper']->id)
                ->where('is_present', false)
                ->pluck('student_id')->map(fn ($id) => (int) $id)->all(),
            'sat' => $c['graded'] ? [self::GRADE] : $c['entry']->filter(fn (ExamComponent $p) => $p->isSat())->pluck('id')->all(),
            'done' => collect($rows)->where('complete', true)->count(),
            'label' => $this->attendance->label($class, $section),
        ];
    }

    /**
     * Save changed rows. Each row is saved or refused on its own, so one wrong
     * box never holds up the rest of the class.
     *
     * A part whose tests are typed in it takes a box per test, keyed
     * "<part id>-<test exam id>" (testKey()); each goes into that test.
     *
     * @param  array<int|string, array<int|string, mixed>>  $rows  student id => [part id | "part-test" => "32.5" | "A" | ""]
     * @return array{saved: array<int, array<string, mixed>>, errors: array<int, array<int|string, string>>}
     */
    public function saveRows(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, array $rows, User $user): array
    {
        $c = $this->context($exam, $class, $section, $subject, $user);
        $this->assertOpen($exam, $class, $section, $subject);

        $onList = $c['roster']->pluck('student_id')->map(fn ($id) => (int) $id)->all();
        $typedIds = $c['typed']->pluck('id')->map(fn ($id) => (int) $id)->all();
        $clean = [];
        $cleanGrades = [];
        $errors = [];
        // part id => [student id => [test exam id => value]]
        $testCells = [];

        foreach ($rows as $studentId => $cells) {
            $studentId = (int) $studentId;

            if (! in_array($studentId, $onList, true)) {
                $errors[$studentId]['row'] = __('This student is not on the :subject list.', ['subject' => $subject->name]);

                continue;
            }

            // The test boxes go to their tests, below - never into this exam.
            $cells = (array) $cells;
            $ownTests = [];

            foreach ($cells as $key => $value) {
                if (! is_string($key) || ! preg_match('/^(\d+)-(\d+)$/', $key, $m)) {
                    continue;
                }

                unset($cells[$key]);

                if (! in_array((int) $m[1], $typedIds, true)) {
                    $errors[$studentId][$key] = __('This part is worked out from earlier tests. It is not typed.');

                    continue;
                }

                $ownTests[(int) $m[1]][(int) $m[2]] = is_scalar($value) ? (string) $value : '';
            }

            if (isset($errors[$studentId])) {
                continue;
            }

            foreach ($ownTests as $partId => $values) {
                $testCells[$partId][$studentId] = $values;
            }

            if ($c['either']) {
                [$marks, $grade, $problems] = $this->cleanEither($c, (array) $cells);

                if ($problems !== []) {
                    $errors[$studentId] = $problems;
                } else {
                    $clean[$studentId] = $marks;
                    $cleanGrades[$studentId] = $grade;
                }

                continue;
            }

            [$values, $problems] = $c['graded'] ? $this->cleanGrade($c, (array) $cells) : $this->clean($c, (array) $cells);

            if ($problems !== []) {
                $errors[$studentId] = $problems;
            } else {
                $clean[$studentId] = $values;
            }
        }

        if ($c['either']) {
            // Marks first, then grades: whichever a row was given clears the other.
            $this->saveMarks($c, array_filter($clean), $exam, $class, $section, $subject, $user);

            if (array_filter($cleanGrades) !== []) {
                $this->saveGrades($c, array_filter($cleanGrades), $exam, $class, $section, $subject, $user);
            }
        } elseif ($clean !== [] && $c['graded']) {
            $this->saveGrades($c, $clean, $exam, $class, $section, $subject, $user);
        } elseif ($clean !== []) {
            $this->saveMarks($c, $clean, $exam, $class, $section, $subject, $user);
        }

        // Each test box into its own test - the same save the marks register
        // uses - then the part works out afresh below.
        foreach ($testCells as $partId => $students) {
            $result = $this->saveTestBoxes($exam, $class, $section, $subject, $partId, $students, $user);

            foreach ($result['errors'] as $studentId => $problems) {
                foreach ($problems as $testId => $message) {
                    $errors[(int) $studentId][self::testKey($partId, (int) $testId)] = $message;
                }
            }
        }

        $savedIds = collect(array_keys($clean + $cleanGrades));

        if ($savedIds->isEmpty()) {
            return ['saved' => [], 'errors' => $errors];
        }

        $saved = $this->withTests($c, $this->rows($exam, $c, $savedIds), $this->typedTests($c, $savedIds)['cells']);

        return [
            'saved' => array_map(fn (array $row) => $row + ['value' => self::boxValue($c, $row)], $saved),
            'errors' => $errors,
        ];
    }

    /** A test box's key on a list: "<part id>-<test exam id>". */
    public static function testKey(int $partId, int $examId): string
    {
        return $partId.'-'.$examId;
    }

    /**
     * Save the boxes of the tests a part is brought in from - the one save
     * for them, used by Marks entry, the app and the marks register. Each box
     * goes to its own test through saveRows(), so that test's rules hold (who
     * may type, a submitted list, a closed exam, what a box takes). A test
     * with more than one part for the subject has no single box and is
     * refused. When the tests are typed in this part (typesTestsHere()), this
     * list's own lock counts too.
     *
     * @param  array<int|string, array<int|string, string>>  $rows  student id => [test exam id => "8.5" | "A" | ""]
     * @return array{saved: array<int, array<int, string>>, errors: array<int, array<int, string>>}
     */
    public function saveTestBoxes(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, int $partId, array $rows, User $user): array
    {
        $c = $this->paperContext($exam, $class, $subject);
        $part = $c ? $c['carried']->firstWhere('id', $partId) : null;

        if (! $c || ! $part) {
            throw new DomainRefusal(__(':subject is not in :exam for :class.', ['subject' => $subject->name, 'exam' => $exam->name, 'class' => $class->name]));
        }

        if ($part->typesTestsHere()) {
            $this->assertOpen($exam, $class, $section, $subject);
        }

        $sources = collect($this->carriedDetail($c['paper'], $part, (int) $c['values'][$part->id], collect())['sources'])
            ->keyBy(fn (array $source) => $source['exam']->id);

        // test exam id => [student id => value]
        $byTest = [];

        foreach ($rows as $studentId => $cells) {
            foreach ((array) $cells as $testId => $value) {
                $byTest[(int) $testId][(int) $studentId] = is_scalar($value) ? (string) $value : '';
            }
        }

        $saved = [];
        $errors = [];

        foreach ($byTest as $testId => $students) {
            $source = $sources->get($testId);

            if (! $source || count($source['maxes']) !== 1) {
                foreach (array_keys($students) as $studentId) {
                    $errors[$studentId][$testId] = __(':part is worked out from earlier tests. It is not typed.', ['part' => $part->title]);
                }

                continue;
            }

            $entry = (int) array_key_first($source['maxes']);

            // A row is sent whole: a box that is as stored is left alone, so
            // a locked test never refuses a mark typed elsewhere in the row.
            $stored = ExamMark::query()
                ->where('exam_id', $testId)
                ->where('exam_component_id', $entry)
                ->where('subject_id', $subject->id)
                ->whereIn('student_id', array_keys($students))
                ->get()
                ->keyBy('student_id');

            foreach ($students as $studentId => $value) {
                $old = self::cell($stored->get($studentId));
                $new = strtoupper(trim($value));

                if ($old === $new || ($old === self::ABSENT && preg_match('/^A[A-Z]*$/', $new)) || (is_numeric($new) && $old !== '' && $old !== self::ABSENT && (float) $new === (float) $old)) {
                    $saved[$studentId][$testId] = $old;
                    unset($students[$studentId]);
                }
            }

            if ($students === []) {
                continue;
            }

            try {
                $result = $this->saveRows(
                    $source['exam'], $class, $section, $subject,
                    array_map(fn (string $value) => [$entry => $value], $students),
                    $user,
                );
            } catch (RuntimeException|AuthorizationException $e) {
                foreach (array_keys($students) as $studentId) {
                    $errors[$studentId][$testId] = $e->getMessage();
                }

                continue;
            }

            foreach ($result['errors'] as $studentId => $problems) {
                $errors[(int) $studentId][$testId] = (string) ($problems[$entry] ?? reset($problems));
            }

            foreach ($result['saved'] as $studentId => $row) {
                $saved[(int) $studentId][$testId] = (string) ($row['cells'][$entry] ?? '');
            }
        }

        return ['saved' => $saved, 'errors' => $errors];
    }

    /**
     * The boxes of the tests typed in this list's parts, and what each
     * student has in them: a typed box for a test with one part for the
     * subject, else that test's total, shown only.
     *
     * @param  Collection<int, int>  $ids
     * @return array{boxes: array<int, list<array{key: string, exam: Exam, out_of: int, entry: ?int}>>, cells: array<int, array<string, string>>}
     */
    private function typedTests(array $c, Collection $ids): array
    {
        $boxes = [];
        $cells = [];

        foreach ($ids as $id) {
            $cells[(int) $id] = [];
        }

        foreach ($c['typed'] ?? [] as $part) {
            $detail = $this->carriedDetail($c['paper'], $part, (int) $c['values'][$part->id], $ids);

            foreach ($detail['sources'] as $source) {
                $test = $source['exam'];
                $key = self::testKey($part->id, $test->id);
                $entry = count($source['maxes']) === 1 ? (int) array_key_first($source['maxes']) : null;

                $boxes[$part->id][] = ['key' => $key, 'exam' => $test, 'out_of' => $source['out_of'], 'entry' => $entry];

                $typed = $entry === null ? collect() : ExamMark::query()
                    ->where('exam_id', $test->id)
                    ->where('exam_component_id', $entry)
                    ->where('subject_id', $c['paper']->subject_id)
                    ->whereIn('student_id', $ids)
                    ->get()
                    ->keyBy('student_id');

                foreach ($ids as $id) {
                    $id = (int) $id;
                    $score = $detail['rows'][$id]['scores'][$test->id] ?? null;

                    $cells[$id][$key] = $entry !== null
                        ? self::cell($typed->get($id))
                        : ($score === null ? '' : self::number(round($score * $source['out_of'], 2)));
                }
            }
        }

        return ['boxes' => $boxes, 'cells' => $cells];
    }

    /**
     * Marks entry's rows with their test boxes. A part whose tests are typed
     * here has to work out to a value before the row is done.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, string>>  $cells
     * @return array<int, array<string, mixed>>
     */
    private function withTests(array $c, array $rows, array $cells): array
    {
        if (($c['typed'] ?? collect())->isEmpty()) {
            return $rows;
        }

        foreach ($rows as $id => $row) {
            $rows[$id]['tests'] = $cells[$id] ?? [];

            if ($row['direct'] ?? false) {
                continue;
            }

            foreach ($c['typed'] as $part) {
                if (($row['carried'][$part->id] ?? null) === null) {
                    $rows[$id] = array_merge($rows[$id], ['complete' => false, 'below' => false, 'grade' => null, 'remark' => null]);
                }
            }
        }

        return $rows;
    }

    /**
     * Write marks boxes, changed ones only.
     *
     * @param  array<int, array<int, float|string|null>>  $clean
     */
    private function saveMarks(array $c, array $clean, Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, User $user): void
    {
        if ($clean === []) {
            return;
        }

        $before = ExamMark::query()
            ->where('exam_id', $exam->id)
            ->where('subject_id', $subject->id)
            ->whereIn('student_id', array_keys($clean))
            ->get()
            ->mapWithKeys(fn (ExamMark $mark) => [$mark->student_id.'-'.$mark->exam_component_id => self::cell($mark)]);

        DB::transaction(function () use ($clean, $exam, $class, $section, $subject, $user, $before) {
            // One write for the whole batch, not two queries a box: a
            // class of forty was 260 queries (M11-10). Only boxes whose
            // value changed are written, so an untouched box keeps who
            // entered it - as updateOrCreate did, one at a time.
            $write = [];
            $clear = [];

            foreach ($clean as $studentId => $values) {
                foreach ($values as $partId => $value) {
                    $old = $before->get($studentId.'-'.$partId, '');
                    $new = $value === null ? '' : ($value === self::ABSENT ? self::ABSENT : self::number((float) $value));

                    if ($old === $new) {
                        continue;
                    }

                    $this->logChange($exam, $class, $section, $subject, $user, $studentId, $partId, $old, $new);

                    if ($value === null) {
                        $clear[$partId][] = $studentId;

                        continue;
                    }

                    $write[] = [
                        'school_id' => $exam->school_id,
                        'exam_component_id' => $partId,
                        'subject_id' => $subject->id,
                        'student_id' => $studentId,
                        'exam_id' => $exam->id,
                        'school_class_id' => $class->id,
                        'section_id' => $section?->id,
                        'marks' => $value === self::ABSENT ? null : $value,
                        'is_absent' => $value === self::ABSENT,
                        'entered_by' => $user->id,
                    ];
                }
            }

            foreach ($clear as $partId => $students) {
                ExamMark::query()
                    ->where('exam_component_id', $partId)
                    ->where('subject_id', $subject->id)
                    ->whereIn('student_id', $students)
                    ->delete();
            }

            if ($write !== []) {
                // uq_exam_mark is (exam_component_id, subject_id, student_id).
                ExamMark::query()->upsert(
                    $write,
                    ['exam_component_id', 'subject_id', 'student_id'],
                    ['exam_id', 'school_class_id', 'section_id', 'marks', 'is_absent', 'entered_by', 'updated_at'],
                );
            }

            ExamMarkSheet::query()->firstOrCreate(
                ['exam_id' => $exam->id, 'school_class_id' => $class->id, 'section_id' => $section?->id, 'subject_id' => $subject->id],
                ['status' => ExamMarkSheet::DRAFT],
            );
        });
    }

    /** Hand the list in. Every student needs every box; after this it is locked. */
    public function submit(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, User $user): ExamMarkSheet
    {
        RolloverService::assertOpen($exam->academic_session_id);

        $sheet = $this->sheet($exam, $class, $section, $subject, $user);

        if ($exam->marksClosed()) {
            throw new DomainRefusal(__('Marks entry for :exam is closed.', ['exam' => $exam->name]));
        }

        if ($sheet['record']?->isSubmitted()) {
            return $sheet['record'];
        }

        if ($sheet['rows']->isEmpty()) {
            throw new DomainRefusal(__('Nobody is on this list.'));
        }

        $missing = $sheet['rows']->where('complete', false)->count();

        if ($missing > 0) {
            throw new DomainRefusal(trans_choice(
                $sheet['graded']
                    ? '{1}1 student still has no grade. Type AB for anyone who was absent.|[2,*]:count students still have no grade. Type AB for anyone who was absent.'
                    : '{1}1 student still has marks missing. Type A for anyone who was absent.|[2,*]:count students still have marks missing. Type A for anyone who was absent.',
                $missing,
                ['count' => $missing],
            ));
        }

        return DB::transaction(function () use ($exam, $class, $section, $subject, $user) {
            $this->log($exam, $class, $section, $subject, $user, ExamMarkChange::SUBMITTED);

            return ExamMarkSheet::query()->updateOrCreate(
                ['exam_id' => $exam->id, 'school_class_id' => $class->id, 'section_id' => $section?->id, 'subject_id' => $subject->id],
                ['status' => ExamMarkSheet::SUBMITTED, 'submitted_by' => $user->id, 'submitted_at' => now()],
            );
        });
    }

    /**
     * Unlock a submitted list, saying why - the reason goes in the change log.
     * Who may do it is the caller's check (exam.marks.reopen).
     */
    public function reopen(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, User $user, string $reason): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        $reason = trim($reason);
        $record = $this->record($exam, $class, $section, $subject);

        if (! $record?->isSubmitted()) {
            return;
        }

        if ($exam->marksClosed()) {
            throw new DomainRefusal(__('Marks entry for :exam is closed. Open it again first.', ['exam' => $exam->name]));
        }

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why the list is being reopened — it goes in the change log.'));
        }

        DB::transaction(function () use ($exam, $class, $section, $subject, $user, $reason, $record) {
            $record->update(['status' => ExamMarkSheet::DRAFT, 'submitted_at' => null]);
            $this->log($exam, $class, $section, $subject, $user, ExamMarkChange::REOPENED, note: mb_substr($reason, 0, 200));
        });
    }

    /**
     * Close the whole exam's marks entry. Every list has to be submitted
     * first; the close is written to each list's change log.
     */
    public function close(Exam $exam, User $user): int
    {
        RolloverService::assertOpen($exam->academic_session_id);

        if ($exam->marksClosed()) {
            return 0;
        }

        $sheets = $this->sheets($exam, $user);
        $open = $sheets->where('status', '!=', 'SUBMITTED')->count();

        if ($sheets->isEmpty()) {
            throw new DomainRefusal(__('No subject list in :exam has been started.', ['exam' => $exam->name]));
        }

        if ($open > 0) {
            throw new DomainRefusal(trans_choice(
                '{1}1 subject list is not submitted yet. Every list is submitted before marks entry closes.|[2,*]:count subject lists are not submitted yet. Every list is submitted before marks entry closes.',
                $open,
                ['count' => $open],
            ));
        }

        DB::transaction(function () use ($exam, $user, $sheets) {
            $exam->update(['marks_closed_at' => now(), 'marks_closed_by' => $user->id]);

            foreach ($sheets as $sheet) {
                $this->log($exam, $sheet['class'], $sheet['section'], $sheet['subject'], $user, ExamMarkChange::CLOSED);
            }
        });

        return $sheets->count();
    }

    /** Open a closed exam's marks entry again, saying why. */
    public function open(Exam $exam, User $user, string $reason): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        $reason = trim($reason);

        if (! $exam->marksClosed()) {
            return;
        }

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why marks entry is being opened again — it goes in the change log.'));
        }

        DB::transaction(function () use ($exam, $user, $reason) {
            $exam->update(['marks_closed_at' => null, 'marks_closed_by' => null]);

            foreach ($this->sheets($exam, $user) as $sheet) {
                $this->log($exam, $sheet['class'], $sheet['section'], $sheet['subject'], $user, ExamMarkChange::OPENED, note: mb_substr($reason, 0, 200));
            }
        });
    }

    /**
     * A list's change log, latest first.
     *
     * @return Collection<int, ExamMarkChange>
     */
    public function changes(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject): Collection
    {
        return ExamMarkChange::query()
            ->with(['user', 'student', 'component'])
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->where('section_id', $section?->id)
            ->where('subject_id', $subject->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * The students on a list, by roll number.
     *
     * @return Collection<int, Enrollment>
     */
    public function roster(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject): Collection
    {
        // Nobody in a section the subject is not taught in.
        if (! $this->structure->teaches($class->id, $section?->id, $subject->id, (int) $exam->academic_session_id)) {
            return collect();
        }

        $optional = (bool) DB::table('class_subject')
            ->where('school_class_id', $class->id)
            ->where('subject_id', $subject->id)
            ->value('is_optional');
        $dropped = array_keys(app(StudentSubjectService::class)->dropped((int) $exam->academic_session_id)[$subject->id] ?? []);

        return Enrollment::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id), fn ($q) => $q->whereNull('section_id'))
            ->where('status', 'ACTIVE')
            ->when($optional, fn ($q) => $q->whereIn('student_id', StudentSubject::query()
                ->where('academic_session_id', $exam->academic_session_id)
                ->where('subject_id', $subject->id)
                ->select('student_id')))
            ->when($dropped !== [], fn ($q) => $q->whereNotIn('student_id', $dropped))
            ->with('student')
            ->get()
            ->filter(fn (Enrollment $enrollment) => $enrollment->student !== null)
            ->sortBy(fn (Enrollment $enrollment) => [$enrollment->roll_no === null ? 1 : 0, (int) $enrollment->roll_no, $enrollment->student->first_name])
            ->values();
    }

    /** "class-section-subject", with 0 for a class not split into sections. */
    public static function key(int $classId, ?int $sectionId, int $subjectId): string
    {
        return $classId.'-'.($sectionId ?? 0).'-'.$subjectId;
    }

    /** 32.5, 32, 0 - never 32.50. */
    /**
     * What a marks-or-grade row's one box (`value`) shows: the grade given,
     * else the marks of a one-part paper. Null for any other list.
     *
     * @param  array<string, mixed>  $row
     */
    public static function boxValue(array $c, array $row): ?string
    {
        if (! $c['either']) {
            return null;
        }

        $cells = $row['cells'] ?? [];

        if (($row['direct'] ?? false) || $c['entry']->count() !== 1) {
            return (string) ($cells[self::GRADE] ?? '');
        }

        return (string) ($cells[$c['entry']->first()->id] ?? '');
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    // ============================================================ internals

    /**
     * Everything a list needs, after checking the list may be opened at all.
     *
     * @return array{paper: ExamSubject, parts: Collection<int, ExamComponent>, values: array<int, int>, entry: Collection<int, ExamComponent>, carried: Collection<int, ExamComponent>, roster: Collection<int, Enrollment>}
     */
    private function context(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, User $user): array
    {
        $c = $this->paperContext($exam, $class, $subject)
            ?? throw new DomainRefusal(__(':subject is not in :exam for :class.', ['subject' => $subject->name, 'exam' => $exam->name, 'class' => $class->name]));

        if ($c['graded'] && ($c['version'] === null || $c['version']->bands->isEmpty())) {
            throw new DomainRefusal(__(':subject is graded, but no grade scale applies to it in :class for :exam. Set one up on Examination → Grade scales.', [
                'subject' => $subject->name, 'class' => $class->name, 'exam' => $exam->name,
            ]));
        }

        // Marks typed before the section lost the subject stay in the table,
        // unseen; ticking the section again brings them back.
        if (! $this->structure->teaches($class->id, $section?->id, $subject->id, (int) $exam->academic_session_id)) {
            throw new DomainRefusal(__(':subject is not taught in :class. Tick the section for it on Settings → Subjects first.', [
                'subject' => $subject->name,
                'class' => $this->attendance->label($class, $section),
            ]));
        }

        $teaches = $this->teaching($user, $exam);

        if ($teaches !== null && ! $this->covers($teaches, $class->id, $section?->id, $subject->id)) {
            throw new AuthorizationException(__('Marks for :subject in :class are entered by the teacher who takes it.', [
                'subject' => $subject->name,
                'class' => $this->attendance->label($class, $section),
            ]));
        }

        return $c + ['roster' => $this->roster($exam, $class, $section, $subject)];
    }

    /**
     * A paper and what it is marked out of, or null when the subject has no
     * paper in this exam for this class. No permission is checked here.
     *
     * @return array{paper: ExamSubject, graded: bool, either: bool, version: ?GradeScaleVersion, parts: Collection<int, ExamComponent>, values: array<int, int>, entry: Collection<int, ExamComponent>, carried: Collection<int, ExamComponent>, typed: Collection<int, ExamComponent>}|null
     */
    private function paperContext(Exam $exam, SchoolClass $class, Subject $subject): ?array
    {
        $paper = $this->exams->papers($exam)
            ->where('school_class_id', $class->id)
            ->where('subject_id', $subject->id)
            ->with('subject')
            ->first();

        if (! $paper) {
            return null;
        }

        // The scale a graded subject is given, or a total shown as a grade is
        // read on: the version in force on the exam's first day.
        // A subject taking marks or a grade per student reads its grades on
        // the scale that matches it: a marks scale when its marks turn into
        // a grade, else any scale whose grades may be picked.
        $subject = $paper->subject;
        $graded = $subject->isGraded();
        $either = $subject->takesEitherMarksOrGrade();
        $version = $subject->showsGrade() || $either
            ? $this->grades->versionFor($subject, $class, $exam, $subject->marksOrGrade() ? false : null)
            : null;
        $version?->loadMissing('bands');

        $parts = $graded ? collect() : $this->marks->components($exam, $class);
        $values = $paper->marksFor($parts);

        return [
            'paper' => $paper,
            'graded' => $graded,
            'either' => $either,
            'version' => $version,
            'parts' => $parts,
            'values' => $values,
            'entry' => $parts->filter(fn (ExamComponent $p) => $p->source !== ExamComponent::CARRIED && ($values[$p->id] ?? 0) > 0)->values(),
            'carried' => $parts->filter(fn (ExamComponent $p) => $p->source === ExamComponent::CARRIED && ($values[$p->id] ?? 0) > 0)->values(),
            // Brought-in parts whose tests are typed right here, a box a test
            // (tests-typed-in-part-plan.md).
            'typed' => $parts->filter(fn (ExamComponent $p) => $p->typesTestsHere() && ($values[$p->id] ?? 0) > 0)->values(),
        ];
    }

    /**
     * What some students got in one subject of an exam - for the result
     * engine. Null when the subject has no paper for the class in that exam.
     * `max` is the paper's total; a graded subject's rows carry the band.
     *
     * @param  Collection<int, int>  $ids
     * @return array{graded: bool, max: int, date: ?string, rows: array<int, array<string, mixed>>}|null
     */
    public function scores(Exam $exam, SchoolClass $class, Subject $subject, Collection $ids): ?array
    {
        $c = $this->paperContext($exam, $class, $subject);

        if (! $c || ($c['graded'] && ! $c['version'])) {
            return $c ? ['graded' => true, 'max' => 0, 'date' => $c['paper']->exam_on?->toDateString(), 'rows' => []] : null;
        }

        $rows = $this->rows($exam, $c, $ids);

        if ($c['graded']) {
            // (A marks-or-grade row picked a grade carries its band already.)
            $bands = ExamGrade::query()->with('band')->where('exam_id', $exam->id)->where('subject_id', $subject->id)
                ->whereIn('student_id', $ids)->get()->keyBy('student_id');

            foreach ($rows as $id => $row) {
                $rows[$id]['band'] = $bands->get($id)?->band;
            }
        }

        return [
            'graded' => $c['graded'],
            // Rows may be marks, or a grade picked instead (`direct`).
            'either' => $c['either'],
            'max' => array_sum($c['values']),
            // The marks it takes to pass this paper - null for none - and
            // whether its theory and practical are passed apart instead.
            'pass' => $c['paper']->passMarksFor($c['parts']),
            'split' => $c['paper']->passesPartsSeparately($c['parts']),
            // What the practical parts are out of - for a subject whose theory
            // and practical are passed separately (Subject::passesPartsSeparately).
            'practical_max' => self::practicalMax($c),
            'date' => $c['paper']->exam_on?->toDateString(),
            'rows' => $rows,
        ];
    }

    /**
     * Each student's boxes, what the carried parts work out to, and the total.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, array{cells: array<int, string>, carried: array<int, ?float>, total: float, complete: bool, absent: bool, below: bool}>
     */
    private function rows(Exam $exam, array $c, Collection $ids): array
    {
        if ($c['graded']) {
            return $this->gradedRows($exam, $c, $ids);
        }

        $marks = ExamMark::query()
            ->where('exam_id', $exam->id)
            ->where('subject_id', $c['paper']->subject_id)
            ->whereIn('student_id', $ids)
            ->whereIn('exam_component_id', $c['entry']->pluck('id'))
            ->get()
            ->groupBy('student_id');

        $brought = $this->carriedFor($c, $ids);
        $pass = $c['paper']->passMarksFor($c['parts']);
        $out = [];

        // Theory and practical passed separately: each part against its own
        // pass mark. A paper with no practical in it is all theory.
        $subject = $c['paper']->subject;
        $practicalIds = $c['entry']->where('source', ExamComponent::PRACTICAL)->pluck('id')->all();
        $practicalMax = self::practicalMax($c);
        $theoryMax = array_sum($c['values']) - $practicalMax;
        $split = $c['paper']->passesPartsSeparately($c['parts']) && $practicalMax > 0;
        // Numbers, set on the Subjects page (owner, 2026-09-23).
        $theoryPass = $split && $theoryMax > 0 ? $subject->theoryPassMarks() : null;
        $practicalPass = $split ? $subject->practicalPassMark() : null;

        foreach ($ids as $id) {
            $own = $marks->get($id, collect())->keyBy('exam_component_id');
            $cells = $c['entry']->mapWithKeys(fn (ExamComponent $part) => [$part->id => self::cell($own->get($part->id))])->all();
            $carried = $c['carried']->mapWithKeys(fn (ExamComponent $part) => [$part->id => $brought[$id][$part->id]['value'] ?? null])->all();
            // The same, unrounded - for a report that rounds it its own way (one decimal).
            $exact = $c['carried']->mapWithKeys(fn (ExamComponent $part) => [$part->id => $brought[$id][$part->id]['exact'] ?? null])->all();

            $row = ['cells' => $cells, 'carried' => $carried, 'carried_exact' => $exact] + self::summary($cells, $carried, $pass);
            $outOf = array_sum($c['values']);

            $practical = round(array_sum(array_map(
                fn ($id) => is_numeric($cells[$id] ?? null) ? (float) $cells[$id] : 0.0,
                $practicalIds,
            )), 2);
            $row['practical'] = $practical;

            if ($split) {
                $row['below'] = $row['complete'] && ! $row['absent'] && (
                    ($theoryPass !== null && $theoryPass > $row['total'] - $practical)
                    || ($practicalPass !== null && $practical < $practicalPass)
                );
            }

            // Marks shown as a grade: the band the total reaches, once complete.
            // Marks-or-grade marks too, when the scale says where each grade
            // starts; else they stay marks (owner, 2026-12-05).
            $band = $c['version'] && ($subject->showsGrade() || ($subject->marksOrGrade() && $c['version']->convertsMarks())) && $row['complete'] && ! $row['absent'] && $outOf > 0
                ? $c['version']->bandFor($row['total'] / $outOf * 100)
                : null;

            $out[(int) $id] = $row + ['grade' => $band?->grade, 'remark' => $band?->remark, 'direct' => false];
        }

        return $c['either'] ? $this->withDirectGrades($exam, $c, $ids, $out) : $out;
    }

    /**
     * A marks-or-grade row given a grade instead: the grade box, and the row
     * done on it - marks then count for nothing (marks-or-grade-plan.md 2b).
     *
     * @param  Collection<int, int>  $ids
     * @param  array<int, array<string, mixed>>  $out
     * @return array<int, array<string, mixed>>
     */
    private function withDirectGrades(Exam $exam, array $c, Collection $ids, array $out): array
    {
        $given = ExamGrade::query()
            ->with('band')
            ->where('exam_id', $exam->id)
            ->where('subject_id', $c['paper']->subject_id)
            ->whereIn('student_id', $ids)
            ->get()
            ->keyBy('student_id');

        foreach ($out as $id => $row) {
            $grade = $given->get($id);
            $cell = match (true) {
                $grade === null => '',
                $grade->is_absent => self::ABSENT,
                default => (string) $grade->band?->grade,
            };

            $out[$id]['cells'][self::GRADE] = $cell;

            if ($cell === '') {
                continue;
            }

            $out[$id] = array_merge($out[$id], [
                'direct' => true,
                'total' => 0.0,
                'complete' => true,
                'absent' => $cell === self::ABSENT,
                'below' => (bool) $grade->band?->is_fail,
                'grade' => $cell === self::ABSENT ? null : $cell,
                'remark' => $grade->band?->remark,
                'band' => $grade->band,
            ]);
        }

        return $out;
    }

    /**
     * A marks-or-grade row: its marks boxes, the grade box (`grade`) and the
     * one box (`value`), each read by readTyped(). A grade - typed, or a
     * percentage turned into one - wins: the marks go. Marks typed clear the
     * grade. `value` is the row's one box: a number in it is the marks of a
     * one-part paper, AB marks every part absent, empty clears everything.
     * `grade` keeps its old meaning: AB is a grade "absent", empty clears
     * only the grade.
     *
     * @return array{0: array<int, float|string|null>, 1: array<string, int|string|null>, 2: array<int|string, string>}
     */
    private function cleanEither(array $c, array $cells): array
    {
        $subject = $c['paper']->subject;
        $version = $c['version'];
        $one = $c['entry']->count() === 1 ? $c['entry']->first() : null;
        $marks = [];
        $grade = [];
        $problems = [];
        // box key => band id, or AB for a grade "absent"
        $picked = [];

        foreach ($c['entry'] as $part) {
            if (! array_key_exists($part->id, $cells)) {
                continue;
            }

            $read = $this->readTyped($subject, $version, self::text($cells[$part->id]), (float) $c['values'][$part->id], $part->title);

            match ($read['kind']) {
                'empty' => $marks[$part->id] = null,
                'absent' => $marks[$part->id] = self::ABSENT,
                'marks' => $marks[$part->id] = $read['marks'],
                'grade' => $picked[$part->id] = $read['band']->id,
                default => $problems[$part->id] = $read['message'],
            };
        }

        foreach ([self::VALUE, self::GRADE] as $key) {
            if (! array_key_exists($key, $cells)) {
                continue;
            }

            $raw = self::text($cells[$key]);

            // No scale in force: only marks are taken, as before.
            if (! $version && $key === self::GRADE) {
                if (trim($raw) !== '') {
                    $problems[$key] = __('No grade scale applies to :subject here. Type marks, or set a scale up on Examination → Grade scales.', ['subject' => $subject->name]);
                }

                continue;
            }

            $read = $this->readTyped($subject, $version, $raw, $one ? (float) $c['values'][$one->id] : null, $one?->title ?? '');

            switch ($read['kind']) {
                case 'empty':
                    if ($version) {
                        $grade = [self::GRADE => null];
                    }

                    if ($key === self::VALUE) {
                        $marks = $c['entry']->mapWithKeys(fn (ExamComponent $part) => [$part->id => null])->all();
                    }
                    break;
                case 'absent':
                    if ($key === self::GRADE) {
                        $picked[$key] = self::ABSENT;
                    } else {
                        $marks = $c['entry']->mapWithKeys(fn (ExamComponent $part) => [$part->id => self::ABSENT])->all();
                    }
                    break;
                case 'marks':
                    if ($one) {
                        $marks[$one->id] = $read['marks'];
                    } else {
                        $problems[$key] = __('Type the marks in each part’s box. This box takes a grade or a percentage.');
                    }
                    break;
                case 'grade':
                    $picked[$key] = $read['band']->id;
                    break;
                default:
                    $problems[$key] = $read['message'];
            }
        }

        if ($problems === [] && count(array_unique($picked)) > 1) {
            $problems[array_key_first($picked)] = __('Two different grades were typed for one student. Type one.');
        }

        if ($problems !== []) {
            return [[], [], $problems];
        }

        if ($picked !== []) {
            // A grade given: the marks go.
            $marks = $c['entry']->mapWithKeys(fn (ExamComponent $part) => [$part->id => null])->all();
            $grade = [self::GRADE => reset($picked)];
        } elseif (array_filter($marks, fn ($v) => $v !== null) !== [] && $version) {
            // Marks typed: the grade goes.
            $grade = [self::GRADE => null];
        }

        return [$marks, $grade, []];
    }

    /**
     * What one typed box means - the one reading of a box for Marks entry,
     * the Marks register and the app (simple-grades-plan.md rule 5).
     *
     * A Number subject: marks (up to 2 decimals, at most `$max`), A / AB /
     * "absent" for absent, empty. A Grade subject (marks or grade) and a
     * graded one also take a grade of the scale (any case), and a percentage
     * ("62%", "62.5 %") - read as the grade it reaches, when the scale says
     * where each grade starts. A graded subject takes no marks. An "A…" that
     * is not a grade of the scale is still absent there, as it always was.
     *
     * @return array{kind: 'empty'|'absent'}|array{kind: 'marks', marks: float}|array{kind: 'grade', band: GradeBand, percent: ?float}|array{kind: 'invalid', message: string}
     */
    public function readTyped(Subject $subject, ?GradeScaleVersion $version, string $typed, ?float $max = null, string $label = ''): array
    {
        $raw = trim($typed);
        $upper = mb_strtoupper($raw);
        $number = '/^\d{1,3}(\.\d{1,2})?$/';

        if ($raw === '') {
            return ['kind' => 'empty'];
        }

        $outOf = fn () => $max !== null && (float) $upper > $max
            ? ['kind' => 'invalid', 'message' => $label !== ''
                ? __(':part is out of :max.', ['part' => $label, 'max' => self::number($max)])
                : __('This box is out of :max.', ['max' => self::number($max)])]
            : ['kind' => 'marks', 'marks' => (float) $upper];

        // A Number subject: numbers, and A for absent (as always).
        if (! $subject->isGraded() && ! $subject->takesEitherMarksOrGrade()) {
            if (preg_match('/^A[A-Z]*$/', $upper)) {
                return ['kind' => 'absent'];
            }

            if (! preg_match($number, $upper)) {
                return ['kind' => 'invalid', 'message' => $label !== ''
                    ? __(':part: type marks like 32 or 32.5, or A for absent.', ['part' => $label])
                    : __('Type marks like 32 or 32.5, or A for absent.')];
            }

            return $outOf();
        }

        if (in_array($upper, [self::ABSENT, 'ABSENT'], true)) {
            return ['kind' => 'absent'];
        }

        // A subject in the total (an old "Marks -> grade" one): A is absent,
        // never the grade A, so a missed paper counts as nothing.
        if ($subject->countsInTotal() && preg_match('/^A[A-Z]*$/', $upper)) {
            return ['kind' => 'absent'];
        }

        $band = $version?->bands->first(fn (GradeBand $b) => mb_strtoupper(trim($b->grade)) === $upper);

        if ($band) {
            return ['kind' => 'grade', 'band' => $band, 'percent' => null];
        }

        if (preg_match('/^(\d{1,3}(?:\.\d{1,2})?)\s*%$/', $raw, $m)) {
            if (! $version) {
                return ['kind' => 'invalid', 'message' => __('No grade scale applies to :subject here. Type marks, or set a scale up on Examination → Grade scales.', ['subject' => $subject->name])];
            }

            if (! $version->convertsMarks()) {
                return ['kind' => 'invalid', 'message' => __('This scale has no percentages. Type marks or a grade.')];
            }

            $percent = (float) $m[1];

            if ($percent > 100) {
                return ['kind' => 'invalid', 'message' => __('A percentage is at most 100%.')];
            }

            $reached = $version->bandFor($percent);

            return $reached
                ? ['kind' => 'grade', 'band' => $reached, 'percent' => $percent]
                : ['kind' => 'invalid', 'message' => __(':percent% reaches no grade on this scale.', ['percent' => self::number($percent)])];
        }

        if (preg_match($number, $upper) && ! $subject->isGraded()) {
            return $outOf();
        }

        // "A" that is not a grade here: absent, as the boxes always took it.
        if (preg_match('/^A[A-Z]*$/', $upper) && ! $subject->isGraded()) {
            return ['kind' => 'absent'];
        }

        $grades = $version?->bands->pluck('grade')->join(', ') ?? '';

        return ['kind' => 'invalid', 'message' => match (true) {
            $subject->isGraded() => __('Type one of :grades, or AB for absent.', ['grades' => $grades]),
            $version === null => __('No grade scale applies to :subject here. Type marks, or set a scale up on Examination → Grade scales.', ['subject' => $subject->name]),
            $version->convertsMarks() => __('Type marks, a grade (:grades) or a percentage (62%). AB for absent.', ['grades' => $grades]),
            default => __('Type marks or a grade (:grades). AB for absent.', ['grades' => $grades]),
        }];
    }

    /** A box as text: anything but a scalar is empty. */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * A graded subject's rows: the grade, or AB.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function gradedRows(Exam $exam, array $c, Collection $ids): array
    {
        $given = ExamGrade::query()
            ->with('band')
            ->where('exam_id', $exam->id)
            ->where('subject_id', $c['paper']->subject_id)
            ->whereIn('student_id', $ids)
            ->get()
            ->keyBy('student_id');

        $out = [];

        foreach ($ids as $id) {
            $grade = $given->get($id);
            $cell = match (true) {
                $grade === null => '',
                $grade->is_absent => self::ABSENT,
                default => (string) $grade->band?->grade,
            };

            $out[(int) $id] = [
                'cells' => [self::GRADE => $cell],
                'carried' => [],
                'total' => 0.0,
                'complete' => $cell !== '',
                'absent' => $cell === self::ABSENT,
                'below' => (bool) $grade?->band?->is_fail,
                'grade' => $cell === self::ABSENT ? null : ($cell ?: null),
                'remark' => $grade?->band?->remark,
            ];
        }

        return $out;
    }

    /**
     * A graded row's one box: a grade on the scale (any case), AB, or blank.
     *
     * @return array{0: array<string, int|string|null>, 1: array<string, string>}
     */
    private function cleanGrade(array $c, array $cells): array
    {
        if (! array_key_exists(self::GRADE, $cells)) {
            return [[], []];
        }

        $read = $this->readTyped($c['paper']->subject, $c['version'], self::text($cells[self::GRADE]));

        return match ($read['kind']) {
            'empty' => [[self::GRADE => null], []],
            'absent' => [[self::GRADE => self::ABSENT], []],
            'grade' => [[self::GRADE => $read['band']->id], []],
            default => [[], [self::GRADE => $read['message'] ?? __('Type one of :grades, or AB for absent.', [
                'grades' => $c['version']->bands->pluck('grade')->join(', '),
            ])]],
        };
    }

    /** @param array<int, array<string, int|string|null>> $clean */
    private function saveGrades(array $c, array $clean, Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, User $user): void
    {
        $before = $this->gradedRows($exam, $c, collect(array_keys($clean)));
        $grades = $c['version']->bands->pluck('grade', 'id');

        DB::transaction(function () use ($c, $clean, $exam, $class, $section, $subject, $user, $before, $grades) {
            // As with marks: one write for the batch, changed boxes only.
            $write = [];
            $clear = [];

            foreach ($clean as $studentId => $values) {
                $value = $values[self::GRADE] ?? null;
                $old = $before[$studentId]['cells'][self::GRADE] ?? '';
                $new = $value === null ? '' : ($value === self::ABSENT ? self::ABSENT : (string) $grades[$value]);

                if ($old === $new) {
                    continue;
                }

                $this->logChange($exam, $class, $section, $subject, $user, $studentId, null, $old, $new);

                if ($value === null) {
                    $clear[] = $studentId;

                    continue;
                }

                $write[] = [
                    'school_id' => $exam->school_id,
                    'exam_id' => $exam->id,
                    'subject_id' => $subject->id,
                    'student_id' => $studentId,
                    'school_class_id' => $class->id,
                    'section_id' => $section?->id,
                    'grade_band_id' => $value === self::ABSENT ? null : $value,
                    'is_absent' => $value === self::ABSENT,
                    'entered_by' => $user->id,
                ];
            }

            if ($clear !== []) {
                ExamGrade::query()->where('exam_id', $exam->id)->where('subject_id', $subject->id)->whereIn('student_id', $clear)->delete();
            }

            if ($write !== []) {
                // uq_exam_grade is (exam_id, subject_id, student_id).
                ExamGrade::query()->upsert(
                    $write,
                    ['exam_id', 'subject_id', 'student_id'],
                    ['school_class_id', 'section_id', 'grade_band_id', 'is_absent', 'entered_by', 'updated_at'],
                );
            }

            // Somebody has been graded on this version: it stays as it is.
            $this->grades->lock($c['version']);

            ExamMarkSheet::query()->firstOrCreate(
                ['exam_id' => $exam->id, 'school_class_id' => $class->id, 'section_id' => $section?->id, 'subject_id' => $subject->id],
                ['status' => ExamMarkSheet::DRAFT],
            );
        });
    }

    /**
     * A part brought in from earlier tests: for each test with a paper in this
     * subject, the student's share of that paper - counted only once every box
     * of it is filled, an AB box as 0 (a test wholly AB counted as 0 or left
     * out, as Report rules say) - then the best N averaged and scaled to this
     * part's marks. Null until at least one test counts.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, array<int, array{value: ?float, exact: ?float}>>
     */
    private function carriedFor(array $c, Collection $ids): array
    {
        $out = [];

        foreach ($c['carried'] as $part) {
            $rows = $this->carriedDetail($c['paper'], $part, $c['values'][$part->id], $ids)['rows'];

            foreach ($ids as $id) {
                $out[(int) $id][$part->id] = ['value' => $rows[(int) $id]['value'], 'exact' => $rows[(int) $id]['exact']];
            }
        }

        return $out;
    }

    /**
     * A part brought in from earlier tests, test by test - what the marks
     * register shows beside the boxes of those tests. Null when the subject
     * has no paper for the class, or the part is not brought in for it.
     *
     * @param  Collection<int, int>  $ids
     * @return array{marks: int, best_of: ?int, sources: list<array{exam: Exam, paper: ExamSubject, maxes: array<int, int>, out_of: int}>, rows: array<int, array{scores: array<int, float>, counted: list<int>, value: ?float}>}|null
     */
    public function broughtIn(Exam $exam, SchoolClass $class, Subject $subject, int $partId, Collection $ids): ?array
    {
        $c = $this->paperContext($exam, $class, $subject);
        $part = $c ? $c['carried']->firstWhere('id', $partId) : null;

        if (! $part) {
            return null;
        }

        $marks = (int) $c['values'][$part->id];

        return ['marks' => $marks, 'best_of' => $part->best_of] + $this->carriedDetail($c['paper'], $part, $marks, $ids);
    }

    /**
     * The one reckoning of a part brought in from earlier tests. Per student,
     * `scores` is their share of each test (exam id => 0..1), `counted` the
     * tests that make the value, best first, `value` the part's marks (two
     * decimals) and `exact` the same unrounded.
     *
     * A test the student was absent for - every box of it AB - is counted as
     * 0 (Report rules "absent_tests" = zero, the default and the old way) or
     * left out, the best N taken from the rest (skip); left out of the only
     * test, the part stays empty. One AB box among marks is always 0.
     *
     * @param  Collection<int, int>  $ids
     * @return array{sources: list<array{exam: Exam, paper: ExamSubject, maxes: array<int, int>, out_of: int}>, rows: array<int, array{scores: array<int, float>, counted: list<int>, value: ?float, exact: ?float}>}
     */
    private function carriedDetail(ExamSubject $paper, ExamComponent $part, int $marks, Collection $ids): array
    {
        $sources = [];
        $scores = [];
        $skipAbsent = ExamSheetService::absentTests() === 'skip';

        foreach (Exam::query()->whereKey($part->carried_from ?? [])->ordered()->get() as $source) {
            $sourcePaper = ExamSubject::query()
                ->where('exam_id', $source->id)
                ->where('school_class_id', $paper->school_class_id)
                ->where('subject_id', $paper->subject_id)
                ->with('subject')
                ->first();

            if (! $sourcePaper) {
                continue;
            }

            $sourceParts = $this->marks->components($source, $paper->school_class_id)
                ->reject(fn (ExamComponent $p) => $p->source === ExamComponent::CARRIED);
            $maxes = array_filter($sourcePaper->marksFor($sourceParts));
            $outOf = array_sum($maxes);

            if ($outOf === 0) {
                continue;
            }

            $sources[] = ['exam' => $source, 'paper' => $sourcePaper, 'maxes' => $maxes, 'out_of' => $outOf];

            $got = ExamMark::query()
                ->where('exam_id', $source->id)
                ->where('subject_id', $paper->subject_id)
                ->whereIn('student_id', $ids)
                ->whereIn('exam_component_id', array_keys($maxes))
                ->where(fn ($q) => $q->whereNotNull('marks')->orWhere('is_absent', true))
                ->get()
                ->groupBy('student_id');

            // A test counts once every box of it is filled; an AB box is 0.
            foreach ($got as $studentId => $rows) {
                if ($rows->count() < count($maxes)) {
                    continue;
                }

                if ($skipAbsent && $rows->every(fn (ExamMark $m) => $m->is_absent)) {
                    continue;
                }

                $scores[(int) $studentId][$source->id] = (float) $rows->sum(fn (ExamMark $m) => $m->is_absent ? 0 : (float) $m->marks) / $outOf;
            }
        }

        $rows = [];

        foreach ($ids as $id) {
            $own = $scores[(int) $id] ?? [];

            if ($own === []) {
                $rows[(int) $id] = ['scores' => [], 'counted' => [], 'value' => null, 'exact' => null];

                continue;
            }

            // Best first; the best N averaged and scaled to the part's marks.
            arsort($own);
            $counted = $part->best_of ? array_slice($own, 0, $part->best_of, true) : $own;

            $exact = array_sum($counted) / count($counted) * $marks;

            $rows[(int) $id] = [
                'scores' => $own,
                'counted' => array_keys($counted),
                'value' => round($exact, 2),
                'exact' => $exact,
            ];
        }

        return ['sources' => $sources, 'rows' => $rows];
    }

    /**
     * One row's boxes, checked. Nothing is saved from a row with a problem.
     *
     * @return array{0: array<int, float|string|null>, 1: array<int, string>}
     */
    private function clean(array $c, array $cells): array
    {
        $values = [];
        $problems = [];
        $subject = $c['paper']->subject;

        foreach ($c['entry'] as $part) {
            if (! array_key_exists($part->id, $cells)) {
                continue;
            }

            $read = $this->readTyped($subject, null, self::text($cells[$part->id]), (float) $c['values'][$part->id], $part->title);

            match ($read['kind']) {
                'empty' => $values[$part->id] = null,
                'absent' => $values[$part->id] = self::ABSENT,
                'marks' => $values[$part->id] = $read['marks'],
                default => $problems[$part->id] = $read['message'] ?? '',
            };
        }

        return [$values, $problems];
    }

    /** @return array{total: float, complete: bool, absent: bool, below: bool} */
    /** What the paper's practical parts are out of; 0 when it has none. */
    private static function practicalMax(array $c): int
    {
        return (int) $c['entry']
            ->where('source', ExamComponent::PRACTICAL)
            ->sum(fn (ExamComponent $p) => $c['values'][$p->id] ?? 0);
    }

    private static function summary(array $cells, array $carried, ?int $pass): array
    {
        $total = 0.0;
        $complete = true;
        $absent = $cells !== [];

        foreach ($cells as $value) {
            if ($value === '') {
                $complete = false;
                $absent = false;
            } elseif ($value !== self::ABSENT) {
                $absent = false;
                $total += (float) $value;
            }
        }

        foreach ($carried as $value) {
            $total += (float) ($value ?? 0);
        }

        $total = round($total, 2);

        return [
            'total' => $total,
            'complete' => $complete,
            'absent' => $absent,
            // Absent for the whole paper is reported as absent, not as a fail.
            'below' => $complete && ! $absent && $pass !== null && $total < $pass,
        ];
    }

    private static function cell(?ExamMark $mark): string
    {
        if (! $mark) {
            return '';
        }

        if ($mark->is_absent) {
            return self::ABSENT;
        }

        return $mark->marks === null ? '' : self::number((float) $mark->marks);
    }

    /** A box that had a value and now has another, or none. */
    private function logChange(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, User $user, int $studentId, ?int $partId, string $old, string $new): void
    {
        if ($old === '' || $old === $new) {
            return;
        }

        $this->log($exam, $class, $section, $subject, $user, $new === '' ? ExamMarkChange::CLEARED : ExamMarkChange::CHANGED,
            $studentId, $partId, $old, $new === '' ? null : $new);
    }

    private function log(
        Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, User $user, string $action,
        ?int $studentId = null, ?int $partId = null, ?string $old = null, ?string $new = null, ?string $note = null,
    ): void {
        ExamMarkChange::create([
            'exam_id' => $exam->id,
            'school_class_id' => $class->id,
            'section_id' => $section?->id,
            'subject_id' => $subject->id,
            'student_id' => $studentId,
            'exam_component_id' => $partId,
            'action' => $action,
            'old_value' => $old,
            'new_value' => $new,
            'note' => $note,
            'user_id' => $user->id,
        ]);
    }

    private function assertOpen(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        if ($exam->marksClosed()) {
            throw new DomainRefusal(__('Marks entry for :exam was closed on :date. Ask for it to be opened again to change a mark.', [
                'exam' => $exam->name,
                'date' => $exam->marks_closed_at->format('d/m/Y'),
            ]));
        }

        $record = $this->record($exam, $class, $section, $subject);

        if ($record?->isSubmitted()) {
            throw new DomainRefusal(__(':subject marks for :class were submitted by :name on :date. Ask for them to be reopened to change a mark.', [
                'subject' => $subject->name,
                'class' => $this->attendance->label($class, $section),
                'name' => $record->submittedBy?->name ?? __('someone'),
                'date' => $record->submitted_at?->format('d/m/Y') ?? '',
            ]));
        }
    }

    private function record(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject): ?ExamMarkSheet
    {
        return ExamMarkSheet::query()
            ->with('submittedBy')
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->where('section_id', $section?->id)
            ->where('subject_id', $subject->id)
            ->first();
    }

    /** @return Collection<int, ExamComponent> the parts typed in for this paper */
    private function entryParts(ExamSubject $paper, Collection $parts): Collection
    {
        $values = $paper->marksFor($parts);

        return $parts->filter(fn (ExamComponent $p) => $p->source !== ExamComponent::CARRIED && ($values[$p->id] ?? 0) > 0)->values();
    }

    /**
     * Null: every list. Otherwise the "class-section-subject" keys this
     * person may enter: their own subjects where they teach them, and every
     * subject of the exam in the section they are class teacher of - the
     * class teacher types the whole class on the marks register too.
     *
     * A subject with teachers ticked on Settings -> Subjects -> Teachers is
     * theirs alone: it is taken out of everybody else's keys, the class
     * teacher's included. A tick gives no class a person did not have.
     */
    public function teaching(User $user, Exam $exam): ?Collection
    {
        if (Abilities::allows($user, self::ALL)) {
            return null;
        }

        $staffId = $user->staff?->id;

        if (! $staffId) {
            return collect();
        }

        $own = SubjectTeacher::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('staff_id', $staffId)
            ->get(['school_class_id', 'section_id', 'subject_id'])
            // Plain keys, not models: an empty Eloquent collection would stay
            // one and fail on unique() once the class teacher's keys join it.
            ->toBase()
            ->map(fn ($row) => self::key((int) $row->school_class_id, $row->section_id ? (int) $row->section_id : null, (int) $row->subject_id));

        $classTeacherOf = app(TeachingScope::class)->classTeacherSections($user, (int) $exam->academic_session_id);

        $closed = $this->subjectsOfOthers((int) $staffId, (int) $exam->academic_session_id);
        $mine = fn (Collection $keys) => $keys
            ->reject(fn (string $key) => isset($closed[(int) substr($key, strrpos($key, '-') + 1)]))
            ->unique()
            ->values();

        if ($classTeacherOf->isEmpty()) {
            return $mine($own);
        }

        $papers = $this->exams->papers($exam)->get(['school_class_id', 'subject_id']);

        return $mine($own->concat($classTeacherOf->flatMap(fn (array $s) => $papers
            ->where('school_class_id', $s['class'])
            ->map(fn (ExamSubject $paper) => self::key($s['class'], $s['section'], (int) $paper->subject_id)))));
    }

    /**
     * The subjects whose marks are for ticked teachers, this one not among
     * them. A tick counts only while its teacher, still on the roll, teaches
     * the subject that session - a teacher who left must not lock the rest out.
     *
     * @return array<int, int> subject id => subject id
     */
    private function subjectsOfOthers(int $staffId, int $sessionId): array
    {
        $ticked = DB::table('subject_mark_staff')
            ->join('staff', 'staff.id', '=', 'subject_mark_staff.staff_id')
            ->whereNull('staff.deleted_at')
            ->whereIn('staff.status', ['ACTIVE', 'ON_LEAVE'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('subject_teachers')
                ->whereColumn('subject_teachers.subject_id', 'subject_mark_staff.subject_id')
                ->whereColumn('subject_teachers.staff_id', 'subject_mark_staff.staff_id')
                ->where('subject_teachers.academic_session_id', $sessionId))
            ->get(['subject_mark_staff.subject_id', 'subject_mark_staff.staff_id']);

        return $ticked->groupBy('subject_id')
            ->reject(fn (Collection $rows) => $rows->contains(fn ($row) => (int) $row->staff_id === $staffId))
            ->keys()
            ->mapWithKeys(fn ($id) => [(int) $id => (int) $id])
            ->all();
    }

    /** A teacher named for the whole class covers every section of it. */
    public function covers(Collection $teaches, int $classId, ?int $sectionId, int $subjectId): bool
    {
        return $teaches->contains(self::key($classId, $sectionId, $subjectId))
            || $teaches->contains(self::key($classId, null, $subjectId));
    }
}
