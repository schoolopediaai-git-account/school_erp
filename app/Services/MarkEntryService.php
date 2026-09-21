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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
 *     (Timetable setup → subject teachers); everything for anyone allowed
 *     `exam.marks.all`. A graded subject's list takes one grade a student,
 *     from the grade scale in force on the exam's first day (M11-05);
 *   - **which students.** The section's active students - for an optional
 *     subject, only those who chose it (StudentSubjectService's choices);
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

    public function __construct(
        private readonly ExamService $exams,
        private readonly MarkDistributionService $marks,
        private readonly AttendanceService $attendance,
        private readonly GradeScaleService $grades,
    ) {}

    /** @return Collection<int, Exam> this session's exams with the date sheet out, latest first */
    public function exams(): Collection
    {
        return $this->exams->exams()
            ->filter(fn (Exam $exam) => $exam->isPublished())
            ->sortByDesc(fn (Exam $exam) => $exam->starts_on->toDateString())
            ->values();
    }

    /**
     * Every subject list this person can fill in for an exam, in school order,
     * with how far each has got.
     *
     * @return Collection<int, array{key: string, class: SchoolClass, section: ?Section, subject: Subject, students: int, done: int, status: string}>
     */
    public function sheets(Exam $exam, User $user): Collection
    {
        if (! $exam->isPublished()) {
            return collect();
        }

        $papers = $this->exams->papers($exam)->with('subject')->get()
            ->filter(fn (ExamSubject $paper) => $paper->subject !== null);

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

        $ordered = $papers->sortBy(fn (ExamSubject $paper) => [
            $classes[$paper->school_class_id]->sequence ?? 0,
            $paper->subject->sort_order ?? 0,
            $paper->subject->name,
        ]);

        $sheets = collect();

        foreach ($ordered as $paper) {
            $entry = $paper->subject->isGraded()
                ? collect([self::GRADE])
                : $this->entryParts($paper, $distributions->get($paper->school_class_id, collect()))->pluck('id');

            if ($entry->isEmpty()) {
                continue;
            }

            $bySection = $enrollments
                ->where('school_class_id', $paper->school_class_id)
                ->groupBy(fn ($enrollment) => (int) $enrollment->section_id)
                ->sortBy(fn ($group, $sectionId) => $sectionId ? ($sections[$sectionId]->name ?? '') : '');

            foreach ($bySection as $sectionId => $group) {
                $sectionId = ((int) $sectionId) ?: null;

                if ($teaches !== null && ! $this->covers($teaches, $paper->school_class_id, $sectionId, $paper->subject_id)) {
                    continue;
                }

                $ids = $group->pluck('student_id');

                if (isset($optional[$paper->school_class_id.'-'.$paper->subject_id])) {
                    $ids = $ids->intersect($chosen->get($paper->subject_id, collect()))->values();
                }

                if ($ids->isEmpty()) {
                    continue;
                }

                $done = $ids->filter(fn ($id) => $entry->diff($filled->get($paper->subject_id.'-'.$id, []))->isEmpty())->count();
                $started = $ids->contains(fn ($id) => $filled->has($paper->subject_id.'-'.$id));
                $key = self::key($paper->school_class_id, $sectionId, $paper->subject_id);

                $sheets->push([
                    'key' => $key,
                    'class' => $classes[$paper->school_class_id],
                    'section' => $sectionId ? $sections->get($sectionId) : null,
                    'subject' => $paper->subject,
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
     * @return array{paper: ExamSubject, graded: bool, bands: Collection<int, GradeBand>, scale: ?GradeScaleVersion, entry: Collection<int, ExamComponent>, carried: Collection<int, ExamComponent>, sources: array<int, string>, max: array<int, int>, total: int, pass: ?int, rows: Collection<int, array<string, mixed>>, record: ?ExamMarkSheet, done: int, label: string}
     */
    public function sheet(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, User $user): array
    {
        $c = $this->context($exam, $class, $section, $subject, $user);
        $rows = $this->rows($exam, $c, $c['roster']->pluck('student_id'));

        $sources = $c['carried']->mapWithKeys(fn (ExamComponent $part) => [
            $part->id => Exam::query()->whereKey($part->carried_from ?? [])->ordered()->pluck('name')->join(', '),
        ])->all();

        return [
            'paper' => $c['paper'],
            'graded' => $c['graded'],
            'bands' => $c['version']?->bands ?? collect(),
            'scale' => $c['version'],
            'entry' => $c['entry'],
            'carried' => $c['carried'],
            'sources' => $sources,
            'max' => $c['values'],
            'total' => array_sum($c['values']),
            'pass' => $c['paper']->passMarksFor($c['parts']),
            'rows' => $c['roster']->map(fn (Enrollment $enrollment) => [
                'enrollment' => $enrollment,
                'student' => $enrollment->student,
            ] + $rows[$enrollment->student_id])->values(),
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
     * @param  array<int|string, array<int|string, mixed>>  $rows  student id => [part id => "32.5" | "A" | ""]
     * @return array{saved: array<int, array<string, mixed>>, errors: array<int, array<int|string, string>>}
     */
    public function saveRows(Exam $exam, SchoolClass $class, ?Section $section, Subject $subject, array $rows, User $user): array
    {
        $c = $this->context($exam, $class, $section, $subject, $user);
        $this->assertOpen($exam, $class, $section, $subject);

        $onList = $c['roster']->pluck('student_id')->map(fn ($id) => (int) $id)->all();
        $clean = [];
        $errors = [];

        foreach ($rows as $studentId => $cells) {
            $studentId = (int) $studentId;

            if (! in_array($studentId, $onList, true)) {
                $errors[$studentId]['row'] = __('This student is not on the :subject list.', ['subject' => $subject->name]);

                continue;
            }

            [$values, $problems] = $c['graded'] ? $this->cleanGrade($c, (array) $cells) : $this->clean($c, (array) $cells);

            if ($problems !== []) {
                $errors[$studentId] = $problems;
            } else {
                $clean[$studentId] = $values;
            }
        }

        if ($clean !== [] && $c['graded']) {
            $this->saveGrades($c, $clean, $exam, $class, $section, $subject, $user);
        } elseif ($clean !== []) {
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

        return [
            'saved' => $clean === [] ? [] : $this->rows($exam, $c, collect(array_keys($clean))),
            'errors' => $errors,
        ];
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
        $optional = (bool) DB::table('class_subject')
            ->where('school_class_id', $class->id)
            ->where('subject_id', $subject->id)
            ->value('is_optional');

        return Enrollment::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id), fn ($q) => $q->whereNull('section_id'))
            ->where('status', 'ACTIVE')
            ->when($optional, fn ($q) => $q->whereIn('student_id', StudentSubject::query()
                ->where('academic_session_id', $exam->academic_session_id)
                ->where('subject_id', $subject->id)
                ->select('student_id')))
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
        if (! $exam->isPublished()) {
            throw new DomainRefusal(__('Marks for :exam are entered once its date sheet is out.', ['exam' => $exam->name]));
        }

        $c = $this->paperContext($exam, $class, $subject)
            ?? throw new DomainRefusal(__(':subject is not in :exam for :class.', ['subject' => $subject->name, 'exam' => $exam->name, 'class' => $class->name]));

        if ($c['graded'] && ($c['version'] === null || $c['version']->bands->isEmpty())) {
            throw new DomainRefusal(__(':subject is graded, but no grade scale applies to it in :class for :exam. Set one up on Examination → Grade scales.', [
                'subject' => $subject->name, 'class' => $class->name, 'exam' => $exam->name,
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
     * @return array{paper: ExamSubject, graded: bool, version: ?GradeScaleVersion, parts: Collection<int, ExamComponent>, values: array<int, int>, entry: Collection<int, ExamComponent>, carried: Collection<int, ExamComponent>}|null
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
        $graded = $paper->subject->isGraded();
        $version = $paper->subject->showsGrade() ? $this->grades->versionFor($paper->subject, $class, $exam) : null;
        $version?->loadMissing('bands');

        $parts = $graded ? collect() : $this->marks->components($exam, $class);
        $values = $paper->marksFor($parts);

        return [
            'paper' => $paper,
            'graded' => $graded,
            'version' => $version,
            'parts' => $parts,
            'values' => $values,
            'entry' => $parts->filter(fn (ExamComponent $p) => $p->source !== ExamComponent::CARRIED && ($values[$p->id] ?? 0) > 0)->values(),
            'carried' => $parts->filter(fn (ExamComponent $p) => $p->source === ExamComponent::CARRIED && ($values[$p->id] ?? 0) > 0)->values(),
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
            $bands = ExamGrade::query()->with('band')->where('exam_id', $exam->id)->where('subject_id', $subject->id)
                ->whereIn('student_id', $ids)->get()->keyBy('student_id');

            foreach ($rows as $id => $row) {
                $rows[$id]['band'] = $bands->get($id)?->band;
            }
        }

        return [
            'graded' => $c['graded'],
            'max' => array_sum($c['values']),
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

        foreach ($ids as $id) {
            $own = $marks->get($id, collect())->keyBy('exam_component_id');
            $cells = $c['entry']->mapWithKeys(fn (ExamComponent $part) => [$part->id => self::cell($own->get($part->id))])->all();
            $carried = $c['carried']->mapWithKeys(fn (ExamComponent $part) => [$part->id => $brought[$id][$part->id] ?? null])->all();

            $row = ['cells' => $cells, 'carried' => $carried] + self::summary($cells, $carried, $pass);
            $outOf = array_sum($c['values']);

            // Marks shown as a grade: the band the total reaches, once complete.
            $band = $c['version'] && $row['complete'] && ! $row['absent'] && $outOf > 0
                ? $c['version']->bandFor($row['total'] / $outOf * 100)
                : null;

            $out[(int) $id] = $row + ['grade' => $band?->grade, 'remark' => $band?->remark];
        }

        return $out;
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

        $raw = mb_strtoupper(trim((string) $cells[self::GRADE]));

        if ($raw === '') {
            return [[self::GRADE => null], []];
        }

        if (in_array($raw, [self::ABSENT, 'ABSENT'], true)) {
            return [[self::GRADE => self::ABSENT], []];
        }

        $band = $c['version']->bands->first(fn (GradeBand $b) => mb_strtoupper($b->grade) === $raw);

        if (! $band) {
            return [[], [self::GRADE => __('Type one of :grades, or AB for absent.', [
                'grades' => $c['version']->bands->pluck('grade')->join(', '),
            ])]];
        }

        return [[self::GRADE => $band->id], []];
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
     * of it is filled, absent as nothing - then the best N averaged and scaled
     * to this part's marks. Null until at least one test is complete.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, array<int, ?float>>
     */
    private function carriedFor(array $c, Collection $ids): array
    {
        $paper = $c['paper'];
        $out = [];

        foreach ($c['carried'] as $part) {
            $scores = [];

            foreach (Exam::query()->whereKey($part->carried_from ?? [])->get() as $source) {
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

                $got = ExamMark::query()
                    ->where('exam_id', $source->id)
                    ->where('subject_id', $paper->subject_id)
                    ->whereIn('student_id', $ids)
                    ->whereIn('exam_component_id', array_keys($maxes))
                    ->where(fn ($q) => $q->whereNotNull('marks')->orWhere('is_absent', true))
                    ->get()
                    ->groupBy('student_id');

                foreach ($got as $studentId => $marks) {
                    if ($marks->count() < count($maxes)) {
                        continue;
                    }

                    $scores[(int) $studentId][] = $marks->sum(fn (ExamMark $m) => $m->is_absent ? 0 : (float) $m->marks) / $outOf;
                }
            }

            foreach ($ids as $id) {
                $list = $scores[(int) $id] ?? [];

                if ($list === []) {
                    $out[(int) $id][$part->id] = null;

                    continue;
                }

                rsort($list);

                if ($part->best_of) {
                    $list = array_slice($list, 0, $part->best_of);
                }

                $out[(int) $id][$part->id] = round(array_sum($list) / count($list) * $c['values'][$part->id], 2);
            }
        }

        return $out;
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

        foreach ($c['entry'] as $part) {
            if (! array_key_exists($part->id, $cells)) {
                continue;
            }

            $raw = strtoupper(trim((string) $cells[$part->id]));
            $max = $c['values'][$part->id];

            if ($raw === '') {
                $values[$part->id] = null;
            } elseif (preg_match('/^A[A-Z]*$/', $raw)) {
                $values[$part->id] = self::ABSENT;
            } elseif (! preg_match('/^\d{1,3}(\.\d{1,2})?$/', $raw)) {
                $problems[$part->id] = __(':part: type marks like 32 or 32.5, or A for absent.', ['part' => $part->title]);
            } elseif ((float) $raw > $max) {
                $problems[$part->id] = __(':part is out of :max.', ['part' => $part->title, 'max' => $max]);
            } else {
                $values[$part->id] = (float) $raw;
            }
        }

        return [$values, $problems];
    }

    /** @return array{total: float, complete: bool, absent: bool, below: bool} */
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

    /** Null: every list. Otherwise the "class-section-subject" keys this person teaches. */
    private function teaching(User $user, Exam $exam): ?Collection
    {
        if (Abilities::allows($user, self::ALL)) {
            return null;
        }

        $staffId = $user->staff?->id;

        if (! $staffId) {
            return collect();
        }

        return SubjectTeacher::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('staff_id', $staffId)
            ->get(['school_class_id', 'section_id', 'subject_id'])
            ->map(fn ($row) => self::key((int) $row->school_class_id, $row->section_id ? (int) $row->section_id : null, (int) $row->subject_id));
    }

    /** A teacher named for the whole class covers every section of it. */
    private function covers(Collection $teaches, int $classId, ?int $sectionId, int $subjectId): bool
    {
        return $teaches->contains(self::key($classId, $sectionId, $subjectId))
            || $teaches->contains(self::key($classId, null, $subjectId));
    }
}
