<?php

namespace App\Livewire\Exams;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\CompactsHtml;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\MarkRegisterService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Examination → Marks register: a section's students down, every subject
 * across, one part of the result at a time (docs/reference/sophia-marks-register.md).
 *
 * The grid (resources/js/register-grid.js) keeps the boxes in the browser and
 * hands the changed boxes to saveRows() a moment after typing stops - never a
 * box at a time (ADR-007). View tabs, the subject pick and the student search
 * are the browser's too, so nothing typed is lost to a round trip.
 *
 * Thin by ADR-002: which classes, parts, columns and boxes exist, and every
 * rule a box follows, are MarkRegisterService's. The route's
 * `can:exam.marks.register` guards the page; typing needs its Edit.
 */
class MarksRegister extends Component implements CompactsHtml
{
    use InteractsWithToasts;

    public const EDIT = 'exam.marks.register:edit';

    #[Url(as: 'exam')]
    public ?int $examId = null;

    #[Url(as: 'class')]
    public ?int $classId = null;

    /** 0: a class that is not split into sections. */
    #[Url(as: 'section')]
    public ?int $sectionId = null;

    /** A part of the class's marks distribution; 0 is the grades of a class with nothing else (MarkRegisterService::GRADES). */
    #[Url(as: 'part')]
    public ?int $partId = null;

    #[Url(as: 'stream')]
    public ?int $streamId = null;

    /** A student_status lookup: students who left with it, to see only. Null: the active students. */
    #[Url(as: 'students')]
    public ?int $statusId = null;

    /** @var array<string, mixed> what this request already looked up */
    private array $memo = [];

    public function mount(): void
    {
        abort_unless(Gate::allows('exam.marks.register'), 403);

        $this->settle();
    }

    /**
     * Class first (owner, 2026-12-09): Class → Section → Stream → Exam →
     * Marks of. A new class empties everything after it but keeps the exam
     * if the class has it too; settle() drops whatever else no longer fits.
     */
    public function updatedClassId(): void
    {
        $this->reset(['sectionId', 'streamId', 'partId', 'statusId']);
        $this->settle();
    }

    public function updatedSectionId(): void
    {
        $this->settle();
    }

    public function updatedStreamId(): void
    {
        $this->settle();
    }

    /**
     * Each exam has its own parts, so the part open now is looked for by its
     * name in the new exam: Theory of the Half Yearly to Theory of the Annual.
     */
    public function updatedExamId(): void
    {
        $title = $this->partId ? ExamComponent::query()->whereKey($this->partId)->value('title') : null;

        $this->memo = [];

        if ($title !== null) {
            $this->partId = $this->parts()->first(fn (array $part) => $part['id'] === $this->partId
                || mb_strtolower(trim($part['title'])) === mb_strtolower(trim((string) $title)))['id'] ?? null;
        }

        $this->settle();
    }

    public function updatedPartId(): void
    {
        $this->settle();
    }

    /**
     * Save the boxes the grid says changed - only those, never a row's
     * untouched boxes. Renderless: the grid already shows what was typed.
     *
     * @param  array<int|string, array<int|string, mixed>>  $rows  student id => [column id => "32.5" | "AB" | "B1" | ""]
     * @return array{ok: bool, saved: array<int, array<int|string, string>>, errors: array<int, array<int|string, string>>, derived: array<int, array<int|string, string>>}
     */
    #[Renderless]
    #[Can(self::EDIT)]
    public function saveRows(array $rows, MarkRegisterService $register): array
    {
        [$exam, $class, $section] = $this->target();

        if (! $exam || ! $class || $this->partId === null || $this->statusId || $rows === []) {
            return ['ok' => false, 'saved' => [], 'errors' => [], 'derived' => []];
        }

        try {
            $result = $register->save($exam, $class, $section, $this->partId, $rows, auth()->user());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return ['ok' => false, 'saved' => [], 'errors' => [], 'derived' => []];
        }

        $refused = array_sum(array_map('count', $result['errors']));

        if ($refused > 0) {
            $this->toastError(trans_choice(
                '{1}1 box was not saved — fix the red box.|[2,*]:count boxes were not saved — fix the red boxes.',
                $refused,
                ['count' => $refused],
            ));
        }

        // derived: what a part brought in from earlier tests now works out to.
        return ['ok' => true, 'saved' => $result['saved'], 'errors' => $result['errors'], 'derived' => $result['derived']];
    }

