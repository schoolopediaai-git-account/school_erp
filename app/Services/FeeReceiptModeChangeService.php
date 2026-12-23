<?php

namespace App\Services;

use App\Events\FeePaymentRecorded;
use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeePoster;
use App\Models\Accounts\BankClearance;
use App\Models\Accounts\Cheque;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptModeChange;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;

/**
 * Change an issued receipt's payment mode, bank account, reference or
 * cheque bank (owner, 2026-11-20) - "Change mode" on the Receipts list of
 * Collect fees. No second person approves it: a confirm box with a reason,
 * then it is done (owner's choice).
 *
 * The receipt is updated, and its Accounts voucher is altered with the same
 * number (PostingService::alter, edit log written), so the money moves from
 * the old cash / bank ledger to the new one. The amount, the fees and the
 * date never change here. Every change is kept as a FeeReceiptModeChange row
 * and in the activity log - who and when.
 *
 * Refused when it would leave Accounts wrong behind the cashier's back: a
 * cheque already deposited, cleared or bounced in Banking; a voucher line
 * already matched with a bank statement; a locked month or closed year.
 */
class FeeReceiptModeChangeService
{
    /** Modes whose cheque / DD bank is asked for. */
    public const BANK_MODES = ['CHEQUE', 'DD'];

    public function __construct(
        private readonly LookupCatalogue $lookups,
        private readonly FeePoster $poster,
        private readonly ActivityLogger $activity,
        private readonly FeeCompanyService $companies,
    ) {}

