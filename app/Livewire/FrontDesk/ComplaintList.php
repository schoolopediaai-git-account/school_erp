<?php

namespace App\Livewire\FrontDesk;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FrontDesk\Complaint;
use App\Models\FrontDesk\ComplaintFile;
use App\Models\User;
use App\Services\ComplaintService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\ComplaintScope;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Complaints (front-desk-module.md §6, M23-34): the front desk writes them
 * down, gives each to somebody, and that person - or a head - solves or
 * closes it. Every note and status change stays in the history.
 *
 * Thin by ADR-002: who sees what is ComplaintScope's answer and every rule is
 * ComplaintService's. The same component serves the desk (route
 * frontdesk.complaints) and the person a complaint was given to (route
 * frontdesk.complaints.mine, from the bell) - the scope decides which
 * complaints either of them gets.
 */
class ComplaintList extends Component
{
    use InteractsWithToasts, WithFileUploads, WithPagination;

    /** The status tab: a Complaint status code. */
    #[Url]
    public string $tab = Complaint::OPEN;

    #[Url]
    public string $search = '';

    /** A complaint_type code. */
    #[Url]
    public string $type = '';

    /** A staff id, or 'none' for not given to anybody. */
    #[Url]
    public string $assigned = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** The complaint open in the drawer; in the URL so the bell's link opens it. */
    #[Url(as: 'complaint')]
    public ?int $viewingId = null;

    /** The complaint in the form: null closed, 0 while writing a new one. */
    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Narrowing the student list in the form: class, then section. */
    public ?int $pickClass = null;

    public ?int $pickSection = null;

    /** What is typed to find a parent. */
    public string $parentSearch = '';

    public ?TemporaryUploadedFile $file = null;

    /** @var array{note: string, status: string, resolution: string} */
    public array $reply = ['note' => '', 'status' => '', 'resolution' => ''];

    public string $giveTo = '';

    public ?int $confirmingId = null;

