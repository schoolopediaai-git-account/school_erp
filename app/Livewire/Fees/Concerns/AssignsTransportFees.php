<?php

namespace App\Livewire\Fees\Concerns;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Models\Student;
use App\Services\TransportFeeService;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

/**
 * "Transport fees" on the Collect fees side panel (owner, 2026-11-16): each
 * student's own transport fee, typed a month at a time - one child's bus
 * costs more than another's - for 12 months unless fewer are typed.
 *
 * The year comes to ONE bill line, the total, on the system head "Transport
 * fees" (owner: "collection list main total hi show karna hai"): it is a
 * one-off line made by FeeOneOffChargeService, the same way previous year
 * fees are, so it shows on Collect fees, Fee dues and the receipt like any
 * other line and can be paid in parts. A receipt on it posts to the head's
 * own income ledger, "Transport fees" under Fee income in Accounts
 * (ChartOfAccountsService::ledgerForFeeHead) - nothing extra is written for
 * Accounts. The monthly figure and the months are kept on the line's charge
 * entry, and shown under the head. One line a year per student; taken off
 * again, with a reason, while nothing is paid on it.
 *
 * The component says whose fees are open (transportStudent()) and refreshes
 * its own figures after (afterTransportChange()).
 */
trait AssignsTransportFees
{
    /** The "Transport fees" drawer is open. */
    public bool $transportOpen = false;

    /** One month's transport fee for this student, in rupees. */
    public string $transportMonthly = '';

    /** How many months it is charged for - 12 for a full year. */
    public string $transportMonths = '12';

    public string $transportNote = '';

    /** The transport line "Remove" is asking about - a bill line id. */
    #[Locked]
    public ?int $transportRemoveId = null;

    public string $transportRemoveReason = '';

    abstract protected function transportStudent(): ?Student;

    abstract protected function afterTransportChange(): void;

    #[Can('fees.transport')]
    public function openTransport(): void
    {
        if ($this->transportStudent() === null) {
            return;
        }

        $this->resetTransport();
        $this->transportOpen = true;
    }

    public function closeTransport(): void
    {
        $this->transportOpen = false;
        $this->resetTransport();
    }

    #[Can('fees.transport')]
    public function saveTransport(): void
    {
        $student = $this->transportStudent();

        if ($student === null) {
            return;
        }

        $this->validate([
            'transportMonthly' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'transportMonths' => ['required', 'integer', 'min:1', 'max:12'],
            'transportNote' => ['nullable', 'string', 'max:120'],
        ], [
            'transportMonthly.required' => __('Type the transport fee for one month.'),
            'transportMonthly.gt' => __('The amount must be more than ₹0.'),
            'transportMonths.min' => __('Type between 1 and 12 months.'),
            'transportMonths.max' => __('Type between 1 and 12 months.'),
        ], [
            'transportMonthly' => __('amount a month'),
            'transportMonths' => __('months'),
            'transportNote' => __('note'),
        ]);

        $monthly = Money::paise((float) $this->transportMonthly);
        $months = (int) $this->transportMonths;
        $total = number_format(Money::paise($monthly * $months), 2, '.', '');

        try {
            app(TransportFeeService::class)->add($student, $total, $this->transportReason($monthly, $months, trim($this->transportNote)));
        } catch (DomainRefusal $refusal) {
            $refusal->field === 'amount'
                ? $this->addError('transportMonthly', $refusal->getMessage())
                : $this->toastError($refusal->getMessage());

            return;
        }

        $this->closeTransport();
        $this->afterTransportChange();
        $this->toast(__(':amount transport fee added. It shows in the fees below as one line.', ['amount' => Money::rupees((float) $total)]));
    }

    /** "Remove" on a transport line: asks first, with a reason. */
    #[Can('fees.transport')]
    public function askRemoveTransport(int $demandId): void
    {
        $line = $this->transportLine($demandId);

        $this->transportRemoveId = $line !== null && $line['paid'] <= 0.004 ? $demandId : null;
        $this->reset('transportRemoveReason');
        $this->resetValidation('transportRemoveReason');
    }

    public function cancelRemoveTransport(): void
    {
        $this->transportRemoveId = null;
        $this->reset('transportRemoveReason');
        $this->resetValidation('transportRemoveReason');
    }

    #[Can('fees.transport')]
    public function confirmRemoveTransport(): void
    {
        $id = $this->transportRemoveId;

        if ($id === null || $this->transportLine($id) === null) {
            $this->cancelRemoveTransport();

            return;
        }

        $this->validate(['transportRemoveReason' => ['required', 'string', 'max:200']], [
            'transportRemoveReason.required' => __('Say why this is being taken off the fees.'),
        ], ['transportRemoveReason' => __('reason')]);

        try {
            app(TransportFeeService::class)->remove($id, trim($this->transportRemoveReason));
        } catch (DomainRefusal $refusal) {
            if ($refusal->field === 'reason') {
                $this->addError('transportRemoveReason', $refusal->getMessage());

                return;
            }

            $this->cancelRemoveTransport();
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->cancelRemoveTransport();
        $this->afterTransportChange();
        $this->toast(__('Transport fee taken off.'));
    }

    /**
     * What the screen needs: whether this person may add or remove, the
     * student's transport line this year keyed by bill line, the total being
     * typed, and the line "Remove" is asking about.
     *
     * @return array{can: bool, canRemove: bool, lines: array<int, array{id: int, amount: float, paid: float, detail: string}>, total: ?float, removing: ?array<string, mixed>}
     */
    protected function transportView(?Student $student): array
    {
        $lines = $student === null ? [] : $this->transportLines($student);

        $total = null;
        if ($this->transportOpen && is_numeric($this->transportMonthly) && (float) $this->transportMonthly > 0
            && ctype_digit($this->transportMonths) && (int) $this->transportMonths >= 1 && (int) $this->transportMonths <= 12) {
            $total = Money::paise(Money::paise((float) $this->transportMonthly) * (int) $this->transportMonths);
        }

        return [
            'can' => $student !== null && Gate::allows('fees.transport'),
            'canRemove' => Gate::allows('fees.transport'),
            'lines' => $lines,
            'total' => $total,
            'removing' => $this->transportRemoveId !== null ? ($lines[$this->transportRemoveId] ?? null) : null,
        ];
    }

    /**
     * The student's live transport lines this session, keyed by bill line.
     *
     * @return array<int, array{id: int, amount: float, paid: float, outstanding: float, detail: string}>
     */
    private function transportLines(Student $student): array
    {
        return app(TransportFeeService::class)->lines($student);
    }

    /** @return array<string, mixed>|null one of the open student's transport lines */
    private function transportLine(int $demandId): ?array
    {
        $student = $this->transportStudent();

        return $student === null ? null : ($this->transportLines($student)[$demandId] ?? null);
    }

    /** "₹800.00 a month × 12 months · Route 3" - shown under the head. */
    private function transportReason(float $monthly, int $months, string $note): string
    {
        $text = trans_choice('{1}:amount a month × 1 month|[2,*]:amount a month × :count months', $months, [
            'amount' => Money::rupees($monthly),
            'count' => $months,
        ]);

        return $note !== '' ? $text.' · '.$note : $text;
    }

    private function resetTransport(): void
    {
        $this->reset(['transportMonthly', 'transportMonths', 'transportNote']);
        $this->resetValidation(['transportMonthly', 'transportMonths', 'transportNote']);
    }
}
