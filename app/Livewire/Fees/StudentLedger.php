<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Fees\Concerns\SplitsInstalments;
use App\Models\FeeDemand;
use App\Models\FeeReceipt;
use App\Models\FeeRefund;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeEntryRemovalService;
use App\Services\FeeLedgerService;
use App\Services\FeeReceiptGroupsService;
use App\Services\FeeRefundService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * One student's fee record, and the four ways to change it (M08-26).
 *
 * The collect screen takes money and nothing else. Everything that reduces
 * what a student owes without money arriving lives here, and each one is its
 * own named action with its own ability and a mandatory reason:
 *
 *   **Waive**      a fine given up, case by case, after it fell due
 *   **Adjust**     a correction that is neither a concession nor a waiver
 *   **Write off**  every open balance given up at once - the principal's
 *   **Refund**     money handed back; the student owes it again
 *
 * And on the receipts: tick paid instalments and **Refund instalments** -
 * the fee handed back, part of it kept if the school says so, the
 * instalments closed (FeeRefundService, owner 2026-11-19).
 *
 * That is the whole answer to the legacy system's *Less* box, which did all
 * four invisibly and recorded none of them. Nothing here deletes anything: a
 * waiver is an entry, a write-off is a set of entries, and both can be
 * reversed with the original left standing.
 */
class StudentLedger extends Component
{
    use InteractsWithToasts, SplitsInstalments;

    public Student $student;

    /** Which action is open: waive · adjust · writeoff · refund · cancel. */
    #[Url]
    public string $doing = '';

    /** The bill line or receipt the open action is about. */
    public ?int $targetId = null;

    public string $amount = '';

    public string $reason = '';

    /** @var list<int|string> the receipt's fees ticked to delete */
    public array $deleteParts = [];

    /** Instalments ticked on the receipts for a refund (demand ids). */
    public array $refundPick = [];

    /** The refund drawer is open; then its confirm box. */
    public bool $refunding = false;

    public bool $refundConfirming = false;

    public string $refundOn = '';

    public string $refundMode = '';

    public string $refundBank = '';

    public string $refundReference = '';

    public string $refundReason = '';

    /** none, percent or amount */
    public string $deductType = FeeRefund::DEDUCT_NONE;

    public string $deductValue = '';

    public function mount(Student $student): void
    {
        abort_unless(auth()->check(), 403);

        $this->student = $student;

        // "Balance" (the ledger, advance netted) sits beside "Outstanding now"
        // (the counter's quote): bring the ledger up to the rules first so the
        // two agree, as every other page reads the same ledger (owner,
        // 2026-11-24). It posts only a gap, so a second open moves nothing;
        // the student row is locked so two people opening at once take turns.
        // A closed session is left as it was closed.
        $this->bringLedgerUpToDate();

        // From the address alone (a reload, a shared link) an action on one
        // row - which bill line, which receipt - has no row: it stays shut.
        // The old whole-amount Refund is gone from this page (owner,
        // 2026-11-19): refunds are instalment by instalment, on the receipts.
        if (! in_array($this->doing, ['', 'writeoff'], true)) {
            $this->doing = '';
        }
    }

    /**
     * Post what the rules say is due now (concessions, late fee) for this
     * student, so the ledger every other page reads matches the counter.
     */
    private function bringLedgerUpToDate(): void
    {
        $session = app(SchoolContext::class)->session();

        if ($session === null || $session->isClosed()) {
            return;
        }

        DB::transaction(function () use ($session) {
            Student::query()->whereKey($this->student->id)->lockForUpdate()->first();
            app(FeeCalculationService::class)->refresh($this->student, now(), (int) $session->id);
        });
    }

    public function start(string $action, ?int $targetId = null): void
    {
        $this->doing = $action;
        $this->targetId = $targetId;
        $this->reset(['amount', 'reason']);
        $this->resetValidation();

        // A waiver defaults to the whole fine; nobody wants to retype it.
        if ($action === 'waive' && $targetId) {
            $demand = FeeDemand::find($targetId);
            $this->amount = (string) app(FeeCalculationService::class)->postedFine($demand);
        }
    }

    /** Delete on a receipt's row: the fee of that row is ticked, the others can be. */
    public function startDelete(int $receiptId, ?int $lineId = null): void
    {
        $this->start('delete', $receiptId);

        $parts = array_keys($this->deletingParts());
        $this->deleteParts = count($parts) === 1 ? [(string) $parts[0]] : ($lineId !== null && in_array($lineId, $parts, true) ? [(string) $lineId] : []);
    }

