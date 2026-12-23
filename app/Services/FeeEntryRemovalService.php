<?php

namespace App\Services;

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Exceptions\DomainRefusal;
use App\Models\FeeEntryDeletion;
use App\Models\FeeLedgerEntry;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptLine;
use App\Models\Inventory\StockHandoverDue;
use App\Models\User;
use App\Services\Accounts\FeeVoucherRemovalService;
use App\Support\Access\Abilities;
use App\Support\Fees\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a fee entry (owner, 2026-12-02), for the admin and the principal
 * and whoever they give it to.
 *
 * For a wrong entry: it goes from everywhere - the receipt lists, the reports,
 * the parents' app, the student's statement and Accounts - and the fee is
 * owed again. Underneath, nothing is erased: the payment is reversed the usual
 * way, and the pair kept out of sight, so every balance stays right. The
 * receipt's number is never used again.
 *
 * A receipt of several fees can lose some of them and keep the rest.
 */
class FeeEntryRemovalService
{
    public const ABILITY = 'fees.entry.delete';

    /** Delete on Reports -> Fee transactions; each page asks for its own. */
    public const TRANSACTIONS = 'reports.fees.transactions:delete';

    /** The relief that can be deleted one by one; a rule's concession and a TC's come off where they were given. */
    public const RELIEF = [
        FeeConcessionReportService::COUNTER,
        FeeConcessionReportService::WAIVER_FEE,
        FeeConcessionReportService::WAIVER_FINE,
    ];

    public function __construct(
        private readonly FeeCollectionService $collection,
        private readonly FeeLedgerService $ledger,
        private readonly FeeConcessionReportService $relief,
        private readonly FeeCalculationService $calculator,
        private readonly ActivityLogger $activity,
        private readonly FeeVoucherRemovalService $vouchers,
    ) {}

    /**
     * What a receipt is made of, each part deleted on its own: its fees, and
     * the advance if it holds one (key 0).
     *
     * @return array<int, array{label: string, amount: float}> receipt line id => part
     */
    public function parts(FeeReceipt $receipt): array
    {
        $receipt->loadMissing('lines.demand');
        $names = app(FeeReceiptGroupsService::class)->names(collect([$receipt]));
        $parts = [];

        foreach ($receipt->lines as $line) {
            $parts[(int) $line->id] = ['label' => $names[$line->id] ?? (string) $line->head_name, 'amount' => $line->total()];
        }

        if ((float) $receipt->advance_amount > 0.004) {
            $parts[0] = ['label' => __('Advance'), 'amount' => (float) $receipt->advance_amount];
        }

        return $parts;
    }

    /**
     * Delete a receipt, or only some of its fees: $only names the parts
     * (parts()), null for all of it. Every part named is the whole receipt.
     *
     * @param  list<int>|null  $only
     */
    public function receipt(FeeReceipt $receipt, string $reason, User $by, ?array $only = null): void
    {
        $reason = $this->check($by, $reason);
        RolloverService::assertOpen($receipt->academic_session_id);

        DB::transaction(function () use ($receipt, $reason, $by, $only) {
            $locked = FeeReceipt::query()->whereKey($receipt->id)->lockForUpdate()->first()
                ?? throw new DomainRefusal(__('That receipt is already deleted.'));

            $this->vouchers->assertRemovable((int) $locked->id);
            $parts = $this->parts($locked);

            if ($only !== null && $parts !== []) {
                $only = array_values(array_unique(array_map('intval', $only)));

                if ($only === [] || array_diff($only, array_keys($parts)) !== []) {
                    throw DomainRefusal::forField('parts', __('Tick the fees to delete.'));
                }

                if (count($only) < count($parts)) {
                    $this->some($locked, array_intersect_key($parts, array_flip($only)), $reason, $by);

                    return;
                }
            }

            $this->record($locked, $parts !== [] ? $parts : [0 => ['label' => __('Advance'), 'amount' => (float) $locked->total_amount]], $reason, $by);

            // Refuses what Cancel refuses, such as a refunded instalment.
            $this->collection->cancel($locked, $reason);

            $locked->update(['removed_at' => now(), 'removed_by' => $by->id, 'remove_reason' => $reason]);

            // In this transaction, not the after-commit listener: a receipt
            // is never gone while its entry stays in the books.
            $this->vouchers->remove(FeeReceiptCancelled::fromReceipt($locked));
            $this->hide($this->collection->entriesOf($locked)->modelKeys());

            $this->activity->log('receipt.deleted', sprintf(
                'Deleted receipt %s for %s (%s) — %s',
                $locked->receipt_no,
                $locked->student?->fullName() ?? 'a student',
                Money::rupees((float) $locked->total_amount),
                $reason,
            ), $locked);
        });
    }

