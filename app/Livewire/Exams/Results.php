<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\ReportCardTemplate;
use App\Models\ReportFile;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\BoardProfileService;
use App\Services\ExamReportService;
use App\Services\ExamService;
use App\Services\ReportFileService;
use App\Services\ResultService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Examination → Results (M12-01, M12-03, M12-05).
 *
 * The results this session makes - "Term 1", "Annual" - each from weighted
 * exams. Admin and principal set them up, make them and publish them
 * (`results.manage`); anyone who can open the page reads a class's
 * tabulation, and the class teacher writes each student's remark
 * (`results.remarks`). Every report card is a PDF, one or a class at a time.
 *
 * Thin by ADR-002: every rule is ResultService's.
 */
class Results extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'result')]
    public ?int $setupId = null;

    #[Url(as: 'class')]
    public ?int $classId = null;

    #[Url(as: 'section')]
    public ?int $sectionId = null;

    /** null: no form; 0: a new result; otherwise the one being changed. */
    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** @var array<int|string, string> result id => remark */
    public array $remarks = [];

    public ?int $confirmingDelete = null;

    public function mount(): void
    {
        if ($this->setupId) {
            $this->open($this->setupId);
        }
    }

    public function compose(): void
    {
        $this->authorizeManage();
        $this->editingId = 0;
        // A new result starts from the board's rules in force today (M01-05);
        // the office can change either before saving.
        $board = app(BoardProfileService::class)->resultDefaults();

        $this->form = [
            'name' => '', 'report_title' => '', 'design' => '',
            'compartment_limit' => (string) ($board['compartment_limit'] ?? ''),
            'min_attendance' => (string) ($board['min_attendance'] ?? ''),
            'classes' => [], 'exams' => [],
        ];
        $this->resetErrorBag();
    }

    public function edit(int $id): void
    {
        $this->authorizeManage();
        $setup = ResultSetup::with(['classes', 'exams'])->findOrFail($id);

        $this->editingId = $setup->id;
        $this->form = [
            'name' => $setup->name,
            'report_title' => (string) $setup->report_title,
            'design' => (string) ($setup->report_card_template_id ?? ''),
            'compartment_limit' => (string) ($setup->compartment_limit ?? ''),
            'min_attendance' => (string) ($setup->min_attendance ?? ''),
            'classes' => $setup->classes->pluck('id')->map(fn ($id) => (string) $id)->all(),
            'exams' => $setup->exams->whereNull('school_class_id')
                ->mapWithKeys(fn ($row) => [$row->exam_id => rtrim(rtrim((string) $row->weight, '0'), '.')])->all(),
        ];
        $this->resetErrorBag();
    }

    public function cancel(): void
    {
        $this->editingId = null;
        $this->form = [];
        $this->resetErrorBag();
    }

    public function allClasses(bool $on): void
    {
        $this->form['classes'] = $on ? SchoolClass::query()->ordered()->pluck('id')->map(fn ($id) => (string) $id)->all() : [];
    }

    public function save(ResultService $results): void
    {
        $this->authorizeManage();
        $setup = $this->editingId ? ResultSetup::findOrFail($this->editingId) : null;

        $saved = $this->attempt(fn () => $results->save($this->form, $setup));

        if ($saved) {
            $this->toast($setup ? __(':name saved.', ['name' => $saved->name]) : __(':name added. Make the results once the marks are in.', ['name' => $saved->name]));
            $this->cancel();
        }
    }

    public function generate(int $id, ResultService $results): void
    {
        $this->authorizeManage();
        $setup = ResultSetup::findOrFail($id);
        $count = $this->attempt(fn () => $results->generate($setup, auth()->user()));

        if ($count !== null) {
            $this->toast(trans_choice('{0}:name made — nobody is on these classes’ rolls.|{1}:name made for 1 student.|[2,*]:name made for :count students.', $count, ['count' => $count, 'name' => $setup->name]));
            $this->open($setup->id);
        }
    }

    public function publish(int $id, ResultService $results): void
    {
        $this->authorizeManage();
        $setup = ResultSetup::findOrFail($id);

        if ($this->attempt(fn () => tap(true, fn () => $results->publish($setup, auth()->user())))) {
            $this->toast(__(':name is published.', ['name' => $setup->name]));
        }
    }

    public function unpublish(int $id, ResultService $results): void
    {
        $this->authorizeManage();
        $setup = ResultSetup::findOrFail($id);
        $results->unpublish($setup);
        $this->toast(__(':name is back to unpublished.', ['name' => $setup->name]));
    }

    public function delete(ResultService $results): void
    {
        $this->authorizeManage();
        $setup = ResultSetup::find($this->confirmingDelete);
        $this->confirmingDelete = null;

        if ($setup && $this->attempt(fn () => tap(true, fn () => $results->delete($setup)))) {
            if ($this->setupId === $setup->id) {
                $this->setupId = null;
            }
            $this->toast(__(':name removed.', ['name' => $setup->name]));
        }
    }

    /**
     * Ask the queue for this class's report cards (M12-07). Forty pages of PDF
     * is not a page load; the file appears below when it is built.
     */
    public function prepareCards(ReportFileService $files): void
    {
        $setup = $this->setupId ? ResultSetup::with('classes')->find($this->setupId) : null;
        $class = $this->classId ? SchoolClass::find($this->classId) : null;

        if (! $setup || ! $class) {
            return;
        }

        $section = $this->sectionId ? Section::find($this->sectionId) : null;
        $label = $setup->name.' · '.$class->name.($section ? ' '.$section->name : '');

        $file = $this->attempt(fn () => $files->request(
            ReportFile::REPORT_CARDS,
            $label,
            ['setup' => $setup->id, 'class' => $class->id, 'section' => $section?->id],
            auth()->user(),
        ));

        if ($file) {
            $this->toast(__('Building the report cards for :label. They appear below when they are ready.', ['label' => $label]));
        }
    }

    /** Open a result's tabulation, on its first class. */
    public function open(int $id): void
    {
        $setup = ResultSetup::with('classes')->find($id);

        if (! $setup) {
            $this->setupId = null;

            return;
        }

        $this->setupId = $setup->id;

        if (! $setup->classes->contains('id', $this->classId)) {
            $this->classId = $setup->classes->sortBy('sequence')->first()?->id;
            $this->sectionId = null;
        }

        $this->loadRemarks();
    }

    public function close(): void
    {
        $this->setupId = null;
        $this->remarks = [];
    }

    public function updatedClassId(): void
    {
        $this->sectionId = null;
        $this->loadRemarks();
    }

    public function updatedSectionId(): void
    {
        $this->loadRemarks();
    }

    public function saveRemark(int $resultId, ResultService $results): void
    {
        $result = Result::with('setup')->where('result_setup_id', $this->setupId)->findOrFail($resultId);

        try {
            $results->remark($result, (string) ($this->remarks[$resultId] ?? ''), auth()->user());
        } catch (DomainRefusal $e) {
            $this->addError("remarks.{$resultId}", $e->getMessage());

            return;
        }

        $this->resetErrorBag("remarks.{$resultId}");
        $this->toast(__('Remark saved for :name.', ['name' => $result->student?->fullName()]));
    }

    private function loadRemarks(): void
    {
        $setup = $this->setupId ? ResultSetup::find($this->setupId) : null;

        $this->remarks = $setup && $this->classId
            ? app(ResultService::class)->results($setup, $this->classId, $this->sectionId)
                ->mapWithKeys(fn (Result $r) => [$r->id => (string) $r->getAttribute('remark')])->all()
            : [];
    }

    private function attempt(callable $call): mixed
    {
        $this->resetErrorBag();

        try {
            return $call();
        } catch (DomainRefusal $e) {
            $e->field ? $this->addError('form.'.$e->field, $e->getMessage()) : $this->toastError($e->getMessage());

            return null;
        }
    }

    private function authorizeManage(): void
    {
        abort_unless(Gate::allows(ResultService::MANAGE), 403);
    }

    #[Layout('components.layouts.app')]
    public function render(ResultService $results, ExamService $exams)
    {
        $setups = $results->setups();
        $setup = $this->setupId ? $setups->firstWhere('id', $this->setupId) : null;
        $rows = $setup && $this->classId ? $results->results($setup, $this->classId, $this->sectionId) : collect();

        // The subjects as columns: every subject on this class's results, in order.
        $columns = $rows->flatMap(fn (Result $r) => collect($r->subjects)->map(fn ($s) => ['id' => $s['id'], 'code' => $s['code'], 'name' => $s['name'], 'graded' => $s['graded']]))
            ->unique('id')
            ->sortBy('graded')
            ->values();

        return view('livewire.exams.results', [
            'setups' => $setups,
            'setup' => $setup,
            'rows' => $rows,
            'columns' => $columns,
            'classes' => SchoolClass::query()->ordered()->get(),
            'exams' => $exams->exams(),
            'sections' => $setup && $this->classId
                ? Section::query()->whereIn('id', $setup->results()->where('school_class_id', $this->classId)->whereNotNull('section_id')->select('section_id'))->orderBy('name')->pluck('name', 'id')->all()
                : [],
            'files' => $setup ? app(ReportFileService::class)->recent(ReportFile::REPORT_CARDS) : collect(),
            'designs' => ReportCardTemplate::query()->ordered()->get(),
            // The class's figures, from the read model rather than added up here (M12-08).
            'summary' => $setup && $this->classId && $rows->isNotEmpty()
                ? app(ExamReportService::class)->summary($setup, $this->classId, $this->sectionId)
                : null,
            'canManage' => Gate::allows(ResultService::MANAGE),
            'canRemarkFor' => fn (Result $r) => $results->canRemark(auth()->user(), $r->setRelation('setup', $setup)),
            'statuses' => Result::statusLabels(),
            'confirming' => $this->confirmingDelete ? $setups->firstWhere('id', $this->confirmingDelete) : null,
        ])->title(__('Results'));
    }
}