    /**
     * The register as an Excel file: the columns and students on the screen,
     * as stored.
     *
     * @param  list<int|string>  $columnIds
     * @param  list<int>  $studentIds
     */
    public function exportExcel(array $columnIds, array $studentIds, bool $attendance, MarkRegisterService $register): ?StreamedResponse
    {
        [$exam, $class, $section] = $this->target();

        if (! $exam || ! $class || $this->sectionId === null || $this->partId === null) {
            return null;
        }

        try {
            $grid = $register->grid($exam, $class, $section, $this->partId, auth()->user(), $this->streamId, $this->statusId);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return null;
        }

        $columnIds = array_map(strval(...), array_filter($columnIds, is_scalar(...)));
        $studentIds = array_map(intval(...), array_filter($studentIds, is_scalar(...)));
        $sheet = $this->sheet($grid);
        $columns = collect($sheet['columns'])->filter(fn (array $c) => in_array((string) $c['id'], $columnIds, true))->values();
        $rows = $grid['rows']->filter(fn (array $row) => in_array((int) $row['student']->id, $studentIds, true))->values();
        $info = collect($sheet['students'])->keyBy('id');
        $title = $exam->name.' - '.$grid['part']['title'].' - '.$grid['label'];

        return response()->streamDownload(fn () => Sheet::report('php://output', function (string $target, int $top) use ($title, $columns, $rows, $info, $attendance) {
            $bold = (new Style)->setFontBold();
            // Text is never read as a formula; a mark goes in as a number.
            $text = fn (string $v, ?Style $style = null) => new StringCell($v, $style);
            $mark = fn (?string $v) => match (true) {
                $v === null || $v === '' => new EmptyCell(null, null),
                is_numeric($v) => new NumericCell((float) $v, null),
                default => new StringCell($v, null),
            };

            $writer = new Writer;
            $writer->openToFile($target);

            for ($i = 0; $i < $top; $i++) {
                $writer->addRow(Row::fromValues([]));
            }

            $writer->addRow(new Row([$text($title, $bold)]));
            $writer->addRow(new Row([
                ...array_map(fn (string $h) => $text($h, $bold), [__('Roll no'), __('Adm no'), __('Class / Section'), __('Name'), ...($attendance ? [__('Attendance')] : [])]),
                ...$columns->map(fn (array $c) => $text($c['name'].' ('.($c['graded'] ? __('Grade') : (($c['either'] ?? false) ? __(':n or grade', ['n' => $c['max']]) : $c['max'])).')', $bold))->all(),
            ], Sheet::border()));

            foreach ($rows as $row) {
                $one = $info[$row['student']->id];
                $writer->addRow(new Row([
                    $mark($one['roll'] === '·' ? '' : $one['roll']),
                    ...array_map(fn (string $v) => $text($v), [$one['adm'], $one['cls'], $one['name'], ...($attendance ? [$one['att']] : [])]),
                    ...$columns->map(fn (array $c) => $mark($row['cells'][$c['id']] ?? null))->all(),
                ], Sheet::border()));
            }

            $writer->close();
        }), str('marks-register-'.$title)->slug().'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    #[Layout('components.layouts.app')]
    public function render(MarkRegisterService $register)
    {
        $exams = $this->exams();
        $classes = $this->classes();
        $class = $this->schoolClass();
        $classExams = $this->classExams();
        $exam = $this->exam();
        $parts = $this->parts();
        $grid = null;
        $refusal = null;

        [, , $section] = $this->target();

        if ($exam && $class && $this->sectionId !== null && $this->partId !== null) {
            try {
                $grid = $register->grid($exam, $class, $section, $this->partId, auth()->user(), $this->streamId, $this->statusId);

                // Nobody of this section left with that status.
                if ($this->statusId && ! array_key_exists($this->statusId, $grid['statuses'])) {
                    $this->statusId = null;
                    $grid = $register->grid($exam, $class, $section, $this->partId, auth()->user(), $this->streamId);
                }

                // (A stream the section does not have is dropped in settle().
                // One nobody of the picked students is in stays picked and
                // shows nobody: dropping it here left the dropdown saying
                // Sci-Bio over the other stream's students.)
            } catch (RuntimeException $e) {
                $refusal = $e->getMessage();
            }
        }

        $canEdit = Gate::allows(self::EDIT);

        return view('livewire.exams.marks-register', [
            'exams' => $exams,
            'exam' => $exam,
            'examOptions' => $classExams->mapWithKeys(fn (Exam $e) => [$e->id => $e->name])->all(),
            'classes' => $classes,
            'class' => $class,
            'sectionOptions' => $this->sectionOptions(),
            'streamOptions' => $this->streamOptions(),
            'partOptions' => $parts->mapWithKeys(fn (array $part) => [$part['id'] => $this->partLabel($part)])->all(),
            'part' => $parts->firstWhere('id', $this->partId),
            'grid' => $grid,
            'refusal' => $refusal,
            'canEdit' => $canEdit,
            'schoolName' => app(SchoolContext::class)->school()?->name,
            'sheet' => $grid ? $this->sheet($grid) : null,
            // Why nothing can be typed, or null: closed first, then the person.
            // A part brought in from earlier tests is typed in those tests' boxes.
            'readOnly' => $grid ? ($grid['readOnly']
                ?? (! $canEdit ? __('You can see these marks but not change them.') : null)) : null,
        ])->title(__('Marks register'));
    }

    // ------------------------------------------------------------ internal

    /**
     * Drop what the current choice does not have, and pick what has only one
     * answer: a class's only exam, an exam's only part. The section is always
     * picked by hand, even when the class has only one.
     */
    private function settle(): void
    {
        $this->memo = [];

        if (! $this->schoolClass()) {
            $this->reset(['classId', 'sectionId', 'streamId', 'partId', 'statusId']);

            // An exam from the address waits for a class - if it is one of the list.
            if ($this->examId && ! $this->exams()->contains('id', $this->examId)) {
                $this->examId = null;
            }

            return;
        }

        if ($this->sectionId !== null && ! array_key_exists($this->sectionId, $this->sectionOptions())) {
            $this->sectionId = null;
            $this->statusId = null;
        }

        if ($this->streamId !== null && ! array_key_exists($this->streamId, $this->streamOptions())) {
            $this->streamId = null;
        }

        $exams = $this->classExams();

        if ($this->examId !== null && ! $exams->contains('id', $this->examId)) {
            $this->examId = null;
        }

        if ($this->examId === null && $exams->count() === 1) {
            $this->examId = $exams->first()->id;
        }

        $parts = $this->parts();

        if ($this->partId !== null && ! $parts->contains('id', $this->partId)) {
            $this->partId = null;
        }

        if ($this->partId === null && $parts->count() === 1) {
            $this->partId = $parts->first()['id'];
        }
    }

    /** @return Collection<int, Exam> every exam of Marks entry's list: is there anything at all */
    private function exams(): Collection
    {
        return $this->memo['exams'] ??= app(MarkRegisterService::class)->exams();
    }

    /**
     * The Exam dropdown: the picked class's exams this person has a subject
     * in, for the section and stream picked so far.
     *
     * @return Collection<int, Exam>
     */
    private function classExams(): Collection
    {
        $class = $this->schoolClass();

        if (! $class) {
            return collect();
        }

        $key = 'exams-'.$class->id.'-'.($this->sectionId ?? 'any').'-'.($this->streamId ?? 'all');

        return $this->memo[$key] ??= app(MarkRegisterService::class)->examsFor($this->user(), $class, $this->sectionId, $this->streamId, $this->byExam());
    }

    private function exam(): ?Exam
    {
        return $this->examId ? $this->classExams()->firstWhere('id', $this->examId) : null;
    }

    /** @return Collection<int, array{class: SchoolClass, sections: Collection<int, ?Section>}> */
    private function classes(): Collection
    {
        return $this->memo['classes'] ??= app(MarkRegisterService::class)->classesForUser($this->user(), $this->byExam());
    }

    /** @return array<int, Collection<int, array{class: SchoolClass, sections: Collection<int, ?Section>}>> each exam's classes for this person, read once a request */
    private function byExam(): array
    {
        return $this->memo['by-exam'] ??= app(MarkRegisterService::class)->classesByExam($this->user());
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function schoolClass(): ?SchoolClass
    {
        return $this->classId ? $this->classes()->first(fn (array $row) => $row['class']->id === $this->classId)['class'] ?? null : null;
    }

    /** @return array<int, string> stream id => name; empty for a class without streams */
    private function streamOptions(): array
    {
        if (! $this->schoolClass()) {
            return [];
        }

        $key = 'streams-'.$this->classId.'-'.($this->sectionId ?? 'any');

        return $this->memo[$key] ??= app(ClassSectionOptions::class)->streams($this->classId, $this->sectionId ?: null);
    }

    /** @return array<int, string> section id (0: not split) => label */
    private function sectionOptions(): array
    {
        $row = $this->classId ? $this->classes()->first(fn (array $row) => $row['class']->id === $this->classId) : null;

        if (! $row) {
            return [];
        }

        // The class's own running sections - never one it has dropped - of
        // them only those this person has marks in; 0 for students with no
        // section, in a class that is not split.
        $options = collect(app(ClassSectionOptions::class)->sections($row['class']->id))
            ->only($row['sections']->filter()->map(fn (Section $section) => $section->id)->all())
            ->all();

        return $row['sections']->containsStrict(null) ? [0 => __('Whole class')] + $options : $options;
    }

    /** @return Collection<int, array{id: int, title: string, marks: int, carried: bool, grades: bool}> */
    private function parts(): Collection
    {
        $exam = $this->exam();
        $class = $this->schoolClass();

        if (! $exam || ! $class) {
            return collect();
        }

        return $this->memo['parts-'.$exam->id.'-'.$class->id] ??= app(MarkRegisterService::class)->parts($exam, $class);
    }

    /** @param array{id: int, title: string, marks: int, carried: bool, grades: bool} $part */
    private function partLabel(array $part): string
    {
        if ($part['id'] === MarkRegisterService::GRADES) {
            return $part['title'];
        }

        return collect([
            $part['title'],
            __('out of :n', ['n' => $part['marks']]),
            $part['grades'] ? __('with grades') : null,
            $part['carried'] ? __('worked out') : null,
        ])->filter()->join(' · ');
    }

    /** @return array{0: ?Exam, 1: ?SchoolClass, 2: ?Section} */
    private function target(): array
    {
        $exam = $this->exam();
        $class = $this->schoolClass();
        $section = $this->sectionId ? Section::find($this->sectionId) : null;

        if (! $exam || ! $class || $this->sectionId === null || ($this->sectionId && ! $section)) {
            return [$exam, $class, null];
        }

        return [$exam, $class, $section];
    }

    /**
     * The grid as the browser draws it: students and boxes as data, so the
     * row is written once in the view and never forty times (R-9).
     *
     * @param  array<string, mixed>  $grid  MarkRegisterService::grid()
     * @return array{students: list<array<string, mixed>>, values: object, columns: list<array<string, mixed>>}
     */
    private function sheet(array $grid): array
    {
        $number = fn (float $n) => rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');

        return [
            'students' => $grid['rows']->map(fn (array $row) => [
                'id' => $row['student']->id,
                'roll' => (string) ($row['enrollment']->roll_no ?? '·'),
                'adm' => (string) $row['student']->admission_no,
                'name' => $row['student']->fullName(),
                'cls' => $grid['label'],
                // One stream for everybody says nothing.
                'stream' => count($grid['streams']) > 1 ? $row['stream'] : null,
                'att' => $row['attendance'] ? $number($row['attendance']['attended']).'/'.$row['attendance']['marked'] : '—',
                'find' => mb_strtolower($row['student']->fullName().' '.$row['enrollment']->roll_no.' '.$row['student']->admission_no),
            ])->values()->all(),
            'values' => (object) $grid['rows']->mapWithKeys(fn (array $row) => [$row['student']->id => (object) $row['cells']])->all(),
            'columns' => $grid['columns']->map(fn (array $column) => [
                'id' => $column['id'],
                'subject' => $column['subject_id'],
                'name' => $column['name'] ?? $column['subject']->name,
                // A part brought in from earlier tests: the subject over its columns.
                'group' => $column['group'],
                'label' => $column['label'],
                'role' => $column['role'],
                'max' => $column['max'],
                'graded' => $column['graded'],
                // Marks or a grade per student; `bands` is the scale's grades.
                'either' => $column['either'] ?? false,
                'kind' => (string) $column['kind'],
                'carried' => $column['carried'],
                'locked' => $column['locked'],
                'bands' => $column['bands'],
                // Where each grade starts, in `bands` order (null: no %).
                'mins' => $column['mins'] ?? [],
            ])->values()->all(),
        ];
    }
}
