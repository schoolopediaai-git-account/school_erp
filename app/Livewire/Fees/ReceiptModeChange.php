<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\Ledger;
use App\Models\FeeReceipt;
use App\Services\FeeCompanyService;
use App\Services\FeeReceiptModeChangeService;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * "Change mode" on a receipt of Collect fees (owner, 2026-11-20): Online to
 * Cash, one bank account to another, a reference typed wrong. Two steps -
 * the new details with a reason, then a confirm box naming what moves in
 * Accounts. No second person approves it (owner's choice).
 *
 * Its own component so the counter (CollectFees) stays as it is; the
 * counter opens it with the `change-receipt-mode` event and refreshes on
 * `receipt-mode-changed`. Needs fees.receipt.cancel - the same people who
 * may cancel a receipt may correct how it was paid.
 */
class ReceiptModeChange extends Component
{
    use InteractsWithToasts;

    #[Locked]
    public ?int $receiptId = null;

    /** 'form' - the new details; 'confirm' - what will change. */
    public string $step = 'form';

    public string $modeCode = '';

    public string $depositLedgerId = '';

    public string $instrumentNo = '';

    public string $bankCode = '';

    public string $reason = '';

    #[On('change-receipt-mode')]
    public function open(int $id): void
    {
        abort_unless(auth()->user()?->can('fees.receipt.cancel'), 403);

        $receipt = FeeReceipt::query()->find($id);

        if ($receipt === null || $receipt->isCancelled()) {
            return;
        }

        $this->resetValidation();
        $this->receiptId = $receipt->id;
        $this->step = 'form';
        $this->modeCode = (string) ($receipt->mode_code ?? 'CASH');
        $this->depositLedgerId = $receipt->deposit_ledger_id !== null ? (string) $receipt->deposit_ledger_id : '';
        $this->instrumentNo = (string) ($receipt->instrument_no ?? '');
        $this->bankCode = (string) ($receipt->bank_code ?? '');
        $this->reason = '';
    }

    public function close(): void
    {
        $this->reset();
        $this->resetValidation();
    }

    /** A new mode: cash has no account; another mode takes its default bank. */
    public function updatedModeCode(): void
    {
        if ($this->modeCode === 'CASH') {
            $this->depositLedgerId = '';

            return;
        }

        $receipt = $this->receipt();

        if ($receipt === null || ($this->depositLedgerId !== '' && array_key_exists((int) $this->depositLedgerId, $this->accounts($receipt)))) {
            return;
        }

        $ledgerId = app(FeeCompanyService::class)->defaultBankFor($receipt->student_id !== null ? (int) $receipt->student_id : null, $this->modeCode);
        $this->depositLedgerId = $ledgerId !== null ? (string) $ledgerId : '';
    }

    /** Step 1 -> 2: checked here, then the confirm box says what moves. */
    public function review(): void
    {
        $this->validate([
            'modeCode' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:300'],
            'instrumentNo' => ['nullable', 'string', 'max:60'],
        ], [
            'reason.required' => __('Say why the mode is being changed.'),
        ]);

        $receipt = $this->receipt();

        if ($receipt === null) {
            $this->close();

            return;
        }

        if (! $this->differs($receipt)) {
            $this->addError('modeCode', __('Nothing is different from the receipt as it is.'));

            return;
        }

        $this->step = 'confirm';
    }

    public function back(): void
    {
        $this->step = 'form';
    }

    #[Can('fees.receipt.cancel')]
    public function save(): void
    {
        $receipt = $this->receipt();

        if ($receipt === null) {
            $this->close();

            return;
        }

        try {
            app(FeeReceiptModeChangeService::class)->change($receipt, [
                'mode_code' => $this->modeCode,
                'deposit_ledger_id' => $this->depositLedgerId,
                'instrument_no' => $this->instrumentNo,
                'bank_code' => $this->bankCode,
                'instrument_date' => $receipt->instrument_date?->toDateString(),
            ], $this->reason);
        } catch (DomainRefusal $refusal) {
            $this->step = 'form';
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__('Receipt :no is now :mode.', ['no' => $receipt->receipt_no, 'mode' => app(LookupCatalogue::class)->labelFor('payment_mode', $this->modeCode)]));
        $this->dispatch('receipt-mode-changed');
        $this->close();
    }

    private function receipt(): ?FeeReceipt
    {
        return $this->receiptId !== null ? FeeReceipt::query()->with('mode', 'depositAccount')->find($this->receiptId) : null;
    }

    /** @return array<int, string> the student's company's bank accounts in use */
    private function accounts(FeeReceipt $receipt): array
    {
        return app(FeeCompanyService::class)->bankAccountsFor($receipt->student_id !== null ? (int) $receipt->student_id : null);
    }

    private function differs(FeeReceipt $receipt): bool
    {
        $cash = $this->modeCode === 'CASH';
        $bankMode = in_array($this->modeCode, FeeReceiptModeChangeService::BANK_MODES, true);

        return $this->modeCode !== (string) $receipt->mode_code
            || (! $cash && $this->depositLedgerId !== (string) ($receipt->deposit_ledger_id ?? ''))
            || (! $cash && trim($this->instrumentNo) !== (string) ($receipt->instrument_no ?? ''))
            || ($bankMode && $this->bankCode !== (string) ($receipt->bank_code ?? ''));
    }

    /** "Cash" or "School Fees A/c" - where the money sits in Accounts. */
    private function placeOf(string $modeCode, string $ledgerId): string
    {
        if ($modeCode !== 'CASH' && $ledgerId !== '') {
            return (string) (Ledger::query()->withTrashed()->find((int) $ledgerId)?->name ?? '');
        }

        return (string) app(LookupCatalogue::class)->labelFor('payment_mode', $modeCode);
    }

    public function render()
    {
        $receipt = $this->receipt();
        $lookups = app(LookupCatalogue::class);

        return view('livewire.fees.receipt-mode-change', [
            'receipt' => $receipt,
            'modes' => $lookups->options('payment_mode'),
            'banks' => $lookups->options('bank'),
            'accounts' => $receipt && $this->modeCode !== 'CASH' ? $this->accounts($receipt) : [],
            'amount' => $receipt ? Money::rupees((float) $receipt->total_amount) : '',
            'fromPlace' => $receipt ? $this->placeOf((string) $receipt->mode_code, (string) ($receipt->deposit_ledger_id ?? '')) : '',
            'toPlace' => $receipt ? $this->placeOf($this->modeCode, $this->depositLedgerId) : '',
            'fromMode' => $receipt?->mode?->name ?? '',
            'toMode' => (string) $lookups->labelFor('payment_mode', $this->modeCode),
        ]);
    }
}
