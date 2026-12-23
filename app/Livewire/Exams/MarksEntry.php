<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\CompactsHtml;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Services\MarkEntryService;
use App\Support\Academics\ClassSectionOptions;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Examination → Marks entry (M11-06).
 *
 * Pick an exam, then a subject list; type each student's marks and press Enter
 * to go down. The grid (resources/js/marks-grid.js) keeps the boxes in the
 * browser and hands changed rows to saveRows() a moment after typing stops -
 * a row at a time, never a box at a time (ADR-007). A teacher sees the lists
 * they teach; heads see all.
 *
 * Thin by ADR-002: every rule is MarkEntryService's. The route's
 * `can:exam.marks.enter` guards the page and every call on it.
 */
class MarksEntry extends Component implements CompactsHtml
{
    use InteractsWithToasts;

    #[Url(as: 'exam')]
    public ?int $examId = null;

    #[Url(as: 'class')]
    public ?int $classId = null;

    /** 0: a class that is not split into sections. */
    #[Url(as: 'section')]
    public ?int $sectionId = null;

    #[Url(as: 'subject')]
    public ?int $subjectId = null;

    /** todo: lists not submitted yet. all: every list. */
    #[Url(as: 'show')]
    public string $show = 'todo';

    public string $classFilter = '';

    /** Why a submitted list is being opened again - required, and logged. */
    public string $reopenReason = '';

    /** Why a closed exam's marks entry is being opened again. */
    public string $openReason = '';

