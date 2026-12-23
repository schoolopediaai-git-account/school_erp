<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Examination → Exams: the exams this session holds, the classes that sit each
 * one, and whether its date sheet is out (M11-02).
 *
 * Adding or changing an exam is step 1 of three (ExamSteps): Save and
 * continue goes on to its marks distribution, then its subjects.
 *
 * There is no date sheet to put out (owner, 2026-09-23): an exam is ready
 * once its three steps are done, and open for marks once it has subjects.
 *
 * An exam a part takes its marks from (PT-1, PT-2, PT-3 under All's PT) is
 * listed inside that exam's card, not on its own, and "Add a test" there
 * adds an exam already ticked into the part (owner, 2026-10-26). Which exam
 * feeds which is the marks distribution's - nothing here names a test.
 *
 * Thin by ADR-002 - classes that cannot leave once their papers are set, an
 * exam that cannot go once its marks are in: all of it
 * is ExamService's. The route's `can:exams.setup` guards the page and every
 * button on it.
 */
class ExamList extends Component
{
    use InteractsWithToasts;

    /**
     * The exam being written; 0 while adding one. In the URL, so the stepper
     * on the next two steps can send you back to it.
     */
    #[Url(as: 'edit', except: null)]
    public ?int $editingId = null;

    /**
     * all | ready | empty - which exams to list. The figures at the
     * top link here: "Exams ready" opens on the ready ones, "Classes with no
     * subjects" on the exams that still have such a class.
     */
    #[Url(as: 'show', except: 'all')]
    public string $show = 'all';

    /** @var array<string, mixed> */
    public array $form = self::BLANK;

    private const BLANK = ['name' => '', 'code' => '', 'classes' => [], 'note' => ''];

    /**
     * Adding a test into a part of another exam: the exam and the part's key
     * (MarkDistributionService::takenFrom). Null for an exam of its own.
     *
     * @var array{exam: int, part: string}|null
     */
    public ?array $feeding = null;

    public function mount(): void
    {
        $this->show = in_array($this->show, ['all', 'ready', 'empty'], true) ? $this->show : 'all';

        match (true) {
            $this->editingId === 0 && Gate::allows('exams.setup:add') => $this->compose(),
            $this->editingId > 0 && Exam::whereKey($this->editingId)->exists() => $this->edit($this->editingId),
            default => $this->editingId = null,
        };
    }

    public function compose(): void
    {
        $this->feeding = null;
        $this->editingId = 0;
        $this->form = self::BLANK;
        $this->resetErrorBag();
    }

    /**
     * Add a test that a part of another exam takes its marks from: the
     * part's classes ticked, and a name like the tests already there.
     */
    public function composeFor(int $examId, string $part, MarkDistributionService $marks): void
    {
        if ($this->denies('exams.setup:add')) {
            return;
        }

        $exam = Exam::findOrFail($examId);
        $group = collect($marks->takenFrom(collect([$exam]))[$exam->id] ?? [])->firstWhere('key', $part);

        if (! $group) {
            return;
        }

        $this->compose();
        $this->feeding = ['exam' => $exam->id, 'part' => $part];
        $this->form['classes'] = array_map('strval', $group['classes']);
        $this->form['name'] = self::nextName(Exam::query()->whereKey($group['from'])->pluck('name'));
    }

    public function edit(int $id): void
    {
        $exam = Exam::with('classes')->findOrFail($id);

        $this->feeding = null;
        $this->editingId = $exam->id;
        $this->form = [
            'name' => $exam->name,
            'code' => $exam->code,
            'classes' => $exam->classes->pluck('id')->map(fn ($id) => (string) $id)->all(),
            'note' => $exam->note ?? '',
        ];
        $this->resetErrorBag();
    }

    public function close(): void
    {
        $this->feeding = null;
        $this->editingId = null;
        $this->form = self::BLANK;
        $this->resetErrorBag();
    }

    /** Save, then on to step 2 - or step 3 for somebody who cannot set marks. */
    public function saveAndContinue(ExamService $exams): void
    {
        $exam = $this->store($exams);

        if (! $exam) {
            return;
        }

        $next = match (true) {
            Gate::allows('exams.marks') => route('exams.marks', ['exam' => $exam->id]),
            Gate::allows('exams.papers') => route('exams.subjects', ['exam' => $exam->id]),
            default => null,
        };

        if ($next === null) {
            $this->close();
            $this->toast(__(':exam saved.', ['exam' => $exam->name]));

            return;
        }

        session()->flash('status', __(':exam saved. Next: its classes and marks.', ['exam' => $exam->name]));
        $this->redirect($next, navigate: true);
    }

    public function save(ExamService $exams): void
    {
        $adding = ! $this->editingId;

        if ($exam = $this->store($exams)) {
            $this->close();
            $this->toast($adding
                ? __(':exam added. Next, set its classes and marks on Exam setup.', ['exam' => $exam->name])
                : __(':exam saved.', ['exam' => $exam->name]));
        }
    }

    private function store(ExamService $exams): ?Exam
    {
        if ($this->denies($this->editingId ? 'exams.setup:edit' : 'exams.setup:add')) {
            return null;
        }

        $feeding = ! $this->editingId ? $this->feeding : null;

        // Classes are put in on Exam setup (owner, 2026-12-04); only a test
        // added under a part of another exam starts with that part's classes.
        $data = $this->form;

        if (! $feeding) {
            unset($data['classes']);
        }

        $exam = $this->attempt(fn () => DB::transaction(function () use ($exams, $feeding, $data) {
            $exam = $exams->saveExam($data, $this->editingId ? Exam::findOrFail($this->editingId) : null, auth()->id());

            // A test added under a part goes straight into it.
            if ($feeding) {
                app(MarkDistributionService::class)->addSource(Exam::findOrFail($feeding['exam']), $feeding['part'], $exam);
            }

            return $exam;
        }));

        return $exam instanceof Exam ? $exam : null;
    }

    #[Can('exams.setup:delete')]
    public function delete(int $id, ExamService $exams): void
    {
        if ($this->attempt(fn () => $exams->deleteExam(Exam::findOrFail($id)))) {
            $this->close();
            $this->toast(__('Removed.'));
        }
    }

    /**
     * The next name after tests named alike - "PT-4" after PT-1, PT-2, PT-3;
     * blank when they are not numbered the one way.
     *
     * @param  Collection<int, string>  $names
     */
    private static function nextName(Collection $names): string
    {
        $numbered = $names->map(fn (string $name) => preg_match('/^(.*?)(\d+)$/u', trim($name), $m) ? [$m[1], (int) $m[2]] : null);

        if ($numbered->isEmpty() || $numbered->contains(null) || $numbered->pluck(0)->unique()->count() !== 1) {
            return '';
        }

        return $numbered->first()[0].($numbered->max(1) + 1);
    }

    /**
     * The one try/catch on this screen. A refusal about one field is also put
     * under that field, so a missing name is marked where it was typed.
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
        $progress = $list->mapWithKeys(fn (Exam $exam) => [$exam->id => $exams->overview($exam)]);
        $readyExams = $list->mapWithKeys(fn (Exam $exam) => [$exam->id => $exams->isReady($exam)]);

        $marks = app(MarkDistributionService::class);
        $byId = $list->keyBy('id');
        // exam id => its parts brought in from other exams, with those exams.
        $takes = collect($marks->takenFrom($list))->map(fn (array $parts) => array_map(fn (array $part) => $part + [
            'exams' => collect($part['from'])->map(fn (int $id) => $byId->get($id))->filter()->values(),
        ], $parts));

        $shown = $list->filter(fn (Exam $exam) => match ($this->show) {
            'ready' => $readyExams[$exam->id],
            'empty' => $progress[$exam->id]->contains(fn (array $row) => $row['papers'] === 0),
            default => true,
        })->values();

        // A test listed inside a card shown is not listed again on its own.
        $inside = $shown->flatMap(fn (Exam $exam) => collect($takes->get($exam->id, []))->flatMap(fn (array $part) => $part['from']))->unique()->all();

        // What each test is out of, in its first class - "PT-2 · out of 80".
        $outOf = $list->mapWithKeys(fn (Exam $exam) => [$exam->id => (int) ($marks->forExam($exam)->first()?->sum('marks') ?? 0)]);

        // The parts the exam being edited feeds, for the form: "PT of All".
        $feedsInto = $this->editingId ? $takes->flatMap(fn (array $parts, int $examId) => collect($parts)
            ->filter(fn (array $part) => in_array($this->editingId, $part['from'], true))
            ->map(fn (array $part) => ['part' => $part['title'], 'exam' => $byId->get($examId)?->name]))->values() : collect();

        $feeding = $this->feeding ? collect($takes->get($this->feeding['exam'], []))->firstWhere('key', $this->feeding['part']) : null;

        return view('livewire.exams.exam-list', [
            'exams' => $shown->reject(fn (Exam $exam) => in_array($exam->id, $inside, true))->values(),
            'takes' => $takes,
            'outOf' => $outOf,
            'feedsInto' => $feedsInto,
            'feedingInto' => $feeding ? ['part' => $feeding['title'], 'exam' => $byId->get($this->feeding['exam'])?->name] : null,
            'listed' => $list->count(),
            'needSubjects' => $list->filter(fn (Exam $exam) => $progress[$exam->id]->contains(fn (array $row) => $row['papers'] === 0))->count(),
            'progress' => $progress,
            'readyExams' => $readyExams,
            'summary' => $exams->summary(),
        ])->title(__('Exam name'));
    }
}
