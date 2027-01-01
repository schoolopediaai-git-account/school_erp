<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamSubject;
use App\Models\Holiday;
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
 *   - **where it prints.** Its place in the class's marksheet order, typed
 *     on Exam subjects (orderPaper) - the order results, report cards and
 *     marks entry list subjects in;
 *   - **when it is sat - if anybody says.** Exam subjects no longer asks
 *     for a date or a time (owner, 2026-09-23). A paper dated by another
 *     caller is still held to the session, Sundays, holidays and clashes, and
 *     its exam's days follow its dates (syncDates);
 *   - **when a date sheet may go out.** Every class with a distribution, at
 *     least one paper, every marked paper worth something. No date needed.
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

        // Nothing asks for a kind or a term any more (owner, 2026-09-23). An
        // exam already set keeps its own; a new one is a term exam, and an
        // older caller that still sends one is heard.
        $kind = LookupChoice::resolve(
            'exam_kind',
            isset($data['kind_code']) ? (string) $data['kind_code'] : null,
            in_array($data['kind'] ?? null, Exam::KINDS, true) ? $data['kind'] : null,
            $exam?->kind_code,
            $exam?->kind,
            'TERM',
            'kind_code',
        );

        $term = array_key_exists('term_code', $data) || array_key_exists('term', $data)
            ? ($data['term_code'] ?? (isset($data['term']) && $data['term'] !== '' ? 'TERM_'.(int) $data['term'] : null))
            : $exam?->term_code;
        $term = $term === '' ? null : $term;

        if ($term !== null && ! in_array($term, $this->catalogue()->codes('exam_term'), true)) {
            throw DomainRefusal::forField('term_code', __('That term is not on the list. Add it under Settings → Lists → Exam terms.'));
        }

        // Only this school's classes - the global scope filters the rest out.
        $classIds = SchoolClass::query()
            ->whereKey(collect($data['classes'] ?? [])->map(fn ($id) => (int) $id)->filter()->all())
            ->pluck('id');

        // The exam's form asks only its name (owner, 2026-12-04): with no
        // classes sent, a new exam has none yet and a saved one keeps its own.
        $classesGiven = array_key_exists('classes', $data);

        if ($classesGiven && $classIds->isEmpty()) {
            throw DomainRefusal::forField('classes', __('Choose the classes that sit this exam.'));
        }

        $code = $this->codeFor(trim((string) ($data['code'] ?? '')), $name, $exam);

        $attributes = [
            'name' => $name,
            'code' => $code,
            'kind_code' => $kind[0],
            'kind' => $kind[1],
            'term_code' => $term,
            'note' => trim((string) ($data['note'] ?? $exam?->note ?? '')) ?: null,
        ];

        return DB::transaction(function () use ($exam, $attributes, $classIds, $classesGiven, $userId) {
            if ($exam) {
                if ($classesGiven) {
                    $this->assertClassesCanGo($exam, $classIds);
                }

                $exam->update($attributes);
            } else {
                $exam = Exam::create($attributes + ['status' => Exam::DRAFT, 'created_by' => $userId]);
            }

            if ($classesGiven) {
                $leaving = $exam->classes()->pluck('school_classes.id')->diff($classIds)->values()->all();

                if ($leaving !== []) {
                    $exam->classes()->detach($leaving);
                }

                $this->addClasses($exam, $classIds->all());

                // A class that no longer sits the exam has no distribution in it.
                ExamComponent::query()->where('exam_id', $exam->id)->whereNotIn('school_class_id', $classIds)->delete();
            }

            return $exam->fresh('classes');
        });
    }

    /**
     * Put classes into an exam. A class new to it gets its own exam subjects
     * (ExamSubjectListService). A class already in it is left as it is.
     *
     * @param  list<int|string>  $classIds
     */
    public function addClasses(Exam $exam, array $classIds): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        $new = SchoolClass::query()
            ->whereKey(array_map('intval', $classIds))
            ->whereNotIn('id', $exam->classes()->pluck('school_classes.id'))
            ->get();

        foreach ($new as $class) {
            $exam->classes()->attach($class->id, ['school_id' => $exam->school_id]);
            app(ExamSubjectListService::class)->fill($exam, $class);
        }
    }

    /**
     * Take a class out of an exam, with its papers and marks distribution.
     * Not once its marks are entered, nor while another exam takes its marks.
     */
    public function removeClass(Exam $exam, SchoolClass $class): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        if (in_array($class->id, $this->marks->markedClassIds($exam), true)) {
            throw new DomainRefusal(__('Marks are already entered for :class in :exam, so it cannot be removed.', ['class' => $class->name, 'exam' => $exam->name]));
        }

        $taker = ExamComponent::query()
            ->with('exam')
            ->where('source', ExamComponent::CARRIED)
            ->where('school_class_id', $class->id)
            ->where('exam_id', '!=', $exam->id)
            ->get()
            ->first(fn (ExamComponent $part) => $part->exam && in_array($exam->id, array_map('intval', $part->carried_from ?? []), true));

        if ($taker) {
            throw new DomainRefusal(__(':part of :other takes its marks from :exam. Change that part first.', ['part' => $taker->title, 'other' => $taker->exam->name, 'exam' => $exam->name]));
        }

        DB::transaction(function () use ($exam, $class) {
            ExamSubject::query()->where('exam_id', $exam->id)->where('school_class_id', $class->id)->delete();
            ExamComponent::query()->where('exam_id', $exam->id)->where('school_class_id', $class->id)->delete();
            $exam->classes()->detach($class->id);
            $this->syncDates($exam);
        });
    }

    /**
     * Save one marks distribution for several exams and classes at once, all
     * or nothing. A class not yet in an exam is put into it.
     *
     * @param  list<int|string>  $examIds
     * @param  list<int|string>  $classIds
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function saveDistribution(array $examIds, array $classIds, array $rows, ?string $pattern = null): int
    {
        $exams = Exam::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->whereKey(array_map('intval', $examIds))
            ->get();

        if ($exams->isEmpty()) {
            throw DomainRefusal::forField('exams', __('Tick the exams these marks are for.'));
        }

        if (! SchoolClass::query()->whereKey(array_map('intval', $classIds))->exists()) {
            throw DomainRefusal::forField('classes', __('Tick the classes this distribution is for.'));
        }

        return DB::transaction(function () use ($exams, $classIds, $rows, $pattern) {
            $saved = 0;

            foreach ($exams as $exam) {
                $this->addClasses($exam, $classIds);
                $saved += $this->marks->save($exam, $classIds, $rows, $pattern);
            }

            return $saved;
        });
    }

    /** An exam can go until marks are entered for it - they would go with it. */
    public function deleteExam(Exam $exam): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        if ($this->marks->markedClassIds($exam) !== []) {
            throw new DomainRefusal(__('Marks are already entered for :exam, so it cannot be removed.', ['exam' => $exam->name]));
        }

        // A part of another exam that takes marks from this one (PT from
        // PT-1, PT-2, PT-3) stops taking them from it. A part left with no
        // exam to take from is the person's to change first.
        $takers = ExamComponent::query()
            ->with('exam')
            ->where('source', ExamComponent::CARRIED)
            ->where('exam_id', '!=', $exam->id)
            ->get()
            ->filter(fn (ExamComponent $part) => in_array($exam->id, array_map('intval', $part->carried_from ?? []), true));

        foreach ($takers as $part) {
            if (count($part->carried_from ?? []) === 1) {
                throw new DomainRefusal(__(':part of :other takes its marks only from :exam. Change that part on Marks distribution first.', [
                    'part' => $part->title, 'other' => $part->exam?->name, 'exam' => $exam->name,
                ]));
            }
        }

        DB::transaction(function () use ($exam, $takers) {
            foreach ($takers as $part) {
                $left = array_values(array_diff(array_map('intval', $part->carried_from), [$exam->id]));

                $part->update([
                    'carried_from' => $left,
                    // Best 2 of 2 is all of them.
                    'best_of' => $part->best_of && $part->best_of < count($left) ? $part->best_of : null,
                ]);
            }

            $exam->delete();
        });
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

        // No paper needs a date to go out (owner, 2026-09-23): Exam subjects
        // sets which subjects are in the exam and their order, nothing else.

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
        ])->sortBy(fn (array $row) => self::placing($row['paper'], $row['subject']))->values();
    }

    /**
     * Where a subject sits in a class's marksheet order: papers in the exam
     * first, those placed on Exam subjects by their place, the rest in the
     * Subjects list's own order; subjects not in the exam after all of them.
     *
     * @return list<int|string>
     */
    public static function placing(?ExamSubject $paper, Subject $subject): array
    {
        return [
            $paper ? 0 : 1,
            $paper?->sort_order ?? PHP_INT_MAX,
            (int) $subject->sort_order,
            $subject->name,
        ];
    }

    /**
     * A paper's place in its class's marksheet order, as typed on Exam
     * subjects - 1 first. Blank puts it after the numbered ones; two papers
     * with the same number print in the Subjects list's order.
     */
    public function orderPaper(Exam $exam, SchoolClass $class, Subject $subject, mixed $order): ExamSubject
    {
        $paper = ExamSubject::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->where('subject_id', $subject->id)
            ->first();

        if (! $paper) {
            throw DomainRefusal::forField('order', __(':subject is not in :exam for :class — tick it first.', ['subject' => $subject->name, 'exam' => $exam->name, 'class' => $class->name]));
        }

        $order = trim((string) $order);

        if ($order !== '' && (! ctype_digit($order) || (int) $order < 1 || (int) $order > 99)) {
            throw DomainRefusal::forField('order', __('The order is a number from 1 to 99 — 1 prints first.'));
        }

        $paper->update(['sort_order' => $order === '' ? null : (int) $order]);

        return $paper;
    }

    /**
     * Move one paper a place up (-1) or down (+1) in its class's marksheet
     * order. Every paper of the class is numbered afresh, 1, 2, 3, so the
     * order written down is exactly the order on screen.
     */
    public function movePaper(Exam $exam, SchoolClass $class, Subject $subject, int $direction): void
    {
        $papers = $this->papersFor($exam, $class)->filter(fn (array $row) => $row['paper'] !== null)->values();
        $from = $papers->search(fn (array $row) => $row['subject']->id === $subject->id);

        if ($from === false) {
            throw new DomainRefusal(__(':subject is not in :exam for :class.', ['subject' => $subject->name, 'exam' => $exam->name, 'class' => $class->name]));
        }

        $to = $from + ($direction < 0 ? -1 : 1);

        if ($to < 0 || $to >= $papers->count()) {
            return;
        }

        $order = $papers->all();
        [$order[$from], $order[$to]] = [$order[$to], $order[$from]];

        DB::transaction(function () use ($order) {
            foreach (array_values($order) as $i => $row) {
                $row['paper']->update(['sort_order' => $i + 1]);
            }
        });
    }

    /**
     * Put a class's papers in the order dragged on Exam subjects, numbered
     * 1, 2, 3 afresh. Papers not in $subjectIds (another section's) keep
     * their places.
     *
     * @param  list<int|string>  $subjectIds  the moved papers, first first
     */
    public function reorderPapers(Exam $exam, SchoolClass $class, array $subjectIds): void
    {
        $papers = $this->papersFor($exam, $class)->filter(fn (array $row) => $row['paper'] !== null)->values();
        $order = self::mergeOrder($papers->map(fn (array $row) => (int) $row['subject']->id)->all(), $subjectIds);
        $byId = $papers->keyBy(fn (array $row) => (int) $row['subject']->id);

        DB::transaction(function () use ($order, $byId) {
            foreach ($order as $i => $id) {
                $byId[$id]['paper']->update(['sort_order' => $i + 1]);
            }
        });
    }

    /**
     * The current order with the moved ids put, in their new order, into the
     * places they held; ids not in the current order are ignored.
     *
     * @param  list<int>  $current
     * @param  list<int|string>  $moved
     * @return list<int>
     */
    public static function mergeOrder(array $current, array $moved): array
    {
        $moved = array_values(array_unique(array_intersect(array_map('intval', $moved), $current)));
        $next = 0;
        $order = [];

        foreach ($current as $id) {
            $order[] = in_array($id, $moved, true) ? $moved[$next++] : $id;
        }

        return $order;
    }

    /** Put a subject into the exam for a class, marked the way its class is. */
    public function includePaper(Exam $exam, SchoolClass $class, Subject $subject): ExamSubject
    {
        $this->assertSits($exam, $class, $subject);

        // A subject put into the exam goes to the end of the marksheet order.
        $last = (int) ExamSubject::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->max('sort_order');

        return ExamSubject::query()->firstOrCreate(
            ['exam_id' => $exam->id, 'school_class_id' => $class->id, 'subject_id' => $subject->id],
            ['sort_order' => $last + 1],
        );
    }

    /** Take a subject out of the exam for a class. */
    public function excludePaper(Exam $exam, SchoolClass $class, Subject $subject): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        // Its marks would stay in the database where no screen shows them.
        if ($this->hasMarks($exam, $class, $subject)) {
            throw new DomainRefusal(__('Marks are already entered for :subject in :exam, so it cannot be taken out.', ['subject' => $subject->name, 'exam' => $exam->name]));
        }

        ExamSubject::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->where('subject_id', $subject->id)
            ->delete();

        $this->syncDates($exam);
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

        [$examOn, $startsAt, $endsAt] = $this->when($exam, $class, $subject, $data);

        $paper = ExamSubject::query()->updateOrCreate(
            ['exam_id' => $exam->id, 'school_class_id' => $class->id, 'subject_id' => $subject->id],
            [
                'marks' => $own,
                'exam_on' => $examOn?->toDateString(),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ],
        );

        $this->syncDates($exam);

        return $paper;
    }

    /**
     * One subject's marks split in an exam for a class (Exam subjects ->
     * Marks split): every part of the class's split with what the class is
     * marked out of and what this subject is - its own number where it has
     * one. Null when the subject has no paper, or is graded.
     *
     * @return array{own: bool, locked: ?string, total: int, parts: list<array{id: int, title: string, source: string, class: int, marks: int}>}|null
     */
    public function subjectSplit(Exam $exam, SchoolClass $class, Subject $subject): ?array
    {
        $paper = $this->papers($exam)->where('school_class_id', $class->id)->where('subject_id', $subject->id)->with('subject')->first();

        if (! $paper || $paper->subject->isGraded()) {
            return null;
        }

        $parts = $this->marks->components($exam, $class);
        $values = $paper->marksFor($parts);

        return [
            'own' => ($paper->marks ?? []) !== [],
            'locked' => $this->splitLock($exam, $class, $subject),
            'total' => array_sum($values),
            'parts' => $parts->map(fn (ExamComponent $p) => [
                'id' => (int) $p->id,
                'title' => (string) $p->title,
                'source' => (string) $p->source,
                'class' => (int) $p->marks,
                'marks' => (int) $values[$p->id],
            ])->values()->all(),
        ];
    }

    /**
     * Give one subject its own marks split in an exam for a class - IT's
     * Theory 50 + Practical 50 beside the class's PT, MA, Portfolio, SE and
     * Annual exam. `marks` is {class part id: marks}: 0 leaves the part out
     * of this subject, blank keeps the class's number. `add` is parts only
     * this subject has, {part type code: marks}; each becomes a part of the
     * class's split worth 0, so no other subject changes.
     *
     * Not once marks are entered for the subject - they were typed against
     * the split as it is.
     *
     * @param  array<int|string, mixed>  $marks
     * @param  array<string, mixed>  $add
     */
    public function saveSubjectSplit(Exam $exam, SchoolClass $class, Subject $subject, array $marks, array $add = []): ExamSubject
    {
        RolloverService::assertOpen($exam->academic_session_id);

        if ($why = $this->splitLock($exam, $class, $subject)) {
            throw new DomainRefusal($why);
        }

        $paper = $this->papers($exam)->where('school_class_id', $class->id)->where('subject_id', $subject->id)->first()
            ?? throw new DomainRefusal(__(':subject is not in :exam for :class — tick it in first.', ['subject' => $subject->name, 'exam' => $exam->name, 'class' => $class->name]));

        return DB::transaction(function () use ($exam, $class, $subject, $marks, $add, $paper) {
            foreach ($add as $code => $value) {
                $value = trim((string) $value);

                if ($value === '') {
                    continue;
                }

                if (! ctype_digit($value) || (int) $value < 1 || (int) $value > 999) {
                    throw DomainRefusal::forField("add.{$code}", __('A part added for this subject needs its marks — a whole number from 1 to 999.'));
                }

                $marks[$this->marks->subjectPart($exam, $class, (string) $code)->id] = $value;
            }

            // What the subject comes to, part by part, before it is kept.
            $parts = $this->marks->components($exam, $class);
            $total = 0;
            $written = 0;

            foreach ($parts as $part) {
                $raw = trim((string) ($marks[$part->id] ?? ''));
                $value = $raw === '' ? $part->marks : (int) $raw;

                if ($raw !== '' && (! ctype_digit($raw) || (int) $raw > 999)) {
                    throw DomainRefusal::forField("marks.{$part->id}", __(':part is a whole number from 0 to 999 — or blank for the class’s :marks.', ['part' => $part->title, 'marks' => $part->marks]));
                }

                $total += $value;

                if ($part->source === ExamComponent::WRITTEN && $value > 0 && ++$written > 1) {
                    throw DomainRefusal::forField("marks.{$part->id}", __('Only one part of a subject can be its exam paper. Make :part 0 here, or give the other one 0.', ['part' => $part->title]));
                }
            }

            if ($total < 1 || $total > 999) {
                throw DomainRefusal::forField('marks', __(':subject would be out of :total — a subject is out of 1 to 999.', ['subject' => $subject->name, 'total' => $total]));
            }

            $paper = $this->savePaper($exam, $class, $subject, [
                'marks' => $marks,
                'exam_on' => $paper->exam_on?->toDateString(),
                'starts_at' => $paper->startsAt(),
                'ends_at' => $paper->endsAt(),
            ]);

            $this->marks->dropUnusedSubjectParts($exam, $class);

            return $paper;
        });
    }

    /** Put one subject back on its class's marks split. */
    public function resetSubjectSplit(Exam $exam, SchoolClass $class, Subject $subject): ExamSubject
    {
        RolloverService::assertOpen($exam->academic_session_id);

        if ($why = $this->splitLock($exam, $class, $subject)) {
            throw new DomainRefusal($why);
        }

        return DB::transaction(function () use ($exam, $class, $subject) {
            $paper = ExamSubject::query()
                ->where(['exam_id' => $exam->id, 'school_class_id' => $class->id, 'subject_id' => $subject->id])
                ->firstOrFail();
            $paper->update(['marks' => null]);

            $this->marks->dropUnusedSubjectParts($exam, $class);

            return $paper->fresh();
        });
    }

    /** Marks or grades are entered for a subject of a class in an exam. */
    private function hasMarks(Exam $exam, SchoolClass $class, Subject $subject): bool
    {
        $where = ['exam_id' => $exam->id, 'school_class_id' => $class->id, 'subject_id' => $subject->id];

        return DB::table('exam_marks')->where($where)->exists() || DB::table('exam_grades')->where($where)->exists();
    }

    /** Why a subject's split cannot change, or null: marks typed against it. */
    private function splitLock(Exam $exam, SchoolClass $class, Subject $subject): ?string
    {
        $typed = DB::table('exam_marks')
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->where('subject_id', $subject->id)
            ->exists();

        return $typed ? __('Marks are already entered for :subject in :exam, so its marks split stays as it is.', ['subject' => $subject->name, 'exam' => $exam->name]) : null;
    }

    /**
     * Date a paper that is already in the exam for the class - its day and
     * times, nothing else (Admit cards). The same rules as savePaper; a
     * subject with no paper here is refused rather than put into the exam,
     * because which subjects are sat is decided on Exam subjects.
     */
    public function schedulePaper(Exam $exam, SchoolClass $class, Subject $subject, ?string $examOn, ?string $startsAt, ?string $endsAt): ExamSubject
    {
        RolloverService::assertOpen($exam->academic_session_id);

        $paper = $this->papers($exam)
            ->where('school_class_id', $class->id)
            ->where('subject_id', $subject->id)
            ->first();

        if (! $paper) {
            throw new DomainRefusal(__(':subject is not in :exam for :class — add it on Exam subjects first.', [
                'subject' => $subject->name,
                'exam' => $exam->name,
                'class' => $class->name,
            ]));
        }

        [$on, $from, $to] = $this->when($exam, $class, $subject, [
            'exam_on' => $examOn,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);

        $paper->update([
            'exam_on' => $on?->toDateString(),
            'starts_at' => $from,
            'ends_at' => $to,
        ]);

        $this->syncDates($exam);

        return $paper;
    }

    /**
     * The exam's first and last days, from its date sheet: the earliest and
     * the latest day a paper is dated, or none while nothing is.
     */
    public function syncDates(Exam $exam): void
    {
        $span = ExamSubject::query()
            ->where('exam_id', $exam->id)
            ->whereNotNull('exam_on')
            ->selectRaw('min(exam_on) as first_day, max(exam_on) as last_day')
            ->first();

        // A section's own dates on Admit cards count too (owner, 2026-12-21).
        $own = DB::table('exam_paper_rooms')
            ->join('exam_subjects', 'exam_subjects.id', '=', 'exam_paper_rooms.exam_subject_id')
            ->where('exam_subjects.exam_id', $exam->id)
            ->where('exam_paper_rooms.own_slot', true)
            ->whereNotNull('exam_paper_rooms.exam_on')
            ->selectRaw('min(exam_paper_rooms.exam_on) as first_day, max(exam_paper_rooms.exam_on) as last_day')
            ->first();

        $days = array_filter([$span?->first_day, $span?->last_day, $own?->first_day, $own?->last_day]);
        $days = array_map(fn ($day) => substr((string) $day, 0, 10), $days);

        $exam->update([
            'starts_on' => $days === [] ? null : min($days),
            'ends_on' => $days === [] ? null : max($days),
        ]);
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
            // The same part in the other class is the same type (part_id).
            $theirs = $this->marks->components($exam, $class);

            foreach ($source as $paper) {
                $subject = $examinable->get($paper->subject_id);

                if (! $subject) {
                    continue;
                }

                // Marks typed against a subject's split keep it as it is.
                if ($this->hasMarks($exam, $class, $subject)) {
                    continue;
                }

                // Only the subject's own numbers go across: the class's split
                // is each class's own.
                $values = $paper->marks ?? [];
                $marks = [];

                foreach ($fromParts as $part) {
                    $match = $theirs->first(fn (ExamComponent $c) => $part->part_id !== null && $c->part_id === $part->part_id)
                        ?? $theirs->first(fn (ExamComponent $c) => mb_strtolower($c->title) === mb_strtolower($part->title));

                    if ($match && array_key_exists($part->id, $values)) {
                        $marks[$match->id] = (string) $values[$part->id];
                    }
                }

                $existing = ExamSubject::query()
                    ->where('exam_id', $exam->id)
                    ->where('school_class_id', $class->id)
                    ->where('subject_id', $subject->id)
                    ->first();

                // Nothing of its own to copy: the other class's numbers stay.
                if ($values === []) {
                    $marks = $existing?->marks ?? [];
                }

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

                // The marksheet order goes with the papers. (pass_marks is no
                // longer read; copying it keeps old rows alike.)
                ExamSubject::query()
                    ->where('exam_id', $exam->id)
                    ->where('school_class_id', $class->id)
                    ->where('subject_id', $subject->id)
                    ->update(['sort_order' => $paper->sort_order, 'pass_marks' => $paper->pass_marks]);

                $copied++;
            }
        }

        return ['copied' => $copied, 'undated' => $undated];
    }

    // ================================================================ reads

    /** @return Collection<int, Exam> this session's exams, soonest first */
    /**
     * The tests whose marks are typed in a part of another exam brought in
     * from them ("Tests' marks are typed in this part"): exam id => the class
     * ids they are typed elsewhere for. Such a test is not listed on its own
     * for those classes - marks entry, register, reports, app
     * (tests-typed-in-part-plan.md). Of the session in the top bar.
     *
     * @return array<int, list<int>>
     */
    public function typedElsewhere(?int $sessionId = null): array
    {
        $sessionId ??= $this->context->sessionId();

        return ExamComponent::query()
            ->where('source', ExamComponent::CARRIED)
            ->where('typed_in_part', true)
            ->whereIn('exam_id', Exam::query()->where('academic_session_id', $sessionId)->select('id'))
            ->get(['school_class_id', 'carried_from'])
            ->flatMap(fn (ExamComponent $part) => collect($part->carried_from ?? [])->map(fn ($id) => [(int) $id, (int) $part->school_class_id]))
            ->groupBy(0)
            ->map(fn (Collection $pairs) => $pairs->pluck(1)->unique()->values()->all())
            ->all();
    }

    /** This class types its marks of the test in another exam's part. */
    public function isTypedElsewhere(Exam $exam, int $classId): bool
    {
        return in_array($classId, $this->typedElsewhere($exam->academic_session_id)[$exam->id] ?? [], true);
    }

    /**
     * The exams listed on their own for marks and reports: every exam but a
     * test each of whose classes types its marks in another exam's part.
     *
     * @return Collection<int, Exam>
     */
    public function listedExams(): Collection
    {
        $elsewhere = $this->typedElsewhere();

        return $this->exams()->reject(function (Exam $exam) use ($elsewhere) {
            if (! isset($elsewhere[$exam->id])) {
                return false;
            }

            $classes = ExamComponent::query()->where('exam_id', $exam->id)->distinct()->pluck('school_class_id')
                ->merge(ExamSubject::query()->where('exam_id', $exam->id)->distinct()->pluck('school_class_id'))
                ->map(fn ($id) => (int) $id)->unique();

            return $classes->isNotEmpty() && $classes->diff($elsewhere[$exam->id])->isEmpty();
        })->values();
    }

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
        // One page asks for the same exam's overview several times (its card,
        // whether it is ready, the figures at the top); work it out once. A
        // service is resolved afresh for each request and each action, so what
        // an action just changed is never read from here.
        return $this->overviews[$exam->id] ??= $this->buildOverview($exam);
    }

    /** @var array<int, Collection<int, array<string, mixed>>> exam id => its overview, for this request */
    private array $overviews = [];

    private function buildOverview(Exam $exam): Collection
    {
        $papers = $this->papers($exam)->get()->groupBy('school_class_id');
        $distributions = $this->marks->forExam($exam);

        // Every class's examinable subjects in one query - the same rule as
        // examinable(), not one query a class.
        $classes = $exam->classes()
            ->with(['subjects' => fn ($q) => $q->shownIn('exams')
                ->where('subjects.is_active', true)
                ->wherePivot('is_active', true)])
            ->ordered()
            ->get();

        return $classes->map(function (SchoolClass $class) use ($papers, $distributions) {
            $own = $papers->get($class->id, collect());

            return [
                'class' => $class,
                'subjects' => $class->subjects->count(),
                'papers' => $own->count(),
                'dated' => $own->whereNotNull('exam_on')->count(),
                'distributed' => $distributions->has($class->id),
            ];
        });
    }

    /**
     * Set up in full - every class that sits it has a marks distribution and
     * at least one subject. Nothing has to be put out after that: marks can
     * be entered as soon as it has subjects.
     */
    public function isReady(Exam $exam): bool
    {
        $rows = $this->overview($exam);

        return $rows->isNotEmpty() && $rows->every(fn (array $row) => $row['distributed'] && $row['papers'] > 0);
    }

    /** The numbers on the Exams page. */
    public function summary(): array
    {
        $exams = $this->exams();
        $today = CarbonImmutable::today();

        // Classes that sit an exam and have no subject in it yet.
        $empty = $exams->sum(fn (Exam $exam) => $this->overview($exam)->where('papers', 0)->count());
        // The overview already counts each class's papers.
        $papers = $exams->sum(fn (Exam $exam) => $this->overview($exam)->sum('papers'));

        return [
            'exams' => $exams->count(),
            // Ready: every class has its marks distribution and a subject.
            'ready' => $exams->filter(fn (Exam $exam) => $this->isReady($exam))->count(),
            'next' => $exams->first(fn (Exam $exam) => $exam->ends_on?->gte($today)),
            'papers' => $papers,
            'empty' => $empty,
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

    /**
     * When a paper is sat, checked: a day the school is open, both times or
     * neither and the right way round, a date for any time, and no other paper
     * of the class at that hour. The one set of rules for every caller that
     * dates a paper - savePaper, schedulePaper.
     *
     * @param  array<string, mixed>  $data  exam_on (Y-m-d), starts_at, ends_at (H:i); blank for none
     * @return array{0: ?CarbonImmutable, 1: ?string, 2: ?string}
     */
    private function when(Exam $exam, SchoolClass $class, Subject $subject, array $data): array
    {
        [$examOn, $startsAt, $endsAt] = $this->slot($data);

        if ($examOn && $startsAt) {
            $this->assertNoClash($exam, $class, $subject, $examOn, $startsAt, $endsAt);
        }

        return [$examOn, $startsAt, $endsAt];
    }

    /**
     * A paper's day and times checked on their own, with no clash check: a
     * real day the school is open, a start and an end or neither, the end
     * after the start, and a time only with a date. Admit cards use it for a
     * section's own dates and check clashes inside the section themselves
     * (owner, 2026-12-21).
     *
     * @param  array{exam_on?: ?string, starts_at?: ?string, ends_at?: ?string}  $data
     * @return array{0: ?CarbonImmutable, 1: ?string, 2: ?string}
     */
    public function slot(array $data): array
    {
        $examOn = null;

        if (($data['exam_on'] ?? null) !== null && $data['exam_on'] !== '') {
            $examOn = $this->date($data['exam_on'], 'exam_on', '');

            // The same answer the attendance register gives: Sundays, declared
            // holidays, days outside the session.
            if ($closed = $this->attendance->closedReason($examOn, Holiday::APPLIES_STUDENTS)) {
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

        return [$examOn, $startsAt, $endsAt];
    }

    /**
     * No two papers at once that one student sits both of - in this exam or
     * any other exam of the session. Two subjects of the same option group
     * never clash: students sit Sanskrit or French in the same slot, never
     * both. Nor do two subjects no student of the class sits together, so
     * XI Arts' History and XI Commerce's Accountancy can both be at 10 AM
     * (owner, 2026-12-07): see sitTogether().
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
            ->first(fn (ExamSubject $other) => (int) $other->subject_id === $subject->id
                || (! ($mine !== null && $groups->get($other->subject_id) === $mine)
                    && $this->sitTogether($class, (int) $exam->academic_session_id, $subject->id, (int) $other->subject_id, $exam->id, (int) $other->exam_id)));

        if ($clash) {
            // In 12-hour time with AM/PM, as the time boxes show it (owner, 2026-12-07).
            $clock = fn (?string $t) => $t ? CarbonImmutable::createFromFormat('H:i', $t)->format('h:i A') : '';

            throw DomainRefusal::forField('starts_at', __(':class already sits :subject from :from to :to on :date (:exam).', [
                'class' => $class->name,
                'subject' => $clash->subject?->name,
                'from' => $clock($clash->startsAt()),
                'to' => $clock($clash->endsAt()),
                'date' => $on->format('d/m/Y'),
                'exam' => $clash->exam?->name,
            ]));
        }
    }

    /**
     * Whether any student of the class sits both subjects this session.
     *
     * A compulsory subject is sat by every student of the sections it is
     * taught in, less any who do not take it; an optional one (a stream's
     * History, Accountancy...) only by the students who chose it. Two compulsory subjects taught in a
     * common section always count, students or not, so a new class with
     * nobody in it yet is still kept from double-booking its sections.
     *
     * A section sits a subject in an exam only if its admit card ticks it,
     * once it has one saved: XI Commerce taught Maths but not ticking it on
     * its card does not stop XI Science's Maths from sharing Accountancy's
     * slot (owner, 2026-12-07). See sittingSections().
     */
    private function sitTogether(SchoolClass $class, int $sessionId, int $a, int $b, int $examA, int $examB): bool
    {
        $optional = DB::table('class_subject')
            ->where('school_class_id', $class->id)
            ->whereIn('subject_id', [$a, $b])
            ->pluck('is_optional', 'subject_id')
            ->map(fn ($v) => (bool) $v);

        $exams = [$a => $examA, $b => $examB];
        $sections = fn (int $id): ?array => $this->sittingSections($class, $sessionId, $id, $exams[$id]);

        if (! ($optional[$a] ?? false) && ! ($optional[$b] ?? false)) {
            $sa = $sections($a);
            $sb = $sections($b);

            if ($sa === [] || $sb === []) {
                return false;
            }

            return $sa === null || $sb === null || array_intersect($sa, $sb) !== [];
        }

        $takers = function (int $id) use ($optional, $sections, $class, $sessionId) {
            if ($optional[$id] ?? false) {
                $limits = $sections($id);

                return DB::table('student_subjects')
                    ->where('academic_session_id', $sessionId)
                    ->where('school_class_id', $class->id)
                    ->where('subject_id', $id)
                    ->when($limits !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('section_id', $limits)->orWhereNull('section_id')))
                    ->pluck('student_id');
            }

            $limits = $sections($id);

            return DB::table('enrollments')
                ->where('academic_session_id', $sessionId)
                ->where('school_class_id', $class->id)
                ->where('status', 'ACTIVE')
                ->when($limits !== null, fn ($q) => $q->whereIn('section_id', $limits))
                ->pluck('student_id')
                ->diff(array_keys(app(StudentSubjectService::class)->dropped($sessionId)[$id] ?? []))
                ->values();
        };

        return $takers($a)->intersect($takers($b))->isNotEmpty();
    }

    /**
     * The sections of the class that sit this subject in this exam: those it
     * is taught in (null = every section), less any section whose saved
     * admit cards for the exam - its own or the whole class's - tick it on
     * none of them. A section with no saved card yet sits every subject it
     * is taught.
     *
     * @return list<int>|null null = every section
     */
    private function sittingSections(SchoolClass $class, int $sessionId, int $subjectId, int $examId): ?array
    {
        $taught = app(AcademicStructureService::class)->sectionIdsFor($class->id, $subjectId, $sessionId);

        $cards = DB::table('admit_card_schedules')
            ->where('exam_id', $examId)
            ->where('school_class_id', $class->id)
            ->get(['section_id', 'subject_ids']);

        if ($cards->isEmpty()) {
            return $taught;
        }

        $ticks = fn ($card) => in_array($subjectId, array_map('intval', (array) json_decode((string) $card->subject_ids, true)), true);
        $classCards = $cards->whereNull('section_id');

        $sections = $taught ?? DB::table('school_class_section')
            ->where('academic_session_id', $sessionId)
            ->where('school_class_id', $class->id)
            ->pluck('section_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // A class with no sections: the class's own card decides.
        if ($sections === []) {
            return $classCards->isEmpty() || $classCards->contains($ticks) ? $taught : [];
        }

        $sitting = array_values(array_filter($sections, function (int $section) use ($cards, $classCards, $ticks) {
            $own = $cards->where('section_id', $section)->merge($classCards);

            return $own->isEmpty() || $own->contains($ticks);
        }));

        return $taught === null && count($sitting) === count($sections) ? null : $sitting;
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