    public function closeExam(MarkEntryService $entry): void
    {
        abort_unless(Gate::allows(MarkEntryService::REOPEN), 403);
        $exam = $this->examId ? Exam::find($this->examId) : null;

        if (! $exam) {
            return;
        }

        try {
            $count = $entry->close($exam, auth()->user());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(trans_choice('{1}Marks entry for :exam is closed — 1 list locked.|[2,*]Marks entry for :exam is closed — :count lists locked.', $count, ['count' => $count, 'exam' => $exam->name]));
    }

    public function openExam(MarkEntryService $entry): void
    {
        abort_unless(Gate::allows(MarkEntryService::REOPEN), 403);
        $exam = $this->examId ? Exam::find($this->examId) : null;

        if (! $exam) {
            return;
        }

        try {
            $entry->open($exam, auth()->user(), $this->openReason);
        } catch (DomainRefusal $e) {
            $e->field ? $this->addError('openReason', $e->getMessage()) : $this->toastError($e->getMessage());

            return;
        }

        $this->openReason = '';
        $this->resetErrorBag('openReason');
        $this->toast(__('Marks entry for :exam is open again.', ['exam' => $exam->name]));
    }

    /**
     * A section by name - "A" is section A of the chosen class, or of every
     * class when none is chosen. WHOLE is a class that is not split.
     */
    public string $sectionFilter = '';

    public const WHOLE_CLASS = '__whole';

    public function mount(MarkEntryService $entry): void
    {
        $list = $entry->exams();

        if (! $this->examId || ! $list->contains('id', $this->examId)) {
            $this->examId = $list->first()?->id;
        }
    }

    public function updatedExamId(): void
    {
        $this->close();
        $this->classFilter = '';
        $this->sectionFilter = '';
    }

    /** A section the new class does not have would show an empty page. */
    public function updatedClassFilter(): void
    {
        $this->sectionFilter = '';
    }

    public function clearFilters(): void
    {
        $this->classFilter = '';
        $this->sectionFilter = '';
    }

    public function open(int $classId, int $sectionId, int $subjectId): void
    {
        $this->classId = $classId;
        $this->sectionId = $sectionId;
        $this->subjectId = $subjectId;
    }

    public function close(): void
    {
        $this->classId = null;
        $this->sectionId = null;
        $this->subjectId = null;
    }

    /**
     * Save the rows the grid says changed. Renderless: the grid already shows
     * what was typed, and redrawing forty rows under a teacher's cursor on
     * every save would lose their place.
     *
     * @param  array<int|string, array<int|string, string>>  $rows
     * @return array{ok: bool, saved: array<int, array<string, mixed>>, errors: array<int, array<int|string, string>>}
     */
    #[Renderless]
    #[Can('exam.marks.enter:edit')]
    public function saveRows(array $rows, MarkEntryService $entry): array
    {
        [$exam, $class, $section, $subject] = $this->target();

        if (! $exam) {
            return ['ok' => false, 'saved' => [], 'errors' => []];
        }

        try {
            $result = $entry->saveRows($exam, $class, $section, $subject, $rows, auth()->user());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return ['ok' => false, 'saved' => [], 'errors' => []];
        }

        if ($result['errors'] !== []) {
            $this->toastError(trans_choice(
                '{1}1 student’s row was not saved — fix the red box.|[2,*]:count students’ rows were not saved — fix the red boxes.',
                count($result['errors']),
                ['count' => count($result['errors'])],
            ));
        }

        return [
            'ok' => true,
            'saved' => collect($result['saved'])->map(fn (array $row) => [
                'total' => MarkEntryService::number($row['total']),
                'carried' => (object) $row['carried'],
                // The test boxes of a part typed here, as saved ("AB" for "a").
                'tests' => (object) ($row['tests'] ?? []),
                'complete' => $row['complete'],
                'grade' => $row['grade'] ?? null,
                'remark' => $row['remark'] ?? null,
                // Marks or grade: true when the row was given a grade, not marks.
                'direct' => (bool) ($row['direct'] ?? false),
                // A Grade subject's one box, as stored ("62%" comes back as its grade).
                'value' => $row['value'] ?? null,
            ])->all(),
            'errors' => $result['errors'],
        ];
    }

    #[Can('exam.marks.enter:edit')]
    public function submit(MarkEntryService $entry): void
    {
        [$exam, $class, $section, $subject] = $this->target();

        if (! $exam) {
            return;
        }

        try {
            $entry->submit($exam, $class, $section, $subject, auth()->user());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__(':subject marks submitted. They are locked now.', ['subject' => $subject->name]));
    }

    public function reopen(MarkEntryService $entry): void
    {
        Gate::authorize(MarkEntryService::REOPEN);

        [$exam, $class, $section, $subject] = $this->target();

        if ($exam) {
            try {
                $entry->reopen($exam, $class, $section, $subject, auth()->user(), $this->reopenReason);
            } catch (DomainRefusal $e) {
                $this->addError('reopenReason', $e->getMessage());

                return;
            }

            $this->reopenReason = '';
            $this->resetErrorBag('reopenReason');
            $this->toast(__(':subject marks are open again for changes.', ['subject' => $subject->name]));
        }
    }

    /** @return array{0: ?Exam, 1: ?SchoolClass, 2: ?Section, 3: ?Subject} */
    private function target(): array
    {
        $exam = $this->examId ? Exam::find($this->examId) : null;
        $class = $this->classId ? SchoolClass::find($this->classId) : null;
        $subject = $this->subjectId ? Subject::find($this->subjectId) : null;
        $section = $this->sectionId ? Section::find($this->sectionId) : null;

        if (! $exam || ! $class || ! $subject || ($this->sectionId && ! $section)) {
            return [null, null, null, null];
        }

        return [$exam, $class, $section, $subject];
    }

    #[Layout('components.layouts.app')]
    public function render(MarkEntryService $entry)
    {
        $exams = $entry->exams();
        $exam = $this->examId ? $exams->firstWhere('id', $this->examId) : null;
        [, $class, $section, $subject] = $this->target();

        $sheets = $exam ? $entry->sheets($exam, auth()->user()) : collect();
        $sheet = null;
        $refusal = null;
        $next = null;

        if ($exam && $class && $subject) {
            try {
                $sheet = $entry->sheet($exam, $class, $section, $subject, auth()->user());
                $changes = $entry->changes($exam, $class, $section, $subject);
            } catch (RuntimeException $e) {
                $refusal = $e->getMessage();
            }

            $key = MarkEntryService::key($class->id, $section?->id, $subject->id);
            $after = $sheets->skipUntil(fn (array $s) => $s['key'] === $key)->skip(1);
            $next = $after->first(fn (array $s) => $s['status'] !== 'SUBMITTED')
                ?? $sheets->first(fn (array $s) => $s['status'] !== 'SUBMITTED' && $s['key'] !== $key);
        }

        $inClass = $sheets->when($this->classFilter !== '', fn ($c) => $c->filter(fn (array $s) => $s['class']->id === (int) $this->classFilter));

        // Sections of the chosen class only - none until a class is picked
        // (a list of one class has it picked already) - and only those it
        // still runs: by name, in order, with "Whole class" last for a class
        // that is not split.
        $listClasses = $sheets->pluck('class')->unique('id');
        $picked = $this->classFilter !== '' ? (int) $this->classFilter : ($listClasses->count() === 1 ? $listClasses->first()->id : null);
        $sectionOptions = $picked === null ? [] : collect(app(ClassSectionOptions::class)->sections($picked))
            ->only($inClass->pluck('section')->filter()->pluck('id')->all())
            ->mapWithKeys(fn (string $name) => [$name => $name])
            ->when($inClass->contains(fn (array $s) => $s['section'] === null), fn ($c) => $c->put(self::WHOLE_CLASS, __('Whole class')))
            ->all();

        return view('livewire.exams.marks-entry', [
            'exams' => $exams,
            'exam' => $exam,
            'class' => $class,
            'section' => $section,
            'subject' => $subject,
            'sheet' => $sheet,
            'refusal' => $refusal,
            'next' => $next,
            'changes' => $changes ?? collect(),
            'sheets' => $sheets,
            'sectionOptions' => $sectionOptions,
            'visible' => $inClass
                ->when($this->sectionFilter !== '', fn ($c) => $c->filter(fn (array $s) => $this->sectionFilter === self::WHOLE_CLASS
                    ? $s['section'] === null
                    : $s['section']?->name === $this->sectionFilter))
                ->when($this->show === 'todo', fn ($c) => $c->filter(fn (array $s) => $s['status'] !== 'SUBMITTED'))
                ->values(),
            'canReopen' => Gate::allows(MarkEntryService::REOPEN),
        ])->title(__('Marks entry'));
    }
}
