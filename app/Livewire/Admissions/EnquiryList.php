<?php

namespace App\Livewire\Admissions;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\AdmissionEnquiry;
use App\Models\Staff;
use App\Services\EnquiryService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\ParentScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admission enquiries (front-desk-module.md §4; M23-19, M23-20, M23-21).
 *
 * Thin (ADR-002): filters in the URL, the list and every change from
 * EnquiryService. One drawer, two faces - the add / edit form, and one
 * enquiry with its follow up history and the "Write a follow up" form.
 * Removing asks in the app's own dialog.
 *
 * `?visitor=<id>` (the Visitor book's "Make an enquiry") opens the form
 * filled from that visitor; `?enquiry=<id>` opens one enquiry.
 */
class EnquiryList extends Component
{
    use InteractsWithToasts, WithPagination;

    private const SORTS = ['child', 'class', 'status', 'enquired', 'next'];

    #[Url]
    public string $status = '';

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public string $source = '';

    #[Url]
    public ?int $assigned = null;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** today | late - from the "follow ups today" strip and the Dashboard tile. */
    #[Url]
    public string $due = '';

    #[Url]
    public string $sort = 'enquired';

    #[Url]
    public string $dir = 'desc';

    /** The enquiry open in the drawer, in the URL so a link opens it. */
    #[Url(as: 'enquiry')]
    public ?int $viewingId = null;

    public bool $showForm = false;

    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** @var array<string, mixed> */
    public array $followUp = [];

    public ?int $confirmingId = null;

    public function mount(EnquiryService $enquiries): void
    {
        abort_if(app(ParentScope::class)->isParent(auth()->user()), 403);
        abort_unless(Gate::allows('admissions.enquiries'), 403);

        $this->form = $enquiries->blank();
        $this->followUp = $this->blankFollowUp();

        if ($this->viewingId !== null && $this->find($this->viewingId) === null) {
            $this->viewingId = null;
        }

        $visitor = request()->integer('visitor');

        if ($visitor > 0 && Gate::allows('admissions.enquiries:add')) {
            $this->viewingId = null;
            $this->form = [...$this->form, ...$this->fromVisitor($visitor)];
            $this->showForm = true;
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'search', 'class', 'source', 'assigned', 'from', 'to', 'due'], true)) {
            $this->resetPage();
        }
    }

    /** The reason note belongs to the reason; a new status starts clean. */
    public function updatedFollowUpStatus(): void
    {
        $this->followUp['reject_reason_code'] = '';
        $this->followUp['reject_note'] = '';
        $this->resetValidation(['followUp.reject_reason_code', 'followUp.reject_note']);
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

    public function showDue(string $which): void
    {
        $this->reset(['status', 'search', 'class', 'source', 'assigned', 'from', 'to']);
        $this->due = in_array($which, ['today', 'late'], true) ? $which : '';
        $this->sort = 'next';
        $this->dir = 'asc';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['status', 'search', 'class', 'source', 'assigned', 'from', 'to', 'due']);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->class !== null || $this->source !== '' || $this->assigned !== null
            || $this->from !== '' || $this->to !== '' || $this->due !== '';
    }

    // ================================================================ drawer

    public function view(int $id): void
    {
        $enquiry = $this->find($id);

        if ($enquiry === null) {
            return;
        }

        $this->closeDrawer();
        $this->viewingId = $enquiry->id;
    }

    public function closeDrawer(): void
    {
        $this->viewingId = null;
        $this->showForm = false;
        $this->editingId = null;
        $this->form = app(EnquiryService::class)->blank();
        $this->followUp = $this->blankFollowUp();
        $this->resetValidation();
    }

    public function startAdding(): void
    {
        if ($this->denies('admissions.enquiries:add')) {
            return;
        }

        $this->closeDrawer();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        if ($this->denies('admissions.enquiries:edit')) {
            return;
        }

        $enquiry = $this->find($id);

        if ($enquiry === null) {
            return;
        }

        $this->closeDrawer();
        $this->editingId = $enquiry->id;
        $this->form = [
            ...app(EnquiryService::class)->blank(),
            ...collect($enquiry->only(['child_name', 'guardian_name', 'mobile', 'email', 'address', 'note']))->map(fn ($v) => (string) $v)->all(),
            'school_class_id' => (string) $enquiry->school_class_id,
            'children_count' => (string) $enquiry->children_count,
            'enquired_on' => (string) $enquiry->enquired_on?->toDateString(),
            'next_follow_up_on' => (string) $enquiry->next_follow_up_on?->toDateString(),
            'assigned_staff_id' => (string) ($enquiry->assigned_staff_id ?? ''),
            'source_code' => (string) $enquiry->source_code,
            'reference_code' => (string) $enquiry->reference_code,
            'academic_session_id' => (string) $enquiry->academic_session_id,
        ];
        $this->showForm = true;
    }

    public function save(EnquiryService $enquiries): void
    {
        if ($this->denies($this->editingId ? 'admissions.enquiries:edit' : 'admissions.enquiries:add')) {
            return;
        }

        $enquiry = $this->editingId ? $this->find($this->editingId) : null;

        if ($this->editingId && $enquiry === null) {
            return;
        }

        try {
            $saved = $enquiries->save($enquiry, $this->form, auth()->id());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('form.'.$field, $messages[0]);
            }

            return;
        }

        $wasEditing = (bool) $this->editingId;
        $this->closeDrawer();
        $this->viewingId = $saved->id;
        $this->toast($wasEditing
            ? __('Enquiry for :child saved.', ['child' => $saved->child_name])
            : __('Enquiry for :child added.', ['child' => $saved->child_name]));
    }

    #[Can('admissions.enquiries:edit')]
    public function saveFollowUp(EnquiryService $enquiries): void
    {
        $enquiry = $this->viewingId ? $this->find($this->viewingId) : null;

        if ($enquiry === null) {
            return;
        }

        try {
            $row = $enquiries->followUp($enquiry, $this->followUp, auth()->id());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('followUp.'.$field, $messages[0]);
            }

            return;
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->followUp = $this->blankFollowUp();
        $this->resetValidation();
        $this->toast($row->changedStatus()
            ? __('Follow up saved. The enquiry is now :status.', ['status' => AdmissionEnquiry::statusLabel((string) $row->status_to)])
            : __('Follow up saved.'));
    }

    #[Can('admissions.enquiries:edit')]
    public function makeApplication(EnquiryService $enquiries): void
    {
        $enquiry = $this->viewingId ? $this->find($this->viewingId) : null;

        if ($enquiry === null) {
            return;
        }

        try {
            $application = $enquiries->makeApplication($enquiry, auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        if (Gate::allows('admissions.applications')) {
            session()->flash('status', __('Application :no made. Fill in the rest of the form here.', ['no' => $application->application_no]));
            $this->redirectRoute('admissions.review', $application, navigate: true);

            return;
        }

        $this->toast(__('Application :no made. The admissions office will complete it.', ['no' => $application->application_no]));
    }

    public function confirmRemove(int $id): void
    {
        if ($this->denies('admissions.enquiries:delete')) {
            return;
        }

        $this->confirmingId = $this->find($id)?->id;
    }

    #[Can('admissions.enquiries:delete')]
    public function remove(EnquiryService $enquiries): void
    {
        $enquiry = $this->confirmingId ? $this->find($this->confirmingId) : null;
        $this->confirmingId = null;

        if ($enquiry === null) {
            return;
        }

        try {
            $enquiries->remove($enquiry);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        if ($this->viewingId === $enquiry->id) {
            $this->closeDrawer();
        }

        $this->toast(__('Enquiry for :child removed.', ['child' => $enquiry->child_name]));
    }

    // ================================================================ render

    /** @return array<string, mixed> */
    private function filters(): array
    {
        return [
            'search' => $this->search,
            'class' => $this->class,
            'source' => $this->source,
            'assigned' => $this->assigned,
            'from' => $this->from,
            'to' => $this->to,
            'due' => $this->due,
            // Only the session picked in the top bar (owner, 2026-12-06).
            'session' => app(SchoolContext::class)->sessionId(),
        ];
    }

    /** @return Builder<AdmissionEnquiry> */
    private function sorted(Builder $query): Builder
    {
        $dir = $this->dir === 'asc' ? 'asc' : 'desc';

        match (in_array($this->sort, self::SORTS, true) ? $this->sort : 'enquired') {
            'child' => $query->orderBy('child_name', $dir),
            'class' => $query->orderByRaw("(select sequence from school_classes where school_classes.id = admission_enquiries.school_class_id) {$dir}"),
            'status' => $query->orderByRaw("FIELD(status, 'NEW', 'FOLLOW_UP', 'REGISTRATION', 'ADMISSION', 'REJECTED') {$dir}"),
            // No follow up planned goes last either way.
            'next' => $query->orderByRaw('next_follow_up_on IS NULL')->orderBy('next_follow_up_on', $dir),
            'enquired' => $query->orderBy('enquired_on', $dir),
        };

        return $query->orderBy('admission_enquiries.id', 'desc');
    }

    /**
     * The "Show me how" walk-through, in the order a receptionist works.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'target' => '[data-guide="add-enquiry"]',
                'title' => __('Write down a new enquiry'),
                'body' => __('When a family asks about admission, press New enquiry. Fill in the child, the parent, the mobile and the class.'),
            ],
            [
                'target' => '[data-guide="due-strip"]',
                'title' => __('Who to call today'),
                'body' => __('This shows how many families to call today, and how many were missed before. Press it to see only them.'),
            ],
            [
                'target' => '[data-guide="status-tabs"]',
                'title' => __('Pick a stage'),
                'body' => __('Each tab shows enquiries at one stage, with how many there are. New ones have not been called yet.'),
            ],
            [
                'target' => '[data-guide="filters"]',
                'title' => __('Find an enquiry'),
                'body' => __('Type a name or a mobile number, or choose a class, where they heard of us, or the staff who follows it up.'),
            ],
            [
                'target' => '[data-guide="open-enquiry"]',
                'title' => __('Open an enquiry'),
                'body' => __('Click the child’s name to see every talk with the family, and to write a new follow up.'),
            ],
        ];
    }

    #[Layout('components.layouts.app')]
    public function render(EnquiryService $enquiries, LookupCatalogue $lookups)
    {
        $base = $enquiries->filtered($this->filters());

        $list = $this->sorted((clone $base)->when(in_array($this->status, AdmissionEnquiry::STATUSES, true), fn ($q) => $q->where('status', $this->status)))
            ->with(['schoolClass', 'assignedStaff'])
            ->withCount('followUpRows')
            ->withMax('followUpRows', 'followed_on')
            ->paginate(25);

        $viewing = $this->viewingId ? $this->find($this->viewingId) : null;
        $viewing?->load(['schoolClass', 'assignedStaff', 'academicSession', 'application', 'student', 'creator', 'followUps.user']);

        $previous = $this->showForm ? $enquiries->previousWithMobile((string) ($this->form['mobile'] ?? ''), $this->editingId) : null;

        return view('livewire.admissions.enquiries', [
            'enquiries' => $list,
            'counts' => $enquiries->counts($base),
            // Counted in the list's session, so a chip's number is what it shows.
            'dueCounts' => $enquiries->due(sessionId: app(SchoolContext::class)->sessionId()),
            'statuses' => AdmissionEnquiry::statusOptions(),
            'choosable' => collect(AdmissionEnquiry::CHOOSABLE)->mapWithKeys(fn ($s) => [$s => AdmissionEnquiry::statusLabel($s)])->all(),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sources' => $lookups->options('enquiry_source'),
            'references' => $lookups->options('enquiry_reference'),
            'modes' => $lookups->options('followup_mode'),
            'reasons' => $lookups->options('enquiry_reject_reason'),
            'otherReasons' => $lookups->codesMappedTo('enquiry_reject_reason', 'OTHER'),
            'staff' => Staff::query()->active()->orderBy('first_name')->orderBy('last_name')->get()->mapWithKeys(fn (Staff $s) => [$s->id => $s->fullName()])->all(),
            'sessions' => AcademicSession::query()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
            'viewing' => $viewing,
            'previous' => $previous,
            'confirming' => $this->confirmingId ? $this->find($this->confirmingId) : null,
            'guide' => $this->guideSteps(),
            'today' => today(),
        ])->title(__('Enquiries'));
    }

    // ============================================================= internals

    private function find(int $id): ?AdmissionEnquiry
    {
        return AdmissionEnquiry::query()->find($id);
    }

    /** @return array<string, string> */
    private function blankFollowUp(): array
    {
        return [
            'followed_on' => today()->toDateString(),
            'mode_code' => '',
            'note' => '',
            'status' => '',
            'next_follow_up_on' => '',
            'reject_reason_code' => '',
            'reject_note' => '',
        ];
    }

    /**
     * The Visitor book's "Make an enquiry": the visitor's name as the parent,
     * their mobile and note, and Walk-in as the source. Read straight from
     * the table so this page does not depend on the visitor model; a missing
     * table or row gives an empty form.
     *
     * @return array<string, string>
     */
    private function fromVisitor(int $id): array
    {
        if (! Schema::hasTable('visitors')) {
            return [];
        }

        $visitor = DB::table('visitors')
            ->where('school_id', app(SchoolContext::class)->schoolId())
            ->where('id', $id)
            ->when(Schema::hasColumn('visitors', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->first();

        if ($visitor === null) {
            return [];
        }

        $walkIn = app(LookupCatalogue::class)->options('enquiry_source');

        return array_filter([
            'guardian_name' => (string) ($visitor->name ?? ''),
            'mobile' => substr((string) preg_replace('/\D/', '', (string) ($visitor->mobile ?? '')), -10),
            'note' => (string) ($visitor->note ?? ''),
            'source_code' => array_key_exists('WALKIN', $walkIn) ? 'WALKIN' : '',
        ], fn (string $v) => $v !== '');
    }
}
