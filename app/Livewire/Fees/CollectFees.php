<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Fees\Concerns\AddsPreviousYearDues;
use App\Livewire\Fees\Concerns\AssignsTransportFees;
use App\Livewire\Fees\Concerns\GivesConcessions;
use App\Livewire\Fees\Concerns\SplitsInstalments;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeLedgerEntry;
use App\Models\FeePreviousYearDue;
use App\Models\FeeReceipt;
use App\Models\FeeReliefRequest;
use App\Models\FeeTcAdjustment;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeChartService;
use App\Services\FeeCollectionOrderService;
use App\Services\FeeCollectionService;
use App\Services\FeeCompanyService;
use App\Services\FeeCounterConcessionService;
use App\Services\FeeGroupService;
use App\Services\FeeReliefApprovalService;
use App\Services\FeeStandingFigures;
use App\Services\FeeTcAdjustmentService;
use App\Services\PreviousYearDuesService;
use App\Services\RteService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The counter (M08-08).
 *
 * Three things a cashier does, and nothing else: find the student, see what is
 * owed, take a figure. **There is no field on this screen that changes what a
 * student owes** - the amounts, the concession and the fine are all computed by
 * `FeeCalculationService` and shown read-only. That is the single biggest
 * difference from the system being replaced, where the same screen let anybody
 * retype the fee, the concession and the fine, and recorded none of it.
 *
 * Relief still exists; it is simply not a cell in this table. Waiving a fine
 * and adjusting a bill are separate, reasoned, ability-gated actions (M08-26).
 *
 * The student is found by typing, not by rendering four hundred names into a
 * `<select>` - the legacy screen was a megabyte of HTML before a cashier had
 * done anything.
 */
class CollectFees extends Component
{
    use AddsPreviousYearDues, AssignsTransportFees, GivesConcessions, InteractsWithToasts, SplitsInstalments, WithPagination;

    #[Url]
    public string $search = '';

    /**
     * Narrow the search to a class, and a section of it. With a class chosen
     * the list shows that class without anything typed - a cashier taking a
     * class's fees in turn walks down it.
     */
    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /**
     * Fee status filter (owner 2026-11-16): '' everyone, 'paid' the whole
     * year paid, 'partly' paid some and still owing, 'unpaid' nothing paid
     * yet. Worked out from this session's bills, not typed anywhere.
     */
    #[Url(as: 'fees')]
    public string $status = '';

    /** The fee status filter's choices - states the screen works out, not school data. */
    public const STATUSES = ['paid', 'partly', 'unpaid'];

    /** The student open in the side panel. */
    #[Url(as: 'student')]
    public ?int $studentId = null;

    /**
     * What the side panel shows: 'collect' - take a payment, with the fees
     * assigned - or 'details', the assigned fees and dues as a report.
     */
    #[Url(as: 'view')]
    public string $panel = 'collect';

    /**
     * What is being paid, and how. The cashier types the amount: it starts at
     * 0 and nothing on the screen fills it (owner, 2026-11-05).
     */
    public string $amount = '0';

    public string $modeCode = 'CASH';

    public string $instrumentNo = '';

    /** The bank of a cheque or DD - a code from the bank list. */
    public string $bankCode = '';

    /**
     * The school's bank account the money goes into - a bank ledger's id from
     * Accounts -> Bank Accounts (owner, 2026-10-15). Kept from one student to
     * the next: a cashier banks the day's cheques in one account.
     */
    public string $depositLedgerId = '';

    public string $remark = '';

    /**
     * Given up at the counter, with a reason (needs fees.waive). Taken off
     * before the payment, so the amount to pay is what is left.
     */
    public string $waive = '';

    public string $waiveReason = '';

    /**
     * A concession typed at the counter, in rupees, with a reason (needs
     * fees.concession + fees.concession:add). Taken off the fee - never the
     * late fee - before the waiver and the payment, for good; the amount to
     * pay is what is left (owner 2026-10-14: concession works like Waive off).
     */
    public string $concessionAmount = '';

    public string $concessionReason = '';

    public string $payDate = '';

    /** The receipt just issued, so the screen can offer to print it. */
    public ?int $lastReceiptId = null;

    /**
     * The bill lines ticked under the payment form - several months paid at
     * once. The payment goes to these and no others; Collect waits until at
     * least one is ticked (owner, 2026-11-05).
     *
     * @var list<int|string>
     */
    public array $selected = [];

    /** Why a line's fine is being waived - one box, used by whichever line asks. */
    public string $fineReason = '';

    /** The line whose late fee the centred "Waive fine" box is open for (owner, 2026-11-18). */
    public ?int $fineWaiveId = null;

    /**
     * An RTE action waiting on a yes: ['kind' => 'undo', 'id' => demand] for
     * "Undo" on a row, ['kind' => 'bulk'] for "Mark selected as RTE".
     *
     * @var array{kind: string, id?: int}|null
     */
    #[Locked]
    public ?array $rteConfirm = null;

    /**
     * Collect pressed and waiting on a yes: the box shows the amount, the
     * concession and the waiver before anything is saved (owner, 2026-11-05).
     */
    #[Locked]
    public bool $collectConfirm = false;

    /**
     * Collect stopped because the amount clears the fee but not its late fee:
     * the message, shown in a box in the middle of the window (owner, 2026-11-17).
     */
    #[Locked]
    public ?string $fineStop = null;

    /**
     * The student whose "Assign fees" is waiting on a yes - a student on the
     * list with no fees this session (owner, 2026-10-16).
     */
    #[Locked]
    public ?int $assignConfirm = null;

    /**
     * "TC taken" (owner, 2026-11-19): the box asking why the ticked dues are
     * closed, and the box asking why they come back (Undo).
     */
    public bool $tcAsking = false;

    public string $tcReason = '';

    public bool $tcUndoAsking = false;

    public string $tcUndoReason = '';

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->payDate = now()->toDateString();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();

