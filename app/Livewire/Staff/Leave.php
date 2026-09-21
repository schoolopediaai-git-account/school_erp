<?php

namespace App\Livewire\Staff;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Staff;
use App\Services\LeaveService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Staff leave in one place (M17-05): the applications waiting on somebody,
 * what each person has left, and the kinds of leave the school gives.
 *
 * Thin by ADR-002 - every rule about days, clashes and balances lives in
 * LeaveService. This screen asks and shows.
 */
class Leave extends Component
{
    use InteractsWithToasts;

    /** requests | balances | types */
    #[Url(as: 'tab')]
    public string $tab = 'requests';

    /** PENDING, APPROVED, REJECTED, CANCELLED or ALL. */
    #[Url(as: 'show')]
    public string $show = LeaveRequest::PENDING;

    #[Url(as: 'staff')]
    public ?int $staffId = null;

    /** Whose balances the second tab is showing. */
    #[Url(as: 'person')]
    public ?int $balanceStaffId = null;

    public bool $applyOpen = false;

    /** @var array<string, mixed> */
    public array $form = [
        'staff_id' => null,
        'leave_type_id' => null,
        'from_date' => '',
        'to_date' => '',
        'half_day' => '',
        'reason' => '',
    ];

    /** The application a decision is being written for. */
    public ?int $decidingId = null;

    public string $decisionNote = '';

    /** The kind of leave being edited; 0 while adding a new one. */
    public ?int $typeId = null;

    /** @var array<string, mixed> */
    public array $typeForm = [];

    public function mount(LeaveService $leave): void
    {
        abort_unless(auth()->check(), 403);

        $this->form['from_date'] = now()->toDateString();
        $this->form['to_date'] = now()->toDateString();
        $this->balanceStaffId ??= $leave->staffOnRoll()->first()?->id;
    }

    // ------------------------------------------------------------- applying

    public function openApply(): void
    {
        $this->applyOpen = true;
        $this->decidingId = null;
    }

    public function closeApply(): void
    {
        $this->applyOpen = false;
        $this->resetForm();
    }

    /** Keep the last day with the first, the way a one-day leave is asked for. */
    public function updatedFormFromDate(string $value): void
    {
        if (! $this->form['to_date'] || $this->form['to_date'] < $value) {
            $this->form['to_date'] = $value;
        }
    }

