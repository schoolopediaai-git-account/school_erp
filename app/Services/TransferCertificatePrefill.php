<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamSubject;
use App\Models\FeeConcessionGrant;
use App\Models\Guardian;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Support\Text\Words;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything the system already knows that a transfer certificate asks for
 * (M14-02) - so the office picks a student and corrects, rather than types.
 *
 * The one rule this class exists for, from the school's owner: **the subjects
 * come by themselves.** They are what the pupil studied in the class they
 * last attended - the class's core subjects and the pupil's own optional
 * choices, the ones ticked for the transfer certificate on Subjects, in the
 * order the marksheet prints them. Nobody selects them.
 *
 * Every value here is a proposal. The form shows it, the office may change
 * it, and only what is on the form when the TC is issued is kept. Nothing is
 * read from here again after that - an issued TC prints its own snapshot.
 *
 * What the system cannot know is left empty, for the office to type: a
 * result that was never published, attendance never marked.
 */
class TransferCertificatePrefill
{
    /** Items the office types; filling again from the record keeps what they typed. */
    public const TYPED = ['ncc', 'games', 'conduct', 'reason', 'remarks', 'application_date', 'issue_date'];

    public function __construct(
        private readonly StudentSubjectService $subjects,
        private readonly FeeCalculationService $fees,
        private readonly AttendanceService $attendance,
    ) {}

    /**
     * The values for every item, keyed as TcFormats names them, and `pen`.
     *
     * @return array<string, mixed>
     */
    public function for(Student $student, Carbon|string|null $on = null): array
    {
        $on = Carbon::parse($on ?? today())->startOfDay();
        $student->loadMissing(['father', 'mother', 'guardians']);

        $last = $this->lastEnrollment($student);
        $first = $this->firstEnrollment($student);
        $result = $this->latestPublishedResult($student);

        return [
            'pen' => (string) $student->pen,
            'pupil_name' => $student->fullName(),
            'mother_name' => (string) $student->mother?->name,
            'father_name' => (string) ($student->father?->name ?? $this->guardianName($student)),
            'nationality' => (string) $student->lookupLabel('nationality'),
            'category' => (string) $student->lookupLabel('category_code'),
            'first_admission' => $this->firstAdmission($student, $first),
            // A day: its figures and its words are both made from it when the
            // TC prints, so the two can never disagree.
            'dob' => (string) $student->dob?->toDateString(),
            'last_class' => $last?->schoolClass ? self::classInWords($last->schoolClass) : '',
            'last_exam' => $result ? $this->examLine($result) : '',
            'failed' => $this->failedLine($student, $last, $result),
            'subjects' => $last ? $this->subjectNames($last) : [],
            'promotion' => $result ? $this->promotionLine($result) : '',
            'dues_paid_upto' => $last ? $this->paidUpToLine($student, $last, $on) : '',
            'concession' => $this->concessionLine($student, $last),
            ...$this->attendanceLines($student, $last, $on),
            ...self::typedDefaults(),
            'application_date' => $on->toDateString(),
            'issue_date' => $on->toDateString(),
        ];
    }

    /**
     * What each typed item reads until somebody says otherwise.
     *
     * @return array<string, string>
     */
    public static function typedDefaults(): array
    {
        return [
            'ncc' => __('Nil'),
            'games' => '-',
            'conduct' => __('Good'),
            'reason' => __('Parent’s request'),
            'remarks' => '-',
        ];
    }

    /**
     * The enrolment of the latest session the pupil was on the roll - the
     * class they last studied in. Not simply this session's: a pupil who left
     * over the summer last studied in last year's class.
     */
    public function lastEnrollment(Student $student): ?Enrollment
    {
        return $this->enrollments($student)->last();
    }

    // ============================================================ the items

    /** "VIII (Eighth)"; a class that is not numbered, by its name. */
    public static function classInWords(SchoolClass $class): string
    {
        $n = Words::classNumber((string) $class->code)
            ?? Words::classNumber(trim(preg_replace('/^class\s+/i', '', (string) $class->name) ?? ''));

        return $n !== null ? Words::roman($n).' ('.Words::ordinal($n).')' : (string) $class->name;
    }

