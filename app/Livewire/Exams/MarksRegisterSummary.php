<?php

namespace App\Livewire\Exams;

use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\MarkRegisterService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Examination -> Marks register -> Summary: who is behind.
 *
 * For every class of an exam, each part of the result, and in each section
 * how many students still have a box empty (the old ERP's "A (42) B (42)").
 * A section with students left opens a side panel naming them and the
 * subjects still empty, with a way into the register at that page.
 *
 * Thin by ADR-002: the whole page is one MarkRegisterService::summary() call,
 * scoped to what the signed-in person may enter; missing() runs only for the
 * section open in the panel. The route's `can:exam.marks.register` guards it,
 * and mount() checks again for a direct Livewire call.
 */
class MarksRegisterSummary extends Component
{
    #[Url(as: 'exam')]
    public ?int $examId = null;

    /** Narrows the page to one class; null: every class. */
    #[Url(as: 'class')]
    public ?int $classFilter = null;

    /** The section open in the side panel: class, section (0: not split), part. */
    public ?int $openClass = null;

    public ?int $openSection = null;

    public ?int $openPart = null;

    public function mount(MarkRegisterService $register): void
    {
        abort_unless(Gate::allows('exam.marks.register'), 403);

        $list = $register->exams();

        if (! $this->examId || ! $list->contains('id', $this->examId)) {
            $this->examId = $list->first()?->id;
        }
    }

    public function updatedExamId(): void
    {
        $this->classFilter = null;
        $this->close();
    }

    public function open(int $classId, int $sectionId, int $partId): void
    {
        $this->openClass = $classId;
        $this->openSection = $sectionId;
        $this->openPart = $partId;
    }

    public function close(): void
    {
        $this->reset(['openClass', 'openSection', 'openPart']);
    }

    #[Layout('components.layouts.app')]
    public function render(MarkRegisterService $register)
    {
        $user = auth()->user();
        $exams = $register->exams();
        $exam = $this->examId ? $exams->firstWhere('id', $this->examId) : null;
        $rows = $exam ? $register->summary($exam, $user) : collect();

        if ($this->classFilter && ! $rows->contains(fn (array $row) => $row['class']->id === $this->classFilter)) {
            $this->classFilter = null;
        }

        // A section is complete when no part of it has a student left.
        $state = [];

        foreach ($rows as $row) {
            foreach ($row['parts'] as $part) {
                foreach ($part['sections'] as $cell) {
                    $key = $row['class']->id.'-'.($cell['section']?->id ?? 0);
                    $state[$key] = ($state[$key] ?? true) && $cell['missing'] === 0;
                }
            }
        }

        return view('livewire.exams.marks-register-summary', [
            'exams' => $exams,
            'exam' => $exam,
            'rows' => $rows,
            'visible' => $this->classFilter ? $rows->filter(fn (array $row) => $row['class']->id === $this->classFilter)->values() : $rows,
            'complete' => count(array_filter($state)),
            'sectionsInAll' => count($state),
            'panel' => $exam ? $this->panel($register, $exam, $rows) : null,
        ])->title(__('Marks register'));
    }

    /**
     * The section open in the side panel: who is left and in what.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array{class: SchoolClass, section: ?Section, part: array<string, mixed>, students: Collection<int, array<string, mixed>>, refusal: ?string}|null
     */
    private function panel(MarkRegisterService $register, Exam $exam, $rows): ?array
    {
        if ($this->openClass === null || $this->openPart === null) {
            return null;
        }

        // Only a section this page shows - the summary is already scoped.
        $row = $rows->first(fn (array $row) => $row['class']->id === $this->openClass);
        $part = $row ? collect($row['parts'])->firstWhere('id', $this->openPart) : null;
        $cell = $part ? collect($part['sections'])->first(fn (array $c) => ($c['section']?->id ?? 0) === (int) $this->openSection) : null;

        if (! $cell) {
            $this->close();

            return null;
        }

        try {
            $students = $register->missing($exam, $row['class'], $cell['section'], $part['id'], auth()->user());
            $refusal = null;
        } catch (RuntimeException $e) {
            $students = collect();
            $refusal = $e->getMessage();
        }

        return ['class' => $row['class'], 'section' => $cell['section'], 'part' => $part, 'students' => $students, 'refusal' => $refusal];
    }
}
