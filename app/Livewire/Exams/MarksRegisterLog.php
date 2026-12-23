<?php

namespace App\Livewire\Exams;

use App\Models\Exam;
use App\Models\SchoolClass;
use App\Services\MarkRegisterService;
use App\Support\Academics\ClassSectionOptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Examination -> Marks register -> Log: who typed what.
 *
 * Two views over one exam: **Entries**, every box that holds a value with who
 * entered it, when, and when it last changed (the old ERP's log table); and
 * **Changes**, the change log across every list - a mark changed or cleared,
 * a list submitted, reopened, the exam closed or opened, with the reason.
 *
 * Read-only. Thin by ADR-002: the rows, their scope (a teacher sees their own
 * lists; `exam.marks.all` everything) and every filter option come from
 * MarkRegisterService. The route's `can:exam.marks.register` guards it, and
 * mount() checks again for a direct Livewire call.
 */
class MarksRegisterLog extends Component
{
    use WithPagination;

    public const PER_PAGE = 50;

    #[Url(as: 'exam')]
    public ?int $examId = null;

    #[Url(as: 'class')]
    public ?int $classId = null;

    /** A section of the chosen class; none until a class is picked. */
    #[Url(as: 'section')]
    public ?int $sectionId = null;

    /** A part of the chosen class's result, or GRADES (0) for the grades. */
    #[Url(as: 'part')]
    public ?int $partId = null;

    #[Url(as: 'subject')]
    public ?int $subjectId = null;

    /** entries: every box with a value. changes: the change log. */
    #[Url(as: 'view')]
    public string $view = 'entries';

    public function mount(MarkRegisterService $register): void
    {
        abort_unless(Gate::allows('exam.marks.register'), 403);

        $list = $register->exams();

        if (! $this->examId || ! $list->contains('id', $this->examId)) {
            $this->examId = $list->first()?->id;
        }

        if (! in_array($this->view, ['entries', 'changes'], true)) {
            $this->view = 'entries';
        }
    }

    /** A filter or the view changed: back to the first page. */
    public function updating(string $property): void
    {
        if (in_array($property, ['examId', 'classId', 'sectionId', 'partId', 'subjectId', 'view'], true)) {
            $this->resetPage();
        }
    }

    public function updatedExamId(): void
    {
        $this->reset(['classId', 'sectionId', 'partId', 'subjectId']);
    }

    /** A new class brings its own sections, parts and subjects. */
    public function updatedClassId(): void
    {
        $this->reset(['sectionId', 'partId', 'subjectId']);
    }

    public function updatedView(): void
    {
        if (! in_array($this->view, ['entries', 'changes'], true)) {
            $this->view = 'entries';
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['classId', 'sectionId', 'partId', 'subjectId']);
        $this->resetPage();
    }

    #[Layout('components.layouts.app')]
    public function render(MarkRegisterService $register)
    {
        $user = auth()->user();
        $exams = $register->exams();
        $exam = $this->examId ? $exams->firstWhere('id', $this->examId) : null;
        $classes = $exam ? $register->classes($exam, $user) : collect();

        $options = $this->options($register, $exam, $classes);
        $filters = [
            'class' => $this->classId,
            'section' => $this->sectionId,
            'part' => $this->partId,
            'subject' => $this->subjectId,
        ];

        $page = null;

        if ($exam) {
            $page = $this->view === 'changes'
                ? $register->changes($exam, $user, $filters, self::PER_PAGE)
                : $register->entries($exam, $user, $filters, self::PER_PAGE);
        }

        return view('livewire.exams.marks-register-log', [
            'exams' => $exams,
            'exam' => $exam,
            'classOptions' => $classes->mapWithKeys(fn (array $row) => [$row['class']->id => $row['class']->name])->all(),
            'sectionOptions' => $options['sections'],
            'partOptions' => $options['parts'],
            'subjectOptions' => $options['subjects'],
            'page' => $page,
            'filtered' => $this->classId !== null,
        ])->title(__('Marks register'));
    }

    /**
     * The choices that follow the class - its sections, parts and subjects -
     * and dropping any value the URL carried that the class does not have.
     *
     * @param  Collection<int, array{class: SchoolClass, sections: Collection<int, mixed>}>  $classes
     * @return array{sections: array<int, string>, parts: array<int, string>, subjects: array<int, string>}
     */
    private function options(MarkRegisterService $register, ?Exam $exam, Collection $classes): array
    {
        $empty = ['sections' => [], 'parts' => [], 'subjects' => []];
        $row = $this->classId ? $classes->first(fn (array $row) => $row['class']->id === $this->classId) : null;

        if (! $exam || ! $row) {
            $this->reset(['classId', 'sectionId', 'partId', 'subjectId']);

            return $empty;
        }

        $class = $row['class'];
        // The class's own running sections - never one it has dropped - of
        // them only those this person has marks in.
        $sections = collect(app(ClassSectionOptions::class)->sections($class->id))
            ->only($row['sections']->filter()->map(fn ($section) => $section->id)->all())
            ->all();

        // The parts that are typed - one brought in from earlier tests has
        // no entries of its own - and the grades, once, when the class has them.
        $parts = $register->parts($exam, $class);
        $partOptions = $parts->where('carried', false)
            ->mapWithKeys(fn (array $part) => [$part['id'] => $part['id'] === MarkRegisterService::GRADES
                ? __('Grades')
                : __(':part · out of :n', ['part' => $part['title'], 'n' => $part['marks']])])
            ->all();

        // A marks-or-grade subject's grades, given instead of marks, are
        // listed under the grades too.
        $takesGrades = $parts->contains('grades', true)
            || $register->subjects($exam, $class, auth()->user())->contains(fn ($subject) => $subject->takesEitherMarksOrGrade());

        if ($takesGrades && ! array_key_exists(MarkRegisterService::GRADES, $partOptions)) {
            $partOptions[MarkRegisterService::GRADES] = __('Grades');
        }

        if ($this->sectionId !== null && ! array_key_exists($this->sectionId, $sections)) {
            $this->sectionId = null;
        }

        // A section picked: only the subjects taught in it.
        $subjects = $register->subjects($exam, $class, auth()->user(), $this->sectionId)->mapWithKeys(fn ($subject) => [$subject->id => $subject->fullLabel()])->all();

        if ($this->partId !== null && ! array_key_exists($this->partId, $partOptions)) {
            $this->partId = null;
        }

        if ($this->subjectId !== null && ! array_key_exists($this->subjectId, $subjects)) {
            $this->subjectId = null;
        }

        return ['sections' => $sections, 'parts' => $partOptions, 'subjects' => $subjects];
    }
}
