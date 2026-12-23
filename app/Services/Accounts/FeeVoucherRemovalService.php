<?php

namespace App\Services\Accounts;

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeePoster;
use App\Models\Accounts\BankClearance;
use App\Models\Accounts\Cheque;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Collection;

/**
 * Takes a deleted fee receipt's entries out of Accounts (owner, 2026-12-02).
 *
 * The voucher is cancelled first, as for any cancelled receipt, and then the
 * voucher and its reversal leave every book together: they net to zero, so no
 * balance moves. Every voucher the receipt ever posted goes - a moved or
 * altered one too.
 *
 * Refused while a month it is in is locked, its year closed, or a line of it
 * is marked cleared with the bank.
 */
class FeeVoucherRemovalService
{
    public function __construct(
        private readonly FeePoster $poster,
        private readonly FinancialYearService $years,
        private readonly AccountsContext $companies,
    ) {}

    /**
     * Before anything is changed: whether these entries may go.
     *
     * @throws DomainRefusal
     */
    public function assertRemovable(int $receiptId): void
    {
        $vouchers = $this->of($receiptId);

        foreach ($vouchers as $voucher) {
            $this->companies->forCompany((int) $voucher->company_id, fn () => $this->years->assertOpen($voucher->voucher_date, (int) $voucher->school_id));
        }

        $lines = VoucherLine::query()->withoutGlobalScopes(['company', Voucher::NOT_REMOVED])->whereIn('voucher_id', $vouchers->pluck('id'))->select('id');

        if (BankClearance::query()->withoutGlobalScope('company')->whereIn('voucher_line_id', $lines)->exists()) {
            throw new DomainRefusal(__('This money is already matched with the bank in Accounts. Take that mark off in Bank reconciliation first.'));
        }
    }

    /** Cancel what is still posted, then take all of it out of the books. Call inside the deleting transaction. */
    public function remove(FeeReceiptCancelled $event): void
    {
        if ($this->of($event->receiptId)->isEmpty()) {
            return;
        }

        $this->poster->cancellation($event);

        $ids = $this->of($event->receiptId)->pluck('id');
        $now = now();

        // toBase(): the models refuse every change; this one is the owner's
        // rule, and it changes no amount.
        Voucher::query()->withoutGlobalScopes(['company', Voucher::NOT_REMOVED])->whereIn('id', $ids)->toBase()->update(['removed_at' => $now]);
        VoucherLine::query()->withoutGlobalScopes(['company', Voucher::NOT_REMOVED])->whereIn('voucher_id', $ids)->toBase()->update(['removed_at' => $now]);
    }

    /**
     * One fee came off a receipt: its old entries go, and the receipt is
     * posted again for what is left, in the company it was in and on its own
     * date. Never posted, or already cancelled: nothing is posted.
     */
    public function replace(FeeReceiptCancelled $old, FeePaymentRecorded $left): void
    {
        $live = $this->poster->liveVoucher($old->receiptId);

        if ($live === null || $live->status !== Voucher::POSTED) {
            return;
        }

        $companyId = (int) $live->company_id;
        $this->remove($old);

        $voucher = $this->poster->repostIn($companyId, $left, FeePoster::receiptKey($old->receiptId).':left:'.$live->id);

        // Its cheque, if any, is now for what is left.
        Cheque::query()->withoutGlobalScope('company')
            ->where('school_id', $left->schoolId)
            ->where('fee_receipt_id', $left->receiptId)
            ->update(['amount' => $left->totalAmount, 'voucher_id' => $voucher->id, 'updated_at' => now()]);
    }

    /** @return Collection<int, Voucher> every voucher of the receipt, with the reversals, in any company */
    private function of(int $receiptId): Collection
    {
        // scope-exempt: across this school's companies on purpose; the school scope still applies.
        $query = fn () => Voucher::query()->withoutGlobalScopes(['company', Voucher::NOT_REMOVED]);
        $found = $query()->where('source_type', 'fee_receipt')->where('source_id', $receiptId)->get();

        do {
            $before = $found->count();
            $ids = $found->pluck('id');
            $found = $found->merge($query()
                ->where(fn ($q) => $q->whereIn('reversal_of_id', $ids)->orWhereIn('altered_from_id', $ids))
                ->get())->unique('id')->values();
        } while ($found->count() > $before);

        return $found;
    }
}
