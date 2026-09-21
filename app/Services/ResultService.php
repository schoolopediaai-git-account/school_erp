<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\BoardProfileVersion;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ReportCardTemplate;
use App\Models\Result;
use App\Models\ResultRemark;
use App\Models\ResultSetup;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Exams\BoardRules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Results (M12-01, M12-03): the one writer of result setups, results and
 * remarks, and the result engine.
 *
 * The rules, all of them data on the setup - no board is named here
 * (ADR-019):
 *
 *   - **what a subject scores.** For each exam in the result that has a paper
 *     in the subject, the student's total and the paper's "out of", each
 *     weighted by the exam's weight; the subject's marks and maximum are the
 *     weighted averages, its percentage the one over the other. Absent counts
 *     as nothing. A subject shown on the report card but in none of the
 *     exams is left off;
 *   - **grades.** A marked subject is graded on the marks scale that applies
 *     to it, as it stood on the last of its exams; a graded subject takes the
 *     grade given in its last exam;
 *   - **passing.** Every marked subject with a pass percentage must reach it.
 *     Graded subjects, and subjects without a pass mark, do not decide it.
 *     Failing in up to `compartment_limit` subjects is a compartment;
 *   - **not a result yet.** A missing mark anywhere makes the result
 *     INCOMPLETE; attendance below `min_attendance` makes it NOT_ELIGIBLE;
 *   - **rank.** Among those who passed, by percentage - equal percentages
 *     share a rank, and the next rank skips (1, 1, 3). In the class, and in
 *     the section;
 *   - **stored whole.** Every result keeps its subjects as they were, so a
 *     published result reads the same whatever changes later. A published
 *     result is not made again until it is unpublished.
 */
class ResultService
{
    public const MANAGE = 'results.manage';

