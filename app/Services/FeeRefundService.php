<?php

namespace App\Services;

use App\Events\FeeInstalmentRefundCancelled;
use App\Events\FeeInstalmentsRefunded;
use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeeRefundPoster;
use App\Models\FeeDemand;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptLine;
use App\Models\FeeRefund;
use App\Models\FeeRefundLine;
use App\Models\Student;
use App\Services\Accounts\PostingService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Refunding paid instalments (owner, 2026-11-19).
 *
 * On a student's fee record the accountant ticks the paid instalments to hand
 * back, gives a reason, and may keep part of it - a percentage or a rupee
 * figure:
 *
 *   - only the fee paid is refunded, never the late fee;
 *   - only an instalment with nothing left to pay can be refunded, once;
 *   - a refunded instalment is closed: the fee ledger is not touched, so it
 *     still reads paid with nothing owing - it is not owed again - and it is
 *     shown "Refunded" under its receipts;
 *   - the money goes back the way it came: the form starts with the payment
 *     mode and bank account of the instalment's latest receipt;
 *   - Accounts gets one Payment voucher (FeeRefundPoster): Dr Fees refund
 *     (Indirect Expenses) for the fee paid, Cr the bank / cash for what went
 *     back, Cr Fee refund deduction (Indirect Incomes) for what was kept;
 *   - a refund made by mistake is cancelled with a reason and its voucher
 *     reversed; while a refund stands, the receipts it refunded cannot be
 *     cancelled.
 */
