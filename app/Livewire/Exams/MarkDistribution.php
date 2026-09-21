<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\SchoolClass;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Support\Context\SchoolContext;
use App\Support\Exams\MarkPatterns;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Examination → Marks distribution, one class at a time (M11-02).
 *
 * Pick a class on the left; on the right, split its total into parts -
 * "Theory 80 + Practical 20", or "Periodic test 10 + Notebook 5 + Subject
 * enrichment 5 + Term exam 80". A class with nothing set opens on a few
 * pattern cards, the one made for that class first, so most classes are one
 * click and a Save. Once a class is right, the same marks can be copied to
 * other classes from underneath it.
 *
 * Thin by ADR-002: every rule is MarkDistributionService's. The route's
 * `can:exams.marks` guards the page and every button on it.
 */
class MarkDistribution extends Component
{
    use InteractsWithToasts;

    /** How many pattern cards show before "show all". */
    private const CARDS = 4;

    #[Url(as: 'exam')]
    public ?int $examId = null;

    #[Url(as: 'class')]
    public ?int $classId = null;

    /** @var list<array<string, mixed>> id, title, source, marks, from, best_of */
    public array $rows = [];

    /** The pattern the rows were last filled from. */
    public ?string $appliedPattern = null;

    /** Pattern cards shown over a class that already has parts. */
    public bool $choosing = false;

    public bool $allPatterns = false;

    /** @var list<string> classes to copy this class's marks to */
    public array $copyTo = [];

    /** Bumped when rows are replaced or removed, so their inputs are redrawn. */
    public int $version = 0;

    public function mount(ExamService $exams): void
    {
        $list = $exams->exams();

        if (! $this->examId || ! $list->contains('id', $this->examId)) {
            $this->examId = ($list->first(fn (Exam $exam) => ! $exam->isPublished() && $exam->ends_on->isFuture())
                ?? $list->first())?->id;
        }

        $this->pickClass();
        $this->load();
    }

    public function updatedExamId(): void
    {
        $this->classId = null;
        $this->pickClass();
        $this->load();
    }

    public function updatedClassId(): void
    {
        $this->load();
    }

    /** Choosing "From earlier tests" ticks the tests this class has already sat. */
    public function updatedRows(mixed $value, string $key): void
    {
        if (! preg_match('/^(\d+)\.source$/', $key, $m) || $value !== ExamComponent::CARRIED) {
            return;
        }

        $i = (int) $m[1];
        $exam = $this->exam();
        $class = $this->schoolClass();

        if (! $exam || ! $class || ! empty($this->rows[$i]['from'])) {
            return;
        }

        $tests = Exam::query()->whereIn('kind', ['UNIT_TEST', 'PERIODIC_TEST'])->pluck('id');

        $this->rows[$i]['from'] = app(MarkDistributionService::class)
            ->earlierExams($exam, null, collect([$class]))
            ->filter(fn (int $id) => $tests->contains($id))
            ->map(fn (int $id) => (string) $id)
            ->values()
            ->all();
    }

    public function pick(int $classId): void
    {
        $this->classId = $classId;
        $this->load();
    }

    /** Fill the parts from a pattern. Nothing is saved until Save. */
    public function usePattern(string $key, MarkDistributionService $marks): void
    {
        $exam = $this->exam();
        $class = $this->schoolClass();

        if (! $exam || ! $class) {
            return;
        }

        $rows = $this->attempt(fn () => $marks->patternRows($exam, $key, collect([$class])));

        if ($rows) {
            $this->rows = $rows;
            $this->appliedPattern = $key;
            $this->choosing = false;
            $this->allPatterns = false;
            $this->version++;
            $this->toast(__('Filled in. Check the marks, then Save.'));
        }
    }

