<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeHead;
use App\Services\FeeStructureService;
use App\Services\HeadAssignmentService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The strip under the class fee chart (owner, 2026-10-13): the fee heads that
 * are not columns on it.
 *
 *   - **for picked students** ("Assign to students" - bus, hostel): never
 *     given by class, so never on the chart. Each shows its amount, edited in
 *     place, and "Pick students (12)", which opens PickHeadStudents.
 *   - **not on the chart yet**: a head whose plan has no due dates in this
 *     session, with the way to give it some.
 *
 * An amount changed here applies to fees given from now on; fees already
 * given keep what they were billed (ADR-011).
 */
class PickedHeads extends Component
{
    use InteractsWithToasts;

    /** The head whose "Pick students" drawer is open. */
    #[Locked]
    public ?int $pickingHead = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);
    }

    /** A head or a plan changed elsewhere on the page: read the strip again. */
    #[On('fee-setup-changed')]
    public function refreshStrip(): void {}

    #[On('open-pick-students')]
    public function openPickStudents(int $id): void
    {
        $head = FeeHead::query()->where('is_active', true)->find($id);

        $this->pickingHead = $head !== null && $head->isForChosen() ? (int) $head->id : null;
    }

    #[On('pick-students-closed')]
    public function closePickStudents(): void
    {
        $this->pickingHead = null;
    }

    /** A Save in the drawer: re-render, so "Pick students (12)" counts again. */
    #[On('head-students-saved')]
    public function pickedStudentsSaved(): void {}

    /**
     * Set a picked-students head's amount, on blur. Only fees given from now
     * on take it.
     */
    #[Can('fees.setup:edit')]
    public function setHeadAmount(int $id, string $typed): void
    {
        $head = FeeHead::query()->where('is_active', true)->find($id);
        $session = app(SchoolContext::class)->session();

        if ($head === null || ! $head->isForChosen()) {
            return;
        }

        if ($session === null || $session->isClosed()) {
            $this->toastError(__('This session is closed, so its fees cannot change.'));

            return;
        }

        $this->resetErrorBag("headAmount.{$id}");

        try {
            $saved = app(FeeStructureService::class)->saveHead([
                'code' => $head->code,
                'name' => $head->name,
                'kind_code' => $head->kind_code,
                'applies_to_code' => $head->applies_to_code,
                'charge_once' => $head->charge_once,
                'is_refundable' => $head->is_refundable,
                'sort_order' => $head->sort_order,
                'amount' => $typed,
            ], $head);
        } catch (DomainRefusal $refusal) {
            $this->addError("headAmount.{$id}", $refusal->getMessage());

            return;
        }

        $saved->amount === null
            ? $this->toastInfo(__('Amount taken off :head.', ['head' => $saved->name]))
            : $this->toast(__(':head: :amount saved.', ['head' => $saved->name, 'amount' => FeeSetup::rupees((float) $saved->amount)]));
    }

    public function render()
    {
        $session = app(SchoolContext::class)->session();
        $assigning = app(HeadAssignmentService::class);
        $dated = $session === null ? [] : $assigning->datedPlanIds($session);

        $heads = FeeHead::query()
            ->chargeable()
            ->where('is_active', true)
            ->with('plan')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $chosen = $heads->filter(fn (FeeHead $h) => $h->isForChosen())->values();
        $undated = $heads->reject(fn (FeeHead $h) => $h->isForChosen() || in_array((int) $h->fee_plan_id, $dated, true))->values();

        return view('livewire.fees.picked-heads', [
            'chosen' => $chosen,
            'undated' => $undated,
            'counts' => $session === null || $chosen->isEmpty() ? [] : $assigning->holderCounts($session, $chosen->pluck('id')->map(fn ($id) => (int) $id)->all()),
            'dated' => $dated,
            'readOnly' => $session === null || $session->isClosed(),
            'canEdit' => Gate::allows('fees.setup:edit'),
            'canChangeHeads' => Gate::allows('fees.setup:edit') || Gate::allows('fees.setup:delete'),
            'canDates' => Gate::allows('fees.setup:edit') || Gate::allows('fees.setup:add'),
        ]);
    }
}
