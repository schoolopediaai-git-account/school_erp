<?php

namespace App\Livewire\Staff;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Staff;
use App\Services\LeaveService;
use App\Support\Context\SessionDay;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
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
    use InteractsWithToasts, WithFileUploads;

    /** requests | balances | types */
    #[Url(as: 'tab')]
    public string $tab = 'requests';

    /**
     * PENDING, APPROVED, REJECTED, CANCELLED or ALL - or AWAY_TODAY and
     * THIS_MONTH, the slices the figures on top count.
     */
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

    /**
     * The optional photo or PDF with the application - a doctor's note.
     * Offered only to somebody with `leave.attach`; its kind and size are
     * checked by LeaveService, the same as over the app.
     */
    public ?TemporaryUploadedFile $attachment = null;

    /** The "+ Add a kind" popup on the apply form. */
    public bool $quickOpen = false;

    public string $quickName = '';

    public bool $quickPaid = true;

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

        // A day inside the top bar session (owner, 2026-12-06).
        $this->form['from_date'] = SessionDay::date();
        $this->form['to_date'] = SessionDay::date();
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
        $this->closeQuickType();
        $this->resetForm();
    }

    /** Keep the last day with the first, the way a one-day leave is asked for. */
    public function updatedFormFromDate(string $value): void
    {
        if (! $this->form['to_date'] || $this->form['to_date'] < $value) {
            $this->form['to_date'] = $value;
        }
    }

    #[Can('leave.manage:add')]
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
            ], auth()->id(), $this->attachment);
        } catch (DomainRefusal $e) {
            $e->field === 'attachment'
                ? $this->addError('attachment', $e->getMessage())
                : $this->toastError($e->getMessage());

            return;
        } catch (RuntimeException|AuthorizationException $e) {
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

    /** "+ Add a kind" under Kind of leave: add it without leaving the form. */
    public function openQuickType(): void
    {
        $this->quickName = '';
        $this->quickPaid = true;
        $this->resetErrorBag('quickName');
        $this->quickOpen = true;
    }

    public function closeQuickType(): void
    {
        $this->quickOpen = false;
        $this->resetErrorBag('quickName');
    }

    #[Can('leave.manage:add')]
    public function saveQuickType(LeaveService $leave): void
    {
        try {
            $type = $leave->quickType($this->quickName, $this->quickPaid);
        } catch (DomainRefusal $e) {
            $this->addError('quickName', $e->getMessage());

            return;
        }

        $this->form['leave_type_id'] = $type->id;
        $this->closeQuickType();
        $this->toast($type->wasRecentlyCreated
            ? __('“:name” added and chosen.', ['name' => $type->name])
            : __('“:name” is already on the list. It is chosen now.', ['name' => $type->name]));
    }

    /** Take the picked file off before sending. */
    public function removeAttachment(): void
    {
        $this->attachment = null;
        $this->resetErrorBag('attachment');
    }

    private function resetForm(): void
    {
        $this->attachment = null;
        $this->resetErrorBag('attachment');
        $this->form = [
            'staff_id' => null,
            'leave_type_id' => null,
            'from_date' => SessionDay::date(),
            'to_date' => SessionDay::date(),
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

    #[Can('leave.manage:edit')]
    public function approve(int $id, LeaveService $leave): void
    {
        $this->act($id, fn (LeaveRequest $r) => $leave->approve($r, auth()->id(), $this->decisionNote),
            __('Approved. The register is marked for the days already gone.'));
    }

    #[Can('leave.manage:edit')]
    public function reject(int $id, LeaveService $leave): void
    {
        $this->act($id, fn (LeaveRequest $r) => $leave->reject($r, auth()->id(), $this->decisionNote),
            __('Refused. The days go back to their balance.'));
    }

    #[Can('leave.manage:edit')]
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

    #[Can('leave.manage:edit')]
    public function allotYear(LeaveService $leave): void
    {
        $written = $leave->allotYear();

        $written
            ? $this->toast(trans_choice('{1}1 balance given for the year.|[2,*]:count balances given for the year.', $written, ['count' => $written]))
            : $this->toastInfo(__('Everybody already has this year’s leave.'));
    }

    /** The office changing one person's allotment by hand. */
    #[Can('leave.manage:edit')]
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
        if ($this->denies($this->typeId ? 'leave.manage:edit' : 'leave.manage:add')) {
            return;
        }

        try {
            $leave->saveType($this->typeForm, $this->typeId ? LeaveType::findOrFail($this->typeId) : null);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->closeType();
        $this->toast(__('Saved.'));
    }

    #[Can('leave.manage:delete')]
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
        $requests = $leave->requests($this->show, $this->staffId);
        $user = auth()->user();

        return view('livewire.staff.leave', [
            'summary' => $leave->summary(),
            'requests' => $requests,
            // A signed, short-lived address for each file this person may open.
            'fileUrls' => $requests->filter(fn (LeaveRequest $r) => $r->hasAttachment())
                ->mapWithKeys(fn (LeaveRequest $r) => [$r->id => $leave->attachmentUrl($r, $user)])
                ->all(),
            'canAttach' => $leave->mayAttach($user),
            'attachmentLimits' => $leave->attachmentRules($user)['limits'],
            'people' => $people,
            'types' => LeaveType::query()->ordered()->get(),
            'activeTypes' => LeaveType::query()->active()->ordered()->get(),
            'balanceStaff' => $balanceStaff,
            'balances' => $balanceStaff ? $leave->balances($balanceStaff) : collect(),
            'holidays' => $leave->pickerHolidays(),
            'guideId' => match ($this->tab) {
                'balances' => 'staff-leave-balances',
                'types' => 'staff-leave-types',
                default => 'staff-leave',
            },
            'guide' => $this->guideSteps(),
        ])->title(__('Staff leave'));
    }

    /**
     * The "Show me how" walk-through, one for each tab - each tab is a
     * different job, so each shows itself the first time it is opened.
     * Each balloon names a real thing on the page (`data-guide`); one that is
     * not on screen - Decide with nothing waiting, the form before it is
     * opened - is skipped by x-guide, and a button somebody's role does not
     * have is left out here.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $canAdd = Gate::allows('leave.manage:add');
        $canEdit = Gate::allows('leave.manage:edit');

        $tabs = [
            'target' => '[data-guide="leave-tabs"]',
            'title' => __('Three tabs'),
            'body' => __('Applications shows the leave asked for. Remaining leaves to take shows the days each person still has. Kinds of leave lists the leave the school gives.'),
        ];

        if ($this->tab === 'balances') {
            return [
                [
                    'target' => '[data-guide="leave-balance-person"]',
                    'title' => __('Pick a person'),
                    'body' => __('Choose a person in the Person box to see their leave.'),
                ],
                [
                    'target' => '[data-guide="leave-balance-list"]',
                    'title' => __('Taken and left'),
                    'body' => __('Each kind of leave shows the days given, the days Taken and the days Left. The bar fills up as the leave is used.'),
                ],
                ...($canEdit ? [
                    [
                        'target' => '[data-guide="leave-give"]',
                        'title' => __('Change the days given'),
                        'body' => __('For a new teacher who joined late, type fewer days in the Give box. It is saved as soon as you leave the box.'),
                    ],
                    [
                        'target' => '[data-guide="leave-allot-year"]',
                        'title' => __('Give everybody the year'),
                        'body' => __('At the start of the year, press Give everybody the year. Everybody gets this year’s leave. People who already have it are left alone.'),
                    ],
                ] : []),
                $tabs,
            ];
        }

        if ($this->tab === 'types') {
            return [
                [
                    'title' => __('Kinds of leave'),
                    'body' => __('Casual, sick, earned, without pay - the leave the school gives, and how many days a year of each.'),
                ],
                [
                    'target' => '[data-guide="leave-types"]',
                    'title' => __('The list'),
                    'body' => __('Each row is one kind of leave, with its days a year and whether it is paid.'),
                ],
                ...($canAdd ? [[
                    'target' => '[data-guide="leave-type-add"]',
                    'title' => __('Add a kind'),
                    'body' => __('Press Add a kind to add a new kind of leave.'),
                ]] : []),
                ...($canAdd || $canEdit ? [[
                    'target' => '[data-guide="leave-type-form"]',
                    'title' => __('Fill it in'),
                    'body' => __('Type a Short code like CL, the Name and the Days a year. Leave Days a year empty for leave without pay. Press Save.'),
                ]] : []),
                ...($canEdit ? [[
                    'target' => '[data-guide="leave-type-edit"]',
                    'title' => __('Edit'),
                    'body' => __('Press Edit to change a kind. Untick Still given to stop giving it without losing its old records.'),
                ]] : []),
                ...(Gate::allows('leave.manage:delete') ? [[
                    'target' => '[data-guide="leave-type-remove"]',
                    'title' => __('Remove'),
                    'body' => __('Press Remove to take a kind off the list.'),
                ]] : []),
                $tabs,
            ];
        }

        return [
            [
                'target' => '[data-guide="leave-stats"]',
                'title' => __('The four numbers'),
                'body' => __('How many applications are waiting, who is away today, the days approved this month and the kinds of leave. Press a box to see that list.'),
            ],
            ...($canAdd ? [
                [
                    'target' => '[data-guide="leave-apply"]',
                    'title' => __('Apply for leave'),
                    'body' => __('A teacher gave you a leave slip? Press Apply for leave to enter it.'),
                ],
                [
                    'target' => '[data-guide="leave-apply-form"]',
                    'title' => __('Fill in the slip'),
                    'body' => __('Choose Who, the Kind of leave, the First day and the Last day, and type the Reason. Press Send for approval.'),
                ],
            ] : []),
            $tabs,
            [
                'target' => '[data-guide="leave-filter"]',
                'title' => __('What to show'),
                'body' => __('Showing is set to Waiting. Pick Approved, Refused or Everything to see other applications, and a Person to see only theirs.'),
            ],
            ...($canEdit ? [
                [
                    'target' => '[data-guide="leave-decide"]',
                    'title' => __('Decide'),
                    'body' => __('Press Decide, type a note if you want, then press Approve or Refuse. Approving marks the staff register by itself.'),
                ],
                [
                    'target' => '[data-guide="leave-take-back"]',
                    'title' => __('Take back'),
                    'body' => __('Press Take back to cancel an application. The days go back to the person’s balance.'),
                ],
            ] : []),
        ];
    }
}
