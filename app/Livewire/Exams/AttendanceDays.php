<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\ExamAttendanceDaysService;
use App\Services\ExamService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Examination -> Exam attendance (owner, 2026-10-26): the days each student
 * attended out of the days counted, for an exam - worked out from Student
 * attendance, and corrected here by hand where the register is wrong. What
 * is shown here is what the report card, the marks register and the result
 * print. A teacher gets the sections they are class teacher of.
 *
 * Thin by ADR-002: the figures and every rule are ExamAttendanceDaysService's.
 */
class AttendanceDays extends Component
{
    use InteractsWithToasts;

    public const EDIT = 'exam.attendance:edit';

    #[Url(as: 'exam')]
    public ?int $examId = null;

    #[Url(as: 'class')]
    public ?int $classId = null;

    #[Url(as: 'section')]
    public ?int $sectionId = null;

    /** The days counted, as typed (Y-m-d); blank is the session's. */
    public ?string $from = null;

    public ?string $to = null;

    /** @var array<int|string, array{attended: string, out_of: string}> student id => what is typed */
    public array $rows = [];

    /** @var array<int|string, string> student id => why it was not saved */
    public array $problems = [];

    public function mount(): void
    {
        abort_unless(Gate::allows('exam.attendance'), 403);

        if (! $this->exam()) {
            $this->examId = $this->exams()->first()?->id;
        }

        $this->settle();
    }

    public function updatedExamId(): void
    {
        $this->reset(['classId', 'sectionId']);
        $this->settle();
    }

    public function updatedClassId(): void
    {
        // A class change always empties the section, never picks one.
        $this->sectionId = null;
        $this->settle();
    }

    public function updatedSectionId(): void
    {
        $this->settle();
    }

    #[Can(self::EDIT)]
    public function savePeriod(ExamAttendanceDaysService $days): void
    {
        $exam = $this->exam() ?? abort(404);

        try {
            $days->setPeriod($exam, $this->from ?: null, $this->to ?: null);
        } catch (DomainRefusal $e) {
            $this->addError($e->field === 'attendance_to' ? 'to' : 'from', $e->getMessage());

            return;
        }

        $this->resetErrorBag();
        $this->loadRows();
        $this->toast(__('Days counted saved.'));
    }

    #[Can(self::EDIT)]
    public function save(ExamAttendanceDaysService $days): void
    {
        [$exam, $class, $section] = $this->target();

        if (! $exam || ! $class) {
            return;
        }

        try {
            $result = $days->save($exam, $class, $section, $this->rows, auth()->user());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->loadRows();
        $this->problems = $result['errors'];

        if ($this->problems !== []) {
            $this->toastError(trans_choice('{1}1 student was not saved — see the red row.|[2,*]:count students were not saved — see the red rows.', count($this->problems), ['count' => count($this->problems)]));

            return;
        }

        $this->toast(__('Exam attendance saved.'));
    }

    /** Put one student back on the daily register's figure. */
    #[Can(self::EDIT)]
    public function useRegister(int $studentId, ExamAttendanceDaysService $days): void
    {
        [$exam, $class, $section] = $this->target();

        if (! $exam || ! $class) {
            return;
        }

        $days->save($exam, $class, $section, [$studentId => ['attended' => '', 'out_of' => '']], auth()->user());
        unset($this->problems[$studentId]);
        $this->loadRows();
    }

    #[Layout('components.layouts.app')]
    public function render(ExamAttendanceDaysService $days)
    {
        [$exam, $class, $section] = $this->target();
        $sheet = $exam && $class && $this->ready() ? $days->sheet($exam, $class, $section) : null;

        return view('livewire.exams.attendance-days', [
            'exams' => $this->exams(),
            'exam' => $exam,
            'classOptions' => $this->classOptions(),
            'sectionOptions' => $this->sectionOptions(),
            'period' => $exam ? $days->period($exam) : null,
            'sheet' => $sheet,
            'canEdit' => Gate::allows(self::EDIT),
        ])->title(__('Exam attendance'));
    }

    // ------------------------------------------------------------ internal

    /** Drop what the exam does not have, and load what is open. */
    private function settle(): void
    {
        if ($this->classId !== null && ! array_key_exists($this->classId, $this->classOptions())) {
            $this->classId = null;
            $this->sectionId = null;
        }

        if ($this->sectionId !== null && ! array_key_exists($this->sectionId, $this->sectionOptions())) {
            $this->sectionId = null;
        }

        $exam = $this->exam();
        $this->from = $exam?->attendance_from?->toDateString();
        $this->to = $exam?->attendance_to?->toDateString();
        $this->problems = [];
        $this->resetErrorBag();
        $this->loadRows();
    }

    private function loadRows(): void
    {
        [$exam, $class, $section] = $this->target();

        $this->rows = $exam && $class && $this->ready()
            ? app(ExamAttendanceDaysService::class)->sheet($exam, $class, $section)
                ->mapWithKeys(fn (array $row) => [(int) $row['enrollment']->student_id => [
                    'attended' => $row['attended'] === null ? '' : rtrim(rtrim(number_format($row['attended'], 1, '.', ''), '0'), '.'),
                    'out_of' => $row['out_of'] === null ? '' : (string) $row['out_of'],
                ]])->all()
            : [];
    }

    /** A class with sections needs one picked; one without opens whole. */
    private function ready(): bool
    {
        return $this->sectionId !== null || $this->sectionOptions() === [];
    }

    /** @return Collection<int, Exam> */
    private function exams(): Collection
    {
        // A test typed in another exam's part ("All" -> PT) is not listed on its own.
        return app(ExamService::class)->listedExams();
    }

    private function exam(): ?Exam
    {
        return $this->examId ? $this->exams()->firstWhere('id', $this->examId) : null;
    }

    /** @return array<int, string> the classes that sit the exam, of those this person may open */
    private function classOptions(): array
    {
        $exam = $this->exam();

        if (! $exam) {
            return [];
        }

        return array_intersect_key(
            app(ClassSectionOptions::class)->classes(auth()->user()),
            array_flip($exam->classes->pluck('id')->all()),
        );
    }

    /** @return array<int, string> */
    private function sectionOptions(): array
    {
        return $this->classId ? app(ClassSectionOptions::class)->sections($this->classId, auth()->user()) : [];
    }

    /** @return array{0: ?Exam, 1: ?SchoolClass, 2: ?Section} */
    private function target(): array
    {
        $exam = $this->exam();
        $class = $this->classId && array_key_exists($this->classId, $this->classOptions()) ? SchoolClass::find($this->classId) : null;
        $section = $class && $this->sectionId ? Section::find($this->sectionId) : null;

        if ($class && ! app(TeachingScope::class)->allowsSection(auth()->user(), $class->id, $section?->id)) {
            return [$exam, null, null];
        }

        return [$exam, $class, $section];
    }
}
