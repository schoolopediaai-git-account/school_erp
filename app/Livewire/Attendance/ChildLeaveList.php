<?php

namespace App\Livewire\Attendance;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\Api\DecideChildLeaveRequest;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\ChildLeaveRequest;
use App\Models\User;
use App\Services\ChildLeaveService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Leave notes: parents send a leave note for their child from the app, and
 * the class teacher approves or refuses it here. An approved note puts the
 * child on Leave in the register.
 *
 * Thin by ADR-002: which notes a person sees, who may decide, and what
 * approving writes are all ChildLeaveService's - the same answers
 * /api/v1/child-leave gives the teacher app.
 */
class ChildLeaveList extends Component
{
    use InteractsWithToasts, WithPagination;

    /** The status tab: a ChildLeaveRequest status. */
    #[Url]
    public string $tab = ChildLeaveRequest::PENDING;

    #[Url]
    public string $class = '';

    #[Url]
    public string $section = '';

    #[Url]
    public string $search = '';

    /** The note open in the drawer; in the URL so the bell's link opens it. */
    #[Url(as: 'note')]
    public ?int $viewingId = null;

    /** Asking "approve this?" for the open note. */
    public bool $confirmingApprove = false;

    /** Optional note on approving. */
    public string $note = '';

    /** Why it is not approved - the parent reads it. */
    public string $reason = '';

    public function mount(ChildLeaveService $leave): void
    {
        abort_unless(Gate::allows(ChildLeaveService::DECIDE) && ! $leave->isParent($this->user()), 403);

        if (! in_array($this->tab, ChildLeaveRequest::STATUSES, true)) {
            $this->tab = ChildLeaveRequest::PENDING;
        }

        // Opened from the bell: show the tab the note is on.
        if ($this->viewingId) {
            $found = $leave->find($this->user(), $this->viewingId);
            $this->viewingId = $found?->id;
            $this->tab = $found?->status ?? $this->tab;
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['class', 'section', 'search'], true)) {
            $this->resetPage();
        }
    }

    public function updatedClass(): void
    {
        $this->section = '';
    }

    public function showTab(string $status): void
    {
        $this->tab = in_array($status, ChildLeaveRequest::STATUSES, true) ? $status : ChildLeaveRequest::PENDING;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('class', 'section', 'search');
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->class !== '' || $this->section !== '' || $this->search !== '';
    }

    // -------------------------------------------------------------- drawer

    public function view(int $id, ChildLeaveService $leave): void
    {
        if (! $leave->find($this->user(), $id)) {
            $this->toastError(__('This leave request is no longer on your list.'));

            return;
        }

        $this->viewingId = $id;
        $this->confirmingApprove = false;
        $this->note = '';
        $this->reason = '';
        $this->resetValidation();
    }

    public function closePanel(): void
    {
        $this->viewingId = null;
        $this->confirmingApprove = false;
        $this->note = '';
        $this->reason = '';
        $this->resetValidation();
    }

    public function confirmApprove(): void
    {
        $this->resetValidation();
        $this->validate(DecideChildLeaveRequest::rulesFor(false));
        $this->confirmingApprove = true;
    }

    public function cancelApprove(): void
    {
        $this->confirmingApprove = false;
    }

    public function approve(ChildLeaveService $leave): void
    {
        $this->confirmingApprove = false;
        $open = $this->open($leave);

        if (! $open) {
            return;
        }

        try {
            $result = $leave->approve($this->user(), $open, $this->note);
        } catch (DomainRefusal|AuthorizationException $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $name = $result['note']->student?->fullName() ?? __('the student');
        $this->toast($result['marked'] > 0
            ? trans_choice('{1}Leave approved for :name. 1 day in the register changed to Leave. The parent is told.|[2,*]Leave approved for :name. :count days in the register changed to Leave. The parent is told.', $result['marked'], ['name' => $name, 'count' => $result['marked']])
            : __('Leave approved for :name. The parent is told.', ['name' => $name]));
        $this->closePanel();
    }

    public function reject(ChildLeaveService $leave): void
    {
        $this->resetValidation();
        $this->validate(DecideChildLeaveRequest::rulesFor(true), [
            'reason.required' => __('Write why the leave is not approved. The parent will read it.'),
        ]);

        $open = $this->open($leave);

        if (! $open) {
            return;
        }

        try {
            $saved = $leave->reject($this->user(), $open, $this->reason);
        } catch (DomainRefusal $refusal) {
            $refusal->field ? $this->addError($refusal->field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        } catch (AuthorizationException $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__('Leave not approved for :name. The parent is told why.', ['name' => $saved->student?->fullName() ?? __('the student')]));
        $this->closePanel();
    }

    // ------------------------------------------------------------- helpers

    private function open(ChildLeaveService $leave): ?ChildLeaveRequest
    {
        $note = $this->viewingId ? $leave->find($this->user(), $this->viewingId) : null;

        if (! $note) {
            $this->toastError(__('This leave request is no longer on your list.'));
            $this->closePanel();
        }

        return $note;
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    #[Layout('components.layouts.app')]
    public function render(ChildLeaveService $leave, TeachingScope $scope, ClassSectionOptions $options)
    {
        $user = $this->user();
        $filters = [
            'school_class_id' => $this->class !== '' ? (int) $this->class : null,
            'section_id' => $this->section !== '' ? (int) $this->section : null,
            'search' => $this->search,
        ];

        $everywhere = $leave->decidesEverywhere($user);
        $viewing = $this->viewingId ? $leave->find($user, $this->viewingId) : null;

        return view('livewire.attendance.child-leave', [
            'rows' => $leave->query($user, $filters + ['status' => $this->tab])->paginate(20),
            'counts' => $leave->counts($user, $filters),
            'statuses' => collect(ChildLeaveRequest::STATUSES)->mapWithKeys(fn (string $s) => [$s => ChildLeaveRequest::statusLabel($s)])->all(),
            // Every class for somebody who decides everywhere, otherwise those they are class teacher of.
            'classes' => $options->classes($user),
            'sections' => $options->sections($this->class !== '' ? (int) $this->class : null, $user),
            'everywhere' => $everywhere,
            // A teacher who is class teacher of no section gets nothing here, and is told why.
            'noSections' => ! $everywhere && $scope->classTeacherSections($user)->isEmpty(),
            'viewing' => $viewing,
            'mayDecide' => $viewing && $viewing->isPending() && $leave->mayDecide($user, $viewing),
            'attachmentUrl' => $viewing ? $leave->attachmentUrl($viewing) : null,
            'guide' => $this->guideSteps(),
        ])->title(__('Student leave'));
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function guideSteps(): array
    {
        return [
            ['title' => __('Student leave'), 'body' => __('Parents send a leave request for their child from the mobile app. The class teacher approves it or not here.')],
            ['target' => '[data-guide="leave-tabs"]', 'title' => __('Waiting, approved, not approved'), 'body' => __('Each tab shows the requests in that state. The number is how many.')],
            ['target' => '[data-guide="leave-filters"]', 'title' => __('Find a request'), 'body' => __('Search by the child’s name, or pick a class and a section.')],
            ['target' => '[data-guide="leave-row"]', 'title' => __('Open a request'), 'body' => __('Press a request to read it. Approve puts the child on Leave in attendance. Not approve needs a reason, which the parent reads.')],
        ];
    }
}