    public function startBlank(): void
    {
        $this->rows = [self::blankRow(ExamComponent::WRITTEN)];
        $this->appliedPattern = null;
        $this->choosing = false;
        $this->version++;
        $this->resetErrorBag();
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

    public function save(MarkDistributionService $marks): void
    {
        $exam = $this->exam();
        $class = $this->schoolClass();

        if (! $exam || ! $class) {
            return;
        }

        if ($this->attempt(fn () => $marks->save($exam, [$class->id], $this->rows, $this->appliedPattern))) {
            $this->load();
            $this->toast(__(':class saved — out of :total.', [
                'class' => $class->name,
                'total' => (int) $marks->components($exam, $class)->sum('marks'),
            ]));
        }
    }

    /** Throw away unsaved changes. */
    public function discard(): void
    {
        $this->load();
    }

    public function copy(MarkDistributionService $marks): void
    {
        $exam = $this->exam();
        $class = $this->schoolClass();

        if (! $exam || ! $class) {
            return;
        }

        $count = $this->attempt(fn () => $marks->copyTo($exam, $class, $this->copyTo));

        if ($count) {
            $this->copyTo = [];
            $this->toast(trans_choice(
                '{1}Copied to 1 class.|[2,*]Copied to :count classes.',
                $count,
                ['count' => $count],
            ));
        }
    }

    /** Tick every other class that has nothing set yet. */
    public function tickUnset(MarkDistributionService $marks): void
    {
        $exam = $this->exam();

        if (! $exam) {
            return;
        }

        $this->copyTo = $marks->overview($exam)
            ->filter(fn (array $row) => $row['parts']->isEmpty() && $row['class']->id !== $this->classId)
            ->map(fn (array $row) => (string) $row['class']->id)
            ->values()
            ->all();
    }

    public function clear(MarkDistributionService $marks): void
    {
        $exam = $this->exam();
        $class = $this->schoolClass();

        if ($exam && $class && $this->attempt(fn () => $marks->clear($exam, $class))) {
            $this->load();
            $this->toast(__('Marks distribution cleared for :class.', ['class' => $class->name]));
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

    /** The first class with nothing set, so the page opens on work to do. */
    private function pickClass(): void
    {
        $exam = $this->exam();

        if (! $exam) {
            $this->classId = null;

            return;
        }

        $classes = $exam->classes()->ordered()->pluck('school_classes.id');

        if ($this->classId && $classes->contains($this->classId)) {
            return;
        }

        $set = ExamComponent::query()->where('exam_id', $exam->id)->distinct()->pluck('school_class_id');

        $this->classId = $classes->first(fn (int $id) => ! $set->contains($id)) ?? $classes->first();
    }

    private function load(): void
    {
        $exam = $this->exam();
        $class = $this->schoolClass();

        $parts = ($exam && $class) ? app(MarkDistributionService::class)->components($exam, $class) : collect();

        $this->rows = $parts->map(fn (ExamComponent $part) => self::rowFor($part))->all();
        $this->appliedPattern = $parts->first()?->pattern;
        $this->choosing = false;
        $this->allPatterns = false;
        $this->copyTo = [];
        $this->version++;
        $this->resetErrorBag();
    }

    /** @return array<string, mixed> */
    private static function rowFor(ExamComponent $part): array
    {
        return [
            'id' => $part->id,
            'title' => $part->title,
            'source' => $part->source,
            'marks' => (string) $part->marks,
            'from' => array_map('strval', $part->carried_from ?? []),
            'best_of' => $part->best_of ? (string) $part->best_of : '',
        ];
    }

    /** @return array<string, mixed> */
    private static function blankRow(string $source): array
    {
        return ['id' => null, 'title' => '', 'source' => $source, 'marks' => '', 'from' => [], 'best_of' => ''];
    }

    /** Rows reduced to what saving compares, so "unsaved changes" is honest. */
    private static function shape(array $rows): array
    {
        return array_map(fn (array $row) => [
            trim((string) ($row['title'] ?? '')),
            (string) ($row['source'] ?? ''),
            trim((string) ($row['marks'] ?? '')),
            collect($row['from'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all(),
            trim((string) ($row['best_of'] ?? '')),
        ], array_values($rows));
    }

    private function exam(): ?Exam
    {
        return $this->examId ? Exam::find($this->examId) : null;
    }

    private function schoolClass(): ?SchoolClass
    {
        return $this->classId ? SchoolClass::find($this->classId) : null;
    }

    #[Layout('components.layouts.app')]
    public function render(ExamService $exams, MarkDistributionService $marks, SchoolContext $context)
    {
        $list = $exams->exams();
        $exam = $this->exam();
        $class = $this->schoolClass();

        /** @var Collection<int, ExamComponent> $saved */
        $saved = ($exam && $class) ? $marks->components($exam, $class) : collect();

        $patterns = MarkPatterns::ordered($context->school()?->board_code, $class?->code);

        return view('livewire.exams.mark-distribution', [
            'exams' => $list,
            'exam' => $exam,
            'class' => $class,
            'overview' => $exam ? $marks->overview($exam) : collect(),
            'saved' => $saved,
            'dirty' => self::shape($this->rows) !== self::shape($saved->map(fn (ExamComponent $p) => self::rowFor($p))->all()),
            // The tests this class could bring marks in from.
            'tests' => ($exam && $class)
                ? $list->filter(fn (Exam $other) => $other->id !== $exam->id && $other->classes->contains('id', $class->id))->values()
                : collect(),
            'patterns' => $this->allPatterns ? $patterns : array_slice($patterns, 0, self::CARDS, true),
            'morePatterns' => max(0, count($patterns) - self::CARDS),
            'sources' => ExamComponent::sourceLabels(),
            'hints' => ExamComponent::sourceHints(),
            'total' => array_sum(array_map(fn ($row) => ctype_digit((string) ($row['marks'] ?? '')) ? (int) $row['marks'] : 0, $this->rows)),
        ])->title(__('Marks distribution'));
    }
}
