<?php

namespace App\Services\Accounts;

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeePoster;
use App\Models\Accounts\Cheque;
use App\Models\Accounts\Voucher;
use App\Models\FeeReceipt;
use App\Models\Lookup;
use App\Services\FeeCollectionService;
use App\Support\Accounts\ListSearch;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The cheque register (M10-22, plan §5.3): in hand -> deposited -> cleared,
 * or bounced.
 *
 * A fee cheque is registered by RecordFeeCheque from the receipt event (only
 * the event's data - accounts never reads fee tables). Its bounce cancels the
 * fee receipt through FeeCollectionService, the one door for that; the fee
 * module then announces the cancellation and the existing accounts listener
 * reverses the receipt's voucher. Any other cheque's bounce cancels its own
 * voucher here. Clearing a cheque also marks its bank line cleared for the
 * bank reconciliation.
 */
class ChequeService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly BankReconciliationService $reconciliation,
        private readonly LookupCatalogue $lookups,
    ) {}

    /**
     * Register a cheque by hand: a donor's cheque, a cheque issued to a
     * vendor. `voucher_number` ties it to the voucher it paid, when given.
     *
     * @param  array<string, mixed>  $data  direction, instrument_no, bank_code, instrument_date, amount, party, voucher_number
     *
     * @throws DomainRefusal
     */
    public function register(array $data, ?int $userId = null): Cheque
    {
        $direction = (string) ($data['direction'] ?? '');
        if (! in_array($direction, Cheque::DIRECTIONS, true)) {
            throw DomainRefusal::forField('direction', __('Say whether the cheque was received or issued.'));
        }

        $voucherId = null;
        $number = trim((string) ($data['voucher_number'] ?? ''));
        if ($number !== '') {
            $voucher = Voucher::query()->where('number', $number)->orderByDesc('revision')->first(); // an altered voucher's live revision (M10-69)
            if ($voucher === null || $voucher->status !== Voucher::POSTED || $voucher->isReversal()) {
                throw DomainRefusal::forField('voucher_number', __('No posted voucher has the number :number.', ['number' => $number]));
            }
            $voucherId = $voucher->id;
        }

        $bankId = $this->bankId($data['bank_code'] ?? null);

        return Cheque::create([
            'direction' => $direction,
            'instrument_no' => $this->text($data['instrument_no'] ?? null, 30),
            'bank_id' => $bankId,
            'instrument_date' => CarbonImmutable::parse((string) $data['instrument_date'])->toDateString(),
            'amount' => $this->positive($data['amount'] ?? null),
            'party' => $this->text($data['party'] ?? null, 150),
            'status' => Cheque::IN_HAND,
            'voucher_id' => $voucherId,
            'created_by' => $userId ?? auth()->id(),
        ]);
    }

    /**
     * The number, bank, date or party typed in later (a fee cheque arrives without them).
     *
     * @param  array<string, mixed>  $data  instrument_no, bank_code, instrument_date, party
     *
     * @throws DomainRefusal
     */
    public function updateDetails(Cheque $cheque, array $data): Cheque
    {
        $cheque->fill([
            'instrument_no' => $this->text($data['instrument_no'] ?? null, 30),
            'bank_id' => $this->bankId($data['bank_code'] ?? null),
            'instrument_date' => CarbonImmutable::parse((string) $data['instrument_date'])->toDateString(),
            'party' => $this->text($data['party'] ?? null, 150),
        ])->save();

        return $cheque;
    }

    /**
     * A fee paid by cheque: registered in hand. Idempotent - the listener may
     * run twice for one receipt.
     */
    public function recordFeeCheque(FeePaymentRecorded $event): ?Cheque
    {
        if (strtoupper($event->modeCode) !== 'CHEQUE' || bccomp($event->totalAmount, '0', 2) <= 0) {
            return null;
        }

        $existing = Cheque::query()->where('school_id', $event->schoolId)->where('fee_receipt_id', $event->receiptId)->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            return Cheque::create([
                'school_id' => $event->schoolId,
                'direction' => Cheque::RECEIVED,
                'instrument_date' => $event->receiptDate,
                'amount' => $event->totalAmount,
                'party' => $this->text(trim(($event->studentName ?? '').' — '.__('Fee receipt :no', ['no' => $event->receiptNo]), ' —'), 150),
                // The bank the counter picked, by id - its name always comes from the Banks list.
                // scope-exempt: a queued listener may run without a school context; the school is named in the where().
                'bank_id' => FeeReceipt::query()->withoutGlobalScopes()->where('school_id', $event->schoolId)->whereKey($event->receiptId)->value('bank_id'),
                'status' => Cheque::IN_HAND,
                'voucher_id' => $this->posting->bySourceKey(FeePoster::receiptKey($event->receiptId))?->id,
                'fee_receipt_id' => $event->receiptId,
                'created_by' => auth()->id(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return Cheque::query()->where('school_id', $event->schoolId)->where('fee_receipt_id', $event->receiptId)->first();
        }
    }

    /** A fee receipt cancelled at the counter: its cheque, if still open, is cancelled with it. */
    public function feeReceiptCancelled(FeeReceiptCancelled $event): void
    {
        Cheque::query()
            ->where('school_id', $event->schoolId)
            ->where('fee_receipt_id', $event->receiptId)
            ->whereIn('status', Cheque::OPEN)
            ->update(['status' => Cheque::CANCELLED, 'bounce_reason' => mb_substr(__('Receipt cancelled: :reason', ['reason' => $event->reason]), 0, 200), 'updated_at' => now()]);
    }

    /** @throws DomainRefusal */
    public function deposit(Cheque $cheque, CarbonInterface|string $date): Cheque
    {
        return $this->move($cheque, [Cheque::IN_HAND], function (Cheque $c) use ($date) {
            $day = $this->day($date, $c, 'deposited_on');
            $c->fill(['status' => Cheque::DEPOSITED, 'deposited_on' => $day->toDateString()])->save();
        });
    }

    /**
     * The bank passed it. Its voucher's bank line is marked cleared on the
     * same date, so the reconciliation does not ask about it again.
     *
     * @throws DomainRefusal
     */
    public function clear(Cheque $cheque, CarbonInterface|string $date): Cheque
    {
        return $this->move($cheque, Cheque::OPEN, function (Cheque $c) use ($date) {
            $day = $this->day($date, $c, 'cleared_on');
            $c->fill(['status' => Cheque::CLEARED, 'cleared_on' => $day->toDateString(), 'deposited_on' => $c->deposited_on ?? $day->toDateString()])->save();

            $voucher = $this->voucherOf($c);
            if ($voucher !== null) {
                foreach ($this->reconciliation->bankLinesOf($voucher) as $line) {
                    $this->reconciliation->clear($line->id, $day);
                }
            }
        });
    }

    /**
     * The cheque came back unpaid. Its money is taken back out of the books:
     * a fee cheque by cancelling the fee receipt (the parent owes the fee
     * again), any other by cancelling its voucher.
     *
     * @throws DomainRefusal
     */
    public function bounce(Cheque $cheque, CarbonInterface|string $date, string $reason): Cheque
    {
        return $this->undo($cheque, Cheque::BOUNCED, $date, $reason, __('Cheque bounced: :reason'));
    }

    /**
     * An issued cheque torn up, or a received one handed back before it was
     * deposited. Takes the money back out of the books the same way.
     *
     * @throws DomainRefusal
     */
    public function cancel(Cheque $cheque, string $reason): Cheque
    {
        return $this->undo($cheque, Cheque::CANCELLED, CarbonImmutable::today(), $reason, __('Cheque cancelled: :reason'));
    }

    /** The voucher the cheque paid: its own, or a fee receipt's posting. */
    public function voucherOf(Cheque $cheque): ?Voucher
    {
        if ($cheque->voucher_id !== null) {
            return Voucher::query()->find($cheque->voucher_id);
        }

        if ($cheque->fee_receipt_id !== null) {
            $voucher = $this->posting->bySourceKey(FeePoster::receiptKey($cheque->fee_receipt_id));
            if ($voucher !== null) {
                $cheque->forceFill(['voucher_id' => $voucher->id])->save();
            }

            return $voucher;
        }

        return null;
    }

    /**
     * The register, filtered. Dates are the cheque's own date, both included.
     *
     * @return Builder<Cheque>
     */
    public function registerQuery(?string $direction, ?string $status, CarbonInterface|string $from, CarbonInterface|string $to, ?string $search = null): Builder
    {
        return Cheque::query()
            // A deleted fee receipt's cheque is on no list.
            ->whereNotIn('cheques.id', Cheque::query()->select('cheques.id')
                ->whereIn('fee_receipt_id', FeeReceipt::query()->withoutGlobalScope(FeeReceipt::NOT_REMOVED)->whereNotNull('removed_at')->select('id')))
            ->with('voucher:id,number,status')
            ->when($direction, fn ($q) => $q->where('direction', $direction))
            ->when($status, fn ($q) => $status === 'open' ? $q->whereIn('status', Cheque::OPEN) : $q->where('status', $status))
            ->whereBetween('instrument_date', [CarbonImmutable::parse($from)->toDateString(), CarbonImmutable::parse($to)->toDateString()])
            // The search box: cheque number, party, bank, the voucher's number, or the amount.
            ->when(ListSearch::clean($search) !== '', function ($q) use ($search) {
                $term = ListSearch::clean($search);
                $like = ListSearch::like($term);
                $amount = ListSearch::amount($term);

                $q->where(function ($w) use ($like, $amount) {
                    $w->where('instrument_no', 'like', $like)
                        ->orWhere('party', 'like', $like)
                        ->orWhereIn('bank_id', $this->banksNamedLike($like))
                        ->orWhereHas('voucher', fn ($v) => $v->where('number', 'like', $like));

                    if ($amount !== null) {
                        $w->orWhere('amount', $amount);
                    }
                });
            })
            ->orderByDesc('instrument_date')
            ->orderByDesc('id');
    }

    /**
     * The cheques behind one openTotals() tile: still open (in hand or
     * deposited), one direction, of every date - the register's list when
     * that tile is picked. The search box narrows it as usual.
     *
     * @return Builder<Cheque>
     */
    public function openRegisterQuery(string $direction, ?string $search = null): Builder
    {
        return $this->registerQuery($direction, 'open', '1900-01-01', '9999-12-31', $search);
    }

    /** @return array{received: string, issued: string, received_count: int, issued_count: int} what is still open */
    public function openTotals(): array
    {
        $rows = Cheque::query()->open()
            ->selectRaw('direction, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total')
            ->groupBy('direction')
            ->toBase()
            ->get()
            ->keyBy('direction');

        return [
            'received' => PostingService::amount((string) ($rows[Cheque::RECEIVED]->total ?? '0')),
            'issued' => PostingService::amount((string) ($rows[Cheque::ISSUED]->total ?? '0')),
            'received_count' => (int) ($rows[Cheque::RECEIVED]->n ?? 0),
            'issued_count' => (int) ($rows[Cheque::ISSUED]->n ?? 0),
        ];
    }

    // ------------------------------------------------------------ internal

    private function undo(Cheque $cheque, string $status, CarbonInterface|string $date, string $reason, string $wording): Cheque
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why.'));
        }

        return $this->move($cheque, Cheque::OPEN, function (Cheque $c) use ($status, $date, $reason, $wording) {
            $day = $this->day($date, $c, 'bounced_on');
            $text = mb_substr(str_replace(':reason', $reason, $wording), 0, 200);

            if ($c->fee_receipt_id !== null) {
                $receipt = FeeReceipt::query()->find($c->fee_receipt_id);
                if ($receipt !== null && ! $receipt->isCancelled()) {
                    // The fee module's own door; its event reverses the voucher.
                    app(FeeCollectionService::class)->cancel($receipt, $text);
                }
            } elseif (($voucher = $this->voucherOf($c)) !== null && $voucher->status === Voucher::POSTED) {
                $this->posting->cancel($voucher, $text);
            }

            $c->fill(['status' => $status, 'bounced_on' => $day->toDateString(), 'bounce_reason' => mb_substr($reason, 0, 200)])->save();
        });
    }

    /**
     * Move a cheque on, under a row lock so two people cannot bounce or clear
     * the same cheque twice.
     *
     * @param  list<string>  $from
     */
    private function move(Cheque $cheque, array $from, callable $change): Cheque
    {
        return DB::transaction(function () use ($cheque, $from, $change) {
            /** @var Cheque $locked */
            $locked = Cheque::query()->whereKey($cheque->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, $from, true)) {
                throw new DomainRefusal(__('This cheque is already :status.', ['status' => __(str_replace('_', ' ', $locked->status))]));
            }

            $change($locked);

            return $locked->refresh();
        });
    }

    private function day(CarbonInterface|string $date, Cheque $cheque, string $field): CarbonImmutable
    {
        $day = CarbonImmutable::parse($date)->startOfDay();

        if ($day->isAfter(CarbonImmutable::today())) {
            throw DomainRefusal::forField($field, __('The date cannot be in the future.'));
        }

        if ($cheque->deposited_on !== null && $field !== 'deposited_on' && $day->lt($cheque->deposited_on)) {
            throw DomainRefusal::forField($field, __('The date cannot be before the cheque was deposited (:date).', ['date' => $cheque->deposited_on->format('d/m/Y')]));
        }

        return $day;
    }

    /**
     * A bank picked from the Banks list, by code. Empty means none.
     *
     * @throws DomainRefusal
     */
    private function bankId(mixed $code): ?int
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }

        return $this->lookups->find('bank', $code)
            ?? throw DomainRefusal::forField('bank_code', __('Pick a bank from the list.'));
    }

    /**
     * Ids of the banks whose name (from the Banks list, never stored text) matches.
     *
     * @return Builder<Lookup>
     */
    private function banksNamedLike(string $like): Builder
    {
        return Lookup::query()->where('type', 'bank')->where('name', 'like', $like)->select('id');
    }

    private function positive(mixed $amount): string
    {
        $value = PostingService::amount($amount ?? '');
        if (bccomp($value, '0', 2) <= 0) {
            throw DomainRefusal::forField('amount', __('Enter an amount more than zero.'));
        }

        return $value;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
