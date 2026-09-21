<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Services\ExamService;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Attributes\Layout;
use Livewire\Component;
use RuntimeException;

/**
 * Examination → Exams: the exams this session holds, the classes that sit each
 * one, and whether its date sheet is out (M11-02).
 *
 * Thin by ADR-002 - dates inside the session, classes that cannot leave once
 * their papers are set, a date sheet that cannot go out half-dated: all of it
 * is ExamService's. The route's `can:exams.setup` guards the page and every
 * button on it.
 */
class ExamList extends Component
{
    use InteractsWithToasts;

    /** The exam being written; 0 while adding one. */
    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    public function compose(): void
    {
        $this->editingId = 0;
        $this->form = [
            'name' => '', 'code' => '', 'kind_code' => app(LookupCatalogue::class)->firstMappedTo('exam_kind', 'TERM') ?? '', 'term_code' => '',
            'starts_on' => '', 'ends_on' => '', 'classes' => [], 'note' => '',
        ];
        $this->resetErrorBag();
    }

    public function edit(int $id): void
    {
        $exam = Exam::with('classes')->findOrFail($id);

        $this->editingId = $exam->id;
        $this->form = [
            'name' => $exam->name,
            'code' => $exam->code,
            'kind_code' => $exam->kind_code ?? app(LookupCatalogue::class)->firstMappedTo('exam_kind', $exam->kind) ?? '',
            'term_code' => (string) ($exam->term_code ?? ''),
            'starts_on' => $exam->starts_on->toDateString(),
            'ends_on' => $exam->ends_on->toDateString(),
            'classes' => $exam->classes->pluck('id')->map(fn ($id) => (string) $id)->all(),
            'note' => $exam->note ?? '',
        ];
        $this->resetErrorBag();
    }

    public function close(): void
    {
        $this->editingId = null;
        $this->form = [];
        $this->resetErrorBag();
    }

    public function allClasses(bool $on): void
    {
        $this->form['classes'] = $on
            ? SchoolClass::query()->ordered()->pluck('id')->map(fn ($id) => (string) $id)->all()
            : [];
    }

    public function save(ExamService $exams): void
    {
        $adding = ! $this->editingId;

        $exam = $this->attempt(fn () => $exams->saveExam(
            $this->form,
            $adding ? null : Exam::findOrFail($this->editingId),
            auth()->id(),
        ));

        if ($exam) {
            $this->close();
            $this->toast($adding
                ? __(':exam added. Set its papers on Exam subjects.', ['exam' => $exam->name])
                : __(':exam saved.', ['exam' => $exam->name]));
        }
    }

    public function publish(int $id, ExamService $exams): void
    {
        if ($this->attempt(fn () => $exams->publish(Exam::findOrFail($id), auth()->id()))) {
            $this->toast(__('The date sheet is out. Teachers can see it now.'));
        }
    }

    public function unpublish(int $id, ExamService $exams): void
    {
        if ($this->attempt(fn () => $exams->unpublish(Exam::findOrFail($id)))) {
            $this->toast(__('Back to draft. Teachers no longer see it.'));
        }
    }

    public function delete(int $id, ExamService $exams): void
    {
        if ($this->attempt(fn () => $exams->deleteExam(Exam::findOrFail($id)))) {
            $this->close();
            $this->toast(__('Removed.'));
        }
    }

    /**
     * The one try/catch on this screen. A refusal about one field is also put
     * under that field, so a wrong end date is marked where it was typed.
     */
    private function attempt(callable $work): mixed
    {
        $this->resetErrorBag();

        try {
            return $work() ?? true;
        } catch (RuntimeException $e) {
            if ($e instanceof DomainRefusal && $e->field) {
                $this->addError('form.'.$e->field, $e->getMessage());
            }

            $this->toastError($e->getMessage());

            return false;
        }
    }

    #[Layout('components.layouts.app')]
    public function render(ExamService $exams)
    {
        $list = $exams->exams();

        return view('livewire.exams.exam-list', [
            'exams' => $list,
            'progress' => $list->mapWithKeys(fn (Exam $exam) => [$exam->id => $exams->overview($exam)]),
            'summary' => $exams->summary(),
            'classes' => SchoolClass::query()->ordered()->get(),
            // Both are lists the school manages (Settings -> Lists).
            'kinds' => app(LookupCatalogue::class)->options('exam_kind'),
            'terms' => app(LookupCatalogue::class)->options('exam_term'),
        ])->title(__('Exams'));
    }
}