    /**
     * @param  array{mode_code: string, deposit_ledger_id?: int|string|null, instrument_no?: ?string, instrument_date?: ?string, bank_code?: ?string}  $data
     *
     * @throws DomainRefusal
     */
    public function change(FeeReceipt $receipt, array $data, string $reason): FeeReceiptModeChange
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why the mode is being changed.'));
        }

        if ($receipt->isCancelled()) {
            throw new DomainRefusal(__('Receipt :no is cancelled; its mode cannot change.', ['no' => $receipt->receipt_no]));
        }

        $to = $this->normalise($receipt, $data);
        $from = [
            'mode_id' => $receipt->mode_id !== null ? (int) $receipt->mode_id : null,
            'deposit_ledger_id' => $receipt->deposit_ledger_id !== null ? (int) $receipt->deposit_ledger_id : null,
            'instrument_no' => filled($receipt->instrument_no) ? (string) $receipt->instrument_no : null,
            'instrument_date' => $receipt->instrument_date?->toDateString(),
            'bank_id' => $receipt->bank_id !== null ? (int) $receipt->bank_id : null,
        ];

        if ($from == $to) {
            throw DomainRefusal::forField('mode_code', __('Nothing is different from the receipt as it is.'));
        }

        return DB::transaction(function () use ($receipt, $from, $to, $reason) {
            /** @var FeeReceipt $locked */
            $locked = FeeReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new DomainRefusal(__('Receipt :no is cancelled; its mode cannot change.', ['no' => $locked->receipt_no]));
            }

            // scope-exempt: the cheque sits in the receipt's company, whichever one is open.
            $cheque = Cheque::query()->withoutGlobalScope('company')->where('fee_receipt_id', $locked->id)->first();
            $this->assertChequeUntouched($cheque);
            $this->assertNotReconciled($locked);

            $fromCode = $this->lookups->code($from['mode_id']);
            $toCode = (string) $this->lookups->code($to['mode_id']);

            $locked->update($to);
            $locked->refresh();

            // Locked month / closed year: alter() refuses, and everything above rolls back.
            $voucher = $this->poster->alterForModeChange(
                FeePaymentRecorded::fromReceipt($locked->loadMissing('lines', 'student')),
                mb_substr(__('Receipt :no mode changed: :reason', ['no' => $locked->receipt_no, 'reason' => $reason]), 0, 200),
            );

            $this->syncCheque($locked, $cheque, $toCode, $voucher, $reason);

            $change = FeeReceiptModeChange::query()->create([
                'school_id' => $locked->school_id,
                'fee_receipt_id' => $locked->id,
                'from_mode_id' => $from['mode_id'],
                'from_deposit_ledger_id' => $from['deposit_ledger_id'],
                'from_instrument_no' => $from['instrument_no'],
                'from_instrument_date' => $from['instrument_date'],
                'from_bank_id' => $from['bank_id'],
                'to_mode_id' => $to['mode_id'],
                'to_deposit_ledger_id' => $to['deposit_ledger_id'],
                'to_instrument_no' => $to['instrument_no'],
                'to_instrument_date' => $to['instrument_date'],
                'to_bank_id' => $to['bank_id'],
                'reason' => mb_substr($reason, 0, 300),
                'voucher_id' => $voucher?->id,
                'changed_by' => auth()->id(),
            ]);

            $this->activity->log(
                'receipt.mode_changed',
                sprintf(
                    'Receipt %s (%s) mode changed: %s → %s — %s',
                    $locked->receipt_no,
                    $locked->student?->fullName() ?? 'a student',
                    $this->describe($from['mode_id'], $from['deposit_ledger_id']),
                    $this->describe($to['mode_id'], $to['deposit_ledger_id']),
                    $reason,
                ),
                $locked,
                array_filter([
                    'mode' => ['from' => $fromCode, 'to' => $toCode],
                    'deposit_ledger_id' => ['from' => $from['deposit_ledger_id'], 'to' => $to['deposit_ledger_id']],
                    'instrument_no' => ['from' => $from['instrument_no'], 'to' => $to['instrument_no']],
                    'instrument_date' => ['from' => $from['instrument_date'], 'to' => $to['instrument_date']],
                    'bank_id' => ['from' => $from['bank_id'], 'to' => $to['bank_id']],
                ], fn (array $pair) => $pair['from'] != $pair['to']),
            );

            return $change;
        });
    }

    /**
     * The receipt's columns as they will be: cash has no bank account,
     * reference or cheque bank; only a cheque or DD keeps its bank.
     *
     * @param  array<string, mixed>  $data
     * @return array{mode_id: int, deposit_ledger_id: ?int, instrument_no: ?string, instrument_date: ?string, bank_id: ?int}
     *
     * @throws DomainRefusal
     */
    private function normalise(FeeReceipt $receipt, array $data): array
    {
        $modeCode = strtoupper(trim((string) ($data['mode_code'] ?? '')));

        if (! in_array($modeCode, $this->lookups->codes('payment_mode'), true)) {
            throw DomainRefusal::forField('mode_code', __('Pick a payment mode from the list.'));
        }

        if ($modeCode === 'CASH') {
            return ['mode_id' => (int) $this->lookups->id('payment_mode', $modeCode), 'deposit_ledger_id' => null, 'instrument_no' => null, 'instrument_date' => null, 'bank_id' => null];
        }

        $depositId = filled($data['deposit_ledger_id'] ?? null) ? (int) $data['deposit_ledger_id'] : null;

        if ($depositId !== null) {
            $this->companies->assertDepositLedger($receipt->student_id !== null ? (int) $receipt->student_id : null, $depositId);
        }

        $bankCode = filled($data['bank_code'] ?? null) ? strtoupper(trim((string) $data['bank_code'])) : null;

        if ($bankCode !== null && ! in_array($bankCode, $this->lookups->codes('bank'), true)) {
            throw DomainRefusal::forField('bank_code', __('Pick the bank from the list.'));
        }

        $instrumentNo = filled($data['instrument_no'] ?? null) ? mb_substr(trim((string) $data['instrument_no']), 0, 60) : null;

        return [
            'mode_id' => (int) $this->lookups->id('payment_mode', $modeCode),
            'deposit_ledger_id' => $depositId,
            'instrument_no' => $instrumentNo,
            'instrument_date' => filled($data['instrument_date'] ?? null) ? (string) $data['instrument_date'] : null,
            'bank_id' => in_array($modeCode, self::BANK_MODES, true) && $bankCode !== null ? (int) $this->lookups->id('bank', $bankCode) : null,
        ];
    }

    /** @throws DomainRefusal */
    private function assertChequeUntouched(?Cheque $cheque): void
    {
        if ($cheque === null || in_array($cheque->status, [Cheque::IN_HAND, Cheque::CANCELLED], true)) {
            return;
        }

        throw new DomainRefusal(__('This receipt\'s cheque is already :status in Accounts → Banking. Undo that there first, then change the mode.', [
            'status' => __($cheque->status),
        ]));
    }

    /**
     * The voucher's bank line already matched with a bank statement: moving
     * it would undo a reconciliation nobody asked to undo.
     *
     * @throws DomainRefusal
     */
    private function assertNotReconciled(FeeReceipt $receipt): void
    {
        $voucher = $this->poster->liveVoucher((int) $receipt->id);

        if ($voucher === null || $voucher->status !== Voucher::POSTED) {
            return;
        }

        // scope-exempt: the voucher may be in another company than the one open; its lines are named by id.
        $cleared = BankClearance::query()->withoutGlobalScopes()
            ->whereIn('voucher_line_id', $voucher->lines()->withoutGlobalScopes()->pluck('id'))
            ->exists();

        if ($cleared) {
            throw new DomainRefusal(__('This receipt is already matched with the bank statement in Accounts → Banking. Unmatch it there first, then change the mode.'));
        }
    }

    /**
     * Keep the cheque register in step: away from a cheque, its open cheque
     * is cancelled; to a cheque, it is registered in hand (or the cancelled
     * one brought back), pointing at the altered voucher.
     */
    private function syncCheque(FeeReceipt $receipt, ?Cheque $cheque, string $toCode, ?Voucher $voucher, string $reason): void
    {
        if ($toCode !== 'CHEQUE') {
            if ($cheque !== null && $cheque->status === Cheque::IN_HAND) {
                $cheque->update([
                    'status' => Cheque::CANCELLED,
                    'bounce_reason' => mb_substr(__('Receipt mode changed: :reason', ['reason' => $reason]), 0, 200),
                ]);
            }

            return;
        }

        $details = [
            'instrument_no' => $receipt->instrument_no,
            'instrument_date' => ($receipt->instrument_date ?? $receipt->receipt_date)->toDateString(),
            'bank_id' => $receipt->bank_id,
            'amount' => number_format((float) $receipt->total_amount, 2, '.', ''),
            'voucher_id' => $voucher?->id ?? $cheque?->voucher_id,
        ];

        if ($cheque !== null) {
            $cheque->update([...$details, 'status' => Cheque::IN_HAND, 'bounce_reason' => null]);

            return;
        }

        Cheque::query()->create([
            ...$details,
            ...($voucher !== null ? ['company_id' => $voucher->company_id] : []),
            'school_id' => $receipt->school_id,
            'direction' => Cheque::RECEIVED,
            'party' => mb_substr(trim(($receipt->student?->fullName() ?? '').' — '.__('Fee receipt :no', ['no' => $receipt->receipt_no]), ' —'), 0, 150),
            'status' => Cheque::IN_HAND,
            'fee_receipt_id' => $receipt->id,
            'created_by' => auth()->id(),
        ]);
    }

    /** "Online (gateway) · School Fees A/c" - for the activity log. */
    private function describe(?int $modeId, ?int $ledgerId): string
    {
        $mode = $this->lookups->label($modeId) ?? '?';
        $account = $ledgerId !== null ? Ledger::query()->withoutGlobalScopes()->withTrashed()->find($ledgerId)?->name : null;

        return $account !== null ? "{$mode} · {$account}" : $mode;
    }
}
