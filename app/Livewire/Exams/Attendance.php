<?php

namespace App\Livewire\Exams;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\ExamSubject;
use App\Models\Section;
use App\Services\ExamAttendanceService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Examination → Exam attendance (M11-04).
 *
 * Pick the exam and the day, then a paper's section: everybody is present
 * until ticked absent. What is saved flags the absent on Marks entry.
 *
 * Thin by ADR-002: every rule is ExamAttendanceService's.
 */
class Attendance extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'exam')]
    public ?int $examId = null;

    #[Url(as: 'day')]
    public string $day = '';

    #[Url(as: 'paper')]
    public ?int $paperId = null;

    /** 0: a class that is not split into sections. */
    #[Url(as: 'section')]
    public int $sectionId = 0;

    /** @var array<int|string, bool> student id => absent */
    public array $absent = [];

    /** @var array<int|string, string> student id => remark */
    public array $remarks = [];

    public function mount(ExamAttendanceService $attendance): void
    {
        $exams = $attendance->exams();

        if (! $this->examId || ! $exams->contains('id', $this->examId)) {
            $this->examId = $exams->first()?->id;
        }

        $this->pickDay($attendance);

        if ($this->paperId) {
            $this->open($this->paperId, $this->sectionId, $attendance);
        }
    }

    public function updatedExamId(): void
    {
        $this->day = '';
        $this->close();
        $this->pickDay(app(ExamAttendanceService::class));
    }

    public function updatedDay(): void
    {
        $this->close();
    }

    public function open(int $paperId, int $sectionId, ExamAttendanceService $attendance): void
    {
        $paper = ExamSubject::query()->where('exam_id', $this->examId)->find($paperId);

        if (! $paper) {
            $this->close();

            return;
        }

        $this->paperId = $paper->id;
        $this->sectionId = $sectionId;

        $sheet = $attendance->sheet($paper, $this->section());
        $this->absent = $sheet['rows']->mapWithKeys(fn ($r) => [$r['student']->id => ! $r['present']])->all();
        $this->remarks = $sheet['rows']->mapWithKeys(fn ($r) => [$r['student']->id => $r['remark']])->all();
    }

    public function close(): void
    {
        $this->paperId = null;
        $this->sectionId = 0;
        $this->absent = [];
        $this->remarks = [];
    }

    public function save(ExamAttendanceService $attendance): void
    {
        $paper = $this->paperId ? ExamSubject::query()->where('exam_id', $this->examId)->find($this->paperId) : null;

        if (! $paper) {
            return;
        }

        try {
            $count = $attendance->save(
                $paper,
                $this->section(),
                array_keys(array_filter($this->absent)),
                $this->remarks,
                auth()->user(),
            );
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(trans_choice(
            '{0}Attendance saved — everybody sat :subject.|{1}Attendance saved — 1 absent from :subject.|[2,*]Attendance saved — :count absent from :subject.',
            $count,
            ['count' => $count, 'subject' => $paper->subject->name],
        ));

        $this->close();
    }

    private function section(): ?Section
    {
        return $this->sectionId ? Section::find($this->sectionId) : null;
    }

    /** Today if a paper is sat today, else the next day with one, else the last. */
    private function pickDay(ExamAttendanceService $attendance): void
    {
        $exam = $this->examId ? Exam::find($this->examId) : null;
        $days = $exam ? $attendance->days($exam) : collect();

        if ($this->day !== '' && $days->contains($this->day)) {
            return;
        }

        $today = today()->toDateString();
        $this->day = $days->first(fn ($d) => $d >= $today) ?? $days->last() ?? '';
    }

    #[Layout('components.layouts.app')]
    public function render(ExamAttendanceService $attendance)
    {
        $exams = $attendance->exams();
        $exam = $this->examId ? $exams->firstWhere('id', $this->examId) : null;
        $paper = $this->paperId ? ExamSubject::query()->with(['subject', 'schoolClass', 'exam'])->find($this->paperId) : null;

        return view('livewire.exams.attendance', [
            'exams' => $exams,
            'exam' => $exam,
            'days' => $exam ? $attendance->days($exam) : collect(),
            'sheets' => $exam && $this->day !== '' && ! $paper ? $attendance->sheets($exam, $this->day) : collect(),
            'sheet' => $paper ? $attendance->sheet($paper, $this->section()) : null,
            'future' => $paper?->exam_on?->isAfter(today()) ?? false,
        ])->title(__('Exam attendance'));
    }
}
