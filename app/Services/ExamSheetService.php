<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamReportNote;
use App\Models\ExamReportSetting;
use App\Models\ExamSubject;
use App\Models\GradeScaleVersion;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Exams\ExamSubjectOrder;
use App\Support\Privacy\Mask;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one engine under every exam report (docs/reference/sophia-exam-reports.md
 * §8 "one engine, many prints"): a class's marks for one or more exams, worked
 * out the way the old ERP printed them - and nothing stored.
 *
 * For each student, each exam, each subject:
 *
 *   - **parts** - every part of the class's marks distribution the subject is
 *     marked in, as typed ("32", "32.5", "AB", "" for empty). A part worked
 *     out from earlier tests (a periodic test "best of two") comes from Marks
 *     entry, rounded as `carried_rounding` says (the old ERP rounded it up);
 *   - **total** - the plain sum of the parts, no weighting (§3.1 rule 1). Any
 *     part that is AB blanks it: `total` null, `blank` "absent" - the old
 *     sheets print "--", the I-VIII cards "-" (rule 2). A part still empty
 *     blanks it too, `blank` "incomplete". `total_zero` is the same sum with
 *     AB and empty as 0 - what Combine 11-12 and the XI-XII card add up (§3.6);
 *   - **theory / practical** - the WRITTEN parts, and every other part
 *     (practical, class work, from earlier tests). For XI-XII that is Theory
 *     and Practical/IA; for IX-X the 80-mark paper and the IA (20) beside it;
 *   - **grade** - a marked subject's grade on its total's percentage, from the
 *     grade scale for marks that covers it (the CBSE nine-point one is a
 *     template); a subject whose marks are shown as a grade (a co-scholastic
 *     "out of 50" read as A/B) on its own scale; a graded subject's grade as
 *     given, or AB.
 *
 * And for each student, over the exams asked for: the grand total and its
 * maximum (marked subjects taken, AB and empty as 0 - not a graded subject,
 * nor one whose marks print as a grade), the percentage, the
 * division, and the rank among the students on the sheet - null, with
 * `failed` or `incomplete` saying why, for a student with an AB, a theory
 * below the cut-off (33 % of its maximum, rounded down) or a mark still
 * missing (§3.6). Only the top `ranked` get a rank label, in Roman figures.
 *
 * The rules are the school's (settings()), each defaulting to the old ERP's.
 * Marks are read through MarkEntryService - the one reader of `exam_marks` -
 * so a sheet, a card and Marks entry never disagree.
 */
class ExamSheetService
{
    /** The rules, as the old ERP had them in code. */
    public const DEFAULTS = [
        // Highest first. A percentage below the last has no division.
        'divisions' => [
            ['label' => 'Dist.', 'min' => 75],
            ['label' => 'I', 'min' => 60],
            ['label' => 'II', 'min' => 45],
            ['label' => 'III', 'min' => 33],
        ],
        // Of each marked subject's theory maximum, rounded down: 23 of 70 passes.
        'theory_pass_percent' => 33,
        // How many get a rank on the sheet; 0 is everybody.
        'ranked' => 3,
        // roman: I, II, III. number: 1, 2, 3.
        'rank_style' => 'roman',
        // A part worked out from earlier tests: up (the old ERP), half (to a
        // whole number), one (one decimal, half up: 10.666 -> 10.7) or none (two decimals).
        'carried_rounding' => 'up',
        // A test wholly AB, in a part worked out from earlier tests: zero -
        // counted as 0 (the old way); skip - left out, the best of the rest.
        'absent_tests' => 'zero',
        // Read a percentage's grade on it rounded to a whole number, half up
        // (90.6 -> 91 -> A1), as the 2026-27 I-VIII cards print; false reads
        // it as it is (90.6 is below 91 -> A2).
        'round_before_grade' => false,
    ];

    public const ROUNDINGS = ['up', 'half', 'one', 'none'];

    public const ABSENT_TESTS = ['zero', 'skip'];

    public const RANK_STYLES = ['roman', 'number'];

    /** Who is on a sheet: the class as it is, those who left with a TC, or both. */
    public const STUDENTS = ['active', 'left', 'all'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly ExamService $exams,
        private readonly MarkDistributionService $marks,
        private readonly MarkEntryService $entry,
        private readonly GradeScaleService $grades,
        private readonly ExamAttendanceDaysService $examAttendance,
        private readonly AcademicStructureService $structure,
    ) {}

    // ============================================================ settings

    /** @return array<string, mixed> the rules in force, defaults filled in */
    public function settings(): array
    {
        $saved = ExamReportSetting::query()->value('rules');
        $saved = is_string($saved) ? (json_decode($saved, true) ?: []) : (array) $saved;

        $rules = array_replace(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));