    /**
     * Some of a receipt's fees: each one's payment is reversed and both leave
     * the statement, the receipt is for what is left under the same number,
     * and Accounts carries only that.
     *
     * @param  array<int, array{label: string, amount: float}>  $parts
     */
    private function some(FeeReceipt $receipt, array $parts, string $reason, User $by): void
    {
        if ($receipt->isCancelled()) {
            throw new DomainRefusal(__('This receipt is cancelled. Tick all its fees to delete it.'));
        }

        app(FeeRefundService::class)->assertReceiptCancellable($receipt);

        // A kit waits to be handed out for this money; taking back part of it
        // would leave the store's list wrong.
        if (StockHandoverDue::query()->where('fee_receipt_id', $receipt->id)->exists()) {
            throw new DomainRefusal(__('A store item is linked to this receipt. Tick all its fees to delete the whole receipt.'));
        }

        $this->record($receipt, $parts, $reason, $by);

        $entries = $this->collection->entriesOf($receipt);
        $gone = [];
        $total = $fine = $advance = 0.0;

        foreach ($parts as $lineId => $part) {
            $line = $lineId === 0 ? null : $receipt->lines->firstWhere('id', $lineId);
            $entry = $entries->first(fn (FeeLedgerEntry $e) => ! in_array($e->id, $gone, true)
                && (int) $e->fee_demand_id === (int) $line?->fee_demand_id
                && abs((float) $e->amount + $part['amount']) < 0.005);

            if ($entry === null) {
                throw new DomainRefusal(__(':fee cannot be deleted alone. Tick all the fees to delete the whole receipt.', ['fee' => $part['label']]));
            }

            $this->ledger->reverse($entry, 'Deleted from receipt '.$receipt->receipt_no.': '.$reason);
            $gone[] = $entry->id;
            $total += $part['amount'];
            $line === null ? $advance += $part['amount'] : $fine += (float) $line->fine_amount;
        }

        $old = FeeReceiptCancelled::fromReceipt($receipt->setAttribute('cancel_reason', $reason));
        $receipt->syncOriginalAttribute('cancel_reason');
        $receipt->discardChanges();

        FeeReceiptLine::query()->whereKey(array_keys($parts))->where('fee_receipt_id', $receipt->id)->toBase()->update(['removed_at' => now()]);

        $receipt->update([
            'total_amount' => Money::paise((float) $receipt->total_amount - $total),
            'fine_amount' => Money::paise((float) $receipt->fine_amount - $fine),
            'advance_amount' => Money::paise((float) $receipt->advance_amount - $advance),
        ]);

        $left = FeeReceipt::query()->with('lines', 'student')->findOrFail($receipt->id);
        $this->vouchers->replace($old, FeePaymentRecorded::fromReceipt($left));
        $this->hide($gone);

        if ($left->student !== null) {
            $this->calculator->refresh($left->student, now(), (int) $left->academic_session_id);
        }

        $this->activity->log('receipt.part_deleted', sprintf(
            'Deleted %s (%s) from receipt %s for %s — %s',
            collect($parts)->pluck('label')->implode(', '),
            Money::rupees($total),
            $left->receipt_no,
            $left->student?->fullName() ?? 'a student',
            $reason,
        ), $left);
    }