    private function guardianName(Student $student): ?string
    {
        // No father on record: the guardian who is not the mother, the family's
        // contact first.
        return $student->guardians
            ->reject(fn (Guardian $g) => $g->relationship === 'MOTHER')
            ->sortByDesc('is_primary_contact')
            ->first()?->name;
    }

    /** "12/04/2019, Class I" - the day they were admitted, and the class they joined. */
    private function firstAdmission(Student $student, ?Enrollment $first): string
    {
        return collect([
            $student->admission_date?->format('d/m/Y'),
            $first?->schoolClass?->name,
        ])->filter()->implode(', ');
    }

    /** "Annual Examination 2025-26 — Passed". */
    private function examLine(Result $result): string
    {
        $title = $result->setup->title();
        $session = (string) $result->setup->academicSession?->name;

        if ($session !== '' && ! str_contains($title, $session)) {
            $title .= ' '.$session;
        }

        $said = match ($result->status) {
            Result::PASS => __('Passed'),
            Result::FAIL => __('Failed'),
            Result::COMPARTMENT => __('Compartment'),
            Result::NOT_ELIGIBLE => __('Not eligible (attendance)'),
            default => $result->statusLabel(),
        };

        return $title.' — '.$said;
    }

    /**
     * How many times they failed in the class they last studied: a year they
     * sat in it again, plus a published fail in it that no second year
     * followed yet. "No" when neither.
     */
    private function failedLine(Student $student, ?Enrollment $last, ?Result $result): string
    {
        if ($last === null) {
            return '';
        }

        $years = $this->enrollments($student)->where('school_class_id', $last->school_class_id)->count();
        $times = max(0, $years - 1);

        if ($result && $result->status === Result::FAIL
            && (int) $result->school_class_id === (int) $last->school_class_id
            && (int) $result->setup->academic_session_id === (int) $last->academic_session_id) {
            $times++;
        }

        return match (true) {
            $times === 0 => __('No'),
            $times === 1 => __('Yes, once'),
            $times === 2 => __('Yes, twice'),
            default => __('Yes, :n times', ['n' => $times]),
        };
    }

    /** "Yes, to IX (Ninth)" - the next class in the school's own order. */
    private function promotionLine(Result $result): string
    {
        if ($result->status === Result::COMPARTMENT) {
            return __('Subject to passing the compartment examination');
        }

        if ($result->status !== Result::PASS) {
            return __('No');
        }

        $class = $result->schoolClass;
        $next = $class
            ? SchoolClass::query()->where('is_active', true)->where('sequence', '>', $class->sequence)->ordered()->first()
            : null;

        return $next ? __('Yes, to :class', ['class' => self::classInWords($next)]) : __('Yes');
    }

    /**
     * The subjects of the class they last studied: its core subjects and the
     * pupil's own choices, only those ticked for the transfer certificate, in
     * the marksheet's order.
     *
     * @return list<string>
     */
    private function subjectNames(Enrollment $enrollment): array
    {
        if ($enrollment->schoolClass === null) {
            return [];
        }

        $subjects = $this->subjects->subjectsIn($enrollment)
            ->filter(fn (Subject $s) => $s->isShownIn('tc'));

        $order = $this->marksheetOrder($enrollment);

        return $subjects
            ->sortBy(fn (Subject $s) => [
                // A paper the marksheet has placed comes first, in its place;
                // the rest follow in the Subjects list's own order.
                isset($order[$s->id]) ? 0 : 1,
                $order[$s->id] ?? 0,
                (int) $s->sort_order,
                $s->name,
            ])
            ->map(fn (Subject $s) => (string) $s->name)
            ->values()
            ->all();
    }