class FeeRefundService
{
    /** The refund number series (DocumentNumberService), one per session. */
    public const SERIES = 'REFUND';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
        private readonly DocumentNumberService $numbers,
        private readonly PostingService $posting,
        private readonly ActivityLogger $activity,
        private readonly FeeCalculationService $sums,
    ) {}

    /**
     * Every instalment of this session the student has paid on, by demand id:
     * the fee paid (receipts not cancelled, late fee left out), what is left
     * to pay, whether it can be refunded, and the mode and bank account of
     * its latest receipt.
     *
     * @return array<int, array{paid: float, balance: float, refunded: bool, can: bool, mode_code: ?string, deposit_ledger_id: ?int, head_name: string}>
     */
    public function refundable(Student $student, ?int $sessionId = null): array
    {
        $sessionId ??= $this->context->sessionId();

        $lines = FeeReceiptLine::query()
            ->whereNotNull('fee_demand_id')
            ->whereHas('receipt', fn ($q) => $q->where('student_id', $student->id)
                ->where('academic_session_id', $sessionId)
                ->where('status', FeeReceipt::ISSUED))
            ->with('receipt')
            ->get();

        if ($lines->isEmpty()) {
            return [];
        }

        $balances = [];
        foreach ($this->sums->sheet($student, null, $sessionId)['lines'] as $line) {
            $balances[(int) $line['demand']->id] = (float) $line['balance'];
        }

        $refunded = $this->liveLines($lines->pluck('fee_demand_id')->unique()->all())
            ->pluck('fee_demand_id')->map(fn ($id) => (int) $id)->flip();

        $out = [];
        foreach ($lines->groupBy('fee_demand_id') as $demandId => $group) {
            $paid = Money::paise((float) $group->sum('principal_amount'));
            $latest = $group->sortByDesc(fn (FeeReceiptLine $l) => [$l->receipt->receipt_date->format('Y-m-d'), $l->receipt->id])->first()->receipt;
            $balance = $balances[(int) $demandId] ?? 0.0;
            $isRefunded = $refunded->has((int) $demandId);

            $out[(int) $demandId] = [
                'paid' => $paid,
                'balance' => $balance,
                'refunded' => $isRefunded,
                'can' => ! $isRefunded && $paid > 0.004 && $balance <= 0.004,
                'mode_code' => $latest->mode_code,
                'deposit_ledger_id' => $latest->deposit_ledger_id !== null ? (int) $latest->deposit_ledger_id : null,
                'head_name' => (string) $group->first()->head_name,
            ];
        }

        return $out;
    }

    /**
     * The refunds on these instalments, cancelled ones too, by demand id -
     * what the receipts table shows under each instalment.
     *
     * @param  list<int>  $demandIds
     * @return array<int, list<array{refund: FeeRefund, line: FeeRefundLine}>>
     */
    public function refundsByDemand(array $demandIds): array
    {
        if ($demandIds === []) {
            return [];
        }

        $out = [];
        $lines = FeeRefundLine::query()->whereIn('fee_demand_id', $demandIds)
            ->with(['refund.depositAccount', 'refund.refundedBy'])
            ->orderByDesc('id')
            ->get();

        foreach ($lines as $line) {
            $out[(int) $line->fee_demand_id][] = ['refund' => $line->refund, 'line' => $line];
        }

        return $out;
    }

    /**
     * What a deduction comes to on these gross figures, split over the lines
     * in proportion (the last line takes the paise left over).
     *
     * @param  array<int, float>  $grossByDemand
     * @return array{gross: float, deduction: float, net: float, lines: array<int, array{gross: float, deduction: float, net: float}>}
     *
     * @throws DomainRefusal
     */
    public function work(array $grossByDemand, string $type, mixed $value): array
    {
        $gross = Money::paise(array_sum($grossByDemand));
        $value = $this->number($value);

        $deduction = match ($type) {
            FeeRefund::DEDUCT_NONE => 0.0,
            FeeRefund::DEDUCT_PERCENT => ($value < 0 || $value > 100)
                ? throw DomainRefusal::forField('deduction_value', __('The percentage must be between 0 and 100.'))
                : Money::paise($gross * $value / 100),
            FeeRefund::DEDUCT_AMOUNT => ($value < 0 || $value > $gross + 0.004)
                ? throw DomainRefusal::forField('deduction_value', __('The amount kept cannot be more than :gross.', ['gross' => Money::rupees($gross)]))
                : Money::paise($value),
            default => throw DomainRefusal::forField('deduction_type', __('Pick how much the school keeps.')),
        };

        $lines = [];
        $left = $deduction;
        $ids = array_keys($grossByDemand);
        foreach ($ids as $i => $id) {
            $share = $i === array_key_last($ids) || $gross <= 0
                ? $left
                : Money::paise($deduction * $grossByDemand[$id] / $gross);
            $share = min($share, (float) $grossByDemand[$id]);
            $left = Money::paise($left - $share);
            $lines[$id] = ['gross' => (float) $grossByDemand[$id], 'deduction' => $share, 'net' => Money::paise($grossByDemand[$id] - $share)];
        }

        return ['gross' => $gross, 'deduction' => $deduction, 'net' => Money::paise($gross - $deduction), 'lines' => $lines];
    }

    /**
     * Refund the ticked instalments.
     *
     * $data: refunded_on (Y-m-d), mode_code, deposit_ledger_id (not on cash),
     * reference, reason, deduction_type (none · percent · amount),
     * deduction_value.
     *
     * The refund, its number and its voucher are one transaction: a refusal
     * from the books (a locked month) refuses the refund and gives the
     * number back.
     *
     * @param  list<int>  $demandIds
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function refund(Student $student, array $demandIds, array $data, int $userId): FeeRefund
    {
        $demandIds = array_values(array_unique(array_map('intval', $demandIds)));

        if ($demandIds === []) {
            throw new DomainRefusal(__('Tick the instalments to refund.'));
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if (mb_strlen($reason) < 3) {
            throw DomainRefusal::forField('reason', __('Say why this money is being refunded.'));
        }

        $on = $this->date((string) ($data['refunded_on'] ?? ''));

        $modeCode = strtoupper(trim((string) ($data['mode_code'] ?? '')));
        if ($modeCode === '' || ! array_key_exists($modeCode, $this->paymentModes())) {
            throw DomainRefusal::forField('mode_code', __('Pick how the money is given back.'));
        }

        $depositId = $modeCode !== 'CASH' && filled($data['deposit_ledger_id'] ?? null) ? (int) $data['deposit_ledger_id'] : null;
        $companies = app(FeeCompanyService::class);
        if ($depositId !== null && ! array_key_exists($depositId, $this->bankAccounts((int) $student->id))) {
            throw DomainRefusal::forField('deposit_ledger_id', $companies->isMulti()
                ? __('Pick one of the bank accounts of this student’s school.')
                : __('Pick one of the school’s bank accounts.'));
        }

        $session = $this->context->session();
        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session first.'));
        }

        $type = (string) ($data['deduction_type'] ?? FeeRefund::DEDUCT_NONE);
        $reference = filled($data['reference'] ?? null) ? mb_substr(trim((string) $data['reference']), 0, 100) : null;

        return DB::transaction(function () use ($student, $demandIds, $data, $userId, $reason, $on, $modeCode, $depositId, $session, $type, $reference) {
            // Two people refunding the same instalments queue here.
            $demands = FeeDemand::query()->whereIn('id', $demandIds)->where('student_id', $student->id)
                ->with('head')->lockForUpdate()->get()->keyBy('id');

            if ($demands->count() !== count($demandIds)) {
                throw new DomainRefusal(__('One of the ticked instalments is not this student’s.'));
            }

            $open = $this->refundable($student, (int) $session->id);
            $gross = [];

            foreach ($demandIds as $id) {
                $row = $open[$id] ?? null;
                $name = ($demands[$id]->head?->name ?? __('Fee')).' — '.$demands[$id]->instalmentLabel();

                if ($row === null || $row['paid'] <= 0.004) {
                    throw new DomainRefusal(__(':fee has nothing paid to refund.', ['fee' => $name]));
                }
                if ($row['refunded']) {
                    throw new DomainRefusal(__(':fee is already refunded.', ['fee' => $name]));
                }
                if ($row['balance'] > 0.004) {
                    throw new DomainRefusal(__(':fee still has :left to pay. Only a fully paid instalment can be refunded.', ['fee' => $name, 'left' => Money::rupees($row['balance'])]));
                }

                $gross[$id] = $row['paid'];
            }

            $sums = $this->work($gross, $type, $data['deduction_value'] ?? 0);

            if ($sums['net'] <= 0.004) {
                throw DomainRefusal::forField('deduction_value', __('Nothing would be given back. Keep less.'));
            }

            $refund = FeeRefund::create([
                'school_id' => $student->school_id,
                'student_id' => $student->id,
                'academic_session_id' => $session->id,
                'refund_no' => self::formatNumber((string) $session->name, $this->numbers->next(self::SERIES, (int) $session->id, (int) $student->school_id)),
                'refunded_on' => $on->toDateString(),
                'mode_code' => $modeCode,
                'deposit_ledger_id' => $depositId,
                'reference' => $reference,
                'reason' => mb_substr($reason, 0, 300),
                'deduction_type' => $type,
                'deduction_value' => $type === FeeRefund::DEDUCT_NONE ? 0 : $this->number($data['deduction_value'] ?? 0),
                'gross_amount' => $sums['gross'],
                'deduction_amount' => $sums['deduction'],
                'net_amount' => $sums['net'],
                'refunded_by' => $userId,
            ]);

            foreach ($sums['lines'] as $id => $line) {
                FeeRefundLine::create([
                    'fee_refund_id' => $refund->id,
                    'fee_demand_id' => $id,
                    'fee_head_id' => $demands[$id]->fee_head_id,
                    'head_name' => mb_substr(($demands[$id]->head?->name ?? $open[$id]['head_name']).' — '.$demands[$id]->instalmentLabel(), 0, 120),
                    'gross_amount' => $line['gross'],
                    'deduction_amount' => $line['deduction'],
                    'net_amount' => $line['net'],
                ]);
            }

            // Accounts posts it here and now (PostFeeRefundsToAccounts); a
            // refusal from the books rolls all of this back.
            try {
                event(FeeInstalmentsRefunded::fromRefund($refund));
            } catch (DomainRefusal $refusal) {
                throw new DomainRefusal(__('Accounts did not take this refund: :why', ['why' => $refusal->getMessage()]), $refusal->field === 'voucher_date' ? 'refunded_on' : null);
            }

            $voucher = $this->posting->bySourceKeyInAnyCompany(FeeRefundPoster::refundKey($refund->id));
            $refund->update(['voucher_id' => $voucher?->id]);

            $this->activity->log(
                'fees.refunded',
                sprintf(
                    'Refunded %s to %s - %s (%s, kept %s) - %s',
                    Money::rupees($sums['net']),
                    $student->fullName(),
                    $refund->refund_no,
                    implode(', ', array_map(fn ($id) => $demands[$id]->head?->name.' '.$demands[$id]->instalmentLabel(), $demandIds)),
                    Money::rupees($sums['deduction']),
                    $reason,
                ),
                $refund,
                subjectLabel: $refund->refund_no,
            );

            return $refund->refresh();
        });
    }

    /**
     * Cancel a refund made by mistake: it keeps its number and row, the
     * instalments are refundable again, and its voucher is reversed.
     *
     * @throws DomainRefusal
     */
    public function cancel(FeeRefund $refund, string $reason, int $userId): void
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw DomainRefusal::forField('reason', __('Say why this refund is being cancelled.'));
        }

        DB::transaction(function () use ($refund, $reason, $userId) {
            /** @var FeeRefund $locked */
            $locked = FeeRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new DomainRefusal(__('Refund :no is already cancelled.', ['no' => $locked->refund_no]));
            }

            $locked->update([
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'cancel_reason' => mb_substr($reason, 0, 300),
            ]);

            try {
                event(FeeInstalmentRefundCancelled::fromRefund($locked));
            } catch (DomainRefusal $refusal) {
                throw new DomainRefusal(__('Accounts did not take the cancellation: :why', ['why' => $refusal->getMessage()]));
            }

            $this->activity->log(
                'fees.refund.cancelled',
                sprintf('Cancelled fee refund %s for %s (%s) - %s', $locked->refund_no, $locked->student?->fullName() ?? __('a student'), Money::rupees((float) $locked->net_amount), $reason),
                $locked,
                subjectLabel: $locked->refund_no,
            );

            $refund->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * A receipt that paid a refunded instalment cannot be cancelled while the
     * refund stands - the money would be taken back twice.
     *
     * @throws DomainRefusal
     */
    public function assertReceiptCancellable(FeeReceipt $receipt): void
    {
        $demandIds = $receipt->lines()->whereNotNull('fee_demand_id')->pluck('fee_demand_id')->all();
        $line = $this->liveLines($demandIds)->first();

        if ($line !== null) {
            throw new DomainRefusal(__(':fee on this receipt was refunded (:no). Cancel the refund first.', [
                'fee' => $line->head_name,
                'no' => $line->refund->refund_no,
            ]));
        }
    }

    /** "REFUND/2026-27/0001" */
    public static function formatNumber(string $sessionName, int $serial): string
    {
        return self::SERIES.'/'.$sessionName.'/'.str_pad((string) $serial, 4, '0', STR_PAD_LEFT);
    }

    /** @return array<string, string> code => label, as Collect fees offers them */
    public function paymentModes(): array
    {
        return $this->lookups->options('payment_mode');
    }

    /** @return array<int, string> ledger id => label, of the student's accounts company */
    public function bankAccounts(?int $studentId = null): array
    {
        return app(FeeCompanyService::class)->bankAccountsFor($studentId);
    }

    /**
     * Refund lines on these instalments whose refund is not cancelled.
     *
     * @param  array<int, int|string>  $demandIds
     * @return Collection<int, FeeRefundLine>
     */
    private function liveLines(array $demandIds)
    {
        return FeeRefundLine::query()
            ->whereIn('fee_demand_id', $demandIds)
            ->whereHas('refund', fn ($q) => $q->whereNull('cancelled_at'))
            ->with('refund')
            ->get();
    }

    private function number(mixed $value): float
    {
        if (is_string($value)) {
            $value = str_replace([',', '₹', '%', ' '], '', $value);
        }

        if ($value === null || $value === '') {
            return 0.0;
        }

        if (! is_numeric($value)) {
            throw DomainRefusal::forField('deduction_value', __('Enter a number.'));
        }

        return round((float) $value, 2);
    }

    /** @throws DomainRefusal */
    private function date(string $value): Carbon
    {
        try {
            $date = Carbon::createFromFormat('!Y-m-d', trim($value));
        } catch (Throwable) {
            $date = false;
        }

        if (! $date instanceof Carbon || $date->format('Y-m-d') !== trim($value)) {
            throw DomainRefusal::forField('refunded_on', __('Enter the date the money is given back.'));
        }

        if ($date->isAfter(today())) {
            throw DomainRefusal::forField('refunded_on', __('The refund date cannot be in the future.'));
        }

        return $date;
    }
}
