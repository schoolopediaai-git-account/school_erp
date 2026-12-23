<?php

namespace App\Livewire\Exams;

use App\Models\AcademicSession;
use App\Models\SchoolClass;
use App\Services\MonthlySheetService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\SplitPages;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Exam reports -> Academic sheet / Activity sheet (owner, 2026-12-09): a
 * class teacher's monthly sheet to fill by hand. Class, then section, then
 * stream (only where the class has one), then the month; the columns can be
 * narrowed by ticking - none ticked prints them all. Opens as a print view
 * (MonthlySheetService through ExamExportController::monthly).
 */
class MonthlySheets extends Component
{
    #[Locked]
    public string $kind = 'academic';

    #[Url(as: 'class')]
    public ?int $classId = null;

    #[Url(as: 'section')]
    public ?int $sectionId = null;

    #[Url(as: 'stream')]
    public ?int $streamId = null;

    #[Url]
    public string $month = '';

    /** @var list<int> subject or area ids ticked; none is all */
    public array $picked = [];

    public function mount(string $kind = 'academic'): void
    {
        abort_unless(in_array($kind, MonthlySheetService::KINDS, true), 404);
        abort_unless(Gate::allows(SplitPages::examPage($kind)), 403);

        $this->kind = $kind;

        if (! array_key_exists($this->month, $this->months())) {
            $this->month = $this->defaultMonth();
        }

        $this->settle();
    }

    public function updatedClassId(): void
    {
        // A new class always empties the section (no auto-pick) and the ticks.
        $this->reset(['sectionId', 'streamId', 'picked']);
        $this->settle();
    }

    public function updatedSectionId(): void
    {
        $this->reset(['streamId']);
        $this->settle();
    }

    public function updatedStreamId(): void
    {
        $this->settle();
    }

    public function toggle(int $id): void
    {
        if (! array_key_exists($id, $this->columnOptions())) {
            return;
        }

        $this->picked = in_array($id, $this->picked, true)
            ? array_values(array_diff($this->picked, [$id]))
            : [...$this->picked, $id];
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $class = $this->schoolClass();
        $columns = $this->columnOptions();
        $ready = $class !== null && $this->sectionId !== null && $columns !== [];

        return view('livewire.exams.monthly-sheets', [
            'heading' => $this->kind === 'academic'
                ? ['title' => __('Academic sheet'), 'subtitle' => __('A month’s sheet for a section: the students down, each subject across with a box for its learning outcome, and remarks — to print and fill by hand.')]
                : ['title' => __('Activity sheet'), 'subtitle' => __('A month’s sheet for a section: the students down, each co-scholastic activity across with a box for the life skills shown, and remarks — to print and fill by hand.')],
            'class' => $class,
            'classOptions' => $this->classOptions(),
            'sectionOptions' => $this->sectionOptions(),
            'streamOptions' => $class ? app(ClassSectionOptions::class)->streams($class->id, $this->sectionId ?: null) : [],
            'monthOptions' => $this->months(),
            'columnOptions' => $columns,
            'open' => $ready ? route('exams.reports.monthly', array_filter([
                'kind' => $this->kind,
                'class' => $this->classId,
                'section' => (int) $this->sectionId,
                'stream' => $this->streamId,
                'month' => $this->month,
                'picked' => array_values($this->picked),
            ], fn ($v) => $v !== null && $v !== [])) : null,
        ]);
    }

    // ============================================================ internal

    private function settle(): void
    {
        if ($this->classId !== null && ! array_key_exists($this->classId, $this->classOptions())) {
            $this->reset(['classId', 'sectionId', 'streamId', 'picked']);
        }

        if ($this->sectionId !== null && ! array_key_exists($this->sectionId, $this->sectionOptions())) {
            $this->sectionId = null;
        }

        if ($this->streamId !== null && ! array_key_exists($this->streamId, app(ClassSectionOptions::class)->streams($this->classId, $this->sectionId ?: null))) {
            $this->streamId = null;
        }

        $this->picked = array_values(array_filter(array_map('intval', $this->picked), fn (int $id) => array_key_exists($id, $this->columnOptions())));
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }

    /** @return array<string, string> */
    private function months(): array
    {
        $session = $this->session();

        return $session ? MonthlySheetService::months($session) : [];
    }

    private function defaultMonth(): string
    {
        $months = $this->months();
        $now = Carbon::now()->format('Y-m');

        return array_key_exists($now, $months) ? $now : (string) (array_key_first($months) ?? '');
    }

    /** @return array<int, string> */
    private function classOptions(): array
    {
        return app(ClassSectionOptions::class)->classes(auth()->user());
    }

    /** @return array<int, string> 0 is the whole class, when it has no sections */
    private function sectionOptions(): array
    {
        if (! $this->classId) {
            return [];
        }

        $sections = app(ClassSectionOptions::class)->sections($this->classId, auth()->user());

        return $sections === [] ? [0 => __('Whole class')] : [0 => __('All sections — a page each')] + $sections;
    }

    private function schoolClass(): ?SchoolClass
    {
        return $this->classId && array_key_exists($this->classId, $this->classOptions())
            ? SchoolClass::find($this->classId)
            : null;
    }

    /** @return array<int, string> the subjects (academic) or areas (activity) to tick */
    private function columnOptions(): array
    {
        $service = app(MonthlySheetService::class);

        if ($this->kind === 'activity') {
            return $service->areaOptions();
        }

        $class = $this->schoolClass();
        $session = $this->session();

        return $class && $session ? $service->subjectOptions($session, $class, $this->sectionId ?: null) : [];
    }
}
