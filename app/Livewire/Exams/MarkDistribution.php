<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\SchoolClass;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Support\Lookups\LookupBehaviours;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Examination → Marks distribution (M11-02). Step 2 of setting an exam up
 * - "Exam setup".
 *
 * Laid out the way the office knows it from the old ERP's Exam Setup (owner,
 * 2026-09-23, 2026-12-04): one form - the exams, the classes, the marks and
 * their parts - and one list of every exam and class. Several exams and
 * classes are saved at once; a class not yet in an exam is put into it.
 *
 * A part is a type and its marks (owner, 2026-09-23). The types are a list
 * the school keeps - Settings -> Lists -> Marks distribution types, or "+ Add"
 * under the dropdown - and each is linked by id, never typed as text; the
 * type says whether it is the exam paper the date sheet dates, a practical or
 * class work. A part saved earlier as brought in from other exams keeps that.
 *
 * Thin by ADR-002: every rule is MarkDistributionService's. The route's
 * `can:exams.marks` guards the page and every button on it.
 */
class MarkDistribution extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'exam')]
    public ?int $examId = null;

    /** The class being changed, from the list's Edit - or a link to one. */
    #[Url(as: 'class')]
    public ?int $classId = null;

    /** @var list<string> the classes the form saves to */
    public array $classIds = [];

    /** The exam's total marks, as typed. Blank: whatever the parts add up to. */
    public string $outOf = '';

    /** @var list<array<string, mixed>> id, part (type code), source, marks, from, best_of, typed_in_part */
    public array $rows = [];

    /** The pattern a saved split was once filled from, kept as it was. */
    public ?string $appliedPattern = null;

    /** Bumped when rows are replaced or removed, so their inputs are redrawn. */
    public int $version = 0;

    /** @var list<string> the exams the form saves to */
    public array $examIds = [];

    /** The list on the right: one exam of it, or 'all'. */
    public string $listExam = 'all';

    public function mount(ExamService $exams): void
    {
        $list = $exams->exams();

        if (! $this->examId || ! $list->contains('id', $this->examId)) {
            $this->examId = ($list->first(fn (Exam $exam) => $exam->ends_on === null || $exam->ends_on->isFuture())
                ?? $list->first())?->id;
        }

        $exam = $this->exam();

        if ($exam && $this->classId && $exam->classes()->whereKey($this->classId)->exists()) {
            $this->edit($this->classId);
        } else {
            $this->fresh();
        }
    }

    /** A new split: no class ticked yet - the person picks - and one blank part. */
    public function fresh(): void
    {
        $this->examIds = $this->examId ? [(string) $this->examId] : [];
        $this->classId = null;
        $this->classIds = [];
        $this->rows = [self::blankRow(ExamComponent::WRITTEN)];
        $this->outOf = '';
        $this->appliedPattern = null;
        $this->version++;
        $this->resetErrorBag();
    }

    /** Open one class's saved split in the form. */
    public function edit(int $classId, ?int $examId = null): void
    {
        $exam = $examId ? Exam::find($examId) : $this->exam();
        $class = SchoolClass::find($classId);

        if (! $exam || ! $class) {
            return;
        }

        $same = $this->classId === $class->id && $this->examId === $exam->id;

        // Opened by the address (mount): the rows are not filled in yet.
        if (! $same && $this->rows !== [] && $this->refusesOpening()) {
            return;
        }

        $parts = app(MarkDistributionService::class)->components($exam, $class);

        $this->examId = $exam->id;
        $this->examIds = [(string) $exam->id];
        $this->classId = $class->id;
        $this->classIds = [(string) $class->id];
        $this->rows = $parts->isEmpty()
            ? [self::blankRow(ExamComponent::WRITTEN)]
            : $parts->map(fn (ExamComponent $part) => self::rowFor($part))->all();
        $this->outOf = $parts->isEmpty() ? '' : (string) (int) $parts->sum('marks');
        $this->appliedPattern = $parts->first()?->pattern;
        $this->version++;
        $this->resetErrorBag();
    }

    /** Tick every class that can be set, or none. */
    public function allClasses(bool $on): void
    {
        $this->classIds = $on
            ? SchoolClass::query()->where('is_active', true)->ordered()->pluck('id')
                ->diff($this->markedIn($this->pickedExams()))
                ->map(fn ($id) => (string) $id)->values()->all()
            : [];
    }

    /** Tick the classes the chosen exams have with no marks set. */
    public function tickUnset(): void
    {
        $this->classIds = $this->pickedExams()
            ->flatMap(fn (Exam $exam) => $this->unsetClasses($exam))
            ->unique()->values()->all();
    }

    /**
     * A part's type picked: a type counted as "From earlier tests" turns the
     * row into one brought in from other exams, so "Take the marks from"
     * shows under it; any other type turns such a row back (owner, 2026-11-10).
     */
    public function updatedRows(mixed $value, ?string $key = null): void
    {
        if ($key === null || ! preg_match('/^(\d+)\.part$/', $key, $m) || ! isset($this->rows[(int) $m[1]])) {
            return;
        }

        $i = (int) $m[1];
        $code = trim((string) $value);
        $carried = $code !== '' && app(LookupCatalogue::class)->mapsTo('mark_part', $code) === ExamComponent::CARRIED;

        if ($carried) {
            $this->rows[$i]['source'] = ExamComponent::CARRIED;
        } elseif (($this->rows[$i]['source'] ?? '') === ExamComponent::CARRIED) {
            $this->rows[$i]['source'] = '';
            $this->rows[$i]['from'] = [];
            $this->rows[$i]['best_of'] = '';
            $this->rows[$i]['typed_in_part'] = false;
        }
    }

    /** Something is being typed: opening another row would lose it. */
    public function unsaved(): bool
    {
        return $this->classId !== null || collect($this->rows)->contains(
            fn (array $row) => trim((string) ($row['part'] ?? '')) !== '' || trim((string) ($row['marks'] ?? '')) !== '',
        );
    }

    private function refusesOpening(): bool
    {
        if (! $this->unsaved()) {
            return false;
        }

        $this->toastError(__('Save these marks first, or press Cancel.'));

        return true;
    }

    public function addRow(): void
    {
        $this->rows[] = self::blankRow(ExamComponent::INTERNAL);
    }

    public function removeRow(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);
        $this->version++;
        $this->resetErrorBag();
    }

    #[Can('exams.marks:edit')]
    public function save(ExamService $exams): void
    {
        $this->resetErrorBag();

        // The exam's marks, when typed, have to be what the parts add up to -
        // the old Exam Setup's "Exam Mark" and its Total, side by side.
        $sum = self::sum($this->rows);

        if (trim($this->outOf) !== '' && (! ctype_digit(trim($this->outOf)) || (int) $this->outOf !== $sum)) {
            $this->addError('outOf', __('The parts add up to :sum, not :total. Change a part, or the exam marks.', ['sum' => $sum, 'total' => trim($this->outOf)]));
            $this->toastError(__('The parts add up to :sum, not :total.', ['sum' => $sum, 'total' => trim($this->outOf)]));

            return;
        }

        $count = $this->attempt(fn () => $exams->saveDistribution($this->examIds, $this->classIds, $this->rows, $this->appliedPattern));

        if ($count === false) {
            return;
        }

        $this->toast(trans_choice(
            '{1}Saved — out of :total.|[2,*]Saved in :count places — out of :total.',
            (int) $count,
            ['count' => (int) $count, 'total' => $sum],
        ));

        $this->fresh();
    }

    /** The class whose distribution the copy panel copies; null while it is shut. */
    public ?int $copyFrom = null;

    /** The exam that class is copied in. */
    public ?int $copyExam = null;

    /** @var list<string> the classes it is copied to */
    public array $copyTo = [];

    /** Open the copy panel for one class (owner, 2026-09-30: as on Exam subjects). */
    public function startCopy(int $classId, ?int $examId = null): void
    {
        $examId ??= $this->examId;
        $shut = $this->copyFrom === $classId && $this->copyExam === $examId;
        $this->copyFrom = $shut ? null : $classId;
        $this->copyExam = $shut ? null : $examId;
        $this->copyTo = [];
        $this->resetErrorBag('classes');
    }

    public function cancelCopy(): void
    {
        $this->copyFrom = null;
        $this->copyExam = null;
        $this->copyTo = [];
    }

    /** Tick every class that has no distribution yet. */
    public function copyToUnset(): void
    {
        $exam = $this->copyExam ? Exam::find($this->copyExam) : null;
        $this->copyTo = $exam ? array_values(array_diff($this->unsetClasses($exam), [(string) $this->copyFrom])) : [];
    }

    /**
     * Give the ticked classes the same distribution. A class whose marks are
     * being entered is refused by the service, as when it is saved by hand.
     */
    #[Can('exams.marks:edit')]
    public function copy(MarkDistributionService $marks): void
    {
        $exam = $this->copyExam ? Exam::find($this->copyExam) : null;
        $from = $this->copyFrom ? SchoolClass::find($this->copyFrom) : null;

        if (! $exam || ! $from) {
            return;
        }

        $count = $this->attempt(fn () => $marks->copyTo($exam, $from, $this->copyTo));

        if ($count === false) {
            return;
        }

        $this->toast(trans_choice(
            '{1}:from’s marks distribution copied to 1 class.|[2,*]:from’s marks distribution copied to :count classes.',
            $count,
            ['from' => $from->name, 'count' => $count],
        ));

        $this->cancelCopy();
    }

    #[Can('exams.marks:delete')]
    public function clear(int $classId, MarkDistributionService $marks, ?int $examId = null): void
    {
        $exam = $examId ? Exam::find($examId) : $this->exam();
        $class = SchoolClass::find($classId);

        if ($exam && $class && $this->attempt(fn () => $marks->clear($exam, $class))) {
            $this->toast(__('Marks distribution cleared for :class.', ['class' => $class->name]));

            if ($this->classId === $class->id) {
                $this->fresh();
            }
        }
    }

    /** Take a class with no marks set out of an exam. */
    #[Can('exams.marks:delete')]
    public function remove(int $classId, int $examId, ExamService $exams): void
    {
        $exam = Exam::findOrFail($examId);
        $class = SchoolClass::findOrFail($classId);

        if ($this->attempt(fn () => $exams->removeClass($exam, $class))) {
            $this->toast(__(':class removed from :exam.', ['class' => $class->name, 'exam' => $exam->name]));

            if ($this->classId === $class->id && $this->examId === $exam->id) {
                $this->fresh();
            }
        }
    }

    /** The one try/catch on this screen. A refusal about one box is put under it. */
    private function attempt(callable $work): mixed
    {
        $this->resetErrorBag();

        try {
            return $work() ?? true;
        } catch (RuntimeException $e) {
            if ($e instanceof DomainRefusal && $e->field) {
                $this->addError($e->field, $e->getMessage());
            }

            $this->toastError($e->getMessage());

            return false;
        }
    }

    /** @return list<string> */
    private function unsetClasses(Exam $exam): array
    {
        $set = ExamComponent::query()->where('exam_id', $exam->id)->distinct()->pluck('school_class_id');

        return $exam->classes()->ordered()->pluck('school_classes.id')
            ->reject(fn (int $id) => $set->contains($id))
            ->map(fn (int $id) => (string) $id)
            ->values()
            ->all();
    }

    /** @return Collection<int, Exam> */
    private function pickedExams(): Collection
    {
        return app(ExamService::class)->exams()->whereIn('id', array_map('intval', $this->examIds))->values();
    }

    /**
     * @param  Collection<int, Exam>  $exams
     * @return list<int> the classes with marks entered in any of them
     */
    private function markedIn(Collection $exams): array
    {
        $marks = app(MarkDistributionService::class);

        return $exams->flatMap(fn (Exam $exam) => $marks->markedClassIds($exam))->unique()->values()->all();
    }

    /** @return array<string, mixed> */
    private static function rowFor(ExamComponent $part): array
    {
        return [
            'id' => $part->id,
            'part' => app(LookupCatalogue::class)->code($part->part_id) ?? '',
            'title' => $part->title,
            'source' => $part->source,
            'marks' => (string) $part->marks,
            'from' => array_map('strval', $part->carried_from ?? []),
            'best_of' => $part->best_of ? (string) $part->best_of : '',
            'typed_in_part' => $part->typesTestsHere(),
        ];
    }

    /** @return array<string, mixed> */
    private static function blankRow(string $source): array
    {
        return ['id' => null, 'part' => '', 'title' => '', 'source' => $source, 'marks' => '', 'from' => [], 'best_of' => '', 'typed_in_part' => false];
    }

    private static function sum(array $rows): int
    {
        return array_sum(array_map(fn ($row) => ctype_digit(trim((string) ($row['marks'] ?? ''))) ? (int) $row['marks'] : 0, $rows));
    }

    private function exam(): ?Exam
    {
        return $this->examId ? Exam::find($this->examId) : null;
    }

    #[Layout('components.layouts.app')]
    public function render(ExamService $exams, MarkDistributionService $marks)
    {
        $list = $exams->exams();
        $exam = $this->exam();
        $picked = $list->whereIn('id', array_map('intval', $this->examIds));
        $chosen = array_map('intval', $this->classIds);

        $groups = $list->map(fn (Exam $one) => [
            'exam' => $one,
            'rows' => $marks->overview($one),
            // A class whose marks are being entered keeps its parts.
            'marked' => $marks->markedClassIds($one),
        ]);

        return view('livewire.exams.mark-distribution', [
            'exams' => $list,
            'exam' => $exam,
            'classes' => SchoolClass::query()->where('is_active', true)->ordered()->get(),
            'groups' => $groups,
            'markedInPicked' => $groups->whereIn('exam.id', $picked->pluck('id'))->flatMap(fn (array $g) => $g['marked'])->unique()->values()->all(),
            // Without Edit the list is all there is.
            'canEdit' => Gate::allows('exams.marks:edit'),
            'canClear' => Gate::allows('exams.marks:delete'),
            'unsaved' => $this->unsaved(),
            // The exams every ticked class sits, to bring marks in from.
            'tests' => $list->filter(fn (Exam $other) => ! $picked->contains('id', $other->id)
                && $chosen !== []
                && collect($chosen)->every(fn (int $id) => $other->classes->contains('id', $id)))->values(),
            'total' => self::sum($this->rows),
            // The school's marks distribution types, and how each is counted.
            'partTypes' => app(LookupCatalogue::class)->options('mark_part'),
            'countedAs' => collect(app(LookupCatalogue::class)->codes('mark_part'))
                ->mapWithKeys(fn (string $code) => [$code => LookupBehaviours::for('mark_part')['options'][app(LookupCatalogue::class)->mapsTo('mark_part', $code)] ?? null])
                ->filter()
                ->all(),
        ])->title(__('Exam setup'));
    }
}
