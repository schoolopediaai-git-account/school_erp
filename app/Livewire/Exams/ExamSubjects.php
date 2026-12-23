<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\ExamSubjectListService;
use App\Services\MarkDistributionService;
use App\Services\StudentSubjectService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Examination → Exam subjects: a class's exam subjects, set once and used by
 * every exam it sits (owner, 2026-12-04; ExamSubjectListService) - or, with one
 * exam picked (`for`), that exam's own. For either: which subjects are
 * in it, and the order they print in (M11-02). Step 3 of setting an exam up
 *
 * **Only subjects ticked for Exams on Subjects are listed** (owner's rule,
 * 2026-09-13), and only those the class runs - ExamService::examinable().
 *
 * A row is a tick, an order number and the subject's marks split (no date,
 * no time). A subject is marked the way its class is (Marks distribution)
 * unless it is given its own split here (owner, 2026-10-26: IX-X's IT is
 * Theory 50 + Practical 50 beside the class's PT, MA, Portfolio, SE and
 * Annual exam) - ExamService::saveSubjectSplit. The order number is the
 * order results, report cards and marks entry list the subjects in - 1 first. The pass marks are
 * shown, never typed: theory and practical, as set on Settings -> Subjects
 * (owner, 2026-09-30).
 *
 * An order saves itself when the box is left. A refusal is put under its row
 * and the typed number stays, so it can be fixed where it was made. The
 * route's `can:exams.papers` guards the page and every save on it.
 */