    public const REMARKS = 'results.remarks';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly MarkEntryService $entry,
        private readonly GradeScaleService $grades,
        private readonly AttendanceService $attendance,
    ) {}

    /** @return Collection<int, ResultSetup> this session's results */
    public function setups(): Collection
    {
        return ResultSetup::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->with(['classes' => fn ($q) => $q->ordered(), 'exams.exam'])
            ->withCount('results')
            ->ordered()
            ->get();
    }

    /**
     * Create or change a result.
     *
     * @param  array{name?: mixed, report_title?: mixed, compartment_limit?: mixed, min_attendance?: mixed, classes?: array<int|string>, exams?: array<int|string, mixed>}  $data  exams: exam id => weight
     */
    public function save(array $data, ?ResultSetup $setup = null): ResultSetup
    {
        if ($setup?->isPublished()) {
            throw new DomainRefusal(__(':name is published. Unpublish it before changing it.', ['name' => $setup->name]));
        }

        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Give the result a name, like “Term 1” or “Annual”.'));
        }

        $session = $this->context->sessionId();

        if (ResultSetup::query()->where('academic_session_id', $session)->where('name', $name)->when($setup, fn ($q) => $q->whereKeyNot($setup->id))->exists()) {
            throw DomainRefusal::forField('name', __('This session already has a result called :name.', ['name' => $name]));
        }

        $limit = $this->optionalNumber($data['compartment_limit'] ?? null, 0, 10, 'compartment_limit', __('Compartment is for 0 to 10 subjects, or leave it empty.'));
        $attendance = $this->optionalNumber($data['min_attendance'] ?? null, 1, 100, 'min_attendance', __('Attendance needed is 1 to 100%, or leave it empty.'));

        $classes = SchoolClass::query()->whereKey(collect($data['classes'] ?? [])->map(fn ($id) => (int) $id)->filter()->all())->pluck('id');

        if ($classes->isEmpty()) {
            throw DomainRefusal::forField('classes', __('Choose the classes this result is for.'));
        }

        $weights = collect($data['exams'] ?? [])
            ->map(fn ($w) => trim((string) $w))
            ->filter(fn ($w) => $w !== '')
            ->mapWithKeys(fn ($w, $examId) => [(int) $examId => $w]);

        foreach ($weights as $w) {
            if (! is_numeric($w) || (float) $w <= 0 || (float) $w > 100) {
                throw DomainRefusal::forField('exams', __('An exam’s weight is more than 0 and up to 100.'));
            }
        }

        $exams = Exam::query()->where('academic_session_id', $session)->whereKey($weights->keys()->all())->pluck('id');

        if ($exams->isEmpty() || $exams->count() !== $weights->count()) {
            throw DomainRefusal::forField('exams', __('Choose at least one exam of this session, with its weight.'));
        }

        return DB::transaction(function () use ($setup, $name, $data, $limit, $attendance, $classes, $weights) {
            // The design its cards print in (M12-06); none is the default.
            $design = (int) ($data['design'] ?? 0);

            $values = [
                'name' => $name,
                'report_title' => trim((string) ($data['report_title'] ?? '')) ?: null,
                'report_card_template_id' => $design > 0 && ReportCardTemplate::query()->whereKey($design)->exists() ? $design : null,
                'compartment_limit' => $limit,
                'min_attendance' => $attendance,
            ];

            $setup = $setup
                ? tap($setup)->update($values)
                : ResultSetup::create($values + ['sort_order' => (ResultSetup::max('sort_order') ?? 0) + 10]);

            $school = $setup->school_id;
            $setup->classes()->sync($classes->mapWithKeys(fn ($id) => [$id => ['school_id' => $school]])->all());

            $setup->exams()->whereNull('school_class_id')->delete();
            // An override for an exam no longer in the result goes too.
            $setup->exams()->whereNotIn('exam_id', $weights->keys()->all())->delete();

            foreach ($weights as $examId => $weight) {
                $setup->exams()->create(['exam_id' => $examId, 'school_class_id' => null, 'weight' => round((float) $weight, 2)]);
            }

            return $setup->fresh(['classes', 'exams.exam']);
        });
    }

    public function delete(ResultSetup $setup): void
    {
        RolloverService::assertOpen($setup->academic_session_id);

        if ($setup->isPublished()) {
            throw new DomainRefusal(__(':name is published. Unpublish it first.', ['name' => $setup->name]));
        }

        $setup->delete();
    }

    /** exam id => weight for a class: the class's own where it has one. @return array<int, float> */
    public function weights(ResultSetup $setup, int $classId): array
    {
        $rows = $setup->exams()->get();
        $own = $rows->where('school_class_id', $classId)->mapWithKeys(fn ($r) => [$r->exam_id => (float) $r->weight]);

        // replace(), not merge(): merge renumbers integer keys.
        return $rows->whereNull('school_class_id')->mapWithKeys(fn ($r) => [$r->exam_id => (float) $r->weight])
            ->replace($own->all())
            ->all();
    }

    /** Make every result of the setup afresh. Returns how many were made. */
    public function generate(ResultSetup $setup, User $user): int
    {
        RolloverService::assertOpen($setup->academic_session_id);

        if ($setup->isPublished()) {
            throw new DomainRefusal(__(':name is published. Unpublish it before making it again.', ['name' => $setup->name]));
        }

        $made = 0;

        DB::transaction(function () use ($setup, $user, &$made) {
            $kept = [];

            foreach ($setup->classes()->get() as $class) {
                foreach ($this->classResults($setup, $class) as $row) {
                    $result = Result::query()->updateOrCreate(
                        ['result_setup_id' => $setup->id, 'student_id' => $row['student_id']],
                        $row,
                    );
                    $kept[] = $result->id;
                    $made++;
                }
            }

            // Students no longer on these classes' rolls.
            $setup->results()->whereNotIn('id', $kept)->delete();

            $setup->update(['generated_at' => now(), 'generated_by' => $user->id]);

            // The board rules these results were made on read as they are from now on.
            BoardProfileVersion::query()
                ->whereIn('id', $setup->results()->whereNotNull('board_profile_version_id')->distinct()->pluck('board_profile_version_id'))
                ->get()
                ->each(fn (BoardProfileVersion $v) => app(BoardProfileService::class)->lock($v));
        });

        // The read model follows the results it is made from (M12-08).
        app(ExamReportService::class)->refresh($setup);

        return $made;
    }

    public function publish(ResultSetup $setup, User $user): void
    {
        RolloverService::assertOpen($setup->academic_session_id);

        if (! $setup->isGenerated() || $setup->results()->doesntExist()) {
            throw new DomainRefusal(__('Make the results before publishing them.'));
        }

        $setup->update(['published_at' => now(), 'published_by' => $user->id]);
    }

    public function unpublish(ResultSetup $setup): void
    {
        $setup->update(['published_at' => null, 'published_by' => null]);
    }

    /**
     * A class's results, best rank first, then roll order.
     *
     * @return Collection<int, Result>
     */
    public function results(ResultSetup $setup, int $classId, ?int $sectionId = null): Collection
    {
        $remarks = ResultRemark::query()->where('result_setup_id', $setup->id)->pluck('remark', 'student_id');

        return $setup->results()
            ->with(['student', 'section'])
            ->where('school_class_id', $classId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->get()
            ->each(fn (Result $r) => $r->setAttribute('remark', $remarks->get($r->student_id)))
            ->sortBy(fn (Result $r) => [$r->rank === null ? 1 : 0, $r->rank ?? 0, $r->student?->first_name])
            ->values();
    }

    /** Whether this person may write the remark on a student's result. */
    public function canRemark(User $user, Result $result): bool
    {
        if (Abilities::allows($user, self::MANAGE)) {
            return true;
        }

        if (! Abilities::allows($user, self::REMARKS) || ! $user->staff) {
            return false;
        }

        // The class teacher of the student's section.
        return ClassTeacher::query()
            ->where('academic_session_id', $result->setup->academic_session_id)
            ->where('school_class_id', $result->school_class_id)
            ->where('section_id', $result->section_id)
            ->where('staff_id', $user->staff->id)
            ->exists();
    }

    public function remark(Result $result, string $text, User $user): void
    {
        RolloverService::assertOpen($result->setup?->academic_session_id);

        $result->loadMissing('setup');

        if (! $this->canRemark($user, $result)) {
            throw new DomainRefusal(__('The remark is written by the class teacher.'));
        }

        if ($result->setup->isPublished()) {
            throw new DomainRefusal(__(':name is published. Unpublish it to change a remark.', ['name' => $result->setup->name]));
        }

        $text = trim($text);

        if (mb_strlen($text) > 500) {
            throw DomainRefusal::forField('remark', __('A remark is up to 500 characters.'));
        }

        if ($text === '') {
            ResultRemark::query()->where(['result_setup_id' => $result->result_setup_id, 'student_id' => $result->student_id])->delete();

            return;
        }

        ResultRemark::query()->updateOrCreate(
            ['result_setup_id' => $result->result_setup_id, 'student_id' => $result->student_id],
            ['remark' => $text, 'written_by' => $user->id],
        );
    }

    public function remarkFor(Result $result): ?string
    {
        return ResultRemark::query()->where(['result_setup_id' => $result->result_setup_id, 'student_id' => $result->student_id])->value('remark');
    }

    /**
     * Everything one report card prints, from the stored result.
     *
     * @return array<string, mixed>
     */
    public function reportCard(Result $result): array
    {
        $result->loadMissing(['student.father', 'student.mother', 'schoolClass', 'section', 'setup.academicSession']);
        $setup = $result->setup;

        $enrollment = Enrollment::query()
            ->where('academic_session_id', $setup->academic_session_id)
            ->where('student_id', $result->student_id)
            ->first(['roll_no', 'house_id']);
        $roll = $enrollment?->roll_no;

        $subjects = collect($result->subjects);

        // The exams, in the order they were sat, as the columns.
        $exams = $subjects->flatMap(fn ($s) => collect($s['exams'])->map(fn ($e, $id) => ['id' => (int) $id, 'name' => $e['name']]))
            ->unique('id')
            ->values();

        $group = fn (bool $graded) => $subjects->where('graded', $graded)
            ->groupBy('part')
            ->map(fn ($rows, $part) => ['part' => $part, 'subjects' => $rows->values()->all()])
            ->values()
            ->all();

        return [
            'school' => $this->context->school(),
            'setup' => $setup,
            'session' => $setup->academicSession?->name,
            'result' => $result,
            'student' => $result->student,
            'class' => $result->schoolClass,
            'section' => $result->section,
            'roll' => $roll,
            // For a design that prints the house (M12-06).
            'house' => $enrollment?->house_id ? app(LookupCatalogue::class)->label($enrollment->house_id) : null,
            'exams' => $exams->all(),
            'marked' => $group(false),
            'graded' => $group(true),
            'remark' => $this->remarkFor($result),
        ];
    }

    /**
     * The report cards of a class (and section), in roll order.
     *
     * @return list<array<string, mixed>>
     */
    public function reportCards(ResultSetup $setup, int $classId, ?int $sectionId = null): array
    {
        $rolls = Enrollment::query()
            ->where('academic_session_id', $setup->academic_session_id)
            ->where('school_class_id', $classId)
            ->pluck('roll_no', 'student_id');

        return $setup->results()
            ->where('school_class_id', $classId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->with('student')
            ->get()
            ->sortBy(fn (Result $r) => [(int) ($rolls[$r->student_id] ?? PHP_INT_MAX), $r->student?->first_name])
            ->map(fn (Result $r) => $this->reportCard($r))
            ->values()
            ->all();
    }

    // ====================================================== office sheets

    /**
     * The tabulation sheet (M12-05): one class on one landscape page, a
     * student a row and a subject a column, with the totals, the rank and the
     * result beside them. This is the sheet the exam controller signs and the
     * office keeps - the report cards are made from the same stored results,
     * so the two can never disagree.
     *
     * @return array<string, mixed>
     */
    public function tabulation(ResultSetup $setup, int $classId, ?int $sectionId = null): array
    {
        $class = SchoolClass::find($classId);
        $section = $sectionId ? Section::find($sectionId) : null;

        $rolls = Enrollment::query()
            ->where('academic_session_id', $setup->academic_session_id)
            ->where('school_class_id', $classId)
            ->pluck('roll_no', 'student_id');

        $results = $setup->results()
            ->where('school_class_id', $classId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->with(['student', 'section'])
            ->get()
            ->sortBy(fn (Result $r) => [(int) ($rolls[$r->student_id] ?? PHP_INT_MAX), $r->student?->first_name])
            ->values();

        // The columns: every subject anybody in the class was marked in, in
        // the order the engine wrote them. An optional subject is a column
        // too, blank for everyone who does not take it.
        $columns = [];

        foreach ($results as $result) {
            foreach ((array) $result->subjects as $line) {
                $columns[$line['id']] ??= [
                    'id' => (int) $line['id'],
                    'code' => $line['code'],
                    'name' => $line['name'],
                    'graded' => (bool) $line['graded'],
                    'part' => $line['part'],
                    'max' => $line['max'] ?? null,
                ];
            }
        }

        // Marked subjects first, then the graded ones: the totals to the
        // right of the grid only count the marked, so they sit together.
        uasort($columns, fn ($a, $b) => $a['graded'] <=> $b['graded']);

        $rows = $results->map(function (Result $result) use ($columns, $rolls) {
            $lines = collect((array) $result->subjects)->keyBy('id');

            return [
                'result' => $result,
                'student' => $result->student,
                'roll' => $rolls[$result->student_id] ?? null,
                'section' => $result->section,
                'cells' => collect($columns)->map(fn ($c) => $lines->get($c['id']))->all(),
            ];
        })->all();

        return [
            'school' => $this->context->school(),
            'setup' => $setup,
            'session' => $setup->academicSession?->name,
            'class' => $class,
            'section' => $section,
            'columns' => array_values($columns),
            'rows' => $rows,
            'summary' => $this->sheetSummary($results),
        ];
    }

    /**
     * The consolidated marksheet (M12-05): every result of the session side by
     * side, a student a row - Term 1, Term 2, Annual - so the year reads
     * across in one line. Only results that have been made are shown.
     *
     * @return array<string, mixed>
     */
    public function consolidated(int $classId, ?int $sectionId = null): array
    {
        $sessionId = $this->context->sessionId();
        $class = SchoolClass::find($classId);
        $section = $sectionId ? Section::find($sectionId) : null;

        $setups = ResultSetup::query()
            ->where('academic_session_id', $sessionId)
            ->whereNotNull('generated_at')
            ->whereHas('classes', fn ($q) => $q->whereKey($classId))
            ->ordered()
            ->get();

        $rolls = Enrollment::query()
            ->where('academic_session_id', $sessionId)
            ->where('school_class_id', $classId)
            ->pluck('roll_no', 'student_id');

        // Every result of this class across those setups, by student.
        $results = Result::query()
            ->whereIn('result_setup_id', $setups->pluck('id'))
            ->where('school_class_id', $classId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->with(['student', 'section'])
            ->get();

        $rows = $results->groupBy('student_id')
            ->map(fn (Collection $forStudent) => [
                'student' => $forStudent->first()->student,
                'section' => $forStudent->first()->section,
                'roll' => $rolls[$forStudent->first()->student_id] ?? null,
                // One cell a setup; null where that student has no result.
                'cells' => $setups->map(fn (ResultSetup $setup) => $forStudent->firstWhere('result_setup_id', $setup->id))->all(),
            ])
            ->sortBy(fn (array $row) => [(int) ($row['roll'] ?? PHP_INT_MAX), $row['student']?->first_name])
            ->values()
            ->all();

        return [
            'school' => $this->context->school(),
            'session' => AcademicSession::find($sessionId)?->name,
            'class' => $class,
            'section' => $section,
            'setups' => $setups->all(),
            'rows' => $rows,
            // The last made result is the one the year is judged on.
            'summary' => $this->sheetSummary($results->where('result_setup_id', $setups->last()?->id)->values()),
        ];
    }

    /**
     * What the office writes at the foot of a sheet: how many sat, how many
     * passed, and the best mark in the class.
     *
     * @param  Collection<int, Result>  $results
     * @return array<string, mixed>
     */
    private function sheetSummary(Collection $results): array
    {
        $decided = $results->whereNotIn('status', [Result::INCOMPLETE]);
        $passed = $decided->where('status', Result::PASS);
        $percents = $decided->pluck('percent')->filter(fn ($p) => $p !== null)->map(fn ($p) => (float) $p);

        return [
            'appeared' => $results->count(),
            'passed' => $passed->count(),
            'compartment' => $decided->where('status', Result::COMPARTMENT)->count(),
            'failed' => $decided->whereIn('status', [Result::FAIL, Result::NOT_ELIGIBLE])->count(),
            'incomplete' => $results->where('status', Result::INCOMPLETE)->count(),
            'pass_percent' => $decided->count() > 0 ? round($passed->count() / $decided->count() * 100, 2) : null,
            'highest' => $percents->max(),
            'average' => $percents->isNotEmpty() ? round($percents->avg(), 2) : null,
        ];
    }

    // ============================================================= engine

    /**
     * Every result of one class, ranked.
     *
     * @return list<array<string, mixed>>
     */
    public function classResults(ResultSetup $setup, SchoolClass $class): array
    {
        $weights = $this->weights($setup, $class->id);
        $exams = Exam::query()->whereKey(array_keys($weights))->get()->sortBy(fn (Exam $e) => $e->starts_on->toDateString())->values();

        $enrollments = Enrollment::query()
            ->with('student')
            ->where('academic_session_id', $setup->academic_session_id)
            ->where('school_class_id', $class->id)
            ->where('status', 'ACTIVE')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->values();

        if ($enrollments->isEmpty() || $exams->isEmpty()) {
            return [];
        }

        $ids = $enrollments->pluck('student_id');

        $subjects = $class->subjects()
            ->wherePivot('is_active', true)
            ->where('subjects.is_active', true)
            ->get()
            ->filter(fn (Subject $s) => $s->isShownIn('report_card'))
            ->values();

        $chosen = StudentSubject::query()
            ->where('academic_session_id', $setup->academic_session_id)
            ->whereIn('student_id', $ids)
            ->get(['student_id', 'subject_id'])
            ->groupBy('subject_id')
            ->map(fn (Collection $rows) => $rows->pluck('student_id')->map(fn ($id) => (int) $id)->all());

        // exam id => subject id => scores
        $scores = [];
        foreach ($exams as $exam) {
            foreach ($subjects as $subject) {
                $scores[$exam->id][$subject->id] = $this->entry->scores($exam, $class, $subject, $ids);
            }
        }

        // The board's rules for this class on the result's day - the last day
        // of its last exam (M01-05, ADR-019). Never the board's name.
        $profile = app(BoardProfileService::class)->versionFor($class, Carbon::parse($exams->last()->ends_on));
        $rules = BoardRules::normalise($profile?->rules);

        // Attendance from the start of the session to the end of the last exam.
        $attendance = $this->attendance->studentTotals(
            Carbon::parse($setup->loadMissing('academicSession')->academicSession?->starts_on ?? $exams->first()->starts_on),
            Carbon::parse($exams->last()->ends_on),
            $class->id,
        )->mapWithKeys(fn ($row) => [$row['student']->id => $row['percent']]);

        $rows = [];

        foreach ($enrollments as $enrollment) {
            $sid = (int) $enrollment->student_id;
            $lines = [];

            foreach ($subjects as $subject) {
                if ($subject->pivot->is_optional && ! in_array($sid, $chosen->get($subject->id, []), true)) {
                    continue;
                }

                $line = $this->subjectLine($subject, $class, $exams, $weights, $scores, $sid);

                if ($line !== null) {
                    $lines[] = $line;
                }
            }

            $rows[] = $this->summarise($setup, $class, $enrollment, $lines, $attendance->get($sid), $rules)
                + ['board_profile_version_id' => $profile?->id];
        }

        return $this->rank($rows);
    }

    /**
     * One subject of one student's result, or null when the subject is in
     * none of the result's exams.
     *
     * @param  Collection<int, Exam>  $exams
     * @param  array<int, float>  $weights
     * @return array<string, mixed>|null
     */
    private function subjectLine(Subject $subject, SchoolClass $class, Collection $exams, array $weights, array $scores, int $sid): ?array
    {
        $line = [
            'id' => $subject->id,
            'code' => $subject->code,
            'name' => $subject->name,
            'part' => $subject->partLabel() ?? (string) $subject->category,
            'part_code' => (string) $subject->category,
            'graded' => $subject->isGraded(),
            'exams' => [],
        ];

        if ($subject->isGraded()) {
            $grade = null;

            foreach ($exams as $exam) {
                $s = $scores[$exam->id][$subject->id] ?? null;

                if ($s === null) {
                    continue;
                }

                $row = $s['rows'][$sid] ?? null;
                $line['exams'][$exam->id] = [
                    'name' => $exam->name,
                    'grade' => $row['grade'] ?? null,
                    'absent' => (bool) ($row['absent'] ?? false),
                ];

                if ($row && ($row['complete'] ?? false)) {
                    $grade = $row;
                }
            }

            if ($line['exams'] === []) {
                return null;
            }

            return $line + [
                'grade' => $grade['grade'] ?? null,
                'remark' => $grade['remark'] ?? null,
                'absent' => (bool) ($grade['absent'] ?? false),
                'complete' => $grade !== null,
                'obtained' => null, 'max' => null, 'percent' => null,
                'pass_percent' => null, 'passed' => null,
            ];
        }

        $wSum = 0.0;
        $obtained = 0.0;
        $max = 0.0;
        $complete = true;
        $absent = true;
        $last = null;

        foreach ($exams as $exam) {
            $s = $scores[$exam->id][$subject->id] ?? null;

            if ($s === null || $s['max'] <= 0) {
                continue;
            }

            $row = $s['rows'][$sid] ?? ['total' => 0, 'complete' => false, 'absent' => false];
            $w = $weights[$exam->id] ?? 0.0;

            $line['exams'][$exam->id] = [
                'name' => $exam->name,
                'obtained' => round((float) $row['total'], 2),
                'max' => $s['max'],
                'absent' => (bool) $row['absent'],
                'weight' => $w,
            ];

            $complete = $complete && $row['complete'];
            $absent = $absent && $row['absent'];
            $wSum += $w;
            $obtained += $w * (float) $row['total'];
            $max += $w * $s['max'];
            $last = $exam;
        }

        if ($line['exams'] === [] || $wSum <= 0) {
            return null;
        }

        $obtained /= $wSum;
        $max /= $wSum;
        $percent = $max > 0 ? $obtained / $max * 100 : null;

        $band = $percent !== null && $complete
            ? $this->grades->versionFor($subject, $class, $last, marks: true)?->bandFor($percent)
            : null;

        $pass = $subject->pass_percent;

        return $line + [
            'obtained' => round($obtained, 2),
            'max' => round($max, 2),
            'percent' => $percent === null ? null : round($percent, 2),
            'grade' => $band?->grade,
            'remark' => $band?->remark,
            'absent' => $absent,
            'complete' => $complete,
            'pass_percent' => $pass,
            // Not decided while a mark is missing, or with no pass mark.
            'passed' => ! $complete || $pass === null ? null : round($percent ?? 0, 2) >= $pass,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function summarise(ResultSetup $setup, SchoolClass $class, Enrollment $enrollment, array $lines, ?float $attendance, array $rules = []): array
    {
        $lines = $this->counted($lines, BoardRules::normalise($rules));
        $marked = array_values(array_filter($lines, fn ($l) => ! $l['graded']));
        // The total and percentage are over the subjects counted; passing is
        // still every marked subject's own pass mark.
        $inTotal = array_values(array_filter($marked, fn ($l) => $l['counted']));
        $obtained = array_sum(array_column($inTotal, 'obtained'));
        $max = array_sum(array_column($inTotal, 'max'));
        $percent = $max > 0 ? round($obtained / $max * 100, 2) : null;
        $failed = count(array_filter($marked, fn ($l) => $l['passed'] === false));
        $incomplete = count(array_filter($lines, fn ($l) => ! $l['complete']));

        $status = match (true) {
            $incomplete > 0 => Result::INCOMPLETE,
            $setup->min_attendance !== null && $attendance !== null && $attendance < $setup->min_attendance => Result::NOT_ELIGIBLE,
            $failed === 0 => Result::PASS,
            $setup->compartment_limit !== null && $failed <= $setup->compartment_limit => Result::COMPARTMENT,
            default => Result::FAIL,
        };

        // The overall grade: on the scale of the first marked subject.
        $grade = null;
        if ($percent !== null && $inTotal !== [] && $status !== Result::INCOMPLETE) {
            $subject = Subject::find($inTotal[0]['id']);
            $lastExam = Exam::find(array_key_last($inTotal[0]['exams']));
            $grade = $subject && $lastExam ? $this->grades->versionFor($subject, $class, $lastExam, marks: true)?->bandFor($percent)?->grade : null;
        }

        return [
            'student_id' => (int) $enrollment->student_id,
            'school_class_id' => $class->id,
            'section_id' => $enrollment->section_id,
            'obtained' => round($obtained, 2),
            'max' => round($max, 2),
            'percent' => $percent,
            'grade' => $grade,
            'status' => $status,
            'failed_subjects' => $failed,
            'attendance_percent' => $attendance === null ? null : round($attendance, 2),
            'subjects' => $lines,
            'rank' => null,
            'section_rank' => null,
            '_roll' => $enrollment->roll_no,
        ];
    }

    /**
     * Which marked subjects the total is made of (M01-05): all of them, or -
     * when the board's rules say best of N - the subjects it always counts,
     * then the best of the rest by percentage until there are N. Each line
     * says whether it was counted, so the card and the tabulation can show
     * it. A line still being entered counts nothing yet and is left in.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array{best_of: ?int, always_counted: list<string>}  $rules
     * @return list<array<string, mixed>>
     */
    private function counted(array $lines, array $rules): array
    {
        $best = $rules['best_of'] ?? null;
        $marked = array_keys(array_filter($lines, fn ($l) => ! $l['graded']));

        if ($best === null || count($marked) <= $best) {
            return array_map(fn ($l) => $l + ['counted' => ! $l['graded']], $lines);
        }

        $always = array_map('strtoupper', $rules['always_counted'] ?? []);
        $first = array_values(array_filter($marked, fn ($i) => in_array(strtoupper((string) $lines[$i]['code']), $always, true)));
        $rest = array_values(array_diff($marked, $first));

        // Best percentage first; the order the subjects were listed breaks a tie.
        usort($rest, fn ($a, $b) => [($lines[$b]['percent'] ?? -1), $a] <=> [($lines[$a]['percent'] ?? -1), $b]);

        $chosen = array_slice([...$first, ...$rest], 0, max($best, count($first)));

        foreach ($lines as $i => $line) {
            $lines[$i]['counted'] = ! $line['graded'] && in_array($i, $chosen, true);
        }

        return $lines;
    }

    /**
     * Rank those who passed: 1, 1, 3. In the class, and in each section.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function rank(array $rows): array
    {
        $assign = function (array $keys, string $field) use (&$rows) {
            usort($keys, fn ($a, $b) => $rows[$b]['percent'] <=> $rows[$a]['percent']);
            $position = 0;
            $previous = null;
            $rank = 0;

            foreach ($keys as $key) {
                $position++;

                if ($rows[$key]['percent'] !== $previous) {
                    $rank = $position;
                    $previous = $rows[$key]['percent'];
                }

                $rows[$key][$field] = $rank;
            }
        };

        $passed = array_keys(array_filter($rows, fn ($r) => $r['status'] === Result::PASS && $r['percent'] !== null));
        $assign($passed, 'rank');

        foreach (collect($passed)->groupBy(fn ($k) => (int) $rows[$k]['section_id']) as $keys) {
            $assign($keys->all(), 'section_rank');
        }

        return array_map(function ($r) {
            unset($r['_roll']);

            return $r;
        }, $rows);
    }

    private function optionalNumber(mixed $value, int $min, int $max, string $field, string $message): ?int
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (! ctype_digit($value) || (int) $value < $min || (int) $value > $max) {
            throw DomainRefusal::forField($field, $message);
        }

        return (int) $value;
    }
}