    /**
     * Where the marksheet prints each subject: the order set on Exam subjects
     * for this class, across every exam of that session - the latest exam
     * that numbers a subject decides its place, as the result does
     * (ResultService). Exams have no dates of their own any more (owner,
     * 2026-09-23), so "latest" is the one added last; one exam that leaves a
     * subject unnumbered does not throw the rest back into list order.
     *
     * @return array<int, int> subject id => place
     */
    private function marksheetOrder(Enrollment $enrollment): array
    {
        return ExamSubject::query()
            ->join('exams', 'exams.id', '=', 'exam_subjects.exam_id')
            ->where('exams.academic_session_id', $enrollment->academic_session_id)
            ->whereNull('exams.deleted_at')
            ->where('exam_subjects.school_class_id', $enrollment->school_class_id)
            ->whereNotNull('exam_subjects.sort_order')
            // Oldest first, so a later exam's number overwrites an earlier one.
            ->orderBy('exams.id')
            ->get(['exam_subjects.subject_id', 'exam_subjects.sort_order'])
            ->mapWithKeys(fn ($row) => [(int) $row->subject_id => (int) $row->sort_order])
            ->all();
    }

    /** "March 2027"; "Nil" when nothing is paid; "No fees charged" when there was nothing to pay. */
    private function paidUpToLine(Student $student, Enrollment $last, Carbon $on): string
    {
        $paid = $this->fees->paidUpTo($student, (int) $last->academic_session_id, $on);

        return match (true) {
            ! $paid['charged'] => __('No fees charged'),
            $paid['month'] === null => __('Nil'),
            default => $paid['month']->format('F Y'),
        };
    }

    /** The concession on their record, and the ones the fee module gave them. "No" when none. */
    private function concessionLine(Student $student, ?Enrollment $last): string
    {
        $grants = FeeConcessionGrant::query()
            ->where('student_id', $student->id)
            ->when($last, fn ($q) => $q->where('academic_session_id', $last->academic_session_id))
            ->where('status', FeeConcessionGrant::ACTIVE)
            ->with('concession')
            ->get()
            ->map(fn (FeeConcessionGrant $g) => $g->concession?->name);

        $said = collect([$student->lookupLabel('concession_type_code')])
            ->concat($grants)
            ->filter()
            ->unique()
            ->implode(', ');

        return $said !== '' ? $said : __('No');
    }

    /**
     * Working days and days present in the class they last studied, from
     * the day the session opened to the day of leaving (or the session's end).
     * The days the register was marked for them are the working days; a half
     * day counts half, the way every attendance figure in the app does.
     *
     * @return array{working_days: string, days_present: string}
     */
    private function attendanceLines(Student $student, ?Enrollment $last, Carbon $on): array
    {
        $session = $last?->academicSession;

        if ($last === null || $session === null) {
            return ['working_days' => '', 'days_present' => ''];
        }

        $to = $session->ends_on && $session->ends_on->lt($on) ? $session->ends_on : $on;

        $row = $this->attendance->studentTotals($session->starts_on, $to, (int) $last->school_class_id)
            ->first(fn (array $r) => (int) $r['student']->id === (int) $student->id);

        if ($row === null || $row['marked'] === 0) {
            return ['working_days' => '', 'days_present' => ''];
        }

        $present = (float) $row['attended'];

        return [
            'working_days' => (string) $row['marked'],
            'days_present' => fmod($present, 1.0) === 0.0 ? (string) (int) $present : number_format($present, 1),
        ];
    }

    // ============================================================ records

    /** @return Collection<int, Enrollment> oldest session first */
    private function enrollments(Student $student): Collection
    {
        return Enrollment::query()
            ->where('student_id', $student->id)
            ->with(['schoolClass' => fn ($q) => $q->withTrashed(), 'section', 'academicSession'])
            ->get()
            ->sortBy(fn (Enrollment $e) => [$e->academicSession?->starts_on?->toDateString() ?? '0000-00-00', $e->id])
            ->values();
    }

    private function firstEnrollment(Student $student): ?Enrollment
    {
        return $this->enrollments($student)->first();
    }

    /**
     * The newest result the school has published for them: the latest
     * session's, and within it the one published last.
     */
    private function latestPublishedResult(Student $student): ?Result
    {
        return Result::query()
            ->where('student_id', $student->id)
            ->whereHas('setup', fn ($q) => $q->whereNotNull('published_at'))
            ->with(['setup.academicSession', 'schoolClass'])
            ->get()
            ->sortByDesc(fn (Result $r) => [
                $r->setup->academicSession?->starts_on?->toDateString() ?? '0000-00-00',
                $r->setup->published_at?->toDateTimeString() ?? '',
            ])
            ->first();
    }
}