    public function apply(LeaveService $leave): void
    {
        try {
            $request = $leave->apply([
                'staff_id' => (int) $this->form['staff_id'],
                'leave_type_id' => (int) $this->form['leave_type_id'],
                'from_date' => $this->form['from_date'],
                'to_date' => $this->form['to_date'] ?: $this->form['from_date'],
                'half_day' => $this->form['half_day'] ?: null,
                'reason' => $this->form['reason'],
            ], auth()->id());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->applyOpen = false;
        $this->show = LeaveRequest::PENDING;
        $this->resetForm();

        $this->toast(__('Applied for :days — waiting for a decision.', [
            'days' => trans_choice('{1}:days day|[2,*]:days days', (float) $request->days >= 2 ? 2 : 1, [
                'days' => rtrim(rtrim(number_format((float) $request->days, 1), '0'), '.'),
            ]),
        ]));
    }

    private function resetForm(): void
    {
        $this->form = [
            'staff_id' => null,
            'leave_type_id' => null,
            'from_date' => now()->toDateString(),
            'to_date' => now()->toDateString(),
            'half_day' => '',
            'reason' => '',
        ];
    }

    // ------------------------------------------------------------ decisions

    public function decide(int $id): void
    {
        $this->decidingId = $this->decidingId === $id ? null : $id;
        $this->decisionNote = '';
        $this->applyOpen = false;
    }

    public function approve(int $id, LeaveService $leave): void
    {
        $this->act($id, fn (LeaveRequest $r) => $leave->approve($r, auth()->id(), $this->decisionNote),
            __('Approved. The register is marked for the days already gone.'));
    }

    public function reject(int $id, LeaveService $leave): void
    {
        $this->act($id, fn (LeaveRequest $r) => $leave->reject($r, auth()->id(), $this->decisionNote),
            __('Refused. The days go back to their balance.'));
    }

    public function cancel(int $id, LeaveService $leave): void
    {
        $this->act($id, fn (LeaveRequest $r) => $leave->cancel($r, auth()->id()),
            __('Taken back.'));
    }

    private function act(int $id, callable $decision, string $done): void
    {
        $request = LeaveRequest::findOrFail($id);

        try {
            $decision($request);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->decidingId = null;
        $this->decisionNote = '';
        $this->toast($done);
    }

    // ------------------------------------------------------------- balances

    public function allotYear(LeaveService $leave): void
    {
        $written = $leave->allotYear();

        $written
            ? $this->toast(trans_choice('{1}1 balance given for the year.|[2,*]:count balances given for the year.', $written, ['count' => $written]))
            : $this->toastInfo(__('Everybody already has this year’s leave.'));
    }

    /** The office changing one person's allotment by hand. */
    public function setAllotted(int $typeId, string $days, LeaveService $leave): void
    {
        if (! $this->balanceStaffId || ! is_numeric($days)) {
            return;
        }

        $leave->allot(
            Staff::findOrFail($this->balanceStaffId),
            LeaveType::findOrFail($typeId),
            (float) $days,
        );

        $this->toast(__('Saved.'));
    }

    // ---------------------------------------------------------------- types

    public function newType(): void
    {
        $this->typeId = 0;
        $this->typeForm = [
            'code' => '', 'name' => '', 'days_per_year' => '', 'is_paid' => true,
            'half_day_allowed' => true, 'carries_forward' => false,
            'document_after_days' => '', 'note' => '', 'is_active' => true,
        ];
    }

    public function editType(int $id): void
    {
        $type = LeaveType::findOrFail($id);
        $this->typeId = $type->id;
        $this->typeForm = [
            'code' => $type->code,
            'name' => $type->name,
            'days_per_year' => $type->isUnlimited() ? '' : rtrim(rtrim((string) $type->days_per_year, '0'), '.'),
            'is_paid' => $type->is_paid,
            'half_day_allowed' => $type->half_day_allowed,
            'carries_forward' => $type->carries_forward,
            'document_after_days' => $type->document_after_days ?? '',
            'note' => $type->note ?? '',
            'is_active' => $type->is_active,
        ];
    }

    public function closeType(): void
    {
        $this->typeId = null;
        $this->typeForm = [];
    }

    public function saveType(LeaveService $leave): void
    {
        try {
            $leave->saveType($this->typeForm, $this->typeId ? LeaveType::findOrFail($this->typeId) : null);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->closeType();
        $this->toast(__('Saved.'));
    }

    public function deleteType(int $id, LeaveService $leave): void
    {
        try {
            $leave->deleteType(LeaveType::findOrFail($id));
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->closeType();
        $this->toast(__('Removed.'));
    }

    // --------------------------------------------------------------- render

    #[Layout('components.layouts.app')]
    public function render(LeaveService $leave)
    {
        $people = $leave->staffOnRoll();
        $balanceStaff = $this->balanceStaffId ? $people->firstWhere('id', $this->balanceStaffId) : null;

        return view('livewire.staff.leave', [
            'summary' => $leave->summary(),
            'requests' => $leave->requests($this->show, $this->staffId),
            'people' => $people,
            'types' => LeaveType::query()->ordered()->get(),
            'activeTypes' => LeaveType::query()->active()->ordered()->get(),
            'balanceStaff' => $balanceStaff,
            'balances' => $balanceStaff ? $leave->balances($balanceStaff) : collect(),
            'holidays' => $leave->pickerHolidays(),
        ])->title(__('Leave'));
    }
}