    /** @return array<int, array{label: string, amount: float}> */
    private function deletingParts(): array
    {
        $receipt = $this->doing === 'delete' && $this->targetId
            ? FeeReceipt::query()->where('student_id', $this->student->id)->find($this->targetId)
            : null;

        return $receipt ? app(FeeEntryRemovalService::class)->parts($receipt) : [];
    }

    public function cancelAction(): void
    {
        $this->doing = '';
        $this->targetId = null;
        $this->reset(['amount', 'reason']);
        $this->resetValidation();
    }

    public function confirm(): void
    {
        $rules = ['reason' => ['required', 'string', 'min:3', 'max:200']];

        if (in_array($this->doing, ['waive', 'adjust', 'refund'], true)) {
            $rules['amount'] = ['required', 'numeric', $this->doing === 'adjust' ? 'not_in:0' : 'min:0.01'];
        }

        $this->validate($rules, attributes: ['reason' => __('reason'), 'amount' => __('amount')]);

        try {
            match ($this->doing) {
                'waive' => $this->doWaive(),
                'adjust' => $this->doAdjust(),
                'writeoff' => $this->doWriteOff(),
                'refund' => $this->doRefund(),
                'cancel' => $this->doCancelReceipt(),
                'delete' => $this->doDeleteReceipt(),
                'cancel-refund' => $this->doCancelRefund(),
                default => throw new DomainRefusal(__('Nothing to confirm.')),
            };

            // A waiver, adjustment or write-off can clear a line: its late fee
            // follows now, not at night (owner, 2026-11-24).
            $this->bringLedgerUpToDate();
            $this->cancelAction();
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    // ------------------------------------------------------ instalment refund

    /** Open the refund drawer for the ticked instalments. */
    public function openRefund(): void
    {
        abort_unless(auth()->user()?->can('fees.refund.instalment'), 403);

        $rows = $this->pickedRows();

        if ($rows === []) {
            $this->toastError(__('Tick the instalments to refund.'));

            return;
        }

        $this->reset(['refundReference', 'refundReason', 'deductValue', 'refundConfirming']);
        $this->resetValidation();
        $this->deductType = FeeRefund::DEDUCT_NONE;
        $this->refundOn = today()->toDateString();

        // The money goes back the way it came: the mode and bank account of
        // the instalment's latest receipt (owner, 2026-11-19).
        $first = reset($rows);
        $this->refundMode = (string) ($first['mode_code'] ?? 'CASH');
        $this->refundBank = $first['deposit_ledger_id'] !== null ? (string) $first['deposit_ledger_id'] : '';
        $this->refunding = true;
    }

    public function closeRefund(): void
    {
        $this->refunding = false;
        $this->refundConfirming = false;
        $this->resetValidation();
    }

    /** Check the form, then ask before any money goes out. */
    public function askRefund(): void
    {
        abort_unless(auth()->user()?->can('fees.refund.instalment'), 403);

        $this->resetValidation();

        if (mb_strlen(trim($this->refundReason)) < 3) {
            $this->addError('refundReason', __('Say why this money is being refunded.'));

            return;
        }

        try {
            $this->preview();
        } catch (DomainRefusal $refusal) {
            $this->addError($refusal->field === 'deduction_type' ? 'deductType' : 'deductValue', $refusal->getMessage());

            return;
        }

        $this->refundConfirming = true;
    }

    public function cancelRefundConfirm(): void
    {
        $this->refundConfirming = false;
    }

    public function confirmRefund(): void
    {
        abort_unless(auth()->user()?->can('fees.refund.instalment'), 403);

        try {
            $refund = app(FeeRefundService::class)->refund($this->student, array_map('intval', $this->refundPick), [
                'refunded_on' => $this->refundOn,
                'mode_code' => $this->refundMode,
                'deposit_ledger_id' => $this->refundBank !== '' ? $this->refundBank : null,
                'reference' => $this->refundReference,
                'reason' => $this->refundReason,
                'deduction_type' => $this->deductType,
                'deduction_value' => $this->deductValue,
            ], (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->refundConfirming = false;
            $field = match ($refusal->field) {
                'refunded_on' => 'refundOn',
                'mode_code' => 'refundMode',
                'deposit_ledger_id' => 'refundBank',
                'reason' => 'refundReason',
                'deduction_type' => 'deductType',
                'deduction_value' => 'deductValue',
                default => null,
            };
            $field !== null ? $this->addError($field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->refundPick = [];
        $this->closeRefund();
        $this->toast(__(':amount refunded - :no.', ['amount' => Money::rupees((float) $refund->net_amount), 'no' => $refund->refund_no]));
    }

    /**
     * The ticked instalments that can still be refunded, in the order ticked.
     *
     * @return array<int, array<string, mixed>>
     */
    private function pickedRows(): array
    {
        $open = app(FeeRefundService::class)->refundable($this->student);
        $rows = [];

        foreach ($this->refundPick as $id) {
            if (($open[(int) $id]['can'] ?? false) === true) {
                $rows[(int) $id] = $open[(int) $id];
            }
        }

        return $rows;
    }

    /** @return array{gross: float, deduction: float, net: float, lines: array<int, array{gross: float, deduction: float, net: float}>} */
    private function preview(): array
    {
        $gross = array_map(fn (array $row) => (float) $row['paid'], $this->pickedRows());

        if ($gross === []) {
            throw new DomainRefusal(__('Tick the instalments to refund.'));
        }

        return app(FeeRefundService::class)->work($gross, $this->deductType, $this->deductValue);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $sums = app(FeeCalculationService::class);
        $sessionId = app(SchoolContext::class)->sessionId();
        $quote = $sums->quote($this->student);
        $split = $this->splitView($this->student);

        return view('livewire.fees.student-ledger', [
            'quote' => $quote,
            'statement' => app(FeeLedgerService::class)->statementFor($this->student),
            'deletingParts' => $this->deletingParts(),
            'receipts' => $receipts = FeeReceipt::where('student_id', $this->student->id)
                ->where('academic_session_id', $sessionId)
                ->with(['mode', 'lines.demand'])
                ->latest('id')
                ->get(),
            // By the fee they paid, as on Collect fees (owner, 2026-11-17).
            'receiptGroups' => $groups = app(FeeReceiptGroupsService::class)->groups($receipts),
            // Instalment refunds (owner, 2026-11-19).
            'refundable' => app(FeeRefundService::class)->refundable($this->student),
            'refunds' => app(FeeRefundService::class)->refundsByDemand(array_values(array_filter(array_column($groups, 'demand_id')))),
            'refund' => $this->refunding ? $this->refundView() : null,
            'enrollment' => $this->student->enrollments()
                ->where('academic_session_id', $sessionId)
                ->with(['schoolClass', 'section'])
                ->first(),
            'balance' => app(FeeLedgerService::class)->balanceOf($this->student),
            // So the screen can say what a write-off would need.
            'secondApprovalAbove' => FeeRules::WRITE_OFF_SECOND_APPROVAL_ABOVE,
            // Pay monthly instead of quarterly, and putting it back.
            'split' => $split,
            // "Show me how" for the statement.
            'guide' => $this->guideSteps($quote['total'] > 0, $split['can'] && $split['options'] !== []),
        ]);
    }

    /**
     * The walk-through for the statement, in the order the page is read. Each
     * balloon names a real thing on the page (`data-guide`); one that is not
     * on screen - the receipts before any, the action box before one is open -
     * is skipped. Steps about an action the role may not take (waive, adjust,
     * write off, refund, cancel a receipt) are left out.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $owing, bool $canSplit): array
    {
        $canWaive = Gate::allows('fees.waive');
        $canAdjust = Gate::allows('fees.adjust');

        return array_values(array_filter([
            [
                'target' => '[data-guide="fee-summary"]',
                'title' => __('The summary'),
                'body' => __('Balance is what the student owes in all. Outstanding now is what is due today. Press a figure to see more about it.'),
            ],
            Gate::allows('fees.collect') ? [
                'target' => '[data-guide="collect-button"]',
                'title' => __('Collect fees'),
                'body' => __('Press Collect fees to take a payment from this student. You go to the fee counter.'),
            ] : null,
            [
                'target' => '[data-guide="outstanding"]',
                'title' => __('Outstanding'),
                'body' => __('Every fee that is still owed, one line for each instalment, with its due date, late fee and balance.'),
            ],
            $canWaive || $canAdjust ? [
                'target' => '[data-guide="row-actions"]',
                'title' => $canWaive && $canAdjust ? __('Waive fine and Adjust') : ($canWaive ? __('Waive fine') : __('Adjust')),
                'body' => match (true) {
                    $canWaive && $canAdjust => __('Waive fine lets go of a late fee. Adjust corrects a bill line. Both ask for a reason.'),
                    $canWaive => __('Waive fine lets go of a late fee on this line. It asks for a reason.'),
                    default => __('Adjust corrects a bill line. It asks for a reason.'),
                },
            ] : null,
            $canSplit ? [
                'target' => '[data-guide="pay-monthly"]',
                'title' => __('Pay monthly'),
                'body' => __('If a parent cannot pay a whole quarter at once, press Pay monthly. The quarter becomes smaller monthly bills.'),
            ] : null,
            $owing && Gate::allows('fees.writeoff') ? [
                'target' => '[data-guide="write-off"]',
                'title' => __('Write off'),
                'body' => __('Write off lets go of everything this student still owes. Use it only when the school decides so. It asks for a reason.'),
            ] : null,
            [
                'target' => '[data-guide="action-box"]',
                'title' => __('Give a reason and confirm'),
                'body' => __('Type the amount if it asks, and the reason. Press Confirm to save it. Press Cancel to close the box without saving.'),
            ],
            [
                'target' => '[data-guide="receipts"]',
                'title' => __('Receipts'),
                'body' => Gate::allows('fees.receipt.cancel')
                    ? __('Every receipt this year. Press Print to print one again. Press Cancel on a receipt only if it was made by mistake.')
                    : __('Every receipt this year. Press Print to print one again.'),
            ],
            Gate::allows('fees.refund.instalment') ? [
                'target' => '[data-guide="refund-instalments"]',
                'title' => __('Refund instalments'),
                'body' => __('To give fees back, tick paid instalments under Receipts and press Refund instalments. The school may keep a part.'),
            ] : null,
            [
                'target' => '[data-guide="statement"]',
                'title' => __('Statement'),
                'body' => __('Every entry, oldest first. Nothing is ever removed. A mistake is fixed with a new line, so you can always see what happened.'),
            ],
        ]));
    }

    /**
     * What the refund drawer shows: the ticked instalments, the figures as
     * typed so far (or why they do not add up), the modes and bank accounts.
     *
     * @return array<string, mixed>
     */
    private function refundView(): array
    {
        $service = app(FeeRefundService::class);

        try {
            $sums = $this->preview();
            $problem = null;
        } catch (DomainRefusal $refusal) {
            $sums = null;
            $problem = $refusal->getMessage();
        }

        return [
            'rows' => $this->pickedRows(),
            'sums' => $sums,
            'problem' => $problem,
            'modes' => $service->paymentModes(),
            'banks' => $service->bankAccounts((int) $this->student->id),
        ];
    }

    protected function splitStudent(): ?Student
    {
        return $this->student;
    }

    // -------------------------------------------------------------- actions

    private function doWaive(): void
    {
        abort_unless(auth()->user()?->can('fees.waive'), 403);

        $demand = FeeDemand::findOrFail($this->targetId);

        app(FeeLedgerService::class)->waive($demand, (float) $this->amount, $this->reason);

        $this->toast(__(':amount of fine waived.', ['amount' => Money::rupees((float) $this->amount)]));
    }

    private function doAdjust(): void
    {
        abort_unless(auth()->user()?->can('fees.adjust'), 403);

        $demand = FeeDemand::findOrFail($this->targetId);

        app(FeeLedgerService::class)->adjust($demand, (float) $this->amount, $this->reason);

        $this->toast(__('Adjustment of :amount recorded.', ['amount' => Money::rupees((float) $this->amount)]));
    }

    private function doWriteOff(): void
    {
        abort_unless(auth()->user()?->can('fees.writeoff'), 403);

        $result = app(FeeLedgerService::class)->writeOff($this->student, $this->reason);

        $this->toast(__(':amount written off across :lines bill lines.', [
            'amount' => Money::rupees($result['amount']),
            'lines' => $result['lines'],
        ]));
    }

    private function doRefund(): void
    {
        abort_unless(auth()->user()?->can('fees.refund'), 403);

        app(FeeLedgerService::class)->refund($this->student, (float) $this->amount, $this->reason);

        $this->toast(__(':amount refunded.', ['amount' => Money::rupees((float) $this->amount)]));
    }

    private function doCancelRefund(): void
    {
        abort_unless(auth()->user()?->can('fees.refund.instalment'), 403);

        $refund = FeeRefund::query()->where('student_id', $this->student->id)->findOrFail($this->targetId);

        app(FeeRefundService::class)->cancel($refund, $this->reason, (int) auth()->id());

        $this->toast(__('Refund :no cancelled.', ['no' => $refund->refund_no]));
    }

    private function doDeleteReceipt(): void
    {
        abort_unless(auth()->user()?->can(FeeEntryRemovalService::ABILITY), 403);

        $receipt = FeeReceipt::query()->where('student_id', $this->student->id)->find($this->targetId)
            ?? throw new DomainRefusal(__('That receipt is already deleted.'));

        app(FeeEntryRemovalService::class)->receipt($receipt, $this->reason, auth()->user(), array_map('intval', $this->deleteParts));

        $this->toast(__('Deleted from receipt :no.', ['no' => $receipt->receipt_no]));
    }

    private function doCancelReceipt(): void
    {
        abort_unless(auth()->user()?->can('fees.receipt.cancel'), 403);

        $receipt = FeeReceipt::findOrFail($this->targetId);

        app(FeeCollectionService::class)->cancel($receipt, $this->reason);

        $this->toast(__('Receipt :no cancelled.', ['no' => $receipt->receipt_no]));
    }
}