    /**
     * For Reports -> Deleted fees: each part as it was, before it goes.
     *
     * @param  array<int, array{label: string, amount: float}>  $parts
     */
    private function record(FeeReceipt $receipt, array $parts, string $reason, User $by): void
    {
        foreach ($parts as $lineId => $part) {
            FeeEntryDeletion::create([
                'school_id' => $receipt->school_id,
                'academic_session_id' => $receipt->academic_session_id,
                'student_id' => $receipt->student_id,
                'fee_receipt_id' => $receipt->id,
                'receipt_no' => $receipt->receipt_no,
                'entry_date' => $receipt->receipt_date->toDateString(),
                'kind' => FeeCollectionReportService::RECEIPT,
                'label' => mb_substr($part['label'], 0, 200),
                'mode_id' => $receipt->mode_id,
                'amount' => Money::paise($part['amount']),
                'fine_amount' => $lineId === 0 ? 0 : (float) ($receipt->lines->firstWhere('id', $lineId)?->fine_amount ?? 0),
                'reason' => $reason,
                'deleted_by' => $by->id,
                'deleted_on' => now(),
            ]);
        }
    }

    /**
     * Off the statement: the entries with the reversals that undid them -
     * together nought, so no balance moves. toBase(): the model refuses every
     * change, and this one changes no amount.
     *
     * @param  list<int>  $ids
     */
    private function hide(array $ids): void
    {
        FeeLedgerEntry::query()
            ->where(fn ($q) => $q->whereIn('id', $ids)->orWhereIn('reversal_of_id', $ids))
            ->toBase()
            ->update(['removed_at' => now()]);
    }

    public function relief(FeeLedgerEntry $entry, string $reason, User $by): void
    {
        $reason = $this->check($by, $reason);
        RolloverService::assertOpen($entry->academic_session_id);

        if (! in_array($entry->type, [FeeLedgerEntry::CONCESSION, FeeLedgerEntry::WAIVER], true)
            || $entry->isReversal()
            || $entry->reference_type === FeeLedgerEntry::REF_RTE_SHORTFALL
            || ! in_array($this->relief->kindOf($entry), self::RELIEF, true)) {
            throw new DomainRefusal(__('This entry cannot be deleted here. Take it off where it was given.'));
        }

        DB::transaction(function () use ($entry, $reason, $by) {
            // One at a time for a student, so two clicks post one reversal.
            $student = $entry->student()->lockForUpdate()->first();
            // Already deleted by somebody else meanwhile.
            if (FeeLedgerEntry::query()->whereKey($entry->id)->doesntExist()) {
                throw new DomainRefusal(__('That entry is already deleted.'));
            }

            $kind = $this->relief->kindOf($entry);

            FeeEntryDeletion::create([
                'school_id' => $entry->school_id,
                'academic_session_id' => $entry->academic_session_id,
                'student_id' => $entry->student_id,
                'entry_date' => $entry->value_date->toDateString(),
                'kind' => $kind,
                'label' => mb_substr(implode(' — ', array_filter([$entry->demand?->head?->name, $entry->demand?->instalmentLabel()])) ?: __(FeeCollectionReportService::TYPES[$kind]), 0, 200),
                'amount' => Money::paise(abs((float) $entry->amount)),
                'reason' => $reason,
                'deleted_by' => $by->id,
                'deleted_on' => now(),
            ]);

            $this->ledger->reverse($entry, 'Deleted: '.$reason);
            $this->hide([$entry->id]);

            if ($student !== null) {
                $this->calculator->refresh($student, now(), (int) $entry->academic_session_id);
            }

            $this->activity->log('fee.relief_deleted', sprintf(
                'Deleted a relief of %s for %s — %s',
                Money::rupees(abs((float) $entry->amount)),
                $student?->fullName() ?? 'a student',
                $reason,
            ), $student);
        });
    }

    private function check(User $by, string $reason): string
    {
        if (! Abilities::allows($by, self::ABILITY) && ! Abilities::allows($by, self::TRANSACTIONS)) {
            throw new AuthorizationException(__('You may not delete fee entries.'));
        }

        $reason = trim($reason);

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 200) {
            throw DomainRefusal::forField('reason', __('Say why this entry is being deleted (3 to 200 letters).'));
        }

        return $reason;
    }
}