        // The JSON column hands 40.0 back as 40: every number is read the
        // way saveSettings() returns it - whole numbers int, fractions float.
        $rules['divisions'] = array_map(fn ($band) => ['label' => (string) $band['label'], 'min' => self::percentage($band['min'])], (array) $rules['divisions']);
        $rules['theory_pass_percent'] = $rules['theory_pass_percent'] === null ? null : self::percentage($rules['theory_pass_percent']);
        $rules['ranked'] = (int) $rules['ranked'];
        $rules['round_before_grade'] = (bool) $rules['round_before_grade'];

        return $rules;
    }

    /**
     * The "A test the student was absent for" rule alone - for Marks entry,
     * which works the parts from earlier tests out without the rest.
     */
    public static function absentTests(): string
    {
        $saved = ExamReportSetting::query()->value('rules');
        $saved = is_string($saved) ? (json_decode($saved, true) ?: []) : (array) $saved;

        return in_array($saved['absent_tests'] ?? null, self::ABSENT_TESTS, true) ? $saved['absent_tests'] : self::DEFAULTS['absent_tests'];
    }

    /**
     * A percentage's grade on a marks scale, as Report rules say: read as it
     * is, or rounded to a whole number half up first. Null for no percentage
     * or no scale. Every grade a report reads from a percentage comes here.
     *
     * @param  array<string, mixed>  $settings  settings()
     */
    public static function gradeOn(?GradeScaleVersion $version, ?float $percent, array $settings): ?string
    {
        if ($version === null || $percent === null) {
            return null;
        }

        if ($settings['round_before_grade'] ?? false) {
            $percent = floor(round($percent, 6) + 0.5);
        }

        return $version->bandFor($percent)?->grade;
    }

    /**
     * @param  array<string, mixed>  $rules  any of DEFAULTS' keys
     * @return array<string, mixed> what is now in force
     */
    public function saveSettings(array $rules, User $user): array
    {
        $clean = $this->settings();

        if (array_key_exists('divisions', $rules)) {
            $bands = [];

            foreach ((array) $rules['divisions'] as $row) {
                $label = trim((string) ($row['label'] ?? ''));
                $min = trim((string) ($row['min'] ?? ''));

                if ($label === '' && $min === '') {
                    continue;
                }

                if ($label === '' || mb_strlen($label) > 20) {
                    throw DomainRefusal::forField('divisions', __('Every division needs a name of up to 20 letters — Dist., I, II.'));
                }

                if (! is_numeric($min) || (float) $min < 0 || (float) $min > 100) {
                    throw DomainRefusal::forField('divisions', __(':label needs a percentage from 0 to 100.', ['label' => $label]));
                }

                $bands[] = ['label' => $label, 'min' => self::percentage($min)];
            }

            usort($bands, fn ($a, $b) => $b['min'] <=> $a['min']);

            if (count(array_unique(array_column($bands, 'min'))) !== count($bands)) {
                throw DomainRefusal::forField('divisions', __('Two divisions start at the same percentage.'));
            }

            $clean['divisions'] = $bands;
        }

        if (array_key_exists('theory_pass_percent', $rules)) {
            $v = trim((string) $rules['theory_pass_percent']);

            if ($v !== '' && (! is_numeric($v) || (float) $v < 0 || (float) $v > 100)) {
                throw DomainRefusal::forField('theory_pass_percent', __('The theory pass mark is a percentage from 0 to 100, or blank for none.'));
            }

            $clean['theory_pass_percent'] = $v === '' ? null : self::percentage($v);
        }

        if (array_key_exists('ranked', $rules)) {
            $v = trim((string) $rules['ranked']);

            if (! ctype_digit($v) || (int) $v > 999) {
                throw DomainRefusal::forField('ranked', __('How many get a rank is a whole number — 0 for everybody.'));
            }

            $clean['ranked'] = (int) $v;
        }

        if (array_key_exists('rank_style', $rules)) {
            $clean['rank_style'] = in_array($rules['rank_style'], self::RANK_STYLES, true) ? $rules['rank_style'] : self::DEFAULTS['rank_style'];
        }

        if (array_key_exists('carried_rounding', $rules)) {
            $clean['carried_rounding'] = in_array($rules['carried_rounding'], self::ROUNDINGS, true) ? $rules['carried_rounding'] : self::DEFAULTS['carried_rounding'];
        }

        if (array_key_exists('absent_tests', $rules)) {
            $clean['absent_tests'] = in_array($rules['absent_tests'], self::ABSENT_TESTS, true) ? $rules['absent_tests'] : self::DEFAULTS['absent_tests'];
        }

        if (array_key_exists('round_before_grade', $rules)) {
            $clean['round_before_grade'] = filter_var($rules['round_before_grade'], FILTER_VALIDATE_BOOLEAN);
        }

        ExamReportSetting::query()->updateOrCreate(
            ['school_id' => $this->context->schoolId()],
            ['rules' => $clean, 'updated_by' => $user->id],
        );

        return $clean;
    }

    // =============================================================== notes

    /**
     * What the office types for a student's card this session - promoted to,
     * remark, height (cm), weight (kg). Blank clears a field.
     *
     * @param  array{promoted_to?: ?string, remark?: ?string, height_cm?: mixed, weight_kg?: mixed}  $data
     */
    public function saveNote(Student $student, int $sessionId, array $data, User $user): ExamReportNote
    {
        RolloverService::assertOpen($sessionId);

        $values = [];

        foreach (['promoted_to' => 60, 'remark' => 500] as $field => $max) {
            if (array_key_exists($field, $data)) {
                $text = trim((string) $data[$field]);

                if (mb_strlen($text) > $max) {
                    throw DomainRefusal::forField($field, __('Keep it to :max letters.', ['max' => $max]));
                }

                $values[$field] = $text === '' ? null : $text;
            }
        }

        foreach (['height_cm' => [30, 250, __('Height is in centimetres, 30 to 250.')], 'weight_kg' => [5, 200, __('Weight is in kilograms, 5 to 200.')]] as $field => [$min, $max, $message]) {
            if (array_key_exists($field, $data)) {
                $v = trim((string) $data[$field]);

                if ($v !== '' && (! is_numeric($v) || (float) $v < $min || (float) $v > $max)) {
                    throw DomainRefusal::forField($field, $message);
                }

                $values[$field] = $v === '' ? null : round((float) $v, 1);
            }
        }

        return ExamReportNote::query()->updateOrCreate(
            ['academic_session_id' => $sessionId, 'student_id' => $student->id],
            $values + ['updated_by' => $user->id],
        );
    }

    // =============================================================== sheet

    /**
     * One class's (or section's) marks for some exams, worked out.
     *
     * @param  iterable<Exam>|Exam  $exams  in the order they print
     * @param  ?Section  $section  null: every section of the class
     * @param  array{students?: string, stream?: ?int, student?: ?int}  $options  students: active (default) | left | all; stream: a stream lookup id; student: one student
     * @return array{
     *     class: SchoolClass, section: ?Section, session: AcademicSession, exams: Collection<int, Exam>, settings: array<string, mixed>,
     *     subjects: list<array{id: int, subject: Subject, name: string, code: ?string, kind: ?string, kind_label: ?string, graded: bool, shows_grade: bool, either: bool, in_total: bool, optional: bool, decides_pass: bool}>,
     *     parts: array<int, list<array{id: int, title: string, max: int, source: string, carried: bool, written: bool, main: bool}>>,
     *     scales: array<int, ?GradeScaleVersion>, scale: ?GradeScaleVersion,
     *     students: list<array<string, mixed>>
     * }
     *
     * Each student:
     *   enrollment, student, roll, admission_no, name (as typed), display_name (Title Case), dob (Carbon|null),
     *   father, mother, aadhaar (masked), pen, apaar_id, blood_group, gender, gender_code, category, category_code,
     *   house, stream, left (bool: TC), photo (StudentDocument|null),
     *   attendance: ?{attended: float, marked: int, text: "336/434"},
     *   note: {promoted_to: ?string, remark: ?string, height_cm: ?float, weight_kg: ?float},
     *   exams: [exam id => {subjects: [subject id => subject result], total: float, max: int,
     *           percent: ?float (2 dp; null as the overall one is, for that exam alone), grade: ?string}],
     *   grand: float, max: int, percent: ?float (2 dp), grade: ?string, division: ?string, rank: ?int, rank_label: ?string,
     *   failed: bool, incomplete: bool, absent: bool, failed_subjects: list<string>
     *
     * A subject result, for a subject the student takes in that exam (absent
     * from `subjects` when the student does not take it, or it has no paper):
     *   graded: bool,
     *   parts: [part id => "32" | "AB" | ""]  (marked: every part the subject is marked in),
     *   raw: [part id => ?float]  (unrounded, for a sum that rounds once - CON. 9-10's IA),
     *   max: int, max_parts: [part id => int],
     *   total: ?float, total_zero: float, blank: null | "absent" | "incomplete",
     *   theory: ?float, theory_max: int, practical: ?float, practical_max: int  (null: blanked as total is),
     *   percent: ?float, grade: ?string, below_theory: bool,
     *   letter: ?string  (graded: the grade given, or "AB"; null if none yet),
     *   direct: bool  (a subject taking marks or a grade: this student was given
     *           a grade instead of marks - the cell is shaped as a graded one)
     *
     * A marks-or-grade subject (`either`, not `in_total`) prints what was
     * entered - marks for a student given marks (no grade), the grade for one
     * given a grade - and is added to no total. A marks-to-grade student given
     * a grade directly prints that grade.
     *
     * A percentage's `grade` (an exam's, the overall one) is read on the
     * class's marks scale - the one its first marked subject (added to the
     * total) is graded on, the version in force on that exam's first day;
     * the overall one on the last exam's. They are in `scales` (exam id =>
     * ?GradeScaleVersion) and `scale`; gradeOn() reads any other percentage
     * (a subject's total over every exam) the same way.
     */
    public function sheet(iterable|Exam $exams, SchoolClass $class, ?Section $section = null, array $options = []): array
    {
        $exams = collect($exams instanceof Exam ? [$exams] : $exams)->values();

        if ($exams->isEmpty()) {
            throw new DomainRefusal(__('Pick at least one exam.'));
        }

        $session = AcademicSession::query()->findOrFail($exams->first()->academic_session_id);
        $settings = $this->settings();
        $who = in_array($options['students'] ?? 'active', self::STUDENTS, true) ? ($options['students'] ?? 'active') : 'active';

        // ---- the students ------------------------------------------------
        $roster = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id))
            ->when($who === 'active', fn ($q) => $q->where('status', 'ACTIVE'))
            ->when($who === 'left', fn ($q) => $q->where('status', 'LEFT'))
            ->when($who === 'all', fn ($q) => $q->whereIn('status', ['ACTIVE', 'LEFT']))
            ->when($options['stream'] ?? null, fn ($q, $stream) => $q->where('stream_id', $stream))
            ->when($options['student'] ?? null, fn ($q, $id) => $q->where('student_id', $id))
            ->with(['student.father', 'student.mother', 'student.photo', 'section'])
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [$e->section?->name ?? '', $e->roll_no === null ? 1 : 0, (int) $e->roll_no, $e->student->first_name])
            ->values();

        $ids = $roster->pluck('student_id')->map(fn ($id) => (int) $id);

        // ---- the subjects ------------------------------------------------
        $papers = collect();
        $places = app(ExamSubjectOrder::class)->places($class->id, $session->id);

        foreach ($exams as $exam) {
            $papers[$exam->id] = $this->exams->papers($exam)
                ->where('exam_subjects.school_class_id', $class->id)
                ->with('subject')
                ->get()
                ->filter(fn (ExamSubject $p) => $p->subject !== null)
                // One section's sheet: only the subjects taught in it.
                ->filter(fn (ExamSubject $p) => $this->structure->teaches($class->id, $section?->id, (int) $p->subject_id, $session->id))
                ->keyBy('subject_id');
        }

        $optional = DB::table('class_subject')
            ->where('school_class_id', $class->id)
            ->where('is_optional', true)
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $chosen = StudentSubject::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('student_id', $ids)
            ->get(['student_id', 'subject_id'])
            ->groupBy('subject_id')
            ->map(fn (Collection $rows) => $rows->pluck('student_id')->map(fn ($id) => (int) $id)->flip());

        // A normal subject some students do not take is, on this sheet, one
        // chosen by the others: the same dash, the same shorter list.
        foreach (app(StudentSubjectService::class)->dropped((int) $session->id, $ids) as $subjectId => $who) {
            $optional[] = $subjectId;
            $chosen->put($subjectId, $ids->reject(fn (int $id) => isset($who[$id]))->flip());
        }

        $subjects = $papers->flatten(1)
            ->unique('subject_id')
            ->sortBy(fn (ExamSubject $p) => [
                // Marked first, then graded - as the old sheets lay them out -
                // each in the class's Exam subjects list's order.
                $p->subject->isGraded() ? 1 : 0,
                ...ExamSubjectOrder::key($places, $p, $p->subject),
            ])
            ->map(fn (ExamSubject $p) => [
                'id' => (int) $p->subject_id,
                'subject' => $p->subject,
                'name' => $p->subject->name,
                'code' => $p->subject->code,
                'kind' => $p->subject->category,
                // The kind by its id: a report picks by this, never by the code or name.
                'kind_id' => $p->subject->kind_id === null ? null : (int) $p->subject->kind_id,
                'kind_label' => $p->subject->partLabel(),
                'graded' => $p->subject->isGraded(),
                // Marks printed as the grade they reach; a marks-or-grade
                // subject's too, when its scale says where each grade starts.
                'shows_grade' => ($p->subject->showsGrade() && ! $p->subject->isGraded())
                    || ($p->subject->marksOrGrade() && $this->grades->marksVersionFor($p->subject, $class, $exams->last()) !== null),
                // Each student has marks or a grade picked directly: a cell
                // says which (`graded`, `direct`) - marks-or-grade-plan.md 2b.
                'either' => $p->subject->takesEitherMarksOrGrade(),
                // Its marks go into the total (false: graded, or marks or grade).
                'in_total' => $p->subject->countsInTotal(),
                // Not everybody on this sheet takes it.
                'optional' => in_array((int) $p->subject_id, $optional, true),
                'decides_pass' => $p->subject->decidesPass(),
            ])
            ->values()
            ->all();

        // ---- the parts of each exam ------------------------------------------
        $parts = [];
        $components = [];

        foreach ($exams as $exam) {
            $components[$exam->id] = $this->marks->components($exam, $class);
            $maxMarks = $components[$exam->id]->max('marks');

            $parts[$exam->id] = $components[$exam->id]->map(fn (ExamComponent $c) => [
                'id' => (int) $c->id,
                'title' => (string) $c->title,
                'max' => (int) $c->marks,
                'source' => (string) $c->source,
                'carried' => $c->source === ExamComponent::CARRIED,
                'written' => $c->source === ExamComponent::WRITTEN,
                // The paper the exam is named for - the largest; the first on a tie.
                'main' => false,
            ])->values()->all();

            foreach ($parts[$exam->id] as $i => $p) {
                if ($p['max'] === (int) $maxMarks) {
                    $parts[$exam->id][$i]['main'] = true;

                    break;
                }
            }
        }

        // ---- every exam x subject, a query or two each - never one a student ----
        // exam id => subject id => student id => subject result
        $results = [];
        $versions = [];

        foreach ($exams as $exam) {
            foreach ($subjects as $s) {
                $paper = $papers[$exam->id]->get($s['id']);

                if (! $paper) {
                    continue;
                }

                $scores = $this->entry->scores($exam, $class, $s['subject'], $ids);

                if (! $scores) {
                    continue;
                }

                $results[$exam->id][$s['id']] = $s['graded']
                    ? $this->gradedResults($scores)
                    : $this->markedResults($scores, $paper, $components[$exam->id], $exam, $class, $s['subject'], $settings, $versions);
            }
        }

        // ---- the scale a percentage is graded on, exam by exam ---------------
        // The class's marks scale: the one its first marked subject that is
        // added to the total is graded on (scholastic, nine-point).
        $scales = [];
        $counted = collect($subjects)->first(fn (array $s) => ! $s['graded'] && ! $s['shows_grade'] && $s['in_total']);

        foreach ($exams as $exam) {
            $scales[$exam->id] = null;

            if ($counted) {
                $key = $class->id.'|'.$counted['subject']->category.'|marks|'.($exam->starts_on?->toDateString() ?? 'today');

                if (! array_key_exists($key, $versions)) {
                    // The school's total scale (simple-grades-plan.md §1.3).
                    $versions[$key] = $this->grades->totalVersionFor($counted['subject'], $class, $exam);
                    $versions[$key]?->loadMissing('bands');
                }

                $scales[$exam->id] = $versions[$key];
            }
        }

        $scale = $scales[$exams->last()->id] ?? null;

        // ---- particulars ---------------------------------------------------
        $notes = ExamReportNote::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('student_id', $ids)
            ->get()
            ->keyBy('student_id');

        $attendance = $this->attendanceOf($exams, $class, $section);

        // ---- each student ----------------------------------------------------
        $students = [];

        foreach ($roster as $enrollment) {
            $student = $enrollment->student;
            $sid = (int) $student->id;
            $row = [
                'enrollment' => $enrollment,
                'student' => $student,
                'roll' => $enrollment->roll_no,
                'admission_no' => $student->admission_no,
                'name' => $student->fullName(),
                'display_name' => self::titleCase($student->fullName()),
                'dob' => $student->dob,
                'father' => $student->father?->name,
                'mother' => $student->mother?->name,
                'aadhaar' => Mask::aadhaar($student->aadhaar),
                'pen' => $student->pen,
                'apaar_id' => $student->apaar_id,
                'blood_group' => $student->lookupLabel('blood_group'),
                'gender' => $student->lookupLabel('gender'),
                'gender_code' => $student->gender,
                'category' => $student->lookupLabel('category_code'),
                'category_code' => $student->category_code,
                'house' => $enrollment->lookupLabel('house_code'),
                'stream' => $enrollment->stream_id ? $enrollment->lookupLabel('stream_code') : null,
                'section' => $enrollment->section,
                'left' => $enrollment->status === 'LEFT',
                'photo' => $student->photo,
                'attendance' => $attendance->get($sid),
                'note' => [
                    'promoted_to' => $notes->get($sid)?->promoted_to,
                    'remark' => $notes->get($sid)?->remark,
                    'height_cm' => $notes->get($sid)?->height_cm !== null ? (float) $notes->get($sid)->height_cm : null,
                    'weight_kg' => $notes->get($sid)?->weight_kg !== null ? (float) $notes->get($sid)->weight_kg : null,
                ],
                'exams' => [],
            ];

            $grand = 0.0;
            $max = 0;
            $failed = [];
            $absent = false;
            $incomplete = false;

            foreach ($exams as $exam) {
                $own = [];
                $total = 0.0;
                $outOf = 0;
                // This exam alone: a subject failed (AB or theory below the cut-off) or still incomplete.
                $examFailed = false;
                $examIncomplete = false;

                foreach ($subjects as $s) {
                    $r = $results[$exam->id][$s['id']][$sid] ?? null;

                    if ($r === null || ($s['optional'] && ! isset($chosen[$s['id']][$sid]))) {
                        continue;
                    }

                    // Not taught in the student's section (a whole-class
                    // sheet): not theirs, whatever was typed before.
                    if (! $this->structure->teaches($class->id, $enrollment->section_id ? (int) $enrollment->section_id : null, $s['id'], $session->id)) {
                        continue;
                    }

                    $own[$s['id']] = $r;

                    // Graded subjects are not added, nor a subject whose marks
                    // print as a grade (co-scholastic out of 50 read as A/B):
                    // the old ERP adds only the subjects it prints marks for
                    // (§3.1 rule 5, §3.6), and neither decides a pass. A
                    // marks-or-grade subject is in no total either, marks or
                    // grade, and a grade picked instead of marks is a graded cell.
                    if ($r['graded'] || $s['shows_grade'] || ! $s['in_total']) {
                        continue;
                    }

                    $total += $r['total_zero'];
                    $outOf += $r['max'];
                    $absent = $absent || $r['blank'] === 'absent';
                    $incomplete = $incomplete || $r['blank'] === 'incomplete';
                    $examIncomplete = $examIncomplete || $r['blank'] === 'incomplete';

                    if (($r['blank'] === 'absent' || $r['below_theory']) && $s['decides_pass']) {
                        $failed[$s['id']] = $s['name'];
                        $examFailed = true;
                    }
                }

                $examPercent = ! $examFailed && ! $examIncomplete && $outOf > 0 ? round($total / $outOf * 100, 2) : null;

                $row['exams'][$exam->id] = [
                    'subjects' => $own,
                    'total' => round($total, 2),
                    'max' => $outOf,
                    'percent' => $examPercent,
                    'grade' => self::gradeOn($scales[$exam->id], $examPercent, $settings),
                ];
                $grand += $total;
                $max += $outOf;
            }

            $decided = ! $failed && ! $incomplete && $max > 0;
            $percent = $decided ? round($grand / $max * 100, 2) : null;

            $row += [
                'grand' => round($grand, 2),
                'max' => $max,
                'percent' => $percent,
                'grade' => self::gradeOn($scale, $percent, $settings),
                'division' => $percent === null ? null : $this->division($percent, $settings['divisions']),
                'rank' => null,
                'rank_label' => null,
                'failed' => $failed !== [],
                'absent' => $absent,
                'incomplete' => $incomplete,
                'failed_subjects' => array_values($failed),
            ];

            $students[] = $row;
        }

        $this->rank($students, $settings);

        return [
            'class' => $class,
            'section' => $section,
            'session' => $session,
            'exams' => $exams,
            'settings' => $settings,
            'subjects' => $subjects,
            'parts' => $parts,
            'scales' => $scales,
            'scale' => $scale,
            'students' => $students,
        ];
    }

    /** "I", "II", "XIV". */
    public static function roman(int $n): string
    {
        $out = '';

        foreach (['M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90, 'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1] as $letters => $value) {
            while ($n >= $value) {
                $out .= $letters;
                $n -= $value;
            }
        }

        return $out;
    }

    /** "AARADHYA YOGI" -> "Aaradhya Yogi", as the old sheets and cards print names. */
    public static function titleCase(string $name): string
    {
        return mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
    }

    /** 32.5, 32, 0 - never 32.50; null stays null. */
    public static function number(?float $value): ?string
    {
        return $value === null ? null : MarkEntryService::number($value);
    }

    // ============================================================ internals

    /**
     * @param  array{graded: bool, rows: array<int, array<string, mixed>>}  $scores
     * @return array<int, array<string, mixed>>
     */
    private function gradedResults(array $scores): array
    {
        $out = [];

        foreach ($scores['rows'] as $sid => $row) {
            $cell = $row['cells'][MarkEntryService::GRADE] ?? '';

            $out[(int) $sid] = [
                'graded' => true,
                'direct' => false,
                'letter' => $cell === '' ? null : $cell,
                'grade' => $cell === '' ? null : $cell,
                'parts' => [],
                'raw' => [],
                'max' => 0,
                'max_parts' => [],
                'total' => null,
                'total_zero' => 0.0,
                'blank' => $cell === '' ? 'incomplete' : ($cell === MarkEntryService::ABSENT ? 'absent' : null),
                'theory' => null, 'theory_max' => 0, 'practical' => null, 'practical_max' => 0,
                'percent' => null,
                'below_theory' => false,
            ];
        }

        return $out;
    }

    /**
     * A student given a grade directly in a subject that takes marks or a
     * grade: shaped as a graded subject's cell, so every sheet and card that
     * prints `letter` for a graded cell prints it here too, in the same
     * column as the other students' marks.
     *
     * @param  array<string, mixed>  $row  a MarkEntryService::scores() row with `direct`
     * @return array<string, mixed>
     */
    private function directResult(array $row): array
    {
        $absent = (bool) ($row['absent'] ?? false);
        $grade = $absent ? null : ($row['grade'] ?? null);

        return [
            'graded' => true,
            'direct' => true,
            'letter' => $absent ? MarkEntryService::ABSENT : $grade,
            'grade' => $absent ? MarkEntryService::ABSENT : $grade,
            'parts' => [],
            'raw' => [],
            'max' => 0,
            'max_parts' => [],
            'total' => null,
            'total_zero' => 0.0,
            'blank' => $absent ? 'absent' : null,
            'theory' => null, 'theory_max' => 0, 'practical' => null, 'practical_max' => 0,
            'percent' => null,
            'below_theory' => false,
        ];
    }

    /**
     * @param  array{rows: array<int, array<string, mixed>>}  $scores
     * @param  Collection<int, ExamComponent>  $components
     * @param  array<string, ?GradeScaleVersion>  $versions
     * @return array<int, array<string, mixed>>
     */
    private function markedResults(array $scores, ExamSubject $paper, Collection $components, Exam $exam, SchoolClass $class, Subject $subject, array $settings, array &$versions): array
    {
        // Only the parts this subject is marked in, in result order.
        $maxes = array_filter($paper->marksFor($components), fn (int $m) => $m > 0);
        $written = $components->filter(fn (ExamComponent $c) => $c->source === ExamComponent::WRITTEN && isset($maxes[$c->id]))->pluck('id')->all();
        $max = array_sum($maxes);
        $theoryMax = array_sum(array_intersect_key($maxes, array_flip($written)));
        $cutOff = $settings['theory_pass_percent'] === null || $theoryMax === 0 ? null : (int) floor($theoryMax * $settings['theory_pass_percent'] / 100);

        // The scale a marked subject's total is graded on: its own when it is
        // shown as a grade, else the marks scale of its part (nine-point) -
        // the version in force on the exam's first day, so two exams of one
        // sheet either side of a new version are each graded on their own.
        $key = $class->id.'|'.$subject->category.'|'.$subject->result_as.'|'.($exam->starts_on?->toDateString() ?? 'today');

        if (! array_key_exists($key, $versions)) {
            $versions[$key] = $this->grades->marksVersionFor($subject, $class, $exam);
            $versions[$key]?->loadMissing('bands');
        }

        $version = $versions[$key];
        $out = [];

        foreach ($scores['rows'] as $sid => $row) {
            // A grade picked instead of marks (a subject taking either): the
            // cell prints the grade, as a graded subject's does.
            if ($row['direct'] ?? false) {
                $out[(int) $sid] = $this->directResult($row);

                continue;
            }

            $cells = [];
            $raw = [];
            $blank = null;
            $theory = 0.0;
            $practical = 0.0;

            foreach ($maxes as $partId => $partMax) {
                $isCarried = array_key_exists($partId, $row['carried'] ?? []);

                if ($isCarried) {
                    $value = $row['carried'][$partId];
                    $raw[$partId] = $value === null ? null : (float) $value;
                    // One decimal rounds the unrounded figure: 10.645 is 10.6, not 10.65 -> 10.7.
                    $exact = $settings['carried_rounding'] === 'one' ? ($row['carried_exact'][$partId] ?? $value) : $value;
                    $shown = $exact === null ? null : $this->roundCarried((float) $exact, $settings['carried_rounding']);
                    $cells[$partId] = $shown === null ? '' : MarkEntryService::number($shown);
                    $number = $shown;
                } else {
                    $cell = (string) ($row['cells'][$partId] ?? '');
                    $cells[$partId] = $cell;
                    $raw[$partId] = is_numeric($cell) ? (float) $cell : null;
                    $number = is_numeric($cell) ? (float) $cell : null;

                    if ($cell === MarkEntryService::ABSENT) {
                        $blank = 'absent';
                    }
                }

                if ($number === null && $blank === null) {
                    $blank = 'incomplete';
                }

                if (in_array($partId, $written, true)) {
                    $theory += (float) $number;
                } else {
                    $practical += (float) $number;
                }
            }

            $zero = round($theory + $practical, 2);
            $total = $blank === null ? $zero : null;
            $percent = $total !== null && $max > 0 ? round($total / $max * 100, 2) : null;

            $out[(int) $sid] = [
                'graded' => false,
                'direct' => false,
                'letter' => null,
                'parts' => $cells,
                'raw' => $raw,
                'max' => $max,
                'max_parts' => $maxes,
                'total' => $total,
                'total_zero' => $zero,
                'blank' => $blank,
                'theory' => $blank === null ? round($theory, 2) : null,
                'theory_max' => $theoryMax,
                'practical' => $blank === null ? round($practical, 2) : null,
                'practical_max' => $max - $theoryMax,
                'percent' => $percent,
                // Marks-or-grade marks: a grade only on a scale with percentages.
                'grade' => self::gradeOn($version, $percent, $settings),
                // Theory below the cut-off, AB counted as 0 (§3.6).
                'below_theory' => $cutOff !== null && $blank !== 'incomplete' && $theory < $cutOff,
            ];
        }

        return $out;
    }

    /** A percentage rule as stored and read: 33, 32.5 - whole numbers stay int. */
    private static function percentage(mixed $value): int|float
    {
        $value = (float) $value;

        return floor($value) === $value ? (int) $value : $value;
    }

    private function roundCarried(float $value, string $rounding): float
    {
        return match ($rounding) {
            'up' => ceil(round($value, 6)),
            'half' => floor($value + 0.5),
            'one' => round(round($value, 6), 1),
            default => round($value, 2),
        };
    }

    /** @param list<array{label: string, min: float|int}> $bands */
    private function division(float $percent, array $bands): ?string
    {
        foreach ($bands as $band) {
            if ($percent >= (float) $band['min']) {
                return $band['label'];
            }
        }

        return null;
    }

    /**
     * Rank the students with a percentage, highest first: equal percentages
     * share a rank and the next is skipped (1, 1, 3). Only the first `ranked`
     * places get a label.
     *
     * @param  list<array<string, mixed>>  $students
     */
    private function rank(array &$students, array $settings): void
    {
        $order = array_keys(array_filter($students, fn (array $s) => $s['percent'] !== null));
        usort($order, fn ($a, $b) => $students[$b]['percent'] <=> $students[$a]['percent']);

        $rank = 0;
        $previous = null;

        foreach ($order as $i => $key) {
            if ($students[$key]['percent'] !== $previous) {
                $rank = $i + 1;
                $previous = $students[$key]['percent'];
            }

            $students[$key]['rank'] = $rank;

            if ($settings['ranked'] === 0 || $rank <= $settings['ranked']) {
                $students[$key]['rank_label'] = $settings['rank_style'] === 'roman' ? self::roman($rank) : (string) $rank;
            }
        }
    }

    /**
     * Days attended of days counted, as Exam attendance has them for the
     * last of these exams - the daily register's figure unless corrected
     * there: student id => {attended, marked, text "336/434"}.
     *
     * @param  Collection<int, Exam>  $exams
     * @return Collection<int, array{attended: float, marked: int, text: string}>
     */
    private function attendanceOf(Collection $exams, SchoolClass $class, ?Section $section): Collection
    {
        $last = $exams->sortBy(fn (Exam $e) => [$e->starts_on === null ? 1 : 0, $e->starts_on?->timestamp ?? 0, $e->id])->last();

        if (! $last) {
            return collect();
        }

        return $this->examAttendance->totals($last, $class->id, $section?->id)
            ->map(fn (array $row) => ['attended' => $row['attended'], 'marked' => $row['marked'], 'text' => $row['text']]);
    }
}
