<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Exam;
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
use App\Models\Student;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\User;
use App\Support\Exams\ExamSubjectOrder;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The marks register: the same marks as Marks entry, cut the other way - a
 * section's students down, every subject across, one part of the result at a
 * time (docs/reference/sophia-marks-register.md).
 *
 * It owns no marks. Every box is read from `exam_marks` and `exam_grades` and
 * written through MarkEntryService::saveRows, a subject at a time, so every
 * rule of Marks entry holds here unchanged: who may type which subject, what
 * a box takes, a submitted list or a closed exam staying shut, the change
 * log. What lives here is only the register's own shape:
 *
 *   - **which part.** A class's marks distribution, a part at a time. A part
 *     brought in from earlier tests opens with those tests beside it: a box
 *     for each test (saved into that test's own exam), its share scaled to
 *     the part, the best N and what the part works out to - the rule itself
 *     is the distribution's (from, best of), never written in here;
 *   - **where grades go.** A graded subject has one grade an exam, not one a
 *     part: its column shows with the class's largest typed part - or alone,
 *     as GRADES, for a class with nothing but graded subjects;
 *   - **marks or grade.** A subject that takes either (Subject::
 *     takesEitherMarksOrGrade) is a marks column; a student given a grade
 *     instead shows that grade in every part, and counts as done in it;
 *   - **which columns.** The subjects the person may enter (their own, or all
 *     with `exam.marks.all`) that are marked in that part;
 *   - **who is behind** (summary) and **who typed what** (log), over the same
 *     lists.
 */
class MarkRegisterService
{
    /** The part of a class that has nothing but graded subjects. */
    public const GRADES = 0;

    public function __construct(
        private readonly ExamService $exams,
        private readonly MarkDistributionService $marks,
        private readonly MarkEntryService $entry,
        private readonly AttendanceService $attendance,
        private readonly ExamAttendanceDaysService $examAttendance,
        private readonly GradeScaleService $grades,
        private readonly AcademicStructureService $structure,
    ) {}

    /**
     * The exams marks can be entered for - Marks entry's list.
     *
     * @return Collection<int, Exam>
     */
    public function exams(): Collection
    {
        return $this->entry->exams();
    }

    /**
     * Class first (owner, 2026-12-09): every class this person has a subject
     * in, in any exam of Marks entry's list, in school order, each with its
     * sections (null: not split) - classes() of every exam put together. The
     * Class and Section dropdowns of the Marks register and the app's Marks
     * screen, before an exam is picked.
     *
     * @param  array<int, Collection<int, array{class: SchoolClass, sections: Collection<int, ?Section>}>>|null  $byExam  classesByExam(), when already read
     * @return Collection<int, array{class: SchoolClass, sections: Collection<int, ?Section>}>
     */
    public function classesForUser(User $user, ?array $byExam = null): Collection
    {
        $rows = [];

        foreach ($byExam ?? $this->classesByExam($user) as $classes) {
            foreach ($classes as $row) {
                $id = $row['class']->id;
                $rows[$id] ??= ['class' => $row['class'], 'sections' => collect()];
                $rows[$id]['sections'] = $rows[$id]['sections']->concat($row['sections']);
            }
        }

        return collect($rows)
            ->sortBy(fn (array $row) => $row['class']->sequence)
            ->map(fn (array $row) => [
                'class' => $row['class'],
                'sections' => $row['sections']
                    ->unique(fn (?Section $section) => $section?->id ?? 0)
                    ->sortBy(fn (?Section $section) => $section?->name ?? '', SORT_NATURAL)
                    ->values(),
            ])
            ->values();
    }

    /**
     * classes() of every exam of the list, by exam id: read once by a page
     * that asks for both classesForUser() and examsFor().
     *
     * @return array<int, Collection<int, array{class: SchoolClass, sections: Collection<int, ?Section>}>>
     */
    public function classesByExam(User $user): array
    {
        return $this->exams()->mapWithKeys(fn (Exam $exam) => [(int) $exam->id => $this->classes($exam, $user)])->all();
    }

    /**
     * The exams of a class this person has a subject in, picked after Class,
     * Section and Stream (owner, 2026-12-09) - in Marks entry's order.
     *
     * $sectionId: null = any section, 0 = the class's students with no
     * section, else that section. $streamId: only an exam with a paper in a
     * subject that stream takes (StudentSubjectService::subjectIdsOfStream).
     *
     * @param  array<int, Collection<int, array{class: SchoolClass, sections: Collection<int, ?Section>}>>|null  $byExam  classesByExam(), when already read
     * @return Collection<int, Exam>
     */
    public function examsFor(User $user, SchoolClass $class, ?int $sectionId = null, ?int $streamId = null, ?array $byExam = null): Collection
    {
        $streamSubjects = $streamId
            ? app(StudentSubjectService::class)->subjectIdsOfStream($class, $sectionId ?: null, $streamId)
            : null;

        return $this->exams()->filter(function (Exam $exam) use ($user, $class, $sectionId, $streamSubjects, $byExam) {
            $row = ($byExam[$exam->id] ?? $this->classes($exam, $user))->first(fn (array $row) => $row['class']->id === $class->id);

            if (! $row) {
                return false;
            }

            if ($sectionId !== null && ! $row['sections']->contains(
                fn (?Section $section) => ($section?->id ?? 0) === $sectionId
            )) {
                return false;
            }

            return $streamSubjects === null || $this->papers($exam)
                ->where('school_class_id', $class->id)
                ->contains(fn (ExamSubject $paper) => in_array((int) $paper->subject_id, $streamSubjects, true));
        })->values();
    }

    /**
     * The classes of an exam this person has a subject in, in school order,
     * each with its sections (null: a class not split into sections).
     *
     * @return Collection<int, array{class: SchoolClass, sections: Collection<int, ?Section>}>
     */
    public function classes(Exam $exam, User $user): Collection
    {
        // A class that types this test in another exam's part opens it there.
        // (Read once, not once a paper.)
        $elsewhere = $this->exams->typedElsewhere($exam->academic_session_id)[$exam->id] ?? [];
        $papers = $this->papers($exam)->reject(fn (ExamSubject $paper) => in_array((int) $paper->school_class_id, $elsewhere, true));
        $teaches = $this->entry->teaching($user, $exam);

        $pairs = Enrollment::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('status', 'ACTIVE')
            ->whereIn('school_class_id', $papers->pluck('school_class_id')->unique())
            ->distinct()
            ->get(['school_class_id', 'section_id']);

        $classes = SchoolClass::query()->whereIn('id', $pairs->pluck('school_class_id')->unique())->orderBy('sequence')->get();
        $sections = Section::query()->whereIn('id', $pairs->pluck('section_id')->filter()->unique())->get()->keyBy('id');

        return $classes->map(function (SchoolClass $class) use ($pairs, $sections, $papers, $teaches, $exam) {
            $subjectIds = $papers->where('school_class_id', $class->id)->pluck('subject_id');

            $own = $pairs->where('school_class_id', $class->id)
                ->map(fn ($pair) => $pair->section_id ? (int) $pair->section_id : null)
                // A section with a subject taught in it - and, for a teacher,
                // one of theirs.
                ->filter(fn (?int $sectionId) => $subjectIds->contains(fn ($subjectId) => $this->structure->teaches($class->id, $sectionId, (int) $subjectId, (int) $exam->academic_session_id)
                    && ($teaches === null || $this->entry->covers($teaches, $class->id, $sectionId, (int) $subjectId))))
                ->map(fn (?int $sectionId) => $sectionId ? $sections->get($sectionId) : null)
                ->sortBy(fn (?Section $section) => $section?->name ?? '', SORT_NATURAL)
                ->values();

            return ['class' => $class, 'sections' => $own];
        })->filter(fn (array $row) => $row['sections']->isNotEmpty())->values();
    }

    /**
     * The parts of a class's result that the register can open, in result
     * order. `grades` marks the one the graded subjects show with.
     *
     * @return Collection<int, array{id: int, title: string, marks: int, carried: bool, grades: bool}>
     */
    public function parts(Exam $exam, SchoolClass $class): Collection
    {
        $papers = $this->papers($exam)->where('school_class_id', $class->id);

        return $this->partsOf($this->marks->components($exam, $class), $papers);
    }

    /**
     * The subjects of a class this person may enter, in marksheet order -
     * of one section only, when given: those taught in it.
     *
     * @return Collection<int, Subject>
     */
    public function subjects(Exam $exam, SchoolClass $class, User $user, ?int $sectionId = null): Collection
    {
        $teaches = $this->entry->teaching($user, $exam);

        return $this->papers($exam)->where('school_class_id', $class->id)
            ->filter(fn (ExamSubject $paper) => $sectionId === null || $this->structure->teaches($class->id, $sectionId, (int) $paper->subject_id, (int) $exam->academic_session_id))
            ->filter(fn (ExamSubject $paper) => $teaches === null || $teaches->contains(
                fn (string $key) => str_starts_with($key, $class->id.'-') && str_ends_with($key, '-'.$paper->subject_id)
            ))
            ->map(fn (ExamSubject $paper) => $paper->subject)
            ->values();
    }

    /**
     * One register page: a section's students and every subject marked in a
     * part.
     *
     * A cell is '' (empty), marks as "32.5", "AB", or a grade - and null where
     * the student is not on that subject's list (an optional subject they did
     * not choose, or a normal one they do not take), which has no box at all.
     *
     * @return array{
     *     part: array{id: int, title: string, marks: int, carried: bool, grades: bool},
     *     label: string,
     *     readOnly: ?string,
     *     columns: Collection<int, array{id: int|string, subject_id: int, subject: Subject, graded: bool, either: bool, max: ?int, kind: ?string, carried: bool, locked: ?string, bands: list<string>, mins: list<?float>, group: ?string, label: ?string, role: ?string, source: ?int, entry: ?int, students: int, filled: int}>,
     *     kinds: array<string, string>,
     *     skipped: list<string>,
     *     streams: array<int, string>,
     *     statuses: array<int, string>,
     *     rows: Collection<int, array{enrollment: Enrollment, student: Student, stream: ?string, cells: array<int, ?string>, attendance: ?array{attended: float, marked: int}}>
     * }
     */
    public function grid(Exam $exam, SchoolClass $class, ?Section $section, int $partId, User $user, ?int $streamId = null, ?int $statusId = null): array
    {
        $papers = $this->papers($exam)->where('school_class_id', $class->id)->values();
        $components = $this->marks->components($exam, $class);
        $part = $this->partsOf($components, $papers)->firstWhere('id', $partId)
            ?? throw new DomainRefusal(__('Pick which part of :exam to open for :class.', ['exam' => $exam->name, 'class' => $class->name]));

        $teaches = $this->entry->teaching($user, $exam);
        $records = ExamMarkSheet::query()
            ->with('submittedBy')
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->where('section_id', $section?->id)
            ->get()
            ->keyBy('subject_id');

        // ---- the columns ---------------------------------------------------
        $columns = collect();
        $skipped = [];
        $versions = [];

        foreach ($papers as $paper) {
            $subject = $paper->subject;

            // Not taught in this section: no column. Marks typed before stay
            // in the table, unseen.
            if (! $this->structure->teaches($class->id, $section?->id, $subject->id, (int) $exam->academic_session_id)) {
                continue;
            }

            if ($teaches !== null && ! $this->entry->covers($teaches, $class->id, $section?->id, $subject->id)) {
                continue;
            }

            $graded = $subject->isGraded();
            $either = $subject->takesEitherMarksOrGrade();
            $max = null;
            $version = null;

            if ($graded) {
                if (! $part['grades']) {
                    continue;
                }

                $version = $this->version($versions, $subject, $class, $exam);

                if (! $version) {
                    // Marks entry refuses the list for the same reason.
                    $skipped[] = $subject->name;

                    continue;
                }
            } else {
                $max = $part['id'] === self::GRADES ? 0 : ($paper->marksFor($components)[$part['id']] ?? 0);

                if ($max <= 0) {
                    continue;
                }

                // The grades a student may be given instead of marks - none
                // when no scale covers it: then marks only, as Marks entry.
                $version = $either ? $this->version($versions, $subject, $class, $exam) : null;
            }

            if (! $graded && $part['carried']) {
                foreach ($this->broughtColumns($exam, $class, $section, $part, $subject) as $column) {
                    $columns->push($column);
                }

                continue;
            }

            $columns->push([
                'id' => $subject->id,
                'subject_id' => $subject->id,
                'subject' => $subject,
                'graded' => $graded,
                'either' => $either,
                'max' => $max,
                'kind' => $subject->category,
                'carried' => false,
                'locked' => self::lockNote($records->get($subject->id)),
                'bands' => $version ? $version->bands->pluck('grade')->all() : [],
                // Where each grade starts (null: no %) - "62%" typed in a Grade
                // subject's box is the grade it reaches (MarkEntryService::readTyped).
                'mins' => $version ? $version->bands->map(fn ($band) => $band->min_percent === null ? null : (float) $band->min_percent)->all() : [],
                'group' => null,
                'label' => null,
                'role' => null,
                'source' => null,
                'entry' => null,
                'students' => 0,
                'filled' => 0,
            ]);
        }

        // ---- the students --------------------------------------------------
        // Active students, or - to see only - those who left with one status.
        $left = $this->left($exam, $class, $section);
        $statuses = $left->mapWithKeys(fn (Enrollment $e) => [
            (int) $e->student->status_id => (string) app(LookupCatalogue::class)->label((int) $e->student->status_id),
        ])->sort()->all();
        $everyone = $statusId
            ? $left->filter(fn (Enrollment $e) => (int) $e->student->status_id === $statusId)->values()
            : $this->roster($exam, $class, $section);
        $streams = $everyone->filter(fn (Enrollment $e) => $e->stream_id)
            ->mapWithKeys(fn (Enrollment $e) => [(int) $e->stream_id => (string) $e->lookupLabel('stream_code')])
            ->sort()
            ->all();
        $roster = $streamId ? $everyone->where('stream_id', $streamId)->values() : $everyone;
        $ids = $roster->pluck('student_id')->map(fn ($id) => (int) $id);

        $cells = $this->cells($exam, $class, $part, $columns, $ids);
        $chosen = $this->chosen($exam, $class, $columns->pluck('subject_id')->unique()->values(), $ids);
        $attendance = $this->attendanceOf($exam, $class, $section);

        $rows = $roster->map(function (Enrollment $enrollment) use ($columns, $cells, $chosen, $attendance) {
            $sid = (int) $enrollment->student_id;
            $row = [];

            foreach ($columns as $column) {
                $taken = ! isset($chosen[$column['subject_id']]) || isset($chosen[$column['subject_id']][$sid]);
                $row[$column['id']] = $taken ? ($cells[$sid][$column['id']] ?? '') : null;
            }

            return [
                'enrollment' => $enrollment,
                'student' => $enrollment->student,
                'stream' => $enrollment->stream_id ? $enrollment->lookupLabel('stream_code') : null,
                'cells' => $row,
                'attendance' => $attendance->get($sid),
            ];
        })->values();

        $columns = $columns->map(fn (array $column) => [
            'students' => $rows->filter(fn (array $row) => $row['cells'][$column['id']] !== null)->count(),
            'filled' => $rows->filter(fn (array $row) => ($row['cells'][$column['id']] ?? '') !== '')->count(),
        ] + $column)->values();

        return [
            'part' => $part,
            'label' => $this->attendance->label($class, $section),
            // Why nothing on the page can be typed, or null.
            'readOnly' => RolloverService::closedRefusal($exam->academic_session_id)
                ?? ($exam->marksClosed() ? __('Marks entry for :exam was closed on :date. Nothing in it can change.', ['exam' => $exam->name, 'date' => $exam->marks_closed_at->format('d/m/Y')]) : null)
                // Marks are typed only for students on the list.
                ?? ($statusId ? __('These students have left. Their marks can be seen but not changed.') : null),
            'columns' => $columns,
            // The report card parts present, as the school names them - the view tabs.
            'kinds' => $columns->mapWithKeys(fn (array $column) => [(string) $column['kind'] => $column['subject']->partLabel() ?? (string) $column['kind']])->all(),
            'skipped' => $skipped,
            'streams' => $streams,
            // student_status lookup id => name, for those somebody of the section left with.
            'statuses' => $statuses,
            'rows' => $rows,
        ];
    }

    /**
     * Save changed rows of a register page. Each subject's boxes go through
     * MarkEntryService::saveRows, so one subject that cannot be saved - locked,
     * not this teacher's, a mark too high - never holds up the others.
     *
     * @param  array<int|string, array<int|string, mixed>>  $rows  student id => [subject id => "32.5" | "A" | "B1" | ""]
     * @return array{saved: array<int, array<int, string>>, errors: array<int, array<int, string>>}
     */
    public function save(Exam $exam, SchoolClass $class, ?Section $section, int $partId, array $rows, User $user): array
    {
        $papers = $this->papers($exam)->where('school_class_id', $class->id)->keyBy('subject_id');
        $components = $this->marks->components($exam, $class);
        $part = $this->partsOf($components, $papers->values())->firstWhere('id', $partId)
            ?? throw new DomainRefusal(__('Pick which part of :exam to open for :class.', ['exam' => $exam->name, 'class' => $class->name]));

        if ($part['carried']) {
            return $this->saveBrought($exam, $class, $section, $part, $papers->values(), $components, $rows, $user);
        }

        // subject id => [student id => value]
        $bySubject = [];

        foreach ($rows as $studentId => $cells) {
            foreach ((array) $cells as $subjectId => $value) {
                $bySubject[(int) $subjectId][(int) $studentId] = is_scalar($value) ? (string) $value : '';
            }
        }

        $subjects = Subject::query()->whereKey(array_keys($bySubject))->get()->keyBy('id');
        $saved = [];
        $errors = [];

        foreach ($bySubject as $subjectId => $students) {
            $subject = $subjects->get($subjectId);
            $refuse = function (string $message) use (&$errors, $students, $subjectId) {
                foreach (array_keys($students) as $studentId) {
                    $errors[$studentId][$subjectId] = $message;
                }
            };

            if (! $subject) {
                $refuse(__('This subject is not in :exam for :class.', ['exam' => $exam->name, 'class' => $class->name]));

                continue;
            }

            $graded = $subject->isGraded();

            // A subject with 0 for this part has no box in it: Marks entry
            // would skip the value and report it saved as blank.
            $paper = $papers->get($subjectId);
            $noBox = $graded
                ? ! $part['grades']
                : $part['id'] === self::GRADES || ($paper && ($paper->marksFor($components)[$part['id']] ?? 0) <= 0);

            if ($noBox) {
                $refuse(__(':subject is not entered with :part.', ['subject' => $subject->name, 'part' => $part['title']]));

                continue;
            }

            $key = $graded ? MarkEntryService::GRADE : $part['id'];
            $either = ! $graded && $subject->takesEitherMarksOrGrade();

            try {
                $result = $this->entry->saveRows(
                    $exam, $class, $section, $subject,
                    array_map(fn (string $value) => $either ? self::eitherCells((int) $key, $value) : [$key => $value], $students),
                    $user,
                );
            } catch (RuntimeException|AuthorizationException $e) {
                $refuse($e->getMessage());

                continue;
            }

            foreach ($result['errors'] as $studentId => $problems) {
                $errors[(int) $studentId][$subjectId] = (string) ($problems[$key] ?? $problems[MarkEntryService::GRADE] ?? reset($problems));
            }

            foreach ($result['saved'] as $studentId => $row) {
                // A grade given instead of marks shows in the marks box.
                $saved[(int) $studentId][$subjectId] = $either && ($row['direct'] ?? false)
                    ? (string) ($row['cells'][MarkEntryService::GRADE] ?? '')
                    : (string) ($row['cells'][$key] ?? '');
            }
        }

        return ['saved' => $saved, 'errors' => $errors, 'derived' => []];
    }

    /**
     * Who is behind: for every class of an exam, each part, and in each
     * section how many students still have a box empty in it.
     *
     * @return Collection<int, array{class: SchoolClass, total: int, parts: list<array{id: int, title: string, marks: int, carried: bool, grades: bool, students: int, sections: list<array{section: ?Section, students: int, missing: int}>}>}>
     */
    public function summary(Exam $exam, User $user): Collection
    {
        $papers = $this->papers($exam);
        $teaches = $this->entry->teaching($user, $exam);
        $classIds = $papers->pluck('school_class_id')->unique()->values();

        if ($classIds->isEmpty()) {
            return collect();
        }

        $enrollments = Enrollment::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('status', 'ACTIVE')
            ->whereIn('school_class_id', $classIds)
            ->get(['student_id', 'school_class_id', 'section_id']);

        // subject id => [student id => true], for the subjects that are a choice.
        $chosen = StudentSubject::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->whereIn('student_id', $enrollments->pluck('student_id'))
            ->get(['student_id', 'subject_id'])
            ->groupBy('subject_id')
            ->map(fn (Collection $rows) => $rows->pluck('student_id')->flip());

        $optional = DB::table('class_subject')
            ->whereIn('school_class_id', $classIds)
            ->where('is_optional', true)
            ->get(['school_class_id', 'subject_id'])
            ->mapWithKeys(fn ($row) => [$row->school_class_id.'-'.$row->subject_id => true]);

        // subject id => [student id => true], for normal subjects some do not take.
        $dropped = app(StudentSubjectService::class)->dropped((int) $exam->academic_session_id, $enrollments->pluck('student_id'));

        // "subject-student-part" and "subject-student" for what has a value.
        $marked = ExamMark::query()
            ->where('exam_id', $exam->id)
            ->where(fn ($q) => $q->whereNotNull('marks')->orWhere('is_absent', true))
            ->get(['student_id', 'subject_id', 'exam_component_id'])
            ->mapWithKeys(fn (ExamMark $mark) => [$mark->subject_id.'-'.$mark->student_id.'-'.$mark->exam_component_id => true]);

        $gradedDone = ExamGrade::query()
            ->where('exam_id', $exam->id)
            ->where(fn ($q) => $q->whereNotNull('grade_band_id')->orWhere('is_absent', true))
            ->get(['student_id', 'subject_id'])
            ->mapWithKeys(fn (ExamGrade $grade) => [$grade->subject_id.'-'.$grade->student_id => true]);

        $classes = SchoolClass::query()->whereIn('id', $classIds)->orderBy('sequence')->get();
        $sections = Section::query()->whereIn('id', $enrollments->pluck('section_id')->filter()->unique())->get()->keyBy('id');
        $distributions = $this->marks->forExam($exam);
        $versions = [];
        $out = collect();

        foreach ($classes as $class) {
            $components = $distributions->get($class->id, collect());
            $own = $papers->where('school_class_id', $class->id)->values();

            $bySection = $enrollments->where('school_class_id', $class->id)
                ->groupBy(fn ($enrollment) => (int) $enrollment->section_id)
                ->sortBy(fn ($group, $sectionId) => $sectionId ? ($sections->get($sectionId)?->name ?? '') : '', SORT_NATURAL);

            $parts = [];

            foreach ($this->partsOf($components, $own)->where('carried', false) as $part) {
                // The boxes of this part: [subject id, the key it is filled under].
                $boxes = [];

                foreach ($own as $paper) {
                    $subject = $paper->subject;

                    if ($subject->isGraded()) {
                        if ($part['grades'] && $this->version($versions, $subject, $class, $exam)) {
                            $boxes[] = [$subject->id, null, false];
                        }
                    } elseif ($part['id'] !== self::GRADES && ($paper->marksFor($components)[$part['id']] ?? 0) > 0) {
                        // A grade given instead of marks fills every part.
                        $boxes[] = [$subject->id, $part['id'], $subject->takesEitherMarksOrGrade()];
                    }
                }

                $rows = [];

                foreach ($bySection as $sectionId => $group) {
                    $sectionId = ((int) $sectionId) ?: null;
                    $mine = array_values(array_filter($boxes, fn (array $box) => $this->structure->teaches($class->id, $sectionId, $box[0], (int) $exam->academic_session_id)
                        && ($teaches === null || $this->entry->covers($teaches, $class->id, $sectionId, $box[0]))));

                    if ($mine === []) {
                        continue;
                    }

                    $missing = 0;

                    foreach ($group as $enrollment) {
                        $sid = $enrollment->student_id;

                        foreach ($mine as [$subjectId, $componentId, $either]) {
                            if (isset($optional[$class->id.'-'.$subjectId]) && ! isset($chosen[$subjectId][$sid])) {
                                continue;
                            }

                            if (isset($dropped[$subjectId][$sid])) {
                                continue;
                            }

                            $done = $componentId === null
                                ? isset($gradedDone[$subjectId.'-'.$sid])
                                : isset($marked[$subjectId.'-'.$sid.'-'.$componentId]) || ($either && isset($gradedDone[$subjectId.'-'.$sid]));

                            if (! $done) {
                                $missing++;

                                break;
                            }
                        }
                    }

                    $rows[] = [
                        'section' => $sectionId ? $sections->get($sectionId) : null,
                        'students' => $group->count(),
                        'missing' => $missing,
                    ];
                }

                if ($rows !== []) {
                    $parts[] = $part + ['students' => array_sum(array_column($rows, 'students')), 'sections' => $rows];
                }
            }

            if ($parts !== []) {
                $out->push(['class' => $class, 'total' => (int) $components->sum('marks'), 'parts' => $parts]);
            }
        }

        return $out;
    }

    /**
     * The students of one section with a box still empty in a part, and
     * which subjects those are.
     *
     * @return Collection<int, array{enrollment: Enrollment, student: Student, subjects: list<string>}>
     */
    public function missing(Exam $exam, SchoolClass $class, ?Section $section, int $partId, User $user): Collection
    {
        $grid = $this->grid($exam, $class, $section, $partId, $user);
        $names = $grid['columns']->mapWithKeys(fn (array $column) => [$column['id'] => $column['subject']->name]);
        $tags = $grid['columns']->mapWithKeys(fn (array $column) => [$column['id'] => $column['subject']->tag()]);

        return $grid['rows']
            ->map(fn (array $row) => [
                'enrollment' => $row['enrollment'],
                'student' => $row['student'],
                'subjects' => collect($row['cells'])->filter(fn (?string $cell) => $cell === '')->keys()->map(fn ($id) => $names[$id])->values()->all(),
                'tags' => collect($row['cells'])->filter(fn (?string $cell) => $cell === '')->keys()->map(fn ($id) => $tags[$id])->values()->all(),
            ])
            ->filter(fn (array $row) => $row['subjects'] !== [])
            ->values();
    }

    /**
     * The log: every box of an exam that holds a value - who entered it, when,
     * and when it last changed - latest first.
     *
     * @param  array{class?: ?int, section?: ?int, subject?: ?int, part?: ?int}  $filters  part: a component id, or GRADES for the grades
     * @return LengthAwarePaginator<int, array{student: ?Student, roll: ?string, class: string, subject: string, part: string, value: string, by: ?string, entered_at: ?Carbon, changed_at: ?Carbon}>
     */
    public function entries(Exam $exam, User $user, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $part = self::partFilter($filters);

        $marks = $this->scoped(ExamMark::query(), $exam, $user, $filters)
            ->when($part !== null, fn (Builder $q) => $part === self::GRADES ? $q->whereRaw('1 = 0') : $q->where('exam_component_id', $part))
            ->select(['student_id', 'subject_id', 'school_class_id', 'section_id', 'exam_component_id', 'marks', 'is_absent', DB::raw('null as grade_band_id'), 'entered_by', 'created_at', 'updated_at']);

        $grades = $this->scoped(ExamGrade::query(), $exam, $user, $filters)
            ->when($part !== null && $part !== self::GRADES, fn (Builder $q) => $q->whereRaw('1 = 0'))
            ->select(['student_id', 'subject_id', 'school_class_id', 'section_id', DB::raw('null as exam_component_id'), DB::raw('null as marks'), 'is_absent', 'grade_band_id', 'entered_by', 'created_at', 'updated_at']);

        $page = DB::query()
            ->fromSub($marks->toBase()->unionAll($grades->toBase()), 'entries')
            ->orderByDesc('updated_at')
            ->orderBy('student_id')
            ->orderBy('subject_id')
            ->paginate($perPage);

        $items = collect($page->items());
        $names = $this->names($exam, $items);
        $bands = GradeBand::query()->whereKey($items->pluck('grade_band_id')->filter()->unique())->pluck('grade', 'id');

        return $page->through(fn ($row) => [
            'student' => $names['students']->get($row->student_id),
            'roll' => $names['rolls']->get($row->student_id),
            'class' => $names['label']($row->school_class_id, $row->section_id),
            'subject' => (string) ($names['subjects']->get($row->subject_id)?->name ?? '—'),
            'subject_tag' => $names['subjects']->get($row->subject_id)?->tag(),
            'part' => $row->exam_component_id ? (string) ($names['parts']->get($row->exam_component_id) ?? '—') : __('Grade'),
            'value' => match (true) {
                (bool) $row->is_absent => MarkEntryService::ABSENT,
                $row->grade_band_id !== null => (string) ($bands->get($row->grade_band_id) ?? '—'),
                $row->marks !== null => MarkEntryService::number((float) $row->marks),
                default => '',
            },
            'by' => $names['users']->get($row->entered_by),
            'entered_at' => $row->created_at ? Carbon::parse($row->created_at) : null,
            // Only when it was changed after it was first entered.
            'changed_at' => $row->updated_at && $row->updated_at !== $row->created_at ? Carbon::parse($row->updated_at) : null,
        ]);
    }

    /**
     * The change log of an exam across its lists: every mark or grade changed
     * or cleared after it had a value, and every submit, reopen, close and
     * open - latest first. Each line carries `class` and `subject` names.
     *
     * @param  array{class?: ?int, section?: ?int, subject?: ?int, part?: ?int}  $filters
     * @return LengthAwarePaginator<int, ExamMarkChange>
     */
    public function changes(Exam $exam, User $user, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $part = self::partFilter($filters);

        $page = $this->scoped(ExamMarkChange::query(), $exam, $user, $filters)
            ->with(['user', 'student', 'component'])
            // A grade's line has a student and no part; a submit or reopen has neither.
            ->when($part !== null, fn (Builder $q) => $part === self::GRADES
                ? $q->whereNull('exam_component_id')->whereNotNull('student_id')
                : $q->where('exam_component_id', $part))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $names = $this->names($exam, collect($page->items()));

        return $page->through(function (ExamMarkChange $change) use ($names) {
            $change->setAttribute('class_label', $names['label']($change->school_class_id, $change->section_id));
            $change->setAttribute('subject_name', (string) ($names['subjects']->get($change->subject_id)?->name ?? '—'));
            $change->setAttribute('subject_tag', $names['subjects']->get($change->subject_id)?->tag());

            return $change;
        });
    }

    // ============================================================ internals

    /**
     * A marks-or-grade box as Marks entry takes it: the part's box, read by
     * MarkEntryService::readTyped() - marks, AB, a grade of the scale or a
     * percentage (the grade it reaches). A box emptied clears both, so a
     * grade shown in it can be taken away.
     *
     * @return array<int|string, string>
     */
    private static function eitherCells(int $part, string $value): array
    {
        return trim($value) === '' ? [$part => '', MarkEntryService::GRADE => ''] : [$part => $value];
    }

    /** "Submitted by … on …" for a submitted list, or null. */
    private static function lockNote(?ExamMarkSheet $record): ?string
    {
        return $record?->isSubmitted()
            ? __('Submitted by :name on :date', ['name' => $record->submittedBy?->name ?? __('someone'), 'date' => $record->submitted_at?->format('d/m/Y') ?? ''])
            : null;
    }

    /**
     * One subject's columns for a part brought in from earlier tests, in the
     * order the old ERP's periodic-test register reads: for each test its box
     * (`box` - typed when the test has a single part for the subject, else
     * its total shown) and its share scaled to the part (`scaled`); then, for
     * more than one test, the best N added (`best`); then the part (`value`).
     *
     * @param  array{id: int, title: string, marks: int, carried: bool, grades: bool}  $part
     * @return list<array<string, mixed>>
     */
    private function broughtColumns(Exam $exam, SchoolClass $class, ?Section $section, array $part, Subject $subject): array
    {
        $detail = $this->entry->broughtIn($exam, $class, $subject, $part['id'], collect());

        if (! $detail) {
            return [];
        }

        $base = [
            'subject_id' => $subject->id,
            'subject' => $subject,
            'graded' => false,
            // Brought in from earlier tests: worked out from marks only.
            'either' => false,
            'kind' => $subject->category,
            'bands' => [],
            'mins' => [],
            'group' => $subject->name,
            'students' => 0,
            'filled' => 0,
        ];

        $records = ExamMarkSheet::query()
            ->with('submittedBy')
            ->whereIn('exam_id', collect($detail['sources'])->map(fn (array $source) => $source['exam']->id))
            ->where('school_class_id', $class->id)
            ->where('section_id', $section?->id)
            ->where('subject_id', $subject->id)
            ->get()
            ->keyBy('exam_id');

        $columns = [];

        foreach ($detail['sources'] as $source) {
            $test = $source['exam'];
            $entry = count($source['maxes']) === 1 ? (int) array_key_first($source['maxes']) : null;

            $columns[] = $base + [
                'id' => $subject->id.'-'.$test->id,
                'name' => $subject->name.' · '.$test->name,
                'label' => $test->name,
                'max' => $source['out_of'],
                'carried' => $entry === null,
                'locked' => self::lockNote($records->get($test->id)),
                'role' => 'box',
                'source' => $test->id,
                'entry' => $entry,
            ];

            $columns[] = $base + [
                'id' => $subject->id.'-'.$test->id.'-s',
                'name' => $subject->name.' · '.$test->name.' → '.$detail['marks'],
                'label' => '→',
                'max' => $detail['marks'],
                'carried' => true,
                'locked' => null,
                'role' => 'scaled',
                'source' => $test->id,
                'entry' => null,
            ];
        }

        if (count($detail['sources']) > 1) {
            $counted = $detail['best_of'] ?? count($detail['sources']);
            $label = $detail['best_of'] ? __('Best of :n', ['n' => $counted]) : __('All :n', ['n' => $counted]);

            $columns[] = $base + [
                'id' => $subject->id.'-best',
                'name' => $subject->name.' · '.$label,
                'label' => $label,
                'max' => $counted * $detail['marks'],
                'carried' => true,
                'locked' => null,
                'role' => 'best',
                'source' => null,
                'entry' => null,
            ];
        }

        $columns[] = $base + [
            'id' => $subject->id,
            'name' => $subject->name.' · '.$part['title'],
            'label' => $part['title'],
            'max' => $detail['marks'],
            'carried' => true,
            'locked' => null,
            'role' => 'value',
            'source' => null,
            'entry' => null,
        ];

        return $columns;
    }

    /**
     * What one subject's brought-in columns hold: student id => [column id => cell].
     *
     * @param  array{id: int, title: string, marks: int, carried: bool, grades: bool}  $part
     * @param  Collection<int, array<string, mixed>>  $columns  broughtColumns() of one subject
     * @param  Collection<int, int>  $ids
     * @return array<int, array<int|string, string>>
     */
    private function broughtCells(Exam $exam, SchoolClass $class, array $part, Collection $columns, Collection $ids): array
    {
        $subject = $columns->first()['subject'];
        $detail = $this->entry->broughtIn($exam, $class, $subject, $part['id'], $ids);

        if (! $detail) {
            return [];
        }

        $number = fn (float $n) => MarkEntryService::number(round($n, 2));
        $outOf = collect($detail['sources'])->mapWithKeys(fn (array $source) => [$source['exam']->id => $source['out_of']]);
        $typed = [];

        foreach ($columns->where('role', 'box')->whereNotNull('entry') as $column) {
            ExamMark::query()
                ->where('exam_id', $column['source'])
                ->where('exam_component_id', $column['entry'])
                ->where('subject_id', $subject->id)
                ->whereIn('student_id', $ids)
                ->get(['student_id', 'marks', 'is_absent'])
                ->each(function (ExamMark $mark) use (&$typed, $column) {
                    $typed[(int) $mark->student_id][$column['id']] = match (true) {
                        $mark->is_absent => MarkEntryService::ABSENT,
                        $mark->marks === null => '',
                        default => MarkEntryService::number((float) $mark->marks),
                    };
                });
        }

        $cells = [];

        foreach ($ids as $id) {
            $id = (int) $id;
            $row = $detail['rows'][$id] ?? ['scores' => [], 'counted' => [], 'value' => null];

            foreach ($columns as $column) {
                $score = $column['source'] !== null ? ($row['scores'][$column['source']] ?? null) : null;

                $cells[$id][$column['id']] = match ($column['role']) {
                    'box' => $column['entry'] !== null
                        ? ($typed[$id][$column['id']] ?? '')
                        : ($score === null ? '' : $number($score * $outOf[$column['source']])),
                    'scaled' => $score === null ? '' : $number($score * $detail['marks']),
                    'best' => $row['counted'] === [] ? '' : $number(collect($row['counted'])->sum(fn (int $test) => $row['scores'][$test]) * $detail['marks']),
                    default => $row['value'] === null ? '' : $number($row['value']),
                };
            }
        }

        return $cells;
    }

    /**
     * Save the test boxes of a part brought in from earlier tests: each box
     * goes to its own test through MarkEntryService::saveRows, so the test's
     * rules hold (who may type, a submitted list, a closed exam). What the
     * part works out to comes back in `derived` for the students saved.
     *
     * @param  array{id: int, title: string, marks: int, carried: bool, grades: bool}  $part
     * @param  Collection<int, ExamSubject>  $papers
     * @param  Collection<int, ExamComponent>  $components
     * @param  array<int|string, array<int|string, mixed>>  $rows  student id => ["subject-test" => value]
     * @return array{saved: array<int, array<int|string, string>>, errors: array<int, array<int|string, string>>, derived: array<int, array<int|string, string>>}
     */
    private function saveBrought(Exam $exam, SchoolClass $class, ?Section $section, array $part, Collection $papers, Collection $components, array $rows, User $user): array
    {
        $columns = collect();

        foreach ($papers as $paper) {
            if (! $paper->subject->isGraded() && ($paper->marksFor($components)[$part['id']] ?? 0) > 0) {
                $columns = $columns->merge($this->broughtColumns($exam, $class, $section, $part, $paper->subject));
            }
        }

        $columns = $columns->keyBy(fn (array $column) => (string) $column['id']);

        // column id => [student id => value]
        $byColumn = [];

        foreach ($rows as $studentId => $cells) {
            foreach ((array) $cells as $columnId => $value) {
                $byColumn[(string) $columnId][(int) $studentId] = is_scalar($value) ? (string) $value : '';
            }
        }

        $saved = [];
        $errors = [];
        $touched = [];
        // subject id => [student id => [test exam id => value]], and the column of each test.
        $bySubject = [];
        $columnOf = [];

        foreach ($byColumn as $columnId => $students) {
            $column = $columns->get($columnId);

            if (! $column || $column['role'] !== 'box' || $column['entry'] === null) {
                foreach (array_keys($students) as $studentId) {
                    $errors[$studentId][$columnId] = __(':part is worked out from earlier tests. It is not typed.', ['part' => $part['title']]);
                }

                continue;
            }

            $columnOf[$column['subject_id']][(int) $column['source']] = $columnId;

            foreach ($students as $studentId => $value) {
                $bySubject[$column['subject_id']][$studentId][(int) $column['source']] = $value;
            }
        }

        // The one save of test boxes - Marks entry and the app use it too.
        foreach ($bySubject as $subjectId => $students) {
            $subject = $columns->firstWhere('subject_id', $subjectId)['subject'];

            try {
                $result = $this->entry->saveTestBoxes($exam, $class, $section, $subject, $part['id'], $students, $user);
            } catch (RuntimeException|AuthorizationException $e) {
                foreach ($students as $studentId => $tests) {
                    foreach (array_keys($tests) as $testId) {
                        $errors[$studentId][$columnOf[$subjectId][$testId]] = $e->getMessage();
                    }
                }

                continue;
            }

            foreach ($result['errors'] as $studentId => $problems) {
                foreach ($problems as $testId => $message) {
                    $errors[(int) $studentId][$columnOf[$subjectId][$testId]] = $message;
                }
            }

            foreach ($result['saved'] as $studentId => $tests) {
                foreach ($tests as $testId => $cell) {
                    $saved[(int) $studentId][$columnOf[$subjectId][$testId]] = $cell;
                }

                $touched[$subjectId][(int) $studentId] = (int) $studentId;
            }
        }

        // The figures worked out from the boxes just saved, afresh.
        $derived = [];

        foreach ($touched as $subjectId => $studentIds) {
            $group = $columns->where('subject_id', $subjectId)->values();

            foreach ($this->broughtCells($exam, $class, $part, $group, collect(array_values($studentIds))) as $studentId => $cells) {
                foreach ($group as $column) {
                    if ($column['role'] !== 'box' || $column['entry'] === null) {
                        $derived[$studentId][$column['id']] = $cells[$column['id']];
                    }
                }
            }
        }

        return ['saved' => $saved, 'errors' => $errors, 'derived' => $derived];
    }

    /**
     * The part filter as an int, or null for every part. A screen's URL hands
     * it over as "0" or "12"; compared as a string, "0" would never mean
     * GRADES.
     *
     * @param  array<string, mixed>  $filters
     */
    private static function partFilter(array $filters): ?int
    {
        $part = $filters['part'] ?? null;

        return $part === null || $part === '' ? null : (int) $part;
    }

    /**
     * An exam's papers with their subjects, as Exam subjects shows that exam:
     * the class's list in its order, or the exam's own list in its own when
     * it keeps one (owner, 2026-12-05).
     *
     * @return Collection<int, ExamSubject>
     */
    private function papers(Exam $exam): Collection
    {
        $order = app(ExamSubjectOrder::class);
        $places = [];
        $placesOf = function (int $classId) use (&$places, $order, $exam): array {
            return $places[$classId] ??= $order->places($classId, (int) $exam->academic_session_id, $exam);
        };

        return $this->exams->papers($exam)->with('subject')->get()
            ->filter(fn (ExamSubject $paper) => $paper->subject !== null
                && ExamSubjectOrder::listed($placesOf((int) $paper->school_class_id), (int) $paper->subject_id))
            ->sortBy(fn (ExamSubject $paper) => ExamSubjectOrder::key($placesOf((int) $paper->school_class_id), $paper, $paper->subject))
            ->values();
    }

    /**
     * @param  Collection<int, ExamComponent>  $components  one class's distribution
     * @param  Collection<int, ExamSubject>  $papers  that class's papers
     * @return Collection<int, array{id: int, title: string, marks: int, carried: bool, grades: bool}>
     */
    private function partsOf(Collection $components, Collection $papers): Collection
    {
        $marked = $papers->reject(fn (ExamSubject $paper) => $paper->subject->isGraded());
        $hasGraded = $papers->contains(fn (ExamSubject $paper) => $paper->subject->isGraded());

        // A part no subject is marked in is not on the register.
        $parts = $components
            ->filter(fn (ExamComponent $part) => $marked->contains(fn (ExamSubject $paper) => ($paper->marksFor($components)[$part->id] ?? 0) > 0))
            ->map(fn (ExamComponent $part) => [
                'id' => (int) $part->id,
                'title' => (string) $part->title,
                // A part only some subjects have is worth 0 for the class:
                // what those subjects are out of in it.
                'marks' => (int) ($part->marks ?: $marked->map(fn (ExamSubject $paper) => $paper->marksFor($components)[$part->id] ?? 0)->max()),
                'carried' => $part->source === ExamComponent::CARRIED,
                'grades' => false,
            ])
            ->values();

        if (! $hasGraded) {
            return $parts;
        }

        // Grades go with the largest part that is typed; the first on a tie.
        $typed = $parts->where('carried', false);
        $main = $typed->firstWhere('marks', $typed->max('marks'));

        if (! $main) {
            return $parts->push(['id' => self::GRADES, 'title' => __('Grades'), 'marks' => 0, 'carried' => false, 'grades' => true])->values();
        }

        return $parts->map(fn (array $part) => ['grades' => $part['id'] === $main['id']] + $part)->values();
    }

    /**
     * The scale version a graded subject is given on, looked up once per
     * report card part: every subject of a part in a class shares it.
     *
     * @param  array<string, ?GradeScaleVersion>  $cache
     */
    private function version(array &$cache, Subject $subject, SchoolClass $class, Exam $exam): ?GradeScaleVersion
    {
        $key = $class->id.'|'.$subject->category.'|'.$subject->result_as;

        if (! array_key_exists($key, $cache)) {
            // A marks-or-grade subject takes a scale whose grades may be
            // picked, as Marks entry reads it (MarkEntryService::paperContext).
            $version = $this->grades->versionFor($subject, $class, $exam, $subject->marksOrGrade() ? false : null);
            $version?->loadMissing('bands');
            $cache[$key] = $version && $version->bands->isNotEmpty() ? $version : null;
        }

        return $cache[$key];
    }

    /**
     * A section's active students, by roll number.
     *
     * @return Collection<int, Enrollment>
     */
    private function roster(Exam $exam, SchoolClass $class, ?Section $section): Collection
    {
        return Enrollment::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id), fn ($q) => $q->whereNull('section_id'))
            ->where('status', 'ACTIVE')
            ->with('student')
            ->get()
            ->filter(fn (Enrollment $enrollment) => $enrollment->student !== null)
            ->sortBy(fn (Enrollment $enrollment) => [$enrollment->roll_no === null ? 1 : 0, (int) $enrollment->roll_no, $enrollment->student->first_name])
            ->values();
    }

    /**
     * The students who were in this section and have left (TC, LWTC), by roll
     * number: shown on the register, never typed.
     *
     * @return Collection<int, Enrollment>
     */
    private function left(Exam $exam, SchoolClass $class, ?Section $section): Collection
    {
        $lookups = app(LookupCatalogue::class);
        $gone = [...$lookups->idsMappedTo('student_status', 'TRANSFERRED'), ...$lookups->idsMappedTo('student_status', 'LWTC')];

        return Enrollment::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id), fn ($q) => $q->whereNull('section_id'))
            ->whereHas('student', fn ($q) => $q->whereIn('status_id', $gone ?: [0]))
            ->with('student')
            ->get()
            ->sortBy(fn (Enrollment $enrollment) => [$enrollment->roll_no === null ? 1 : 0, (int) $enrollment->roll_no, $enrollment->student->first_name])
            ->values();
    }

    /**
     * What every box holds: student id => [subject id => cell].
     *
     * @param  array{id: int, title: string, marks: int, carried: bool, grades: bool}  $part
     * @param  Collection<int, array<string, mixed>>  $columns
     * @param  Collection<int, int>  $ids
     * @return array<int, array<int, string>>
     */
    private function cells(Exam $exam, SchoolClass $class, array $part, Collection $columns, Collection $ids): array
    {
        $cells = [];
        $marked = $columns->where('graded', false);
        $graded = $columns->where('graded', true);

        if ($part['carried']) {
            // Worked out by Marks entry, a subject at a time.
            foreach ($marked->groupBy('subject_id') as $group) {
                foreach ($this->broughtCells($exam, $class, $part, $group->values(), $ids) as $studentId => $row) {
                    $cells[$studentId] = ($cells[$studentId] ?? []) + $row;
                }
            }
        } elseif ($marked->isNotEmpty()) {
            ExamMark::query()
                ->where('exam_id', $exam->id)
                ->where('exam_component_id', $part['id'])
                ->whereIn('subject_id', $marked->pluck('id'))
                ->whereIn('student_id', $ids)
                ->get(['student_id', 'subject_id', 'marks', 'is_absent'])
                ->each(function (ExamMark $mark) use (&$cells) {
                    $cells[(int) $mark->student_id][(int) $mark->subject_id] = match (true) {
                        $mark->is_absent => MarkEntryService::ABSENT,
                        $mark->marks === null => '',
                        default => MarkEntryService::number((float) $mark->marks),
                    };
                });
        }

        // A marks-or-grade student given a grade: the grade, in the marks box
        // (the marks were cleared when it was picked).
        $either = $part['carried'] ? collect() : $marked->where('either', true);

        if ($either->isNotEmpty()) {
            ExamGrade::query()
                ->with('band')
                ->where('exam_id', $exam->id)
                ->whereIn('subject_id', $either->pluck('id'))
                ->whereIn('student_id', $ids)
                ->where(fn ($q) => $q->whereNotNull('grade_band_id')->orWhere('is_absent', true))
                ->get()
                ->each(function (ExamGrade $grade) use (&$cells) {
                    $cells[(int) $grade->student_id][(int) $grade->subject_id] = $grade->is_absent
                        ? MarkEntryService::ABSENT
                        : (string) $grade->band?->grade;
                });
        }

        if ($graded->isNotEmpty()) {
            ExamGrade::query()
                ->with('band')
                ->where('exam_id', $exam->id)
                ->whereIn('subject_id', $graded->pluck('id'))
                ->whereIn('student_id', $ids)
                ->get()
                ->each(function (ExamGrade $grade) use (&$cells) {
                    $cells[(int) $grade->student_id][(int) $grade->subject_id] = $grade->is_absent
                        ? MarkEntryService::ABSENT
                        : (string) $grade->band?->grade;
                });
        }

        return $cells;
    }

    /**
     * For the subjects not everybody here takes - a choice in this class, or
     * a normal one some students do not take: subject id => [student id =>
     * true] of who takes it. A subject everybody takes has no entry.
     *
     * @param  Collection<int, int>  $subjectIds
     * @param  Collection<int, int>  $ids
     * @return array<int, array<int, true>>
     */
    private function chosen(Exam $exam, SchoolClass $class, Collection $subjectIds, Collection $ids): array
    {
        $optional = DB::table('class_subject')
            ->where('school_class_id', $class->id)
            ->whereIn('subject_id', $subjectIds)
            ->where('is_optional', true)
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id);

        $dropped = app(StudentSubjectService::class)->dropped((int) $exam->academic_session_id, $ids);
        $chosen = [];

        foreach (array_intersect_key($dropped, $subjectIds->flip()->all()) as $subjectId => $who) {
            $chosen[$subjectId] = array_diff_key(array_fill_keys($ids->all(), true), $who);
        }

        if ($optional->isEmpty()) {
            return $chosen;
        }

        $chosen = array_fill_keys($optional->all(), []) + $chosen;

        StudentSubject::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->whereIn('subject_id', $optional)
            ->whereIn('student_id', $ids)
            ->get(['student_id', 'subject_id'])
            ->each(function (StudentSubject $row) use (&$chosen) {
                $chosen[(int) $row->subject_id][(int) $row->student_id] = true;
            });

        return $chosen;
    }

    /**
     * Days attended out of days counted for this exam: student id =>
     * [attended, marked] - Exam attendance's figure, the daily register's
     * unless corrected there. Nothing here is typed.
     *
     * @return Collection<int, array{attended: float, marked: int}>
     */
    private function attendanceOf(Exam $exam, SchoolClass $class, ?Section $section): Collection
    {
        return $this->examAttendance->totals($exam, $class->id, $section?->id)
            ->map(fn (array $row) => ['attended' => $row['attended'], 'marked' => $row['marked']]);
    }

    /**
     * Narrow a query over an exam's lists (marks, grades, changes) to what
     * this person may see and the filters ask for.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @param  array{class?: ?int, section?: ?int, subject?: ?int}  $filters
     * @return Builder<T>
     */
    private function scoped(Builder $query, Exam $exam, User $user, array $filters): Builder
    {
        $teaches = $this->entry->teaching($user, $exam);
        $model = $query->getModel();

        // A list of a subject no longer taught in its section is hidden, its
        // values kept (subject-sections-plan §5).
        $this->structure->onTaught($query, $model->qualifyColumn('school_class_id'), $model->qualifyColumn('section_id'), $model->qualifyColumn('subject_id'), (int) $exam->academic_session_id);

        return $query
            ->where('exam_id', $exam->id)
            ->when($filters['class'] ?? null, fn (Builder $q, $id) => $q->where('school_class_id', $id))
            ->when($filters['section'] ?? null, fn (Builder $q, $id) => $q->where('section_id', $id))
            ->when($filters['subject'] ?? null, fn (Builder $q, $id) => $q->where('subject_id', $id))
            ->when($teaches !== null, fn (Builder $q) => $q->where(function (Builder $own) use ($teaches) {
                // Never everything: an empty list of keys is nothing at all.
                $own->whereRaw('1 = 0');

                foreach ($teaches as $key) {
                    [$classId, $sectionId, $subjectId] = array_map('intval', explode('-', $key));

                    $own->orWhere(fn (Builder $q) => $q
                        ->where('school_class_id', $classId)
                        ->where('subject_id', $subjectId)
                        ->when($sectionId, fn (Builder $q) => $q->where('section_id', $sectionId)));
                }
            }));
    }

    /**
     * The names a page of log lines needs, fetched once.
     *
     * @param  Collection<int, object>  $items  each with student_id, subject_id, school_class_id, section_id, and maybe exam_component_id, entered_by
     * @return array{students: Collection<int, Student>, rolls: Collection<int, ?string>, subjects: Collection<int, string>, parts: Collection<int, string>, users: Collection<int, string>, label: \Closure(?int, ?int): string}
     */
    private function names(Exam $exam, Collection $items): array
    {
        $studentIds = $items->pluck('student_id')->filter()->unique();
        $classes = SchoolClass::query()->whereKey($items->pluck('school_class_id')->filter()->unique())->get()->keyBy('id');
        $sections = Section::query()->whereKey($items->pluck('section_id')->filter()->unique())->get()->keyBy('id');

        return [
            'students' => Student::query()->whereKey($studentIds)->get()->keyBy('id'),
            'rolls' => Enrollment::query()
                ->where('academic_session_id', $exam->academic_session_id)
                ->whereIn('student_id', $studentIds)
                ->pluck('roll_no', 'student_id'),
            'subjects' => Subject::query()->withTrashed()->whereKey($items->pluck('subject_id')->filter()->unique())->get()->keyBy('id'),
            'parts' => ExamComponent::query()->whereKey($items->pluck('exam_component_id')->filter()->unique())->pluck('title', 'id'),
            'users' => User::query()->whereKey($items->pluck('entered_by')->filter()->unique())->pluck('name', 'id'),
            'label' => fn (?int $classId, ?int $sectionId) => ($class = $classes->get($classId))
                ? $this->attendance->label($class, $sectionId ? $sections->get($sectionId) : null)
                : '—',
        ];
    }
}
