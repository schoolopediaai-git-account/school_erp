<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Exam;
use App\Models\ExamClassSubject;
use App\Models\ExamSubject;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A class's exam subjects, set once for the session (owner, 2026-12-04).
 *
 * Each change goes to every exam the class sits, except:
 *   - an exam set on its own (`exam_classes.own_subjects`);
 *   - an exam this class already has marks in, or whose marks are closed.
 *
 * Only the subject that was changed is touched in an exam, so a paper's date
 * and its own marks split are never lost to a change of another subject.
 */
class ExamSubjectListService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly ExamService $exams,
        private readonly MarkDistributionService $marks,
    ) {}

    /** @return Collection<int, ExamClassSubject> keyed by subject id */
    public function entries(SchoolClass $class, ?int $sessionId = null): Collection
    {
        return ExamClassSubject::query()
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->where('school_class_id', $class->id)
            ->get()
            ->keyBy('subject_id');
    }

    /**
     * Every subject the class can be examined in, listed ones first, in order.
     *
     * @return Collection<int, array{subject: Subject, entry: ?ExamClassSubject}>
     */
    public function rows(SchoolClass $class): Collection
    {
        $entries = $this->entries($class);

        return $this->exams->examinable($class)
            ->map(fn (Subject $subject) => ['subject' => $subject, 'entry' => $entries->get($subject->id)])
            ->sortBy(fn (array $row) => [
                $row['entry'] ? 0 : 1,
                $row['entry']?->sort_order ?? PHP_INT_MAX,
                (int) $row['subject']->sort_order,
                $row['subject']->name,
            ])
            ->values();
    }

    public function add(SchoolClass $class, Subject $subject): void
    {
        $this->assertOpen();

        if (! $this->exams->examinable($class)->contains('id', $subject->id)) {
            throw new DomainRefusal(__(':subject is not an exam subject of :class. Set it on Settings → Subjects first.', ['subject' => $subject->name, 'class' => $class->name]));
        }

        DB::transaction(function () use ($class, $subject) {
            $entries = $this->entries($class);

            if (! $entries->has($subject->id)) {
                ExamClassSubject::create([
                    'school_class_id' => $class->id,
                    'subject_id' => $subject->id,
                    'sort_order' => (int) $entries->max('sort_order') + 1,
                ]);
            }

            foreach ($this->following($class) as $exam) {
                $this->exams->includePaper($exam, $class, $subject);
            }

            $this->writeOrder($class);
        });
    }

    public function remove(SchoolClass $class, Subject $subject): void
    {
        $this->assertOpen();

        DB::transaction(function () use ($class, $subject) {
            $this->entries($class)->get($subject->id)?->delete();

            foreach ($this->following($class) as $exam) {
                $this->exams->excludePaper($exam, $class, $subject);
            }
        });
    }

    /** @return int how many subjects were added */
    public function addAll(SchoolClass $class): int
    {
        return DB::transaction(function () use ($class) {
            $missing = $this->rows($class)->whereNull('entry');
            $missing->each(fn (array $row) => $this->add($class, $row['subject']));

            return $missing->count();
        });
    }

    public function order(SchoolClass $class, Subject $subject, mixed $order): void
    {
        $this->assertOpen();

        $order = trim((string) $order);

        if ($order !== '' && (! ctype_digit($order) || (int) $order < 1 || (int) $order > 99)) {
            throw DomainRefusal::forField('order', __('The order is a number from 1 to 99 — 1 prints first.'));
        }

        DB::transaction(function () use ($class, $subject, $order) {
            $entry = $this->entries($class)->get($subject->id)
                ?? throw DomainRefusal::forField('order', __('Tick :subject first.', ['subject' => $subject->name]));

            $entry->update(['sort_order' => $order === '' ? null : (int) $order]);
            $this->writeOrder($class);
        });
    }

    /**
     * Put the class's list in the order dragged on Exam subjects, numbered
     * 1, 2, 3 afresh, and give it to every exam that follows the list.
     * Subjects not in $subjectIds (another section's) keep their places.
     *
     * @param  list<int|string>  $subjectIds  the moved subjects, first first
     */
    public function reorder(SchoolClass $class, array $subjectIds): void
    {
        $this->assertOpen();

        $listed = $this->rows($class)->whereNotNull('entry')->values();
        $order = ExamService::mergeOrder($listed->map(fn (array $row) => (int) $row['subject']->id)->all(), $subjectIds);
        $entries = $listed->keyBy(fn (array $row) => (int) $row['subject']->id);

        DB::transaction(function () use ($class, $order, $entries) {
            foreach ($order as $i => $id) {
                $entries[$id]['entry']->update(['sort_order' => $i + 1]);
            }

            $this->writeOrder($class);
        });
    }

    /**
     * Add this class's subjects to other classes, in the same order. Nothing
     * is taken out of the other classes.
     *
     * @param  list<int|string>  $classIds
     */
    public function copyTo(SchoolClass $from, array $classIds): int
    {
        $source = $this->rows($from)->whereNotNull('entry');
        $targets = SchoolClass::query()->whereKey(array_diff(array_map('intval', $classIds), [$from->id]))->get();

        if ($targets->isEmpty()) {
            throw DomainRefusal::forField('copyTo', __('Tick the classes to copy to.'));
        }

        return DB::transaction(function () use ($source, $targets) {
            $copied = 0;

            foreach ($targets as $class) {
                $can = $this->exams->examinable($class)->pluck('id')->all();

                foreach ($source as $row) {
                    if (in_array($row['subject']->id, $can, true)) {
                        $this->add($class, $row['subject']);
                        $this->order($class, $row['subject'], $row['entry']->sort_order);
                        $copied++;
                    }
                }
            }

            return $copied;
        });
    }

    /** Give an exam a class's subjects, in the class's order. */
    public function fill(Exam $exam, SchoolClass $class): void
    {
        $entries = $this->entries($class, (int) $exam->academic_session_id);

        foreach ($this->exams->examinable($class) as $subject) {
            if ($entry = $entries->get($subject->id)) {
                $this->exams->includePaper($exam, $class, $subject);
                $this->papers($exam, $class)->where('subject_id', $subject->id)->update(['sort_order' => $entry->sort_order]);
            }
        }
    }

    /** Change one exam's subjects only: from now on it keeps its own. */
    public function forExamOnly(Exam $exam, SchoolClass $class, callable $change): mixed
    {
        return DB::transaction(function () use ($exam, $class, $change) {
            $result = $change();
            $this->setOwn($exam, $class, true);

            return $result;
        });
    }

    /** Put an exam back on its class's subjects. */
    public function useClassList(Exam $exam, SchoolClass $class): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        if ($this->hasMarks($exam, $class)) {
            throw new DomainRefusal(__('Marks are already entered for :class in :exam, so its subjects stay as they are.', ['class' => $class->name, 'exam' => $exam->name]));
        }

        DB::transaction(function () use ($exam, $class) {
            $listed = $this->entries($class, (int) $exam->academic_session_id)->keys();
            $this->papers($exam, $class)->whereNotIn('subject_id', $listed)->delete();
            $this->fill($exam, $class);
            $this->setOwn($exam, $class, false);
            $this->exams->syncDates($exam);
        });
    }

    /**
     * Each exam the class sits, how many subjects it has, and why it does not
     * follow the class's list: own, marks, or null when it does.
     *
     * @return Collection<int, array{exam: Exam, papers: int, kept: ?string}>
     */
    public function examsOf(SchoolClass $class): Collection
    {
        // A test typed in another exam's part ("All" -> PT) is not listed on its own.
        return $this->exams->exams()
            ->filter(fn (Exam $exam) => $exam->classes->contains('id', $class->id) && ! $this->exams->isTypedElsewhere($exam, $class->id))
            ->map(fn (Exam $exam) => [
                'exam' => $exam,
                'papers' => $this->exams->papers($exam)->where('school_class_id', $class->id)->count(),
                'kept' => match (true) {
                    $this->hasMarks($exam, $class) => 'marks',
                    $this->isOwn($exam, $class) => 'own',
                    default => null,
                },
            ])
            ->values();
    }

    /**
     * Whether the exam keeps its own subjects for the class (its own list, or
     * kept once marks were entered) rather than following the class's list.
     */
    public function keepsOwn(Exam $exam, int $classId): bool
    {
        return (bool) DB::table('exam_classes')->where(['exam_id' => $exam->id, 'school_class_id' => $classId])->value('own_subjects')
            || $exam->marksClosed()
            || in_array($classId, $this->marks->markedClassIds($exam), true);
    }

    public function isOwn(Exam $exam, SchoolClass $class): bool
    {
        return (bool) DB::table('exam_classes')
            ->where(['exam_id' => $exam->id, 'school_class_id' => $class->id])
            ->value('own_subjects');
    }

    private function hasMarks(Exam $exam, SchoolClass $class): bool
    {
        return $exam->marksClosed() || in_array($class->id, $this->marks->markedClassIds($exam), true);
    }

    /** @return Collection<int, Exam> the exams a change of the list goes to */
    private function following(SchoolClass $class): Collection
    {
        return $this->examsOf($class)->whereNull('kept')->pluck('exam');
    }

    private function writeOrder(SchoolClass $class): void
    {
        $entries = $this->entries($class);

        foreach ($this->following($class) as $exam) {
            foreach ($entries as $entry) {
                $this->papers($exam, $class)->where('subject_id', $entry->subject_id)->update(['sort_order' => $entry->sort_order]);
            }
        }
    }

    /** @return Builder<ExamSubject> */
    private function papers(Exam $exam, SchoolClass $class): Builder
    {
        return ExamSubject::query()->where('exam_id', $exam->id)->where('school_class_id', $class->id);
    }

    private function setOwn(Exam $exam, SchoolClass $class, bool $own): void
    {
        DB::table('exam_classes')
            ->where(['exam_id' => $exam->id, 'school_class_id' => $class->id])
            ->update(['own_subjects' => $own]);
    }

    private function assertOpen(): void
    {
        RolloverService::assertOpen($this->context->sessionId());
    }
}
