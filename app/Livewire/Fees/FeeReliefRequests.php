<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeReliefRequest;
use App\Models\User;
use App\Services\FeeReliefApprovalService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Student fees -> Waive off approvals (owner, 2026-12-07): waive off,
 * typed concession and late fee waivers above the counter limit.
 *
 * Super admin and whoever holds fees.relief.approve (the principal by
 * default, the director) see every request and approve or refuse it
 * (FeeReliefApprovalService::isApprover). Anybody else at the counter sees
 * only their own, and how each was decided. Session by the top bar, like
 * every list.
 */
class FeeReliefRequests extends Component
{
    use InteractsWithToasts, WithPagination;

    #[Url]
    public string $status = '';

    /** The request being approved, asked first in the app's own box. */
    public ?int $approvingId = null;

    /** The request being refused, with the reason typed in the box. */
    public ?int $refusingId = null;

    public string $refuseNote = '';

    public function mount(): void
    {
        $this->authorizeOpen();

        // The principal opens on what waits; the counter on everything of theirs.
        if ($this->status === '' && FeeReliefApprovalService::isApprover($this->user())) {
            $this->status = FeeReliefRequest::PENDING;
        }

        if (! in_array($this->status, ['', ...self::statuses()], true)) {
            $this->status = '';
        }
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    /**
     * A figure tile, clicked: the list keeps to that status; the same tile
     * again shows every status (owner, 2026-12-13). The tile's href stays as
     * the no-script fallback.
     */
    public function showStatus(string $status): void
    {
        $status = in_array($status, self::statuses(), true) ? $status : '';
        $this->status = $this->status === $status ? '' : $status;
        $this->resetPage();
        $this->js("document.getElementById('card-list')?.scrollIntoView({ behavior: 'smooth', block: 'start' })");
    }

    public function askApprove(int $id): void
    {
        abort_unless(FeeReliefApprovalService::isApprover($this->user()), 403);
        $this->approvingId = $id;
    }

    public function approve(): void
    {
        abort_unless(FeeReliefApprovalService::isApprover($this->user()), 403);

        $request = $this->approvingId ? FeeReliefRequest::query()->find($this->approvingId) : null;
        $this->approvingId = null;

        if ($request === null) {
            return;
        }

        try {
            app(FeeReliefApprovalService::class)->approve($request, $this->user());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__('Approved. It is taken off the student’s fees, and :name is told.', ['name' => $request->requester?->name ?? __('the asker')]));
    }

    public function askRefuse(int $id): void
    {
        abort_unless(FeeReliefApprovalService::isApprover($this->user()), 403);
        $this->refusingId = $id;
        $this->reset('refuseNote');
        $this->resetValidation('refuseNote');
    }

    public function refuse(): void
    {
        abort_unless(FeeReliefApprovalService::isApprover($this->user()), 403);

        $this->validate(['refuseNote' => ['required', 'string', 'min:3', 'max:300']], [
            'refuseNote.required' => __('Say why it is refused.'),
            'refuseNote.min' => __('Say why it is refused.'),
        ]);

        $request = $this->refusingId ? FeeReliefRequest::query()->find($this->refusingId) : null;

        if ($request === null) {
            $this->closeBoxes();

            return;
        }

        try {
            app(FeeReliefApprovalService::class)->refuse($request, $this->user(), $this->refuseNote);
        } catch (DomainRefusal $refusal) {
            $this->closeBoxes();
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->closeBoxes();
        $this->toast(__('Refused. :name is told why.', ['name' => $request->requester?->name ?? __('the asker')]));
    }

    public function closeBoxes(): void
    {
        $this->approvingId = null;
        $this->refusingId = null;
        $this->reset('refuseNote');
        $this->resetValidation('refuseNote');
    }

    /** @return list<string> */
    private static function statuses(): array
    {
        return [FeeReliefRequest::PENDING, FeeReliefRequest::APPROVED, FeeReliefRequest::REFUSED];
    }

    /**
     * The route's own rule (Collect fees, or the approving tick), asked again
     * on every request: the route middleware runs on the first load only.
     */
    private function authorizeOpen(): void
    {
        abort_unless(Gate::any(['fees.collect', FeeReliefApprovalService::ABILITY]), 403);
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $this->authorizeOpen();
        $user = $this->user();
        $approver = FeeReliefApprovalService::isApprover($user);
        $sessionId = app(SchoolContext::class)->sessionId();

        $scope = FeeReliefRequest::query()
            ->where('academic_session_id', $sessionId)
            ->when(! $approver, fn ($q) => $q->where('requested_by', $user->id));

        $counts = (clone $scope)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $rows = (clone $scope)
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->with(['student.currentEnrollment.schoolClass', 'student.currentEnrollment.section', 'requester', 'decider'])
            ->orderByRaw("status = 'pending' desc")
            ->latest('id')
            ->paginate(20);

        $service = app(FeeReliefApprovalService::class);

        return view('livewire.fees.fee-relief-requests', [
            'approver' => $approver,
            'rows' => $rows,
            'what' => fn (FeeReliefRequest $r) => $service->what($r),
            'counts' => [
                FeeReliefRequest::PENDING => (int) ($counts[FeeReliefRequest::PENDING] ?? 0),
                FeeReliefRequest::APPROVED => (int) ($counts[FeeReliefRequest::APPROVED] ?? 0),
                FeeReliefRequest::REFUSED => (int) ($counts[FeeReliefRequest::REFUSED] ?? 0),
            ],
            'statusOptions' => [
                FeeReliefRequest::PENDING => __('Waiting'),
                FeeReliefRequest::APPROVED => __('Approved'),
                FeeReliefRequest::REFUSED => __('Refused'),
            ],
            'approving' => $this->approvingId ? FeeReliefRequest::query()->with('student')->find($this->approvingId) : null,
            'refusing' => $this->refusingId ? FeeReliefRequest::query()->with('student')->find($this->refusingId) : null,
        ])->title(__('Waive off approvals'));
    }
}
