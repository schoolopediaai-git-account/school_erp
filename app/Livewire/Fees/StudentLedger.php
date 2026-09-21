<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeDemand;
use App\Models\FeeReceipt;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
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
 * That is the whole answer to the legacy system's *Less* box, which did all
 * four invisibly and recorded none of them. Nothing here deletes anything: a
 * waiver is an entry, a write-off is a set of entries, and both can be
 * reversed with the original left standing.
 */
class StudentLedger extends Component
{
    use InteractsWithToasts;

    public Student $student;

    /** Which action is open: waive · adjust · writeoff · refund · cancel. */
    #[Url]
    public string $doing = '';

    /** The bill line or receipt the open action is about. */
    public ?int $targetId = null;

    public string $amount = '';

    public string $reason = '';

    public function mount(Student $student): void
    {
        abort_unless(auth()->check(), 403);

        $this->student = $student;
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
                default => throw new DomainRefusal(__('Nothing to confirm.')),
            };

            $this->cancelAction();
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $sums = app(FeeCalculationService::class);
        $sessionId = app(SchoolContext::class)->sessionId();

        return view('livewire.fees.student-ledger', [
            'quote' => $sums->quote($this->student),
            'statement' => app(FeeLedgerService::class)->statementFor($this->student),
            'receipts' => FeeReceipt::where('student_id', $this->student->id)
                ->where('academic_session_id', $sessionId)
                ->with('mode')
                ->latest('id')
                ->get(),
            'enrollment' => $this->student->enrollments()
                ->where('academic_session_id', $sessionId)
                ->with(['schoolClass', 'section'])
                ->first(),
            'balance' => app(FeeLedgerService::class)->balanceOf($this->student),
            // So the screen can say what a write-off would need.
            'secondApprovalAbove' => FeeRules::WRITE_OFF_SECOND_APPROVAL_ABOVE,
        ]);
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

    private function doCancelReceipt(): void
    {
        abort_unless(auth()->user()?->can('fees.receipt.cancel'), 403);

        $receipt = FeeReceipt::findOrFail($this->targetId);

        app(FeeCollectionService::class)->cancel($receipt, $this->reason);

        $this->toast(__('Receipt :no cancelled.', ['no' => $receipt->receipt_no]));
    }
}
