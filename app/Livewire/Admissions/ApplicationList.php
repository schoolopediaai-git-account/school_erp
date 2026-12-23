<?php

namespace App\Livewire\Admissions;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AdmissionApplication;
use App\Models\Section;
use App\Services\ApplicationConversionService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\ParentScope;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The admission applications register. Thin (ADR-002): filters in the URL, a
 * sort, a delete, render().
 *
 * Status tabs, Class and Section as two separate filters (as on every
 * student list), a search, and sortable headings - the StudentList pattern:
 * blank values last, numbers as numbers.
 */
class ApplicationList extends Component
{
    use InteractsWithToasts, WithPagination;

    /** The columns a heading can sort by. */
    private const SORTS = ['number', 'name', 'class', 'dob', 'source', 'status', 'submitted'];

    #[Url]
    public string $status = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    #[Url]
    public string $search = '';

    #[Url]
    public string $source = '';

    #[Url]
    public string $sort = 'submitted';

    #[Url]
    public string $dir = 'desc';

    #[Url]
    public int $perPage = 25;

    public ?int $confirmingId = null;

    public function mount(): void
    {
        // Parents never see applications, whatever a role was given.
        abort_if(app(ParentScope::class)->isParent(auth()->user()), 403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'class', 'section', 'search', 'source', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    /** A new class always starts with no section picked. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function sortOn(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['status', 'class', 'section', 'search', 'source']);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->status !== '' || $this->class !== null || $this->search !== '' || $this->source !== '';
    }

    public function confirmDelete(int $id): void
    {
        $this->confirmingId = $id;
    }

    public function cancelDelete(): void
    {
        $this->confirmingId = null;
    }

    #[Can('admissions.applications:delete')]
    public function delete(ApplicationConversionService $conversion): void
    {
        $application = AdmissionApplication::query()->findOrFail($this->confirmingId);
        $this->confirmingId = null;

        try {
            $conversion->delete($application);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__('Application :no removed.', ['no' => $application->application_no]));
    }

    /**
     * The applications of the session picked in the top bar - the list, the
     * tab counts and the section filter all read that one session.
     *
     * @return Builder<AdmissionApplication>
     */
    private function inSession(): Builder
    {
        return AdmissionApplication::query()
            ->where('admission_applications.academic_session_id', app(SchoolContext::class)->sessionId());
    }

    /** @return Builder<AdmissionApplication> */
    private function filtered(): Builder
    {
        return $this->inSession()
            ->search($this->search)
            ->when(in_array($this->status, AdmissionApplication::STATUSES, true), fn ($q) => $q->where('status', $this->status))
            ->when(in_array($this->source, [AdmissionApplication::ONLINE, AdmissionApplication::OFFLINE, AdmissionApplication::ENQUIRY], true), fn ($q) => $q->where('source', $this->source))
            ->when($this->class, fn ($q) => $q->where('school_class_id', $this->class)
                ->when($this->section, fn ($q) => $q->where('section_id', $this->section)));
    }

    /**
     * In the order the headings ask for. Blank values last either way; the
     * application number is a number (its running serial), and the class
     * sorts in teaching order, not A to Z.
     *
     * @return Builder<AdmissionApplication>
     */
    private function sorted(): Builder
    {
        $query = $this->filtered();
        $dir = $this->dir === 'desc' ? 'desc' : 'asc';

        $blankLast = fn (Builder $q, string $expression): Builder => $q
            ->orderByRaw("({$expression}) IS NULL")
            ->orderByRaw("{$expression} {$dir}");

        match (in_array($this->sort, self::SORTS, true) ? $this->sort : 'submitted') {
            'number' => $query->orderBy('serial', $dir),
            'name' => $blankLast($blankLast($query, 'admission_applications.first_name'), 'admission_applications.last_name'),
            'class' => $blankLast($query, '(select sequence from school_classes where school_classes.id = admission_applications.school_class_id)'),
            'dob' => $blankLast($query, 'admission_applications.dob'),
            'source' => $query->orderBy('source', $dir),
            // Workflow order, not alphabetical.
            'status' => $query->orderByRaw("FIELD(status, 'DRAFT', 'SUBMITTED', 'NEEDS_REVIEW', 'APPROVED', 'REJECTED') {$dir}"),
            'submitted' => $blankLast($query, 'COALESCE(admission_applications.submitted_at, admission_applications.created_at)'),
        };

        return $query->orderBy('admission_applications.id', 'desc');
    }

    /** @return array<string, int> how many in each status, for the tabs */
    private function counts(): array
    {
        return $this->inSession()
            ->selectRaw('status, COUNT(*) AS n')
            ->groupBy('status')
            ->pluck('n', 'status')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * The "Show me how" walk-through, in the order a first-time clerk works.
     *
     * Each balloon names a real thing on the page (`data-guide`); one whose
     * thing is not on screen - the first row on an empty list, Scan paper
     * forms without that ability - is skipped rather than pointed at.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'target' => '[data-guide="status-tabs"]',
                'title' => __('Pick a status'),
                'body' => __('Each tab shows the forms at one stage. Submitted and Needs review are the ones still waiting for you.'),
            ],
            [
                'target' => '[data-guide="search"]',
                'title' => __('Find an application'),
                'body' => __('Type a child’s name, an application number or a mobile number. The list changes as you type.'),
            ],
            [
                'target' => '[data-guide="filters"]',
                'title' => __('Make the list shorter'),
                'body' => __('Choose a Class, then a Section. Source shows only online forms or only paper forms.'),
            ],
            [
                'target' => '[data-guide="open-application"]',
                'title' => __('Open an application'),
                'body' => __('Click the child’s name to check the form. There you can admit the child or reject the form.'),
            ],
            [
                'target' => '[data-guide="blank-form"]',
                'title' => __('Print a blank form'),
                'body' => __('Blank paper form gives you a form to print for families who apply on paper. Public page is where parents apply online.'),
            ],
            [
                'target' => '[data-guide="scan-forms"]',
                'title' => __('Add paper forms'),
                'body' => __('When a family hands in a filled paper form, scan it here. It then shows in this list for you to check.'),
            ],
        ];
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.admissions.application-list', [
            'applications' => $this->sorted()->with(['schoolClass', 'section'])->paginate($this->perPage),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'counts' => $this->counts(),
            'statuses' => collect(AdmissionApplication::STATUSES)->mapWithKeys(fn ($s) => [$s => AdmissionApplication::statusLabel($s)])->all(),
            'sources' => collect([AdmissionApplication::ONLINE, AdmissionApplication::OFFLINE, AdmissionApplication::ENQUIRY])->mapWithKeys(fn (string $s) => [$s => AdmissionApplication::sourceLabel($s)])->all(),
            'confirming' => $this->confirmingId ? AdmissionApplication::query()->find($this->confirmingId) : null,
            'guide' => $this->guideSteps(),
        ])->title(__('Applications'));
    }
}