class ExamSubjects extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'exam')]
    public ?int $examId = null;

    /**
     * 'all' sets the class's subjects for every exam; 'exam' only $examId's.
     * 'all' is the class's first exam in the "Subjects for" box (owner,
     * 2026-12-14: no "All exams" option): its subjects are the class's.
     */
    #[Url(as: 'for', except: 'all')]
    public string $scope = 'all';

    /** The "Subjects for" box: an exam's id. The class's first exam is the class list. */
    public string $target = '';

    #[Url(as: 'class')]
    public ?int $classId = null;

    /** Only the subjects taught in this section (a view filter: exam subjects are per class). */
    #[Url(as: 'section')]
    public ?int $sectionId = null;

    /**
     * Only the subjects this stream's students take - the class's core ones
     * and the optional ones they chose (a view filter, like Section). Shown
     * where the class has streams, i.e. XI and XII (owner, 2026-12-07).
     */
    #[Url(as: 'stream')]
    public ?int $streamId = null;

    /**
     * The order box of every paper in the exam, keyed by subject id. A subject
     * not in the exam has no entry.
     *
     * @var array<int, string>
     */
    public array $orders = [];

    /** subject id => "10:42", when that row last saved. */
    public array $saved = [];

    public bool $copyOpen = false;

    /** @var list<string> */
    public array $copyTo = [];

    /** Bumped whenever the rows are reloaded, so the table is redrawn from the server. */
    public int $version = 0;

    /** The subject whose marks split is open in the side panel. */
    public ?int $splitSubjectId = null;

    /** @var array<int|string, string> class part id => this subject's marks */
    public array $splitMarks = [];

    /** @var array<string, string> parts only this subject has: type code => marks */
    public array $splitAdd = [];

    public string $newPart = '';

    public string $newMarks = '';

    /** The exam whose "Use class subjects" waits for a yes, in the app's own box. */
    public ?int $classListExamId = null;

    public function mount(ExamService $exams): void
    {
        // No exam is picked for the person (owner, 2026-12-14): "Select exam"
        // until they choose one - unless a link names one (?exam=).
        $this->pickClass();
        $this->keepExamOfClass();
        $this->load();
    }

    public function updatedTarget(): void
    {
        // "Select exam" (blank, owner 2026-12-14) shows nothing until one is picked.
        $this->examId = $this->target !== '' ? (int) $this->target : null;
        $this->keepExamOfClass();

        $this->closeSplit();
        $this->pickClass();
        $this->resetRows();
        $this->load();
    }

    private function everyExam(): bool
    {
        return $this->scope !== 'exam';
    }

    public function updatedClassId(): void
    {
        // A new class empties the section, the stream and the exam; nothing
        // is picked for it.
        $this->sectionId = null;
        $this->streamId = null;
        $this->examId = null;
        $this->closeSplit();
        $this->keepExamOfClass();
        $this->resetRows();
        $this->load();
    }

    /** A new section has its own streams: start again from All streams. */
    public function updatedSectionId(): void
    {
        $this->streamId = null;
    }

    /** Put a subject into the exam for this class, or take it out. */
    public function toggle(int $subjectId, ExamService $exams, ExamSubjectListService $lists): void
    {
        $in = array_key_exists($subjectId, $this->orders);

        if ($this->denies($in ? 'exams.papers:delete' : 'exams.papers:add')) {
            return;
        }

        [$exam, $class, $subject] = $this->target($subjectId);

        $done = $this->attempt(function () use ($exams, $lists, $exam, $class, $subject, $in) {
            match (true) {
                $this->everyExam() && $in => $lists->remove($class, $subject),
                $this->everyExam() => $lists->add($class, $subject),
                $in => $lists->forExamOnly($exam, $class, fn () => $exams->excludePaper($exam, $class, $subject)),
                default => $lists->forExamOnly($exam, $class, fn () => $exams->includePaper($exam, $class, $subject)),
            };

            $this->toast($in
                ? __(':subject taken out for :class.', ['subject' => $subject->name, 'class' => $class->name])
                : __(':subject added for :class.', ['subject' => $subject->name, 'class' => $class->name]));

            return true;
        }, $subjectId);

        if ($done) {
            unset($this->saved[$subjectId]);
            $this->load();
        }
    }

    /** Tick every subject of the class. */
    #[Can('exams.papers:add')]
    public function selectAll(ExamService $exams, ExamSubjectListService $lists): void
    {
        $class = $this->schoolClass();
        $exam = $this->exam();

        if (! $class || (! $this->everyExam() && ! $exam)) {
            return;
        }

        $done = $this->attempt(fn () => $this->everyExam()
            ? $lists->addAll($class)
            : $lists->forExamOnly($exam, $class, fn () => $exams->papersFor($exam, $class)->whereNull('paper')
                ->each(fn (array $row) => $exams->includePaper($exam, $class, $row['subject']))));

        if ($done !== false) {
            $this->toast(__('All subjects of :class are ticked.', ['class' => $class->name]));
            $this->load();
        }
    }

    /** Ask before putting an exam back on the class's subjects. */
    public function askClassList(int $examId): void
    {
        $this->classListExamId = $examId;
    }

    /** Put one exam back on the class's subjects. */
    #[Can('exams.papers:delete')]
    public function useClassList(int $examId, ExamSubjectListService $lists): void
    {
        $class = $this->schoolClass();
        $exam = Exam::findOrFail($examId);

        if ($this->denies('exams.papers:add')) {
            return;
        }

        $this->classListExamId = null;

        if ($class && $this->attempt(fn () => $lists->useClassList($exam, $class))) {
            // The first exam back on the class's list is the class list again.
            $this->keepExamOfClass();
            $this->toast(__(':exam now has the same subjects as :class.', ['exam' => $exam->name, 'class' => $class->name]));
            $this->load();
        }
    }

    /** Save one row's order number. Called when its box is left. */
    #[Can('exams.papers:edit')]
    public function saveOrder(int $subjectId, ExamService $exams, ExamSubjectListService $lists): void
    {
        // Not in the exam: nothing to order.
        if (! array_key_exists($subjectId, $this->orders)) {
            return;
        }

        [$exam, $class, $subject] = $this->target($subjectId);

        $save = fn () => $this->everyExam()
            ? $lists->order($class, $subject, $this->orders[$subjectId])
            : $lists->forExamOnly($exam, $class, fn () => $exams->orderPaper($exam, $class, $subject, $this->orders[$subjectId]));

        if ($this->attempt($save, $subjectId)) {
            $this->saved[$subjectId] = now()->format('H:i');
            // Redrawn in the new order.
            $this->load();
        }
    }

    /**
     * Save the order the rows were dragged into: the ticked subjects shown,
     * first first. Numbers them 1, 2, 3.
     *
     * @param  list<int|string>  $subjectIds
     */
    #[Can('exams.papers:edit')]
    public function reorder(array $subjectIds, ExamService $exams, ExamSubjectListService $lists): void
    {
        $class = SchoolClass::find($this->classId);

        if (! $class) {
            return;
        }

        $save = function () use ($subjectIds, $class, $exams, $lists) {
            if ($this->everyExam()) {
                $lists->reorder($class, $subjectIds);

                return true;
            }

            $exam = Exam::findOrFail($this->examId);

            return $lists->forExamOnly($exam, $class, fn () => $exams->reorderPapers($exam, $class, $subjectIds)) ?? true;
        };

        if ($this->attempt($save)) {
            $this->resetErrorBag();
            $this->toast(__('Order saved.'));
            // Redrawn in the new order, with the new numbers.
            $this->load();
        }
    }

    /** Open a subject's marks split in the side panel. */
    public function openSplit(int $subjectId, ExamService $exams): void
    {
        // A marks split belongs to one exam: on the class list, the class's
        // first exam (owner, 2026-12-14), as no other exam is picked there.
        if (! $this->exam()) {
            return;
        }

        [$exam, $class, $subject] = $this->target($subjectId);
        $split = $exams->subjectSplit($exam, $class, $subject);

        if (! $split) {
            return;
        }

        $this->splitSubjectId = $subjectId;
        $this->splitMarks = collect($split['parts'])->mapWithKeys(fn (array $part) => [$part['id'] => (string) $part['marks']])->all();
        $this->splitAdd = [];
        $this->newPart = '';
        $this->newMarks = '';
        $this->resetErrorBag();
    }

    public function closeSplit(): void
    {
        $this->reset(['splitSubjectId', 'splitMarks', 'splitAdd', 'newPart', 'newMarks']);
        $this->resetErrorBag();
    }

    /** A part only this subject has, put in the list to save with the rest. */
    public function addSplitPart(): void
    {
        $this->resetErrorBag(['newPart', 'newMarks']);

        if ($this->newPart === '' || app(LookupCatalogue::class)->find('mark_part', $this->newPart) === null) {
            $this->addError('newPart', __('Pick the part — Theory, Practical.'));

            return;
        }

        if (! ctype_digit($this->newMarks) || (int) $this->newMarks < 1 || (int) $this->newMarks > 999) {
            $this->addError('newMarks', __('A whole number from 1 to 999.'));

            return;
        }

        $this->splitAdd[$this->newPart] = $this->newMarks;
        $this->newPart = '';
        $this->newMarks = '';
    }

    public function removeSplitPart(string $code): void
    {
        unset($this->splitAdd[$code]);
    }

    #[Can('exams.papers:edit')]
    public function saveSplit(ExamService $exams): void
    {
        // A marks split belongs to one exam: on the class list, the class's
        // first exam (owner, 2026-12-14), as no other exam is picked there.
        if (! $this->exam()) {
            return;
        }

        if (! $this->splitSubjectId) {
            return;
        }

        [$exam, $class, $subject] = $this->target($this->splitSubjectId);

        try {
            $exams->saveSubjectSplit($exam, $class, $subject, $this->splitMarks, $this->splitAdd);
        } catch (RuntimeException $e) {
            $e instanceof DomainRefusal && $e->field
                ? $this->addError('split', $e->getMessage())
                : $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__(':subject has its own marks split in :exam for :class.', ['subject' => $subject->name, 'exam' => $exam->name, 'class' => $class->name]));
        $this->closeSplit();
        $this->load();
    }

    /** Put the open subject back on the class's split. */
    #[Can('exams.papers:edit')]
    public function resetSplit(ExamService $exams): void
    {
        // A marks split belongs to one exam: on the class list, the class's
        // first exam (owner, 2026-12-14), as no other exam is picked there.
        if (! $this->exam()) {
            return;
        }

        if (! $this->splitSubjectId) {
            return;
        }

        [$exam, $class, $subject] = $this->target($this->splitSubjectId);

        if ($this->attempt(fn () => $exams->resetSubjectSplit($exam, $class, $subject))) {
            $this->toast(__(':subject is marked the way :class is again.', ['subject' => $subject->name, 'class' => $class->name]));
            $this->closeSplit();
            $this->load();
        }
    }

    #[Can('exams.papers:edit')]
    public function copy(ExamSubjectListService $lists): void
    {
        $class = $this->schoolClass();

        // The class's subjects are copied: from any exam that uses them.
        $exam = $this->exam();
        if (! $class || ! $exam || $lists->isOwn($exam, $class)) {
            return;
        }

        $result = $this->attempt(fn () => ['copied' => $lists->copyTo($class, $this->copyTo)]);

        if (! $result) {
            return;
        }

        $this->toast(trans_choice(
            '{0}Nothing copied — those classes are not examined in these subjects.|{1}1 subject copied, in the same order.|[2,*]:count subjects copied, in the same order.',
            $result['copied'],
            ['count' => $result['copied']],
        ));

        $this->copyOpen = false;
        $this->copyTo = [];
    }

    /**
     * The one try/catch on this screen. A refusal about a row is also put
     * under that row, and always toasts.
     */
    private function attempt(callable $work, ?int $subjectId = null, string $box = 'orders'): mixed
    {
        if ($subjectId !== null) {
            $this->resetErrorBag("orders.{$subjectId}");
        }

        try {
            return $work() ?? true;
        } catch (RuntimeException $e) {
            if ($subjectId !== null && $e instanceof DomainRefusal) {
                $this->addError("{$box}.{$subjectId}", $e->getMessage());
            }

            $this->toastError($e->getMessage());

            return false;
        }
    }

    /** Every active class; the class comes first and the exams follow it. */
    private function pickClass(): void
    {
        $ids = SchoolClass::query()->where('is_active', true)->ordered()->pluck('id');

        // No class is picked for the person (owner, 2026-12-14): the page
        // shows nothing until they choose one. One no longer running is dropped.
        if ($this->classId && ! $ids->contains($this->classId)) {
            $this->classId = null;
        }
    }

    /**
     * The exams the "Subjects for" box offers: only those the chosen class
     * sits (owner, 2026-12-06), less a test typed in another exam's part -
     * in the order they were added (owner, 2026-12-14: ascending), the
     * first standing for the class's own list.
     *
     * @return Collection<int, Exam>
     */
    private function examsOfClass(): Collection
    {
        $exams = app(ExamService::class);
        $class = $this->schoolClass();

        return $exams->listedExams()
            ->filter(fn (Exam $e) => $class && $e->classes()->whereKey($class->id)->exists() && ! $exams->isTypedElsewhere($e, $class->id))
            ->sortBy('id')
            ->values();
    }

    /**
     * The "Subjects for" box (owner, 2026-12-14): blank ("Select exam") until
     * an exam is chosen, and again on a new class. The class's first exam
     * sets the class's list; any other exam only its own.
     */
    private function keepExamOfClass(): void
    {
        $list = $this->examsOfClass();

        // None picked, or one the class does not sit: back to "Select exam".
        if (! $this->examId || ! $list->contains('id', $this->examId)) {
            $this->examId = null;
            $this->scope = 'all';
            $this->target = '';

            return;
        }

        // The class's first exam is the class's list - unless it keeps its
        // own subjects, then it is edited like any other exam (owner,
        // 2026-12-14: every exam looks the same on this page).
        $first = $list->first();
        $class = $this->schoolClass();
        $this->scope = $this->examId === $first->id && ! ($class && app(ExamSubjectListService::class)->isOwn($first, $class)) ? 'all' : 'exam';
        $this->target = (string) $this->examId;
    }

    private function load(): void
    {
        $this->orders = [];
        $exam = $this->exam();
        $class = $this->schoolClass();

        if ($class && $this->everyExam()) {
            foreach (app(ExamSubjectListService::class)->rows($class)->whereNotNull('entry') as $row) {
                $this->orders[$row['subject']->id] = (string) ($row['entry']->sort_order ?? '');
            }
        } elseif ($exam && $class) {
            foreach (app(ExamService::class)->papersFor($exam, $class) as $row) {
                if ($row['paper']) {
                    $this->orders[$row['subject']->id] = $row['paper']->sort_order !== null ? (string) $row['paper']->sort_order : '';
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

    /** @return array{0: ?Exam, 1: SchoolClass, 2: Subject} */
    private function target(int $subjectId): array
    {
        return [
            $this->everyExam() ? $this->exam() : Exam::findOrFail($this->examId),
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
    public function render(ExamService $exams, MarkDistributionService $marks, ExamSubjectListService $lists)
    {
        $every = $this->everyExam();
        $exam = $this->exam();
        $class = $this->schoolClass();
        $section = $class && $this->sectionId && array_key_exists($this->sectionId, app(ClassSectionOptions::class)->sections($class->id))
            ? Section::find($this->sectionId)
            : null;
        $streams = app(ClassSectionOptions::class)->streams($class?->id, $section?->id);

        if ($this->streamId !== null && ! array_key_exists($this->streamId, $streams)) {
            $this->streamId = null;
        }

        $streamSubjects = $class && $this->streamId
            ? app(StudentSubjectService::class)->subjectIdsOfStream($class, $section?->id, $this->streamId)
            : null;
        $parts = ($exam && $class) ? $marks->components($exam, $class) : collect();
        $splitSubject = $this->splitSubjectId ? Subject::find($this->splitSubjectId) : null;
        $catalogue = app(LookupCatalogue::class);

        return view('livewire.exams.exam-subjects', [
            'split' => $exam && $class && $splitSubject ? $exams->subjectSplit($exam, $class, $splitSubject) : null,
            'splitSubject' => $splitSubject,
            // Parts a subject can be given that the class does not have yet.
            'newPartOptions' => collect($catalogue->options('mark_part'))
                ->reject(fn ($label, $code) => $parts->contains('part_id', $catalogue->find('mark_part', (string) $code)) || isset($this->splitAdd[$code]))
                ->all(),
            'partLabels' => $catalogue->options('mark_part'),
            // A test typed in another exam's part ("All" -> PT) is not listed on its own.
            'hasExams' => $exams->listedExams()->isNotEmpty(),
            'exams' => $this->examsOfClass(),
            'exam' => $exam,
            'class' => $class,
            'every' => $every,
            'classes' => SchoolClass::query()->where('is_active', true)->ordered()->get(),
            'classListExam' => $this->classListExamId ? Exam::find($this->classListExamId) : null,
            'isOwn' => $exam && $class && $lists->isOwn($exam, $class),
            'sectionOptions' => app(ClassSectionOptions::class)->sections($class?->id),
            'section' => $section,
            'streams' => $streams,
            'stream' => $this->streamId ? ($streams[$this->streamId] ?? null) : null,
            'rows' => (match (true) {
                ! $class => collect(),
                // The class list, with the first exam's paper of each subject
                // for its marks split (owner, 2026-12-14).
                $every => (function () use ($lists, $exams, $exam, $class) {
                    $papers = $exam ? $exams->papersFor($exam, $class)->keyBy(fn (array $row) => $row['subject']->id) : collect();

                    return $lists->rows($class)->map(fn (array $row) => ['subject' => $row['subject'], 'paper' => $papers[$row['subject']->id]['paper'] ?? null]);
                })(),
                $exam !== null => $exams->papersFor($exam, $class),
                default => collect(),
            })->when($section, fn ($rows) => $rows->filter(fn (array $row) => app(AcademicStructureService::class)
                ->teaches($class->id, $section->id, (int) $row['subject']->id, app(SchoolContext::class)->sessionId()))->values())
                ->when($streamSubjects !== null, fn ($rows) => $rows
                    ->filter(fn (array $row) => in_array((int) $row['subject']->id, $streamSubjects, true))->values()),
            'parts' => $parts,
        ])->title(__('Exam subjects'));
    }
}
