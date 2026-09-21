<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamSubject;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\AttendanceService;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Examination → Exam subjects: for one exam and one class, every paper - is
 * the subject in the exam, does it differ from the class's marks, when is it
 * sat (M11-02).
 *
 * **Only subjects ticked for Exams on Subjects are listed** (owner's rule,
 * 2026-09-13), and only those the class runs - ExamService::examinable().
 *
 * The marks columns are the class's marks distribution, one a part. A box
 * left blank is "as the class"; a number is this subject's own.
 *
 * Each row saves itself a moment after the last change in it - one request a
 * paper, never one a box (ADR-007). A refusal is put under the row it belongs
 * to and the typed values stay, so the mistake can be fixed where it was made.
 * The route's `can:exams.papers` guards the page and every save on it.
 */
class ExamSubjects extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'exam')]
    public ?int $examId = null;

    #[Url(as: 'class')]
    public ?int $classId = null;

    /**
     * The boxes of every paper that is in the exam, keyed by subject id:
     * `marks` ({part id: own number or ""}), `exam_on`, `starts_at`, `ends_at`.
     * A subject not in the exam has no entry.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $papers = [];

    /** subject id => "10:42", when that row last saved. */
    public array $saved = [];

    public bool $copyOpen = false;

    /** @var list<string> */
    public array $copyTo = [];

    public bool $copySchedule = false;

    /** Bumped whenever the rows are reloaded, so the table is redrawn from the server. */
    public int $version = 0;

    public function mount(ExamService $exams): void
    {
        $list = $exams->exams();

        // An exam still being set up is the likely reason for being here.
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
        $this->resetRows();
        $this->load();
    }

    public function updatedClassId(): void
    {
        $this->resetRows();
        $this->load();
    }

    /** Put a subject into the exam for this class, or take it out. */
    public function toggle(int $subjectId, ExamService $exams): void
    {
        [$exam, $class, $subject] = $this->target($subjectId);
        $in = array_key_exists($subjectId, $this->papers);

        $this->attempt(function () use ($exams, $exam, $class, $subject, $in) {
            if ($in) {
                $exams->excludePaper($exam, $class, $subject);
                unset($this->papers[$subject->id], $this->saved[$subject->id]);
                $this->toast(__(':subject taken out of :exam for :class.', ['subject' => $subject->name, 'exam' => $exam->name, 'class' => $class->name]));
            } else {
                $paper = $exams->includePaper($exam, $class, $subject);
                $this->papers[$subject->id] = self::boxes($paper, $this->parts($exam, $class));
                $this->toast(__(':subject is in :exam for :class.', ['subject' => $subject->name, 'exam' => $exam->name, 'class' => $class->name]));
            }
        }, $subjectId);

        $this->version++;
    }

    /** Save one row. Called a moment after the last change in it. */
    public function savePaper(int $subjectId, ExamService $exams): void
    {
        // Not in the exam: nothing to save, and saving would put it in.
        if (! array_key_exists($subjectId, $this->papers)) {
            return;
        }

        [$exam, $class, $subject] = $this->target($subjectId);

        if ($this->attempt(fn () => $exams->savePaper($exam, $class, $subject, $this->papers[$subjectId]), $subjectId, quiet: true)) {
            $this->saved[$subjectId] = now()->format('H:i');
        }
    }

    public function copy(ExamService $exams): void
    {
        $exam = $this->exam();
        $class = $this->schoolClass();

        if (! $exam || ! $class) {
            return;
        }

        $result = $this->attempt(fn () => $exams->copyPapers(
            $exam,
            $class,
            array_map('intval', $this->copyTo),
            $this->copySchedule,
        ));

        if (! $result) {
            return;
        }

        $this->toast(trans_choice(
            '{0}Nothing copied — those classes are not examined in these subjects.|{1}1 paper copied.|[2,*]:count papers copied.',
            $result['copied'],
            ['count' => $result['copied']],
        ).($result['undated'] ? ' '.trans_choice(
            '{1}1 date did not fit that class and was left to set.|[2,*]:count dates did not fit those classes and were left to set.',
            $result['undated'],
            ['count' => $result['undated']],
        ) : ''));

        $this->copyOpen = false;
        $this->copyTo = [];
        $this->copySchedule = false;
    }

    /**
     * The one try/catch on this screen. A refusal about one box is also put
     * under its row. A row's own save does not toast its success - the row
     * says "Saved" - but a refusal always toasts.
     */
    private function attempt(callable $work, ?int $subjectId = null, bool $quiet = false): mixed
    {
        if ($subjectId !== null) {
            $boxes = ['exam_on', 'starts_at', 'ends_at', ...array_map(
                fn ($partId) => "marks.{$partId}",
                array_keys($this->papers[$subjectId]['marks'] ?? []),
            )];

            $this->resetErrorBag(array_map(fn (string $box) => "papers.{$subjectId}.{$box}", $boxes));
        }

        try {
            return $work() ?? true;
        } catch (RuntimeException $e) {
            if ($subjectId !== null && $e instanceof DomainRefusal && $e->field) {
                $this->addError("papers.{$subjectId}.{$e->field}", $e->getMessage());
            }

            $this->toastError($e->getMessage());

            return false;
        }
    }

    private function pickClass(): void
    {
        $exam = $this->exam();

        if (! $exam) {
            $this->classId = null;

            return;
        }

        $ids = $exam->classes()->ordered()->pluck('school_classes.id');

        if (! $this->classId || ! $ids->contains($this->classId)) {
            $this->classId = $ids->first();
        }
    }

    private function load(): void
    {
        $this->papers = [];
        $exam = $this->exam();
        $class = $this->schoolClass();

        if ($exam && $class) {
            $parts = $this->parts($exam, $class);

            foreach (app(ExamService::class)->papersFor($exam, $class) as $row) {
                if ($row['paper']) {
                    $this->papers[$row['subject']->id] = self::boxes($row['paper'], $parts);
                }
            }
        }

        $this->version++;
    }

    private function resetRows(): void
    {
        $this->saved = [];
        $this->copyOpen = false;
        $this->copyTo = [];
        $this->resetErrorBag();
    }

    /**
     * @param  Collection<int, ExamComponent>  $parts
     * @return array<string, mixed>
     */
    private static function boxes(ExamSubject $paper, Collection $parts): array
    {
        $own = $paper->marks ?? [];

        return [
            'marks' => $parts->mapWithKeys(fn (ExamComponent $part) => [
                $part->id => array_key_exists($part->id, $own) ? (string) $own[$part->id] : '',
            ])->all(),
            'exam_on' => $paper->exam_on?->toDateString() ?? '',
            'starts_at' => $paper->startsAt() ?? '',
            'ends_at' => $paper->endsAt() ?? '',
        ];
    }

    /** @return Collection<int, ExamComponent> */
    private function parts(Exam $exam, SchoolClass $class): Collection
    {
        return app(MarkDistributionService::class)->components($exam, $class);
    }

    /** @return array{0: Exam, 1: SchoolClass, 2: Subject} */
    private function target(int $subjectId): array
    {
        return [
            Exam::findOrFail($this->examId),
            SchoolClass::findOrFail($this->classId),
            Subject::findOrFail($subjectId),
        ];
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
    public function render(ExamService $exams, AttendanceService $attendance)
    {
        $exam = $this->exam();
        $class = $this->schoolClass();

        return view('livewire.exams.exam-subjects', [
            'exams' => $exams->exams(),
            'exam' => $exam,
            'class' => $class,
            'overview' => $exam ? $exams->overview($exam) : collect(),
            'rows' => ($exam && $class) ? $exams->papersFor($exam, $class) : collect(),
            'parts' => ($exam && $class) ? $this->parts($exam, $class) : collect(),
            // The calendar paints the same shut days the save refuses.
            'holidays' => $attendance->pickerHolidays(),
        ])->title(__('Exam subjects'));
    }
}