        // A new search is a new student; do not carry the old one's figures.
        if ($this->search === '') {
            $this->clearStudent();
        }
    }

    /**
     * Money that is not cash goes to a bank account: the one this payment
     * mode is set to land in (Accounts settings), until the cashier picks
     * another.
     */
    public function updatedModeCode(): void
    {
        if ($this->modeCode === 'CASH') {
            $this->depositLedgerId = '';

            return;
        }

        if ($this->depositLedgerId !== '' && array_key_exists((int) $this->depositLedgerId, $this->depositAccounts())) {
            return;
        }

        // The mode's bank in the student's own accounts company (multi-company
        // plan §4.3). No bank account yet: the field says where to add one.
        $ledgerId = app(FeeCompanyService::class)->defaultBankFor($this->studentId, $this->modeCode);
        $this->depositLedgerId = $ledgerId !== null ? (string) $ledgerId : '';
    }

    /** A new class brings its own sections; the old one's is always dropped. */
    public function updatedClass(): void
    {
        $this->section = null;
        $this->resetPage();
    }

    public function updatedSection(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        if (! in_array($this->status, self::STATUSES, true)) {
            $this->status = '';
        }

        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'class', 'section', 'status']);
        $this->resetPage();
    }

    /**
     * Details: the side panel open on the student's assigned fees and dues,
     * as a report. The list stays behind it - search, class and section - so
     * closing it lands the cashier where they were.
     */
    public function choose(int $id): void
    {
        $this->studentId = $id;
        $this->panel = 'details';
        $this->reset(['amount', 'instrumentNo', 'bankCode', 'remark', 'lastReceiptId', 'fineStop', 'waive', 'waiveReason', 'concessionAmount', 'concessionReason', 'selected', 'fineReason', 'fineWaiveId']);
        $this->resetValidation();
    }

    /**
     * Collect: the side panel open on taking a payment, nothing ticked and
     * the amount at 0.
     */
    public function collectFor(int $id): void
    {
        abort_unless(auth()->user()?->can('fees.collect'), 403);

        $student = Student::find($id);

        if (! $student) {
            return;
        }

        // Cashier "only my school's students" (multi-company plan §5.6).
        if (! app(FeeCompanyService::class)->mayCollectFor((int) $student->id)) {
            $this->toastError(__('This student’s fees are taken at the other school’s counter.'));

            return;
        }

        $this->studentId = $student->id;
        $this->panel = 'collect';
        $this->reset(['amount', 'instrumentNo', 'bankCode', 'remark', 'lastReceiptId', 'fineStop', 'waive', 'waiveReason', 'concessionAmount', 'concessionReason', 'selected', 'fineReason', 'fineWaiveId']);
        $this->resetValidation();

        // The bank kept from the last student may be another company's.
        $this->updatedModeCode();
    }

    /** Switch the open panel between taking a payment and the dues report. */
    public function showPanel(string $panel): void
    {
        $this->panel = in_array($panel, ['collect', 'details'], true) ? $panel : 'collect';
    }

    /**
     * The ticks before this change - so "Collect fees in order" can tell a
     * tick from an untick. Only for this request.
     *
     * @var list<int>|null
     */
    private ?array $selectedBefore = null;

    public function updatingSelected(): void
    {
        $this->selectedBefore ??= array_map('intval', $this->selected);
    }

    /**
     * With "Collect fees in order" on, ticking a later line ticks every
     * earlier unpaid line, and unticking a line unticks the ones after it
     * (FeeCollectionOrderService::ticks) - the same order the server holds
     * the payment to. The amount is left as typed.
     */
    public function updatedSelected(): void
    {
        $student = $this->student();

        if ($student === null) {
            return;
        }

        $this->selected = array_values(array_unique(array_map('intval', $this->selected)));
        $this->resetValidation('selected');

        $order = app(FeeCollectionOrderService::class);

        // For an RTE student the same ticks also choose what the government
        // pays ("Govt pays (RTE)" at the foot) - any lines, in any order - so
        // they are left as ticked for whoever can mark RTE. Paying is still
        // held to the order on the server.
        $ticksPickRte = $student->is_rte && Gate::allows('fees.rte:edit');

        if ($order->enabled() && ! $ticksPickRte) {
            $this->selected = $order->ticks(
                app(FeeCalculationService::class)->quote($student, $this->payDate)['lines'],
                $this->selectedBefore ?? [],
                $this->selected,
            );
        }

        $this->selectedBefore = null;
        $this->resetValidation('amount');
    }

    /** Tick every month still owed, or none. */
    public function selectAll(bool $on): void
    {
        $student = $this->student();

        if ($student === null) {
            return;
        }

        $this->selected = $on
            ? array_map(fn (array $line) => (int) $line['demand']->id, app(FeeCalculationService::class)->quote($student, $this->payDate)['lines'])
            : [];

        $this->updatedSelected();
    }

    /** "Waive fine" on a row: the reason is asked in a box in the middle of the window. */
    #[Can('fees.waive')]
    public function askWaiveFine(int $demandId): void
    {
        $this->fineWaiveId = $demandId;
        $this->reset('fineReason');
        $this->resetValidation('fineReason');
    }

    /** A receipt's mode was changed (ReceiptModeChange): redraw the receipts list. */
    #[On('receipt-mode-changed')]
    public function receiptModeChanged(): void {}

    public function closeWaiveFine(): void
    {
        $this->fineWaiveId = null;
        $this->reset('fineReason');
        $this->resetValidation('fineReason');
    }

    /**
     * Give up one instalment's late fee, with a reason (needs fees.waive).
     * The fee itself stays owed; the amount goes back to 0 to be typed again.
     */
    #[Can('fees.waive')]
    public function waiveFine(int $demandId): void
    {
        $student = $this->student();
        $demand = $student ? FeeDemand::where('student_id', $student->id)->find($demandId) : null;

        if ($demand === null) {
            return;
        }

        $this->validate(['fineReason' => ['required', 'string', 'max:200']], [
            'fineReason.required' => __('Say why the fine is being waived.'),
        ]);

        // Above the counter limit, from anybody but the principal or super
        // admin: sent to the principal, nothing waived yet (owner, 2026-12-07).
        $owing = $this->fineOwing($student, $demand);
        $approvals = app(FeeReliefApprovalService::class);

        if ($owing > 0.004 && $approvals->needsApproval(auth()->user(), $student, $owing)) {
            try {
                $approvals->request(auth()->user(), $student, FeeReliefRequest::FINE, $owing, $this->fineReason, 0.0, null, [(int) $demand->id], $this->payDate);
            } catch (DomainRefusal $refusal) {
                $this->toastError($refusal->getMessage());

                return;
            }

            $this->reset('fineReason', 'fineWaiveId');
            $this->toastInfo(__(':amount late fee is above the limit, so it is sent to the principal. Nothing is waived until it is approved.', ['amount' => Money::rupees($owing)]));

            return;
        }

        try {
            $waived = app(FeeCollectionService::class)->waiveFine($demand, $this->fineReason, $this->payDate);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->reset('fineReason', 'fineWaiveId');
        $this->dispatch('fine-waived');

        // The figures moved: an amount typed before may no longer be right.
        $this->reset('amount');

        $this->toast(__(':amount late fee waived on :head, instalment :n.', [
            'amount' => Money::rupees($waived),
            'head' => $demand->head?->name,
            'n' => $demand->instalment_seq,
        ]));
    }

    /**
     * "Govt pays (RTE)" on one row of Fees assigned: that instalment of an RTE
     * student moves to the government's claim - rte_transfer, voucher, cap
     * and shortfall as always (RteService, design §5.10, owner 2026-10-06).
     */
    #[Can('fees.rte:edit')]
    public function rteMark(int $demandId): void
    {
        $this->rteMove([$demandId]);
    }

    /** "Mark selected as RTE (govt pays)": asks first, with how many and how much. */
    #[Can('fees.rte:edit')]
    public function askRteBulk(): void
    {
        $this->rteConfirm = $this->selected === [] ? null : ['kind' => 'bulk'];
    }

    /** "Undo" on a row on RTE: asks first. */
    #[Can('fees.rte:edit')]
    public function askRteUndo(int $demandId): void
    {
        $this->rteConfirm = ['kind' => 'undo', 'id' => $demandId];
    }

    public function cancelRte(): void
    {
        $this->rteConfirm = null;
    }

    /** The yes to whichever RTE action was asked. */
    #[Can('fees.rte:edit')]
    public function confirmRte(): void
    {
        $asked = $this->rteConfirm;
        $this->rteConfirm = null;

        if ($asked === null) {
            return;
        }

        if ($asked['kind'] === 'bulk') {
            $this->rteMove(array_map('intval', $this->selected));

            return;
        }

        $student = $this->student();

        if ($student === null || ! isset($asked['id'])) {
            return;
        }

        try {
            $done = app(RteService::class)->removeCoverage($student, [(int) $asked['id']], app(SchoolContext::class)->sessionId());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->reset(['selected', 'amount']);
        $this->toast(__(':amount is the parent’s to pay again.', ['amount' => Money::rupees($done['reversed'] + $done['shortfall_reversed'])]));
    }

    /**
     * For a student no longer RTE: move whatever is still on the claim back to
     * the parent.
     */
    #[Can('fees.rte:edit')]
    public function saveRteCovers(): void
    {
        $student = $this->student();

        if ($student === null) {
            return;
        }

        try {
            $done = app(RteService::class)->sync($student, app(SchoolContext::class)->sessionId());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->reset(['selected', 'amount']);
        $this->toast(__(':back moved back to the parent.', ['back' => Money::rupees($done['reversed'])]));
    }

    /** @param  list<int>  $demandIds */
    private function rteMove(array $demandIds): void
    {
        $student = $this->student();

        if ($student === null || $demandIds === []) {
            return;
        }

        try {
            $result = app(RteService::class)->addCoverage($student, $demandIds, app(SchoolContext::class)->sessionId());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        // The figures moved: the ticks and the amount start again.
        $this->reset(['selected', 'amount']);

        $skipped = count($result['skipped']);

        if ($result['moved'] === 0) {
            $this->toastError(__('Nothing moved to RTE: :why.', ['why' => implode('; ', $result['skipped'])]));

            return;
        }

        $message = trans_choice('{1}1 instalment (:amount) moved to the government claim.|[2,*]:count instalments (:amount) moved to the government claim.', $result['moved'], [
            'count' => $result['moved'],
            'amount' => Money::rupees($result['amount']),
        ]);

        $skipped > 0
            ? $this->toastInfo($message.' '.trans_choice('{1}1 skipped: :why.|[2,*]:count skipped: :why.', $skipped, ['count' => $skipped, 'why' => implode('; ', $result['skipped'])]))
            : $this->toast($message);
    }

    /**
     * "Assign fees" on a student with none: asks first, naming the fee
     * groups their class gets on Fee setup.
     */
    #[Can('fees.setup:add')]
    public function askAssign(int $id): void
    {
        $this->assignConfirm = Student::whereKey($id)->exists() ? $id : null;
    }

    public function cancelAssign(): void
    {
        $this->assignConfirm = null;
    }

    /**
     * The yes to "Assign fees": the student gets the fee groups linked to
     * their class on Fee setup - the same path as a new admission
     * (FeeGroupService::giveClassGroups), so the mid-year rule and each
     * head's "who pays" apply as always. Only adds; with fees given, the
     * Collect panel opens on them.
     */
    #[Can('fees.setup:add')]
    public function confirmAssign(): void
    {
        $id = $this->assignConfirm;
        $this->assignConfirm = null;

        $student = $id ? Student::find($id) : null;
        $session = app(SchoolContext::class)->session();

        if ($student === null || $session === null) {
            return;
        }

        if ($session->isClosed()) {
            $this->toastError(__('The :session session is closed. Its fees no longer change.', ['session' => $session->name]));

            return;
        }

        try {
            $done = DB::transaction(fn () => app(FeeGroupService::class)->giveClassGroups($student, $session));
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        if ($done['added'] === 0) {
            $why = array_map(fn (array $r) => $r['reason'], $done['refused']);

            $this->toastError($why !== []
                ? __('No fees given to :name: :why', ['name' => $student->fullName(), 'why' => implode(' ', $why)])
                : __('No fees given to :name. Their class has no fee group ready on Fee setup.', ['name' => $student->fullName()]));

            return;
        }

        $this->toast(__('Fees assigned to :name.', ['name' => $student->fullName()]));

        if ($done['refused'] !== []) {
            $this->toastInfo(__('Left out: :why', ['why' => implode(' ', array_map(fn (array $r) => $r['reason'], $done['refused']))]));
        }

        if (auth()->user()?->can('fees.collect:add')) {
            $this->collectFor($student->id);
        }
    }

    // ------------------------------------------------------------ TC taken

    /** "TC taken": asks first, with the ticked dues and a reason. */
    #[Can('fees.tc_adjust')]
    public function askTc(): void
    {
        if ($this->selected === []) {
            $this->addError('selected', __('Tick the dues to close first.'));

            return;
        }

        $this->tcReason = __('TC taken without paying the fees');
        $this->tcAsking = true;
    }

    public function closeTc(): void
    {
        $this->tcAsking = false;
        $this->tcReason = '';
    }

    #[Can('fees.tc_adjust')]
    public function confirmTc(): void
    {
        $student = $this->student();

        if ($student === null) {
            return;
        }

        try {
            $done = app(FeeTcAdjustmentService::class)->adjust($student, array_map('intval', $this->selected), $this->tcReason, (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->closeTc();
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->closeTc();
        $this->reset(['selected', 'amount']);
        $this->toast(__(':amount of dues closed on TC. Fees after TC: :after.', [
            'amount' => Money::rupees($done->adjustedTotal()),
            'after' => Money::rupees((float) $done->after_tc_amount),
        ]));
    }

    #[Can('fees.tc_adjust')]
    public function askUndoTc(): void
    {
        $this->tcUndoReason = '';
        $this->tcUndoAsking = true;
    }

    public function closeUndoTc(): void
    {
        $this->tcUndoAsking = false;
        $this->tcUndoReason = '';
    }

    #[Can('fees.tc_adjust')]
    public function confirmUndoTc(): void
    {
        $student = $this->student();
        $standing = $student ? app(FeeTcAdjustmentService::class)->standing($student) : null;

        if ($standing === null) {
            $this->closeUndoTc();

            return;
        }

        try {
            app(FeeTcAdjustmentService::class)->undo($standing, $this->tcUndoReason, (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->closeUndoTc();
        $this->toast(__(':amount of dues are owed again.', ['amount' => Money::rupees($standing->adjustedTotal())]));
    }

    /**
     * Of these students, the ones whose dues were closed on TC this session.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function tcTaken(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return FeeTcAdjustment::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->whereIn('student_id', $ids)
            ->standing()
            ->distinct()
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function clearStudent(): void
    {
        $this->studentId = null;
        $this->reset(['tcAsking', 'tcReason', 'tcUndoAsking', 'tcUndoReason']);
        $this->reset(['amount', 'instrumentNo', 'bankCode', 'remark', 'lastReceiptId', 'fineStop', 'waive', 'waiveReason', 'concessionAmount', 'concessionReason', 'selected', 'fineReason', 'fineWaiveId', 'collectConfirm', 'fineStop', 'rteConfirm', 'assignConfirm', 'splitOpen', 'splitFromSeq', 'splitSiblings', 'splitNote', 'undoSplitId', 'undoReason', 'concessionOpen', 'concessionConfirm', 'prevOpen', 'prevCarry', 'prevAmount', 'prevYear', 'prevNote', 'prevSuggestion', 'prevRemoveId', 'prevRemoveReason', 'transportOpen', 'transportMonthly', 'transportMonths', 'transportNote', 'transportRemoveId', 'transportRemoveReason']);
    }

    /**
     * "Collect & issue receipt": checks what is typed, then asks - every time -
     * with the amount, the concession and the waiver. Nothing is saved yet.
     */
    #[Can('fees.collect:add')]
    public function collect(): void
    {
        $this->collectConfirm = $this->paymentIsReady($this->student());
    }

    public function cancelCollect(): void
    {
        $this->collectConfirm = false;
    }

    public function closeFineStop(): void
    {
        $this->fineStop = null;
    }

    /** The yes to the box: only now is anything saved. */
    #[Can('fees.collect:add')]
    public function confirmCollect(): void
    {
        if (! $this->collectConfirm) {
            return;
        }

        $this->collectConfirm = false;
        $this->takePayment($this->student());
    }

    /**
     * Whether Collect can go ahead: a student, at least one line ticked, and
     * figures that pass. Said on the fields when not. Asked again on the yes.
     */
    private function paymentIsReady(?Student $student): bool
    {
        abort_unless(auth()->user()?->can('fees.collect'), 403);

        if ($student === null) {
            $this->toastError(__('Pick a student first.'));

            return false;
        }

        $waiving = $this->waive !== '' && (float) $this->waive > 0;
        $conceding = $this->concessionAmount !== '' && (float) $this->concessionAmount > 0;

        abort_if($waiving && ! auth()->user()?->can('fees.waive'), 403);
        abort_if($conceding && ! (auth()->user()?->can('fees.concession') && auth()->user()->can('fees.concession:add')), 403);

        if ($this->selected === []) {
            $this->addError('selected', __('Tick the months being paid first.'));

            return false;
        }

        $this->validate([
            // Nothing to pay is fine when a concession or a waiver is given;
            // with nothing at all typed, the box says so.
            'amount' => ['nullable', 'numeric', $waiving || $conceding || $this->nothingTyped() ? 'min:0' : 'min:1'],
            'modeCode' => ['required', 'string'],
            'bankCode' => ['nullable', 'string', Rule::in(app(LookupCatalogue::class)->codes('bank'))],
            'depositLedgerId' => ['nullable', Rule::in(array_map('strval', array_keys($this->depositAccounts())))],
            'payDate' => ['required', 'date'],
            'waive' => ['nullable', 'numeric', 'min:0'],
            'waiveReason' => [$waiving ? 'required' : 'nullable', 'string', 'max:200'],
            'concessionAmount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'concessionReason' => [$conceding ? 'required' : 'nullable', 'string', 'max:200'],
        ], [
            'waiveReason.required' => __('Say why this is being waived.'),
            'concessionReason.required' => __('Say why this concession is given.'),
        ], [
            'amount' => __('amount'),
            'modeCode' => __('payment mode'),
            'bankCode' => __('bank'),
            'depositLedgerId' => __('bank account'),
            'payDate' => __('date'),
            'waive' => __('waive off'),
            'waiveReason' => __('reason'),
            'concessionAmount' => __('concession'),
            'concessionReason' => __('reason'),
        ]);

        // A part payment is taken as it is. But the fee is not cleared while
        // its late fee is neither paid nor waived: an amount that covers the
        // fee, short of the fine, is stopped - waive the fine first, or take
        // the full amount with it (owner, 2026-11-17).
        $fined = $this->unwaivedFineOnSelection($student);

        if (! $this->nothingTyped() && $fined > 0.004) {
            $owed = $this->owedOnSelection($student);
            $feeOnly = Money::paise($owed - $fined);
            $given = Money::paise((is_numeric($this->amount) ? max(0.0, (float) $this->amount) : 0.0) + $this->reliefTyped());

            if ($given >= $feeOnly - 0.004 && $given < $owed - 0.004) {
                $this->fineStop = __('A late fee of :fine is still on the ticked fees. Waive the fine first, or collect the full :owed with the late fee. To pay part now, type less than :part.', [
                    'fine' => Money::rupees($fined),
                    'owed' => Money::rupees($owed),
                    'part' => Money::rupees($feeOnly),
                ]);

                return false;
            }
        }

        // Together they cannot give up more than the lines owe - said here,
        // plainly, before either is tried.
        if ($conceding) {
            $owed = $this->owedOnSelection($student);
            $relief = $this->reliefTyped();

            if ($relief > $owed + 0.004) {
                $this->addError('concessionAmount', __('The concession and the waiver come to :relief, but only :owed is owed on these fees. Give no more than that.', [
                    'relief' => Money::rupees($relief),
                    'owed' => Money::rupees($owed),
                ]));

                return false;
            }
        }

        return true;
    }

    /**
     * One way money is taken, whichever panel it starts from: the
     * same rules, the same service, the same receipt.
     */
    private function takePayment(?Student $student): void
    {
        if (! $this->paymentIsReady($student)) {
            return;
        }

        // Asked, and answered yes with all three empty: there is nothing to save.
        if ($this->nothingTyped()) {
            $this->reset(['amount', 'selected']);
            $this->toastInfo(__('Nothing was saved, and no receipt was issued.'));

            return;
        }

        $waiving = (float) $this->waive > 0;
        $conceding = (float) $this->concessionAmount > 0;
        $paying = (float) $this->amount > 0;
        $ticked = array_map('intval', $this->selected);

        // Above the counter limit, from anybody but the principal or super
        // admin: nothing is saved - the payment neither. It goes to the
        // principal instead (owner, 2026-12-07).
        $relief = ($waiving ? (float) $this->waive : 0.0) + ($conceding ? (float) $this->concessionAmount : 0.0);

        if (app(FeeReliefApprovalService::class)->needsApproval(auth()->user(), $student, $relief)) {
            $this->sendForApproval($student, $ticked);

            return;
        }

        try {
            // The concession, the waiver and the payment stand or fall
            // together: a refused concession takes no money either.
            $receipt = DB::transaction(function () use ($student, $waiving, $conceding, $paying, $ticked) {
                if ($conceding) {
                    $this->giveCounterConcession($student, $ticked);
                }

                if ($waiving) {
                    app(FeeCollectionService::class)->waiveOff($student, (float) $this->waive, $this->waiveReason, $this->payDate, $ticked);
                }

                return $paying
                    ? app(FeeCollectionService::class)->collect($student, (float) $this->amount, [
                        'demand_ids' => $ticked,
                        'mode_code' => $this->modeCode,
                        'instrument_no' => $this->instrumentNo ?: null,
                        'bank_code' => $this->bankCode ?: null,
                        'deposit_ledger_id' => $this->modeCode !== 'CASH' && $this->depositLedgerId !== '' ? (int) $this->depositLedgerId : null,
                        'remark' => $this->remark ?: null,
                        'on' => $this->payDate,
                    ])
                    : null;
            });
        } catch (DomainRefusal $refusal) {
            $refusal->field
                ? $this->addError($refusal->field, $refusal->getMessage())
                : $this->toastError($refusal->getMessage());

            return;
        }

        $waived = $waiving ? Money::rupees((float) $this->waive) : null;
        $conceded = $conceding ? Money::rupees((float) $this->concessionAmount) : null;
        $this->reset(['amount', 'instrumentNo', 'bankCode', 'remark', 'fineStop', 'waive', 'waiveReason', 'concessionAmount', 'concessionReason', 'selected']);

        // What was given up, in words: a concession, a waiver, or both.
        $relief = implode(', ', array_filter([
            $conceded ? __(':amount concession', ['amount' => $conceded]) : null,
            $waived ? __(':amount waived', ['amount' => $waived]) : null,
        ]));

        if ($receipt === null) {
            $this->toast(__(':relief. Nothing was left to pay.', ['relief' => $relief]));

            return;
        }

        $this->lastReceiptId = $receipt->id;

        $this->toast($relief !== ''
            ? __('Receipt :no — :amount collected, :relief.', ['no' => $receipt->receipt_no, 'amount' => Money::rupees((float) $receipt->total_amount), 'relief' => $relief])
            : __('Receipt :no — :amount collected.', ['no' => $receipt->receipt_no, 'amount' => Money::rupees((float) $receipt->total_amount)]));
    }

    /**
     * The inline concession, through the counter-concession service - so the
     * limit, the approval, the lines left out and the ledger references are
     * the ones every counter concession has. Its refusals are put on the
     * inline fields.
     *
     * @param  list<int>|null  $ticked
     */
    /**
     * The waive off and the concession typed, kept as one request for the
     * principal. Nothing else is saved; the form is cleared.
     *
     * @param  list<int>  $ticked
     */
    private function sendForApproval(Student $student, array $ticked): void
    {
        $waive = (float) $this->waive > 0 ? (float) $this->waive : 0.0;
        $concession = (float) $this->concessionAmount > 0 ? (float) $this->concessionAmount : 0.0;

        try {
            app(FeeReliefApprovalService::class)->request(
                auth()->user(), $student, FeeReliefRequest::COLLECT,
                $waive, $waive > 0 ? $this->waiveReason : null,
                $concession, $concession > 0 ? $this->concessionReason : null,
                $ticked, $this->payDate,
            );
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->reset(['amount', 'instrumentNo', 'bankCode', 'remark', 'fineStop', 'waive', 'waiveReason', 'concessionAmount', 'concessionReason', 'selected']);
        $this->toastInfo(__(':amount off is above the limit, so it is sent to the principal. Nothing was saved and no receipt was issued. Collect the payment after it is approved.', [
            'amount' => Money::rupees($waive + $concession),
        ]));
    }

    private function giveCounterConcession(Student $student, ?array $ticked): void
    {
        try {
            app(FeeCounterConcessionService::class)->give($student, FeeCounterConcessionService::AMOUNT, (float) $this->concessionAmount, $this->concessionReason, $ticked, null, $this->payDate);
        } catch (DomainRefusal $refusal) {
            throw match ($refusal->field) {
                null => $refusal,
                'adhocReason' => DomainRefusal::forField('concessionReason', $refusal->getMessage()),
                default => DomainRefusal::forField('concessionAmount', $refusal->getMessage()),
            };
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $student = $this->student();

        $sums = app(FeeCalculationService::class);
        $order = app(FeeCollectionOrderService::class);
        $inOrder = $order->enabled();
        $sheet = $student ? $sums->sheet($student, $this->payDate) : null;

        // In order, the lines are listed the way they are taken: previous
        // year first, then instalment by instalment.
        if ($sheet !== null && $inOrder) {
            $sheet['lines'] = $order->sort($sheet['lines']);
        }

        $split = $this->splitView($student);
        $concession = $this->concessionView($student);
        $matches = $this->matches();
        $enrollment = $student?->enrollments()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->with(['schoolClass', 'section'])
            ->first();

        return view('livewire.fees.collect-fees', [
            'matches' => $matches,
            // Students on this page with no fees this session: a tag on the
            // row, and "Assign fees" in place of Collect.
            'unassigned' => $this->unassigned($matches->pluck('id')->all()),
            // Due, not due yet or fully paid - a tag on each row (owner, 2026-11-16).
            'feeStatus' => $this->feeStatus($matches->pluck('id')->all()),
            // Dues closed on TC (owner, 2026-11-19): a "TC taken" tag on the row.
            'tcTaken' => $this->tcTaken($matches->pluck('id')->all()),
            // The open student's TC adjustment, for its line and Undo.
            'tcStanding' => $student ? app(FeeTcAdjustmentService::class)->standing($student) : null,
            'assigning' => $this->assigning(),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'statuses' => [
                'paid' => __('Full payment done'),
                'partly' => __('Some instalments due'),
                'unpaid' => __('Full due (nothing paid)'),
            ],
            'student' => $student,
            // Every fee assigned this session, paid or not: the list under the
            // payment form, and the dues report under Details.
            'sheet' => $sheet,
            // "Collect fees in order" (owner 2026-10-24): a line on the panel says so.
            'inOrder' => $inOrder,
            'enrollment' => $enrollment,
            // The fee chart each student follows (owner, 2026-11-01), when
            // the school has two or more: on each row and on the panel.
            'feeCharts' => app(FeeChartService::class)->chartNames([
                ...$matches->map(fn (Student $s) => $s->enrollments->first())->all(),
                $enrollment,
            ]),
            'quote' => $student ? $sums->quote($student, $this->payDate) : null,
            // Payable (fees + late fee - concession - waive off), the same
            // figure as every fee report (FeeStandingFigures, owner 2026-12-15).
            'payable' => $student ? (app(FeeStandingFigures::class)->charged(app(SchoolContext::class)->sessionId(), [$student->id])[$student->id]['payable'] ?? 0.0) : null,
            // The concession and the waivers, for their own cards.
            'relief' => $student ? $sums->reliefSummary($student, $this->payDate) : null,
            // What the government pays for an RTE student (design §5.10).
            'rte' => $student ? app(RteService::class)->summary($student, $this->payDate) : null,
            'history' => $history = $student
                ? FeeReceipt::where('student_id', $student->id)->latest('id')->limit(8)->with(['mode', 'depositAccount', 'lines.demand'])->get()
                : collect(),
            // What each receipt paid, line by line, as the printed receipt names it.
            'paidFor' => $this->paidFor($history),
            'modes' => app(LookupCatalogue::class)->options('payment_mode'),
            'banks' => app(LookupCatalogue::class)->options('bank'),
            'depositAccounts' => $this->modeCode !== 'CASH' ? $this->depositAccounts() : [],
            // The student's school (accounts company) - a chip, only with two or more.
            'companyChip' => $student ? app(FeeCompanyService::class)->chipFor((int) $student->id) : null,
            'lastReceipt' => $this->lastReceiptId ? FeeReceipt::with('lines')->find($this->lastReceiptId) : null,
            // Waive off waiting for the principal for this student (owner, 2026-12-07).
            'reliefWaiting' => $student
                ? FeeReliefRequest::query()->where('student_id', $student->id)->where('academic_session_id', app(SchoolContext::class)->sessionId())->pending()->get()
                : collect(),
            // The confirm box says when what is typed goes to the principal.
            'reliefNeedsApproval' => $student && $this->collectConfirm
                && app(FeeReliefApprovalService::class)->needsApproval(auth()->user(), $student, max(0.0, (float) $this->waive) + max(0.0, (float) $this->concessionAmount)),
            'fineNeedsApproval' => $student && $this->fineWaiveId !== null
                && ($fd = FeeDemand::where('student_id', $student->id)->find($this->fineWaiveId)) !== null
                && app(FeeReliefApprovalService::class)->needsApproval(auth()->user(), $student, $this->fineOwing($student, $fd)),
            // Shown quietly on the screen: these figures follow rules that are
            // proposed, not yet signed (M08-01).
            'unsigned' => FeeRules::unsigned(),
            // Pay monthly instead of quarterly, and putting it back.
            'split' => $split,
            // A concession given at the counter (owner 2026-10-14).
            'concession' => $concession,
            // What is left to pay on the ticks, shown beside the amount - never filled in.
            'leftToPay' => $student && $this->selected !== [] ? $this->leftToPay($student) : null,
            // Fees left unpaid from an earlier year (owner 2026-10-24).
            'previous' => $this->previousDuesView($student),
            // A transport fee given to this one student (owner 2026-11-16).
            'transport' => $this->transportView($student),
            // "Show me how": the page's walk-through, and one for each view
            // of the side panel.
            'guide' => $this->guideSteps(),
            'drawerGuides' => $student ? [
                'collect' => $this->takePaymentGuide($concession['can'], $split['can'], $inOrder),
                'details' => $this->detailsGuide(),
            ] : null,
        ]);
    }

    /**
     * The page's walk-through: finding the student and opening them. Each
     * balloon names a real thing on the page (`data-guide`); one that is not
     * on screen - the list when nobody matches - is skipped. Without the
     * Collect ability the counter is a look-up, and the guide says so.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $canCollect = Gate::allows('fees.collect:add');

        return array_values(array_filter([
            [
                'target' => '[data-guide="find-student"]',
                'title' => __('Find the student'),
                'body' => __('Type the student\'s name, admission number or a parent\'s mobile number. The list below changes as you type.'),
            ],
            [
                'target' => '[data-guide="class-section"]',
                'title' => __('Class and Section'),
                'body' => __('Pick a class to see only its students. Then pick a section to see only that section. Press Clear to see everybody again.'),
            ],
            [
                'target' => '[data-guide="student-list"]',
                'title' => __('The list of students'),
                'body' => __('25 students show on one page. Use the page numbers at the bottom to see more.'),
            ],
            [
                'target' => '[data-guide="open-details"]',
                'title' => __('Details'),
                'body' => __('Press a student\'s name to see their fees, what is paid and what is still owed. Nothing is changed.'),
            ],
            $canCollect ? [
                'target' => '[data-guide="open-collect"]',
                'title' => __('Collect'),
                'body' => __('Press Collect to take a payment. A panel opens where you tick the months and type the amount.'),
            ] : null,
            [
                'title' => __('The side panel'),
                'body' => $canCollect
                    ? __('The student opens in a panel on the right. It has its own Show me how button. Press the X to close it and come back to the list.')
                    : __('The student opens in a panel on the right. It has its own Show me how button. You can see the fees there, but you cannot take a payment.'),
            ],
        ]));
    }

    /**
     * The side panel on Collect: ticking months, the amount, how it is paid,
     * and the receipt. Steps about relief the role cannot give (concession,
     * waive off) or a split it cannot make are left out; a field only some
     * modes show - Paid into, the reference - is skipped when it is not there.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function takePaymentGuide(bool $canConcede, bool $canSplit, bool $inOrder = false): array
    {
        return array_values(array_filter([
            [
                'target' => '[data-guide="tick-months"]',
                'title' => __('Tick the months'),
                // The guide stays at ten steps: fees from an earlier year and
                // the order fees are taken in are said here, beside the list.
                'body' => __('Tick the months the parent is paying for now. Collect stays off until at least one is ticked.')
                    .($inOrder ? ' '.__('Fees are taken in order: previous year first, then instalment by instalment. Ticking a month ticks the unpaid months before it.') : '')
                    .(Gate::allows('fees.previous_dues') ? ' '.__('Fees left unpaid from an earlier year are added with Previous year fees, just above this list.') : ''),
            ],
            [
                'target' => '[data-guide="pay-amount"]',
                'title' => __('Amount to pay'),
                'body' => __('This is the amount you take. It starts at 0: type what the parent is paying.'),
            ],
            $canConcede ? [
                'target' => '[data-guide="concession"]',
                'title' => __('Concession'),
                'body' => __('To give a concession, type the amount in rupees and the reason. It comes off the fee before the payment.'),
            ] : null,
            Gate::allows('fees.waive') ? [
                'target' => '[data-guide="waive-off"]',
                'title' => __('Waive off'),
                'body' => __('To let go of some money, type the amount and the reason. It comes off before the payment. The reason is kept on the student\'s record.'),
            ] : null,
            [
                'target' => '[data-guide="pay-mode"]',
                'title' => __('Mode'),
                'body' => __('Pick how the parent is paying: cash, cheque, UPI and so on. Check the date too.'),
            ],
            [
                'target' => '[data-guide="paid-into"]',
                'title' => __('Paid into'),
                'body' => __('For any mode that is not cash, pick the school bank account the money goes into.'),
            ],
            [
                'target' => '[data-guide="reference"]',
                'title' => __('Reference number'),
                'body' => __('Type the cheque, DD, UPI or transaction number. For a cheque or DD, also pick the bank it is from.'),
            ],
            $canSplit ? [
                'target' => '[data-guide="pay-monthly"]',
                'title' => __('Pay monthly'),
                'body' => __('If a parent cannot pay a whole quarter at once, press Pay monthly. The quarter becomes smaller monthly bills.'),
            ] : null,
            [
                'target' => '[data-guide="collect-button"]',
                'title' => __('Collect & issue receipt'),
                'body' => __('Check everything, then press this. A box shows the amount, the concession and the waive off. Say yes there, and the money is saved and a receipt number is given.'),
            ],
            [
                'target' => '[data-guide="print-receipt"]',
                'title' => __('Print the receipt'),
                'body' => __('The new receipt shows here. Press Print receipt and give it to the parent.'),
            ],
        ]));
    }

    /**
     * The side panel on Details: the figures, the fees assigned line by line,
     * and the receipts. Read only - nothing on it changes what is owed.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function detailsGuide(): array
    {
        return array_values(array_filter([
            [
                'target' => '[data-guide="fee-figures"]',
                'title' => __('The figures'),
                'body' => __('Assigned is the full fee. Concession and Waived off are taken away. Paid is what the parent has paid. Outstanding is what is still owed.'),
            ],
            [
                'target' => '[data-guide="concessions-line"]',
                'title' => __('Concessions this session'),
                'body' => __('The concessions this student gets this year, and whether each one is in force.'),
            ],
            [
                'target' => '[data-guide="dues"]',
                'title' => __('Assigned fees and dues'),
                'body' => __('Every fee, one line for each instalment: the amount, the concession, the late fee, what is paid and what is left.'),
            ],
            [
                'target' => '[data-guide="receipts"]',
                'title' => __('Receipts'),
                'body' => __('The last receipts of this student. Press Print to print one again.'),
            ],
            Gate::allows('fees.collect:add') ? [
                'target' => '[data-guide="panel-tabs"]',
                'title' => __('Take a payment'),
                'body' => __('Press Collect here to take money from this student.'),
            ] : null,
            [
                'target' => '[data-guide="full-record"]',
                'title' => __('Full record'),
                'body' => __('Press Full record to open the student\'s fee statement, with every entry and every receipt.'),
            ],
        ]));
    }

    protected function splitStudent(): ?Student
    {
        return $this->student();
    }

    protected function concessionStudent(): ?Student
    {
        return $this->student();
    }

    /** @return list<int> */
    protected function concessionTicked(): array
    {
        return array_values(array_unique(array_map('intval', $this->selected)));
    }

    protected function concessionDate(): string
    {
        return $this->payDate !== '' ? $this->payDate : now()->toDateString();
    }

    /**
     * A concession was given: what is owed moved. The ticks stay (they are
     * still the months being paid); the amount goes back to 0 to be typed again.
     */
    protected function afterConcessionGiven(): void
    {
        $student = $this->student();

        if ($student === null || $this->panel !== 'collect' || ! auth()->user()?->can('fees.collect:add')) {
            return;
        }

        // A month the concession cleared is no longer owed, so not ticked.
        $open = array_map(fn (array $line) => (int) $line['demand']->id, app(FeeCalculationService::class)->quote($student, $this->payDate)['lines']);
        $this->selected = array_values(array_intersect(array_map('intval', $this->selected), $open));

        $this->reset('amount');
    }

    protected function previousDuesStudent(): ?Student
    {
        return $this->student();
    }

    /**
     * A previous-year line was added or taken off: what is owed moved. The
     * ticks go (a removed line cannot stay ticked), and the amount with them.
     */
    protected function afterPreviousDuesChange(): void
    {
        $this->reset(['selected', 'amount']);
    }

    protected function transportStudent(): ?Student
    {
        return $this->student();
    }

    /** A transport fee was given or taken off: what is owed moved. */
    protected function afterTransportChange(): void
    {
        $this->reset(['selected', 'amount']);
    }

    /** The months replaced the quarter: the ticks and the amount start again. */
    protected function afterSplitChange(): void
    {
        $this->reset(['selected', 'amount']);
    }

    // -------------------------------------------------------------- internal

    private function student(): ?Student
    {
        return $this->studentId ? Student::find($this->studentId) : null;
    }

    /** Amount, concession and waiver all blank or 0. A bad figure is not nothing: validation says so. */
    private function nothingTyped(): bool
    {
        foreach ([$this->amount, $this->concessionAmount, $this->waive] as $typed) {
            if (trim($typed) !== '' && (! is_numeric($typed) || (float) $typed != 0.0)) {
                return false;
            }
        }

        return true;
    }

    /** What the ticked months (or everything) owe, less the concession and the waiver typed. */
    private function leftToPay(Student $student): float
    {
        return max(0.0, Money::paise($this->owedOnSelection($student) - $this->reliefTyped()));
    }

    /** The concession and the waiver typed, together; a blank or bad figure counts as none. */
    private function reliefTyped(): float
    {
        $figure = fn (string $typed): float => is_numeric($typed) ? max(0.0, (float) $typed) : 0.0;

        return Money::paise($figure($this->concessionAmount) + $figure($this->waive));
    }

    /**
     * The late fee on the ticked lines that is neither paid nor waived yet -
     * the same figure that shows the "Waive fine" link on a row.
     */
    /** The late fee still owed on one instalment, as the row shows it. */
    private function fineOwing(Student $student, FeeDemand $demand): float
    {
        $line = collect(app(FeeCalculationService::class)->quote($student, $this->payDate)['lines'])
            ->first(fn (array $l) => (int) $l['demand']->id === (int) $demand->id);

        return $line === null ? 0.0 : (float) ($line['fine_owing'] ?? 0);
    }

    private function unwaivedFineOnSelection(Student $student): float
    {
        $chosen = array_map('intval', $this->selected);

        return Money::paise(array_sum(array_map(
            fn (array $line) => in_array((int) $line['demand']->id, $chosen, true)
                ? (float) $line['fine_owing']
                : 0.0,
            app(FeeCalculationService::class)->quote($student, $this->payDate)['lines'],
        )));
    }

    /** What the ticked months owe today - or everything, with none ticked. */
    private function owedOnSelection(Student $student): float
    {
        $quote = app(FeeCalculationService::class)->quote($student, $this->payDate);

        if ($this->selected === []) {
            return $quote['total'];
        }

        $chosen = array_map('intval', $this->selected);

        return Money::paise(array_sum(array_map(
            fn (array $line) => in_array((int) $line['demand']->id, $chosen, true) ? $line['balance'] : 0.0,
            $quote['lines'],
        )));
    }

    /**
     * Students matching what has been typed.
     *
     * Name, admission number or a mobile number - the three things a parent at
     * the counter can actually produce. The mobile is looked for on the
     * guardians as well as on the student's emergency contact, because the
     * number a parent quotes is usually their own.
     *
     * Paged at 25 on the server, so a big school never loads at once.
     */
    private function matches()
    {
        // One letter is not a search yet; until two are typed the list is the
        // whole school (or the chosen class), a page at a time.
        $typed = mb_strlen(trim($this->search)) >= 2;

        $term = '%'.trim($this->search).'%';
        $sessionId = app(SchoolContext::class)->sessionId();

        return Student::query()
            ->when($typed, fn ($query) => $query->where(fn ($q) => $q->where('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term)
                ->orWhere('admission_no', 'like', $term)
                ->orWhere('emergency_mobile', 'like', $term)
                ->orWhereHas('guardians', fn ($g) => $g->where('mobile', 'like', $term))))
            // Active students only, searched or not (owner, 2026-11-23): on the
            // roll this session. LWTC students are collected on their own list;
            // students who left are not on this one.
            ->whereHas('enrollments', fn ($e) => $e
                ->where('academic_session_id', $sessionId)
                ->where('status', 'ACTIVE')
                ->when($this->class, fn ($e) => $e->where('school_class_id', $this->class))
                ->when($this->class && $this->section, fn ($e) => $e->where('section_id', $this->section)))
            ->when(in_array($this->status, self::STATUSES, true), fn ($query) => $query->whereIn('students.id', $this->studentsByStatus($this->status, $sessionId)))
            // Cashier "only my school's students" (multi-company plan §5.6).
            ->when(($cashier = app(FeeCompanyService::class)->cashierCompanyIds()) !== null, fn ($query) => app(FeeCompanyService::class)->constrainStudents($query, 'students.id', $cashier ?? []))
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])
            // Father's name and mobile on every row, else the mother's (owner, 2026-11-23).
            ->with(['father.relationshipLookup', 'mother.relationshipLookup'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id')
            ->paginate(25);
    }

    /**
     * The students this session whose fees stand so (owner 2026-11-16), as a
     * sub-query: over every live bill line this session (not cancelled, not a
     * quarter replaced by its months), what is still owed and what has been
     * paid - a payment a cancelled receipt took back does not count.
     *
     *   paid    has bills, owes nothing
     *   partly  paid something, still owes
     *   unpaid  owes, nothing paid yet
     */
    private function studentsByStatus(string $status, ?int $sessionId): Builder
    {
        $entries = DB::table('fee_ledger_entries as e')
            ->whereNotNull('e.fee_demand_id')
            ->groupBy('e.fee_demand_id')
            ->select([
                'e.fee_demand_id',
                DB::raw('SUM(e.amount) as balance'),
                DB::raw("SUM(CASE WHEN e.type = '".FeeLedgerEntry::PAYMENT."' AND NOT EXISTS (SELECT 1 FROM fee_ledger_entries r WHERE r.reversal_of_id = e.id) THEN -e.amount ELSE 0 END) as paid"),
            ]);

        $owed = 'SUM(CASE WHEN COALESCE(b.balance, 0) > 0.004 THEN b.balance ELSE 0 END)';
        $paid = 'SUM(COALESCE(b.paid, 0))';

        return DB::table('fee_demands as d')
            ->leftJoinSub($entries, 'b', 'b.fee_demand_id', '=', 'd.id')
            ->where('d.academic_session_id', $sessionId)
            ->whereNotIn('d.status', [FeeDemand::CANCELLED, FeeDemand::SPLIT])
            ->groupBy('d.student_id')
            ->select('d.student_id')
            ->when($status === 'paid', fn ($q) => $q->havingRaw("{$owed} <= 0.004"))
            ->when($status === 'partly', fn ($q) => $q->havingRaw("{$owed} > 0.004 AND {$paid} > 0.004"))
            ->when($status === 'unpaid', fn ($q) => $q->havingRaw("{$owed} > 0.004 AND {$paid} <= 0.004"));
    }

    /**
     * Of these students, the ones with no live fee assignment this session -
     * one query for the page.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function unassigned(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $holders = FeeAssignment::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->whereIn('student_id', $ids)
            ->active()
            ->distinct()
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_diff(array_map('intval', $ids), $holders));
    }

    /**
     * Where each student on the page stands this session, read from the fee
     * ledger the way Fee dues reads it - one query for the page:
     * 'due' (an instalment's date has passed and it still owes), 'upcoming'
     * (owes, but nothing has fallen due yet) or 'paid' (bills this session,
     * none still owing). A student with no bills at all is left out.
     *
     * @param  list<int>  $ids
     * @return array<int, array{state: string, amount: float, count: int, next: ?Carbon}>
     */
    private function feeStatus(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $today = now()->toDateString();

        $balances = DB::table('fee_ledger_entries')
            ->select('fee_demand_id', DB::raw('SUM(amount) as balance'))
            ->whereNotNull('fee_demand_id')
            ->groupBy('fee_demand_id');

        $rows = DB::table('fee_demands as d')
            ->leftJoinSub($balances, 'b', 'b.fee_demand_id', '=', 'd.id')
            ->where('d.academic_session_id', app(SchoolContext::class)->sessionId())
            ->whereIn('d.student_id', $ids)
            ->whereNotIn('d.status', [FeeDemand::CANCELLED, FeeDemand::SPLIT])
            ->groupBy('d.student_id')
            ->select([
                'd.student_id',
                DB::raw("SUM(CASE WHEN d.status = 'OPEN' AND b.balance > 0.004 AND d.due_date <= '{$today}' THEN b.balance ELSE 0 END) as due_amount"),
                DB::raw("SUM(CASE WHEN d.status = 'OPEN' AND b.balance > 0.004 AND d.due_date <= '{$today}' THEN 1 ELSE 0 END) as due_count"),
                DB::raw("SUM(CASE WHEN d.status = 'OPEN' AND b.balance > 0.004 THEN b.balance ELSE 0 END) as owed"),
                DB::raw("MIN(CASE WHEN d.status = 'OPEN' AND b.balance > 0.004 AND d.due_date > '{$today}' THEN d.due_date END) as next_due"),
            ])
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $state = (float) $row->due_amount > 0.004 ? 'due' : ((float) $row->owed > 0.004 ? 'upcoming' : 'paid');

            $out[(int) $row->student_id] = [
                'state' => $state,
                'amount' => Money::paise((float) ($state === 'due' ? $row->due_amount : $row->owed)),
                'count' => (int) $row->due_count,
                'next' => $row->next_due ? Carbon::parse($row->next_due) : null,
            ];
        }

        return $out;
    }

    /**
     * What the "Assign fees" confirm names: the student, their class and the
     * fee groups linked to it on Fee setup.
     *
     * @return array{name: string, class: ?string, groups: list<string>}|null
     */
    private function assigning(): ?array
    {
        $student = $this->assignConfirm ? Student::find($this->assignConfirm) : null;

        if ($student === null) {
            return null;
        }

        $enrollment = $student->enrollments()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->where('status', 'ACTIVE')
            ->with(['schoolClass', 'section'])
            ->first();

        $groups = $enrollment?->school_class_id
            ? FeeGroup::query()
                ->active()
                ->whereHas('classes', fn ($q) => $q->where('school_classes.id', $enrollment->school_class_id))
                ->orderBy('sort_order')
                ->orderBy('name')
                ->pluck('name')
                ->all()
            : [];

        return [
            'name' => $student->fullName(),
            'class' => $enrollment?->schoolClass ? $enrollment->classLabel() : null,
            'groups' => $groups,
        ];
    }

    /**
     * What each receipt paid, line by line - named the way the printed
     * receipt names it (the head and instalment copied onto the line, a month
     * of a split quarter by its month), a previous year line by its year.
     *
     * @param  iterable<FeeReceipt>  $receipts  with lines.demand loaded
     * @return array<int, list<array{what: string, amount: float, fine: float}>> receipt id => lines
     */
    private function paidFor(iterable $receipts): array
    {
        $demandIds = [];

        foreach ($receipts as $receipt) {
            foreach ($receipt->lines as $line) {
                $demandIds[] = (int) $line->fee_demand_id;
            }
        }

        $years = FeePreviousYearDue::query()->whereIn('fee_demand_id', array_filter($demandIds))->pluck('for_year', 'fee_demand_id');
        $out = [];

        foreach ($receipts as $receipt) {
            $out[$receipt->id] = $receipt->lines->map(function ($line) use ($years) {
                $what = match (true) {
                    isset($years[$line->fee_demand_id]) => PreviousYearDuesService::label((string) $years[$line->fee_demand_id]),
                    (bool) $line->demand?->isSplitPart(), (bool) $line->demand?->isOneTimeFee() => $line->head_name.' — '.$line->demand->instalmentLabel(),
                    (bool) $line->instalment_seq => $line->head_name.' — '.__('Instalment :n', ['n' => $line->instalment_seq]),
                    default => (string) $line->head_name,
                };

                return ['what' => $what, 'amount' => (float) $line->principal_amount, 'fine' => (float) $line->fine_amount];
            })->values()->all();
        }

        return $out;
    }

    /**
     * The school's bank accounts in use, each with its bank and its full
     * account number, so the cashier sees exactly where the money goes -
     * "School Fees A/c · State Bank of India · A/c 30123456789".
     *
     * @return array<int, string>
     */
    private function depositAccounts(): array
    {
        // Only the open student's accounts company's (multi-company plan §4.3).
        return app(FeeCompanyService::class)->bankAccountsFor($this->studentId);
    }
}
