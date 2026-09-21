<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamSubject;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Lookups\LookupChoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Exam setup (M11-02): the exams a session holds, the classes that sit them,
 * and every paper - in the exam or not, a subject's own marks, and its date.
 *
 * The one writer of exams and papers (G-3). The rules that live here and
 * nowhere else:
 *
 *   - **which subjects can have a paper.** Only a subject ticked for *Exams and
 *     marks entry* on Subjects, and only in a class that runs it (owner's rule,
 *     2026-09-13). Untick Exams on a subject and its papers leave every exam -
 *     this screen, the publish check and the app's date sheet all read the same
 *     `examinable()` / `papers()` answer;
 *   - **what a paper is marked out of.** Its class's marks distribution
 *     (MarkDistributionService), except where the subject has its own number
 *     for a part; none at all for a graded subject;
 *   - **when it may be sat.** Inside the exam's days, never on a Sunday or a
 *     declared holiday (AttendanceService's own answer), and never at the same
 *     time as another paper for that class - unless the two are the same
 *     option group, which students sit side by side (Sanskrit or French);
 *   - **when a date sheet may go out.** Every class with a distribution, every
 *     paper that is sat dated, every marked paper worth something.
 *
 * No board rule is decided here (ADR-019).
 */
class ExamService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly AttendanceService $attendance,
        private readonly MarkDistributionService $marks,
    ) {}

    // ================================================================ exams

    /** @param  array<string, mixed>  $data */
    public function saveExam(array $data, ?Exam $exam = null, ?int $userId = null): Exam
    {
        RolloverService::assertOpen($exam?->academic_session_id ?? $this->context->sessionId());

        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw DomainRefusal::forField('name', __('An exam needs a name, like Half Yearly.'));
        }

        // The school's exam kind, or - from older callers - just the built-in
        // kind, which finds the value that behaves like it.
        $kind = LookupChoice::resolve(
            'exam_kind',
            isset($data['kind_code']) ? (string) $data['kind_code'] : null,
            in_array($data['kind'] ?? null, Exam::KINDS, true) ? $data['kind'] : null,
            $exam?->kind_code,
            $exam?->kind,
            'TERM',
            'kind_code',
        );

        // A term from the school's list; a number from an older caller is
        // the built-in "Term n".
        $term = $data['term_code'] ?? (isset($data['term']) && $data['term'] !== '' && $data['term'] !== null ? 'TERM_'.(int) $data['term'] : null);
        $term = $term === '' ? null : $term;

        if ($term !== null && ! in_array($term, $this->catalogue()->codes('exam_term'), true)) {
            throw DomainRefusal::forField('term_code', __('That term is not on the list. Add it under Settings → Lists → Exam terms.'));
        }

        $startsOn = $this->date($data['starts_on'] ?? null, 'starts_on', __('Give the day the exam starts.'));
        $endsOn = $this->date($data['ends_on'] ?? null, 'ends_on', __('Give the day the exam ends.'));

        if ($endsOn->lt($startsOn)) {
            throw DomainRefusal::forField('ends_on', __('An exam cannot end before it starts.'));
        }

        $session = $this->context->session();

        if ($session && ($startsOn->lt($session->starts_on) || $endsOn->gt($session->ends_on))) {
            throw DomainRefusal::forField('starts_on', __('The exam has to fall inside the :session session.', ['session' => $session->name]));
        }

        // Only this school's classes - the global scope filters the rest out.
        $classIds = SchoolClass::query()
            ->whereKey(collect($data['classes'] ?? [])->map(fn ($id) => (int) $id)->filter()->all())
            ->pluck('id');

        if ($classIds->isEmpty()) {
            throw DomainRefusal::forField('classes', __('Choose the classes that sit this exam.'));
        }

        $code = $this->codeFor(trim((string) ($data['code'] ?? '')), $name, $exam);

        $attributes = [
            'name' => $name,
            'code' => $code,
            'kind_code' => $kind[0],
            'kind' => $kind[1],
            'term_code' => $term,
            'starts_on' => $startsOn->toDateString(),
            'ends_on' => $endsOn->toDateString(),
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
        ];

        return DB::transaction(function () use ($exam, $attributes, $classIds, $startsOn, $endsOn, $userId) {
            if ($exam) {
                $this->assertClassesCanGo($exam, $classIds);
                $this->assertPapersStillFit($exam, $startsOn, $endsOn);
                $exam->update($attributes);
            } else {
                $exam = Exam::create($attributes + ['status' => Exam::DRAFT, 'created_by' => $userId]);
            }

            $exam->classes()->sync(
                $classIds->mapWithKeys(fn (int $id) => [$id => ['school_id' => $exam->school_id]])->all(),
            );

            // A class that no longer sits the exam has no distribution in it.
            ExamComponent::query()->where('exam_id', $exam->id)->whereNotIn('school_class_id', $classIds)->delete();

            return $exam->fresh('classes');
        });
    }

    /** A draft can go; a date sheet teachers have already seen cannot. */
    public function deleteExam(Exam $exam): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        if ($exam->isPublished()) {
            throw new DomainRefusal(__('Teachers can already see this date sheet. Take it back to draft first.'));
        }

        DB::transaction(fn () => $exam->delete());
    }

    /** Put the date sheet out - only once every paper is ready to be sat. */
    public function publish(Exam $exam, ?int $userId = null): Exam
    {
        if ($exam->isPublished()) {
            return $exam;
        }

        $distributions = $this->marks->forExam($exam);

        $unset = $exam->classes()->ordered()->get()->reject(fn (SchoolClass $class) => $distributions->has($class->id));

        if ($unset->isNotEmpty()) {
            throw new DomainRefusal(trans_choice(
                '{1}:class has no marks distribution for this exam yet. Set it on Marks distribution first.|[2,*]:class and :others more have no marks distribution for this exam yet. Set them on Marks distribution first.',
                $unset->count(),
                ['class' => $unset->first()->name, 'others' => $unset->count() - 1],
            ));
        }

        $papers = $this->papers($exam)->with('subject')->get();

        if ($papers->isEmpty()) {
            throw new DomainRefusal(__('No subjects are set for this exam yet. Set them on Exam subjects first.'));
        }

        // Only a paper with something to sit needs a day. A result made only of
        // class assessment and earlier tests has no paper to date.
        $undated = $papers->filter(fn (ExamSubject $paper) => $paper->exam_on === null
            && $distributions->get($paper->school_class_id, collect())->contains(fn (ExamComponent $part) => $part->isSat()))->count();

        if ($undated > 0) {
            throw new DomainRefusal(trans_choice(
                '{1}1 paper has no date yet. Date every paper before the date sheet goes out.|[2,*]:count papers have no date yet. Date every paper before the date sheet goes out.',
                $undated,
                ['count' => $undated],
            ));
        }

        $unmarked = $papers->filter(fn (ExamSubject $paper) => $paper->subject?->entersMarks()
            && $paper->totalFor($distributions->get($paper->school_class_id, collect())) === 0)->count();

        if ($unmarked > 0) {
            throw new DomainRefusal(trans_choice(
                '{1}1 marked paper is out of 0 marks.|[2,*]:count marked papers are out of 0 marks.',
                $unmarked,
                ['count' => $unmarked],
            ));
        }

        $exam->update(['status' => Exam::PUBLISHED, 'published_at' => now(), 'published_by' => $userId]);

        return $exam->fresh();
    }

    /** Back to draft, to change what teachers have already seen. */
    public function unpublish(Exam $exam): Exam
    {
        $exam->update(['status' => Exam::DRAFT]);

        return $exam->fresh();
    }

    // =============================================================== papers

    /**
     * The subjects a class can be examined in: ticked for *Exams and marks
     * entry* on Subjects, active, and run by the class. Optional subjects are
     * in - they are sat by the students who chose them.
     *
     * @return Collection<int, Subject>
     */
    public function examinable(SchoolClass $class): Collection
    {
        return $class->subjects()
            ->shownIn('exams')
            ->where('subjects.is_active', true)
            ->wherePivot('is_active', true)
            ->get();
    }

    /**
     * Every paper of an exam that still counts: its subject is still ticked for
     * exams and still run by the class. A paper whose subject was since taken
     * off exams stays in the table - nothing is lost if the tick comes back -
     * but nothing reads it.
     *
     * @return Builder<ExamSubject>
     */
    public function papers(Exam $exam): Builder
    {
        return ExamSubject::query()
            ->where('exam_subjects.exam_id', $exam->id)
            ->whereHas('subject', fn (Builder $q) => $q->shownIn('exams')->where('is_active', true))
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('class_subject')
                ->whereColumn('class_subject.school_class_id', 'exam_subjects.school_class_id')
                ->whereColumn('class_subject.subject_id', 'exam_subjects.subject_id')
                ->where('class_subject.is_active', true));
    }

    /**
     * One class's list for Exam subjects: every subject it can be examined in,
     * and its paper if it has one.
     *
     * @return Collection<int, array{subject: Subject, paper: ?ExamSubject}>
     */
    public function papersFor(Exam $exam, SchoolClass $class): Collection
    {
        $subjects = $this->examinable($class);

        $papers = ExamSubject::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->whereIn('subject_id', $subjects->pluck('id'))
            ->get()
            ->keyBy('subject_id');

        return $subjects->map(fn (Subject $subject) => [
            'subject' => $subject,
            'paper' => $papers->get($subject->id)?->setRelation('subject', $subject),
        ])->values();
    }

    /** Put a subject into the exam for a class, marked the way its class is. */
    public function includePaper(Exam $exam, SchoolClass $class, Subject $subject): ExamSubject
    {
        $this->assertSits($exam, $class, $subject);

        return ExamSubject::query()->firstOrCreate(
            ['exam_id' => $exam->id, 'school_class_id' => $class->id, 'subject_id' => $subject->id],
        );
    }

    /** Take a subject out of the exam for a class. */
    public function excludePaper(Exam $exam, SchoolClass $class, Subject $subject): void
    {
        ExamSubject::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->where('subject_id', $subject->id)
            ->delete();
    }

    /**
     * Save one paper: the subject's own marks, its date and times. Saving a
     * paper puts the subject into the exam for that class if it was not already.
     *
     * `marks` is {component id: marks}. Blank, or the class's own number, is
     * "as the class" and stores nothing; 0 is "this part is not in this
     * subject". A date can go in before anything else - publishing is where a
     * paper has to be whole.
     *
     * @param  array<string, mixed>  $data
     */
    public function savePaper(Exam $exam, SchoolClass $class, Subject $subject, array $data): ExamSubject
    {
        RolloverService::assertOpen($exam->academic_session_id);

        $this->assertSits($exam, $class, $subject);

        $own = null;

        // A graded subject is given a grade, so its paper holds no marks at all.
        if ($subject->entersMarks()) {
            $given = (array) ($data['marks'] ?? []);
            $own = [];

            foreach ($this->marks->components($exam, $class) as $part) {
                $raw = trim((string) ($given[$part->id] ?? ''));

                if ($raw === '') {
                    continue;
                }

                if (! ctype_digit($raw) || (int) $raw > 999) {
                    throw DomainRefusal::forField("marks.{$part->id}", __(':part is a whole number from 0 to 999 — or blank for the class’s :marks.', [
                        'part' => $part->title,
                        'marks' => $part->marks,
                    ]));
                }

                if ((int) $raw !== $part->marks) {
                    $own[$part->id] = (int) $raw;
                }
            }

            $own = $own ?: null;
        }

        $examOn = null;

        if (($data['exam_on'] ?? null) !== null && $data['exam_on'] !== '') {
            $examOn = $this->date($data['exam_on'], 'exam_on', '');

            if ($examOn->lt($exam->starts_on) || $examOn->gt($exam->ends_on)) {
                throw DomainRefusal::forField('exam_on', __(':exam runs from :from to :to.', [
                    'exam' => $exam->name,
                    'from' => $exam->starts_on->format('d/m/Y'),
                    'to' => $exam->ends_on->format('d/m/Y'),
                ]));
            }

            // The same answer the attendance register gives: Sundays, declared
            // holidays, days outside the session.
            if ($closed = $this->attendance->closedReason($examOn)) {
                throw DomainRefusal::forField('exam_on', __('The school is shut on :date — :reason.', [
                    'date' => $examOn->format('d/m/Y'),
                    'reason' => $closed,
                ]));
            }
        }

        $startsAt = $this->time($data['starts_at'] ?? null, 'starts_at');
        $endsAt = $this->time($data['ends_at'] ?? null, 'ends_at');

        if (($startsAt === null) !== ($endsAt === null)) {
            throw DomainRefusal::forField($startsAt === null ? 'starts_at' : 'ends_at', __('Give the paper a start and an end time, or neither.'));
        }

        if ($startsAt !== null && $endsAt <= $startsAt) {
            throw DomainRefusal::forField('ends_at', __('A paper has to end after it starts.'));
        }

        if ($startsAt !== null && $examOn === null) {
            throw DomainRefusal::forField('exam_on', __('A time needs a date.'));
        }

        if ($examOn && $startsAt) {
            $this->assertNoClash($exam, $class, $subject, $examOn, $startsAt, $endsAt);
        }

        return ExamSubject::query()->updateOrCreate(
            ['exam_id' => $exam->id, 'school_class_id' => $class->id, 'subject_id' => $subject->id],
            [
                'marks' => $own,
                'exam_on' => $examOn?->toDateString(),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ],
        );
    }

    /**
     * Copy one class's papers to others in the same exam - each subject's own
     * marks, and the dates and times as well if asked.
     *
     * Only subjects the other class is examined in are copied. A subject's own
     * number goes to the part of the same name in the other class; where that
     * class has no such part, it is marked the way that class is. Where a date
     * would clash or cannot be used for that class, the rest still goes across
     * and the date is left to set - counted in `undated`.
     *
     * @param  list<int>  $toClassIds
     * @return array{copied: int, undated: int}
     */
    public function copyPapers(Exam $exam, SchoolClass $from, array $toClassIds, bool $withSchedule): array
    {
        $source = $this->papers($exam)->where('school_class_id', $from->id)->with('subject')->get();

        if ($source->isEmpty()) {
            throw new DomainRefusal(__(':class has no papers to copy yet.', ['class' => $from->name]));
        }

        $fromParts = $this->marks->components($exam, $from);

        $targets = $exam->classes()
            ->whereIn('school_classes.id', $toClassIds)
            ->where('school_classes.id', '!=', $from->id)
            ->get();

        $copied = 0;
        $undated = 0;

        foreach ($targets as $class) {
            $examinable = $this->examinable($class)->keyBy('id');
            $byTitle = $this->marks->components($exam, $class)->keyBy(fn (ExamComponent $part) => mb_strtolower($part->title));

            foreach ($source as $paper) {
                $subject = $examinable->get($paper->subject_id);

                if (! $subject) {
                    continue;
                }

                $values = $paper->marksFor($fromParts);
                $marks = [];

                foreach ($fromParts as $part) {
                    if ($match = $byTitle->get(mb_strtolower($part->title))) {
                        $marks[$match->id] = (string) ($values[$part->id] ?? '');
                    }
                }

                $existing = ExamSubject::query()
                    ->where('exam_id', $exam->id)
                    ->where('school_class_id', $class->id)
                    ->where('subject_id', $subject->id)
                    ->first();

                $schedule = $withSchedule
                    ? ['exam_on' => $paper->exam_on?->toDateString(), 'starts_at' => $paper->startsAt(), 'ends_at' => $paper->endsAt()]
                    : ['exam_on' => $existing?->exam_on?->toDateString(), 'starts_at' => $existing?->startsAt(), 'ends_at' => $existing?->endsAt()];

                try {
                    $this->savePaper($exam, $class, $subject, ['marks' => $marks] + $schedule);
                } catch (DomainRefusal) {
                    // The schedule does not fit this class: the marks still go.
                    $this->savePaper($exam, $class, $subject, ['marks' => $marks, 'exam_on' => null, 'starts_at' => null, 'ends_at' => null]);
                    $undated++;
                }

                $copied++;
            }
        }

        return ['copied' => $copied, 'undated' => $undated];
    }

    // ================================================================ reads

    /** @return Collection<int, Exam> this session's exams, soonest first */
    public function exams(): Collection
    {
        return Exam::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->with('classes')
            ->ordered()
            ->get();
    }

    /**
     * For each class that sits the exam: how many subjects it can be examined
     * in, how many papers are set, how many of those are dated, and whether
     * its marks distribution is set.
     *
     * @return Collection<int, array{class: SchoolClass, subjects: int, papers: int, dated: int, distributed: bool}>
     */
    public function overview(Exam $exam): Collection
    {
        $papers = $this->papers($exam)->get()->groupBy('school_class_id');
        $distributions = $this->marks->forExam($exam);

        return $exam->classes()->ordered()->get()->map(function (SchoolClass $class) use ($papers, $distributions) {
            $own = $papers->get($class->id, collect());

            return [
                'class' => $class,
                'subjects' => $this->examinable($class)->count(),
                'papers' => $own->count(),
                'dated' => $own->whereNotNull('exam_on')->count(),
                'distributed' => $distributions->has($class->id),
            ];
        });
    }

    /** The numbers on the Exams page. */
    public function summary(): array
    {
        $exams = $this->exams();
        $today = CarbonImmutable::today();

        $undated = $exams->sum(fn (Exam $exam) => $this->papers($exam)->whereNull('exam_on')->count());

        return [
            'exams' => $exams->count(),
            'published' => $exams->where('status', Exam::PUBLISHED)->count(),
            'next' => $exams->first(fn (Exam $exam) => $exam->ends_on->gte($today)),
            'undated' => $undated,
        ];
    }

    /**
     * A published date sheet for one class, day by day - what the app shows a
     * teacher or a parent. Each paper carries its class's parts as `parts`.
     *
     * @return Collection<int, ExamSubject>
     */
    public function dateSheet(Exam $exam, SchoolClass $class): Collection
    {
        if (! $exam->isPublished()) {
            throw new DomainRefusal(__('The date sheet for :exam is not out yet.', ['exam' => $exam->name]));
        }

        // An empty sheet would read as "no exams for you"; this class simply
        // does not sit it, and says so.
        if (! $exam->classes()->where('school_classes.id', $class->id)->exists()) {
            throw new DomainRefusal(__(':class does not sit :exam.', ['class' => $class->name, 'exam' => $exam->name]));
        }

        $parts = $this->marks->components($exam, $class);

        return $this->papers($exam)
            ->where('school_class_id', $class->id)
            ->with('subject')
            ->orderBy('exam_on')
            ->orderBy('starts_at')
            ->get()
            ->each(fn (ExamSubject $paper) => $paper->setRelation('parts', $parts));
    }

    // ============================================================== guards

    private function assertSits(Exam $exam, SchoolClass $class, Subject $subject): void
    {
        if (! $exam->classes()->where('school_classes.id', $class->id)->exists()) {
            throw new DomainRefusal(__(':class does not sit :exam.', ['class' => $class->name, 'exam' => $exam->name]));
        }

        if (! $this->examinable($class)->contains('id', $subject->id)) {
            throw new DomainRefusal(__(':subject has no paper in :class — it has to run in the class and be ticked for Exams on Subjects.', [
                'subject' => $subject->name,
                'class' => $class->name,
            ]));
        }
    }

    /** @param  Collection<int, int>  $classIds */
    private function assertClassesCanGo(Exam $exam, Collection $classIds): void
    {
        $leaving = $exam->classes()->pluck('school_classes.id')->diff($classIds);

        if ($leaving->isEmpty()) {
            return;
        }

        $set = ExamSubject::query()
            ->where('exam_id', $exam->id)
            ->whereIn('school_class_id', $leaving)
            ->with('schoolClass')
            ->get()
            ->groupBy('school_class_id');

        if ($set->isNotEmpty()) {
            $papers = $set->first();

            throw DomainRefusal::forField('classes', trans_choice(
                '{1}:class has 1 paper set in this exam. Take it out on Exam subjects first.|[2,*]:class has :count papers set in this exam. Take them out on Exam subjects first.',
                $papers->count(),
                ['class' => $papers->first()->schoolClass?->name, 'count' => $papers->count()],
            ));
        }
    }

    private function assertPapersStillFit(Exam $exam, CarbonImmutable $startsOn, CarbonImmutable $endsOn): void
    {
        $outside = ExamSubject::query()
            ->where('exam_id', $exam->id)
            ->whereNotNull('exam_on')
            ->where(fn ($q) => $q
                ->whereDate('exam_on', '<', $startsOn->toDateString())
                ->orWhereDate('exam_on', '>', $endsOn->toDateString()))
            ->count();

        if ($outside > 0) {
            throw DomainRefusal::forField('starts_on', trans_choice(
                '{1}1 paper is dated outside those days. Move it first.|[2,*]:count papers are dated outside those days. Move them first.',
                $outside,
                ['count' => $outside],
            ));
        }
    }

    /**
     * No two papers for one class at once - in this exam or any other exam of
     * the session. Two subjects of the same option group are the exception:
     * students sit Sanskrit or French in the same slot, never both.
     */
    private function assertNoClash(Exam $exam, SchoolClass $class, Subject $subject, CarbonImmutable $on, string $startsAt, string $endsAt): void
    {
        $groups = DB::table('class_subject')
            ->where('school_class_id', $class->id)
            ->pluck('option_group', 'subject_id');

        $mine = $groups->get($subject->id);

        $clash = ExamSubject::query()
            ->whereHas('exam', fn (Builder $q) => $q->where('academic_session_id', $exam->academic_session_id))
            ->where('school_class_id', $class->id)
            ->whereDate('exam_on', $on->toDateString())
            ->whereNotNull('starts_at')
            ->where('starts_at', '<', $endsAt.':00')
            ->where('ends_at', '>', $startsAt.':00')
            ->whereNot(fn ($q) => $q->where('exam_id', $exam->id)->where('subject_id', $subject->id))
            ->with(['subject', 'exam'])
            ->get()
            ->first(fn (ExamSubject $other) => ! ($mine !== null && $groups->get($other->subject_id) === $mine));

        if ($clash) {
            throw DomainRefusal::forField('starts_at', __(':class already sits :subject from :from to :to on :date (:exam).', [
                'class' => $class->name,
                'subject' => $clash->subject?->name,
                'from' => $clash->startsAt(),
                'to' => $clash->endsAt(),
                'date' => $on->format('d/m/Y'),
                'exam' => $clash->exam?->name,
            ]));
        }
    }

    // ============================================================= helpers

    /**
     * The code a school typed, or one made from the name. A typed code that is
     * already taken is refused; a made one gets a number, because nobody chose
     * it and nobody should be told off for it.
     */
    private function codeFor(string $given, string $name, ?Exam $exam): string
    {
        $sessionId = $this->context->sessionId();
        $taken = fn (string $code) => Exam::query()
            ->where('academic_session_id', $sessionId)
            ->where('code', $code)
            ->when($exam, fn ($q) => $q->whereKeyNot($exam->id))
            ->exists();

        $normalise = fn (string $value) => trim(substr(strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', $value)), 0, 16), '_');

        if ($given !== '') {
            $code = $normalise($given);

            if ($code === '' || $taken($code)) {
                throw DomainRefusal::forField('code', __('Another exam this session already uses the code :code.', ['code' => $code ?: $given]));
            }

            return $code;
        }

        $base = $normalise($name) ?: 'EXAM';
        $code = $base;

        for ($n = 2; $taken($code); $n++) {
            $code = $base.'_'.$n;
        }

        return $code;
    }

    private function date(mixed $value, string $field, string $missing): CarbonImmutable
    {
        if ($value === null || $value === '') {
            throw DomainRefusal::forField($field, $missing);
        }

        try {
            return CarbonImmutable::parse((string) $value)->startOfDay();
        } catch (Throwable) {
            throw DomainRefusal::forField($field, __('That is not a date.'));
        }
    }

    /** "HH:MM", null for blank; anything else is refused rather than guessed. */
    private function time(mixed $value, string $field): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $value = substr($value, 0, 5);

        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
            throw DomainRefusal::forField($field, __('That is not a time — use 09:30.'));
        }

        return $value;
    }

    private function catalogue(): LookupCatalogue
    {
        return app(LookupCatalogue::class);
    }
}