    public function mount(ComplaintScope $scope): void
    {
        abort_unless($scope->mayOpen(auth()->user()), 403);

        if (! in_array($this->tab, Complaint::STATUSES, true)) {
            $this->tab = Complaint::OPEN;
        }

        // Opened from the bell: show the tab the complaint is on.
        if ($this->viewingId) {
            $complaint = app(ComplaintService::class)->find($this->user(), $this->viewingId);

            if ($complaint) {
                $this->tab = $complaint->status;
                $this->resetReply($complaint);
            } else {
                $this->viewingId = null;
            }
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'type', 'assigned', 'from', 'to'], true)) {
            $this->resetPage();
        }
    }

    public function showTab(string $status): void
    {
        $this->tab = in_array($status, Complaint::STATUSES, true) ? $status : Complaint::OPEN;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'type', 'assigned', 'from', 'to');
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->type !== '' || $this->assigned !== '' || $this->from !== '' || $this->to !== '';
    }

    // ---------------------------------------------------------------- form

    #[Can('frontdesk.complaints:add')]
    public function compose(): void
    {
        $this->viewingId = null;
        $this->editingId = 0;
        $this->file = null;
        $this->pickClass = null;
        $this->pickSection = null;
        $this->parentSearch = '';
        $this->resetValidation();

        $this->form = [
            'complainant_type' => Complaint::PARENT,
            'complainant_id' => null,
            'complainant_name' => '',
            'mobile' => '',
            'type' => '',
            'source' => '',
            'description' => '',
            'complained_on' => Carbon::today()->toDateString(),
            'assigned_staff_id' => null,
        ];
    }

    #[Can('frontdesk.complaints:edit')]
    public function edit(int $id, ComplaintService $complaints, LookupCatalogue $lookups): void
    {
        $complaint = $complaints->find($this->user(), $id);

        if (! $complaint) {
            $this->closePanel();

            return;
        }

        $this->viewingId = null;
        $this->editingId = (int) $complaint->id;
        $this->file = null;
        $this->parentSearch = '';
        $this->resetValidation();

        $this->form = [
            'complainant_type' => $complaint->complainant_type,
            'complainant_id' => match ($complaint->complainant_type) {
                Complaint::PARENT => $complaint->guardian_id,
                Complaint::STAFF => $complaint->complainant_staff_id,
                Complaint::STUDENT => $complaint->student_id,
                default => null,
            },
            'complainant_name' => $complaint->complainant_name,
            'mobile' => (string) $complaint->mobile,
            'type' => (string) $lookups->code($complaint->type_id !== null ? (int) $complaint->type_id : null),
            'source' => (string) $lookups->code($complaint->source_id !== null ? (int) $complaint->source_id : null),
            'description' => $complaint->description,
            'complained_on' => $complaint->complained_on?->toDateString() ?? '',
            'assigned_staff_id' => $complaint->assigned_staff_id,
        ];

        // A student is shown in their class and section, so the list has them.
        $enrolment = $complaint->student?->currentEnrollment;
        $this->pickClass = $enrolment ? (int) $enrolment->school_class_id : null;
        $this->pickSection = $enrolment ? (int) $enrolment->section_id : null;
    }

    public function closePanel(): void
    {
        $this->viewingId = null;
        $this->editingId = null;
        $this->form = [];
        $this->file = null;
        $this->parentSearch = '';
        $this->giveTo = '';
        $this->resetValidation();
    }

    /** A new kind of person: whoever was picked before is forgotten. */
    public function updatedFormComplainantType(): void
    {
        $this->form['complainant_id'] = null;
        $this->form['complainant_name'] = '';
        $this->form['mobile'] = '';
        $this->parentSearch = '';
        $this->resetValidation();
    }

    /** Picked a staff member or a student: their name and mobile come with them. */
    public function updatedFormComplainantId(mixed $value): void
    {
        $this->fillPerson(app(ComplaintService::class), $value ? (int) $value : null);
    }

    public function updatedPickClass(): void
    {
        $this->pickSection = null;

        if (($this->form['complainant_type'] ?? '') === Complaint::STUDENT) {
            $this->form['complainant_id'] = null;
        }
    }

    public function updatedPickSection(): void
    {
        if (($this->form['complainant_type'] ?? '') === Complaint::STUDENT) {
            $this->form['complainant_id'] = null;
        }
    }

    public function pickParent(int $id, ComplaintService $complaints): void
    {
        $this->form['complainant_type'] = Complaint::PARENT;
        $this->form['complainant_id'] = $id;
        $this->parentSearch = '';
        $this->fillPerson($complaints, $id);
    }

    public function unpickParent(): void
    {
        $this->form['complainant_id'] = null;
        $this->form['complainant_name'] = '';
        $this->form['mobile'] = '';
    }

    private function fillPerson(ComplaintService $complaints, ?int $id): void
    {
        $person = $complaints->complainant((string) ($this->form['complainant_type'] ?? ''), $id);

        $this->form['complainant_name'] = $person['name'] ?? '';
        $this->form['mobile'] = $person['mobile'] ?? '';
        $this->resetValidation(['form.complainant_id', 'form.mobile']);
    }

    public function updatedFile(): void
    {
        $this->validateOnly('file', $this->fileRules(), $this->fileMessages());
    }

    public function save(ComplaintService $complaints): void
    {
        if ($this->editingId === null) {
            return;
        }

        $this->validate($this->fileRules(), $this->fileMessages());

        $existing = $this->editingId ? $complaints->find($this->user(), $this->editingId) : null;

        if ($this->editingId && ! $existing) {
            $this->toastError(__('This complaint is no longer on the list.'));
            $this->closePanel();

            return;
        }

        try {
            $saved = $complaints->save($this->user(), $this->form, $this->file, $existing);
        } catch (DomainRefusal $refusal) {
            if ($refusal->field) {
                $this->addError($refusal->field === 'file' ? 'file' : 'form.'.$refusal->field, $refusal->getMessage());
            } else {
                $this->toastError($refusal->getMessage());
            }

            return;
        }

        $this->closePanel();
        $this->toast($existing
            ? __('Complaint changed.')
            : ($saved->assignedStaff
                ? __('Complaint saved and given to :name. They are told.', ['name' => $saved->assignedStaff->fullName()])
                : __('Complaint saved.')));

        // Straight back to it, so the next step - giving it to somebody, or
        // writing what happened - is in front of them.
        $this->tab = $saved->status;
        $this->view((int) $saved->id);
    }

    // -------------------------------------------------------------- drawer

    public function view(int $id): void
    {
        $complaint = app(ComplaintService::class)->find($this->user(), $id);

        if (! $complaint) {
            $this->toastError(__('This complaint is no longer on the list.'));

            return;
        }

        $this->editingId = null;
        $this->viewingId = $id;
        $this->giveTo = '';
        $this->resetReply($complaint);
        $this->resetValidation();
    }

    private function resetReply(Complaint $complaint): void
    {
        $this->reply = ['note' => '', 'status' => $complaint->status, 'resolution' => ''];
    }

    public function sendReply(ComplaintService $complaints): void
    {
        $complaint = $this->viewingId ? $complaints->find($this->user(), $this->viewingId) : null;

        if (! $complaint) {
            $this->closePanel();

            return;
        }

        $this->resetValidation();
        $before = $complaint->status;

        try {
            $saved = $complaints->update($this->user(), $complaint, $this->reply + ['seen_status' => $complaint->status]);
        } catch (DomainRefusal $refusal) {
            if ($refusal->field) {
                $this->addError('reply.'.$refusal->field, $refusal->getMessage());
            } else {
                $this->toastError($refusal->getMessage());
            }

            return;
        }

        $this->toast($saved->status === $before
            ? __('Note saved.')
            : __('Complaint is now :status.', ['status' => Complaint::statusLabel($saved->status)]));
        $this->tab = $saved->status;
        $this->resetReply($saved);
    }

    public function assign(ComplaintService $complaints): void
    {
        $complaint = $this->viewingId ? $complaints->find($this->user(), $this->viewingId) : null;

        if (! $complaint) {
            $this->closePanel();

            return;
        }

        $this->resetValidation('giveTo');
        $staffId = $this->giveTo === 'none' ? null : ((int) $this->giveTo ?: false);

        if ($staffId === false) {
            $this->addError('giveTo', __('Choose who should look into it.'));

            return;
        }

        try {
            $saved = $complaints->assign($this->user(), $complaint, $staffId);
        } catch (DomainRefusal $refusal) {
            $this->addError('giveTo', $refusal->getMessage());

            return;
        }

        $this->giveTo = '';
        $this->toast($saved->assignedStaff
            ? __('Given to :name. They are told.', ['name' => $saved->assignedStaff->fullName()])
            : __('No longer given to anybody.'));
    }

    // -------------------------------------------------------------- remove

    public function confirmRemove(int $id): void
    {
        $this->viewingId = null;
        $this->editingId = null;
        $this->confirmingId = $id;
    }

    public function cancelRemove(): void
    {
        $this->confirmingId = null;
    }

    #[Can('frontdesk.complaints:delete')]
    public function remove(ComplaintService $complaints): void
    {
        $complaint = $this->confirmingId ? $complaints->find($this->user(), $this->confirmingId) : null;
        $this->confirmingId = null;

        if (! $complaint) {
            return;
        }

        try {
            $complaints->delete($this->user(), $complaint);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__('Complaint from :name removed.', ['name' => $complaint->complainant_name]));
    }

    // ------------------------------------------------------------- helpers

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    /** @return array<string, list<string>> */
    private function fileRules(): array
    {
        return ['file' => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png,webp', 'max:'.ComplaintFile::MAX_KB]];
    }

    /** @return array<string, string> */
    private function fileMessages(): array
    {
        return [
            'file.mimes' => __('Attach a photo, a PDF or a Word file.'),
            'file.max' => __('The file is larger than :size MB.', ['size' => ComplaintFile::MAX_KB / 1024]),
        ];
    }

    /**
     * The statuses the reply form offers this person: all of them for whoever
     * may solve it, otherwise only Open and Being worked on (and where it is
     * now, so a note alone can be written on a solved one).
     *
     * @return array<string, string>
     */
    private function replyStatuses(Complaint $complaint, ComplaintScope $scope): array
    {
        $allowed = $scope->mayResolve($this->user(), $complaint)
            ? Complaint::STATUSES
            : (in_array($complaint->status, Complaint::ACTIVE, true) ? Complaint::ACTIVE : [$complaint->status]);

        return collect($allowed)->mapWithKeys(fn (string $s) => [$s => Complaint::statusLabel($s)])->all();
    }

    #[Layout('components.layouts.app')]
    public function render(ComplaintService $complaints, ComplaintScope $scope, LookupCatalogue $lookups)
    {
        $user = $this->user();
        $filters = ['search' => $this->search, 'type' => $this->type, 'assigned' => $this->assigned, 'from' => $this->from, 'to' => $this->to];

        $rows = $complaints->query($user, $filters + ['status' => $this->tab])->paginate(20);
        $viewing = $this->viewingId ? $complaints->find($user, $this->viewingId) : null;
        $editing = $this->editingId ? $complaints->find($user, $this->editingId) : null;
        $confirming = $this->confirmingId ? $complaints->find($user, $this->confirmingId) : null;
        $desk = $scope->seesAll($user);
        $formOpen = $this->editingId !== null;
        $kind = (string) ($this->form['complainant_type'] ?? '');

        return view('livewire.front-desk.complaints', [
            'rows' => $rows,
            'counts' => $complaints->counts($user, $filters),
            'statuses' => collect(Complaint::STATUSES)->mapWithKeys(fn ($s) => [$s => Complaint::statusLabel($s)])->all(),
            'desk' => $desk,
            'canAdd' => $scope->mayAdd($user),
            'canEdit' => $scope->mayEdit($user),
            'canRemove' => $scope->mayRemove($user),
            'types' => $lookups->options('complaint_type'),
            'sources' => $formOpen ? $lookups->options('complaint_source') : [],
            'staff' => $desk || $formOpen ? $complaints->staffOptions() : [],
            'complainantKinds' => collect(Complaint::COMPLAINANT_TYPES)->mapWithKeys(fn ($t) => [$t => Complaint::complainantLabel($t)])->all(),
            'classes' => $formOpen && $kind === Complaint::STUDENT ? app(ClassSectionOptions::class)->classes() : [],
            'pickSections' => $formOpen && $kind === Complaint::STUDENT ? app(ClassSectionOptions::class)->sections($this->pickClass) : [],
            'pickStudents' => $formOpen && $kind === Complaint::STUDENT ? $complaints->studentOptions($this->pickClass, $this->pickSection) : [],
            'parentResults' => $formOpen && $kind === Complaint::PARENT ? $complaints->searchParents($this->parentSearch) : [],
            'viewing' => $viewing,
            'history' => $viewing ? $complaints->history($viewing) : collect(),
            'replyStatuses' => $viewing ? $this->replyStatuses($viewing, $scope) : [],
            'mayUpdate' => $viewing && $scope->mayUpdate($user, $viewing),
            'editing' => $editing,
            'confirming' => $confirming,
            'today' => Carbon::today(),
            'guide' => $this->guideSteps($desk),
            'formGuide' => $formOpen ? $this->formGuideSteps() : [],
            'viewGuide' => $viewing ? $this->viewGuideSteps($desk && $scope->mayEdit($user)) : [],
        ])->title(__('Complaints'));
    }

    /**
     * "Show me how" on the page. The desk's walk-through, or the shorter one
     * for somebody who only sees the complaints given to them.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $desk): array
    {
        if (! $desk) {
            return [
                ['title' => __('Complaints given to you'), 'body' => __('This page shows only the complaints the school gave you to look into.')],
                ['target' => '[data-guide="complaint-tabs"]', 'title' => __('Open, being worked on, solved'), 'body' => __('Each tab shows the complaints in that state. The number is how many.')],
                ['target' => '[data-guide="complaint-row"]', 'title' => __('Open a complaint'), 'body' => __('Press a complaint to read it, see what was done so far, and write what you did.')],
                ['target' => '[data-guide="complaint-days"]', 'title' => __('How long it is open'), 'body' => __('Days since the complaint came. Red means 7 days or more - deal with it first.')],
            ];
        }

        return array_values(array_filter([
            ['target' => '[data-guide="complaint-tabs"]', 'title' => __('Open, being worked on, solved, closed'), 'body' => __('Each tab shows the complaints in that state. The number is how many.')],
            $this->user()->can('frontdesk.complaints:add') ? ['target' => '[data-guide="complaint-new"]', 'title' => __('Write a new complaint'), 'body' => __('Press New complaint. Pick who complained, what it is about, and who should look into it.')] : null,
            ['target' => '[data-guide="complaint-filters"]', 'title' => __('Find a complaint'), 'body' => __('Search by name, mobile or words of the complaint. Narrow by type, by who it is given to, or by dates.')],
            ['target' => '[data-guide="complaint-row"]', 'title' => __('Open a complaint'), 'body' => __('Press a complaint to see its history, write a note, give it to somebody, or mark it solved.')],
            ['target' => '[data-guide="complaint-days"]', 'title' => __('How long it is open'), 'body' => __('Days since the complaint came. Red means 7 days or more.')],
        ]));
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function formGuideSteps(): array
    {
        return [
            ['target' => '[data-guide="complaint-who"]', 'title' => __('Who complained'), 'body' => __('Choose Parent, Student or Staff and find the person - their mobile fills in by itself. For anybody else, choose Someone else and type the name.')],
            ['target' => '[data-guide="complaint-what"]', 'title' => __('What it is about'), 'body' => __('Choose the type and how it came in, then write the complaint in their words.')],
            ['target' => '[data-guide="complaint-assign"]', 'title' => __('Who should look into it'), 'body' => __('Pick a staff member. They get a message in their bell and on their phone, and see it on their dashboard.')],
            ['target' => '[data-guide="complaint-file"]', 'title' => __('A photo or a letter'), 'body' => __('Add a photo or a file if there is one. This is not a must.')],
            ['target' => '[data-guide="complaint-save"]', 'title' => __('Save'), 'body' => __('Save keeps the complaint as Open. Cancel closes this without saving.')],
        ];
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function viewGuideSteps(bool $mayAssign): array
    {
        return array_values(array_filter([
            ['target' => '[data-guide="complaint-detail"]', 'title' => __('The complaint'), 'body' => __('Who complained, when, and what they said.')],
            $mayAssign ? ['target' => '[data-guide="complaint-give"]', 'title' => __('Give it to somebody'), 'body' => __('Pick a staff member and press Give. They are told in their bell.')] : null,
            ['target' => '[data-guide="complaint-reply"]', 'title' => __('Write what happened'), 'body' => __('Write a note, or change the status. Solved needs what was done. Closed needs the reason.')],
            ['target' => '[data-guide="complaint-history"]', 'title' => __('History'), 'body' => __('Every note and change, newest first. Nothing here can be changed or removed.')],
        ]));
    }
}
