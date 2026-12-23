<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\OpenItemSettlement;
use App\Models\Accounts\VendorProfile;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Support\Accounts\ListSearch;
use App\Support\Fees\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Vendors, their bills and their payments (M10-19, M10-40, M10-42).
 *
 * A vendor is a party ledger under the "Vendors" group plus a profile row.
 * A bill is a purchase voucher (Dr the expense / asset ledgers, Cr the
 * vendor) and an **open item** carrying the bill's own date and number. A
 * payment is a payment voucher (Dr the vendor, Cr cash/bank, Cr TDS payable)
 * whose amount is spread over the bills the accountant ticks; whatever is
 * not spread becomes an advance, itself an open item.
 *
 * Open items are not tied to a financial year (plan §5.9): a February bill
 * paid in May is the same item, aged from February, and the May payment
 * touches no expense of the new year - only the vendor's balance.
 *
 * Every write goes through PostingService. What a bill still owes is its
 * amount minus the sum of its settlements; nothing is stored and mutated.
 */
class VendorService
{
    /** Ageing buckets, in days from the bill's own date. */
    public const BUCKETS = ['0-30' => [0, 30], '31-60' => [31, 60], '61-90' => [61, 90], '90+' => [91, PHP_INT_MAX]];

    public function __construct(
        private readonly PostingService $posting,
        private readonly ChartOfAccountsService $chart,
        private readonly FinancialYearService $years,
        private readonly LedgerBalanceService $balances,
    ) {}

    // ------------------------------------------------------------- vendors

    /** Vendor ledgers of this school, removed ones left out. @return Builder<Ledger> */
    public function vendors(): Builder
    {
        return Ledger::query()
            ->where('kind', Ledger::PARTY)
            ->where('account_group_id', $this->chart->group('vendors')->id);
    }

    /**
     * The Vendors page's list, by name. The search box matches the vendor's
     * name; its phone, email, GSTIN, PAN or notes; one of its bills (number
     * or amount); or one of its vouchers - as the party or on a line - by
     * Voucher::scopeSearch (voucher number, narration, ledgers, amount).
     *
     * @return Builder<Ledger>
     */
    public function listQuery(?string $search = null): Builder
    {
        $term = ListSearch::clean($search);

        return $this->vendors()
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = ListSearch::like($term);
                $amount = ListSearch::amount($term);
                $id = $q->qualifyColumn('id');

                $q->where(function (Builder $w) use ($term, $like, $amount, $id) {
                    $w->where($w->qualifyColumn('name'), 'like', $like)
                        ->orWhereIn($id, VendorProfile::query()
                            ->where(fn (Builder $p) => $p->where('phone', 'like', $like)
                                ->orWhere('email', 'like', $like)
                                ->orWhere('gstin', 'like', $like)
                                ->orWhere('pan', 'like', $like)
                                ->orWhere('notes', 'like', $like))
                            ->select('ledger_id'))
                        ->orWhereIn($id, OpenItem::query()
                            ->where(function (Builder $o) use ($like, $amount) {
                                $o->where('reference', 'like', $like);
                                if ($amount !== null) {
                                    $o->orWhere('amount', $amount);
                                }
                            })
                            ->select('party_ledger_id'))
                        ->orWhereIn($id, Voucher::query()->search($term)->whereNotNull('party_ledger_id')->select('party_ledger_id'))
                        ->orWhereIn($id, VoucherLine::query()
                            ->whereIn('voucher_id', Voucher::query()->search($term)->select('vouchers.id'))
                            ->select('ledger_id'));
                });
            })
            ->orderBy('name');
    }

    /** One vendor ledger, or a refusal. */
    public function vendor(int $ledgerId): Ledger
    {
        return $this->vendors()->whereKey($ledgerId)->first()
            ?? throw DomainRefusal::forField('vendor_id', __('There is no such vendor.'));
    }

    public function profile(Ledger $vendor): ?VendorProfile
    {
        return VendorProfile::query()->where('ledger_id', $vendor->id)->first();
    }

    /**
     * A new vendor: its ledger under "Vendors" and its profile.
     *
     * @param  array<string, mixed>  $data  name, phone, email, address, gstin, pan, tds_rate, notes
     */
    public function createVendor(array $data): Ledger
    {
        $name = $this->vendorName($data, null);

        return DB::transaction(function () use ($name, $data) {
            $ledger = Ledger::query()->create([
                'account_group_id' => $this->chart->group('vendors')->id,
                'name' => $name,
                'kind' => Ledger::PARTY,
                'is_active' => true,
            ]);

            VendorProfile::query()->create(['ledger_id' => $ledger->id] + $this->profileFields($data));

            return $ledger;
        });
    }

    /** @param array<string, mixed> $data */
    public function updateVendor(Ledger $vendor, array $data): Ledger
    {
        $vendor = $this->vendor($vendor->id);
        $name = $this->vendorName($data, $vendor->id);

        return DB::transaction(function () use ($vendor, $name, $data) {
            $vendor->fill(['name' => $name])->save();

            VendorProfile::query()->updateOrCreate(['ledger_id' => $vendor->id], $this->profileFields($data));

            return $vendor;
        });
    }

    /**
     * Remove a vendor (soft). Refused while it has an open bill or advance:
     * the money owed does not disappear with the name.
     */
    public function removeVendor(Ledger $vendor): void
    {
        $vendor = $this->vendor($vendor->id);

        if (OpenItem::query()->where('party_ledger_id', $vendor->id)->open()->exists()) {
            throw new DomainRefusal(__(':name still has open bills or advances. Settle or cancel them before removing the vendor.', ['name' => $vendor->name]));
        }

        DB::transaction(function () use ($vendor) {
            VendorProfile::query()->where('ledger_id', $vendor->id)->first()?->delete();
            $vendor->fill(['is_active' => false])->save();
            $vendor->delete();
        });
    }

    // --------------------------------------------------------------- bills

    /**
     * Book a vendor's bill (PU): Dr each line's ledger, Cr the vendor, and an
     * open item dated the bill's own date.
     *
     * $bill: bill_no, bill_date, lines [{ledger_id, amount, narration?}],
     * narration?, voucher_date? (defaults to bill_date; later only when the
     * bill's own year is closed and it goes to Prior period expense).
     *
     * A bill dated in an earlier year that is still open is booked on its
     * own date (the expense stays in that year). When that year is closed or
     * the month locked, it is refused with the way out (M10-42).
     *
     * @param  array<string, mixed>  $bill
     */
    public function recordBill(int $vendorId, array $bill): OpenItem
    {
        $vendor = $this->vendor($vendorId);

        if (empty($bill['bill_date'])) {
            throw DomainRefusal::forField('bill_date', __('Enter the date printed on the bill.'));
        }

        $billDate = CarbonImmutable::parse($bill['bill_date'])->startOfDay();
        $voucherDate = empty($bill['voucher_date']) ? $billDate : CarbonImmutable::parse($bill['voucher_date'])->startOfDay();

        if ($billDate->isAfter(CarbonImmutable::today())) {
            throw DomainRefusal::forField('bill_date', __('A bill cannot be dated in the future.'));
        }

        if ($voucherDate->lt($billDate)) {
            throw DomainRefusal::forField('voucher_date', __('A bill cannot be booked before the date on it.'));
        }

        $this->assertBillDateOpen($voucherDate, $billDate);

        $reference = trim((string) ($bill['bill_no'] ?? ''));
        if ($reference === '') {
            throw DomainRefusal::forField('bill_no', __('Enter the vendor’s bill number.'));
        }

        $duplicate = OpenItem::query()
            ->where('party_ledger_id', $vendor->id)
            ->where('kind', OpenItem::BILL)
            ->where('reference', $reference)
            ->where('status', '!=', OpenItem::CANCELLED)
            ->exists();

        if ($duplicate) {
            throw DomainRefusal::forField('bill_no', __('Bill :no of :vendor is already booked.', ['no' => $reference, 'vendor' => $vendor->name]));
        }

        [$lines, $total] = $this->billLines($bill['lines'] ?? []);
        $lines[] = ['ledger_id' => $vendor->id, 'credit' => $total];

        $narration = trim((string) ($bill['narration'] ?? ''));

        return DB::transaction(function () use ($vendor, $voucherDate, $billDate, $reference, $lines, $total, $narration) {
            $voucher = $this->posting->post([
                'type' => Voucher::PURCHASE,
                'voucher_date' => $voucherDate->toDateString(),
                'party_ledger_id' => $vendor->id,
                'narration' => mb_substr(__('Bill :no of :date', ['no' => $reference, 'date' => $billDate->format('d/m/Y')]).($narration !== '' ? ' — '.$narration : ''), 0, 500),
                'source_type' => 'vendor_bill',
            ], $lines);

            return OpenItem::query()->create([
                'party_ledger_id' => $vendor->id,
                'voucher_id' => $voucher->id,
                'kind' => OpenItem::BILL,
                'item_date' => $billDate->toDateString(),
                'reference' => $reference,
                'amount' => $total,
                'status' => OpenItem::OPEN,
            ]);
        });
    }

    /**
     * Cancel a bill booked by mistake: reverse its voucher and close the
     * item. Refused once anything has been paid or adjusted against it.
     */
    public function cancelBill(OpenItem $bill, string $reason): Voucher
    {
        return DB::transaction(function () use ($bill, $reason) {
            /** @var OpenItem $item */
            $item = OpenItem::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if ($item->kind !== OpenItem::BILL) {
                throw new DomainRefusal(__('Only a bill can be cancelled here. An advance goes when its payment is cancelled.'));
            }

            if ($item->status === OpenItem::CANCELLED) {
                return $item->voucher()->firstOrFail()->reversal()->firstOrFail();
            }

            if (bccomp($this->settled($item), '0', 2) !== 0) {
                throw new DomainRefusal(__('Bill :no has payments against it. Cancel those payments first.', ['no' => $item->reference]));
            }

            $reversal = $this->posting->cancel($item->voucher()->firstOrFail(), $reason);
            $item->fill(['status' => OpenItem::CANCELLED])->save();

            return $reversal;
        });
    }

    // ------------------------------------------------------------ payments

    /**
     * Pay a vendor (PV): Dr the vendor with the whole amount, Cr the cash or
     * bank ledger with what left the account, Cr TDS payable with what was
     * deducted.
     *
     * $pay: date, through_ledger_id, amount (gross, before TDS), tds_amount?,
     * allocations [open_item_id => amount] over the vendor's open bills of
     * any year, narration?, reference? (cheque / UTR).
     *
     * What the allocations do not cover becomes an advance to the vendor.
     *
     * @param  array<string, mixed>  $pay
     */
    public function payVendor(int $vendorId, array $pay): Voucher
    {
        $vendor = $this->vendor($vendorId);

        $amount = PostingService::amount($pay['amount'] ?? null);
        if (bccomp($amount, '0', 2) <= 0) {
            throw DomainRefusal::forField('amount', __('Enter the amount paid.'));
        }

        $tds = PostingService::amount($pay['tds_amount'] ?? null);
        if (bccomp($tds, '0', 2) < 0 || bccomp($tds, $amount, 2) >= 0) {
            throw DomainRefusal::forField('tds_amount', __('TDS must be less than the amount paid.'));
        }

        $through = Ledger::query()->whereKey((int) ($pay['through_ledger_id'] ?? 0))->first();
        if ($through === null || ! $through->isMoney() || ! $through->is_active) {
            throw DomainRefusal::forField('through_ledger_id', __('Choose the cash or bank account the money was paid from.'));
        }

        if (empty($pay['date'])) {
            throw DomainRefusal::forField('date', __('Enter the date of the payment.'));
        }
        $date = CarbonImmutable::parse($pay['date'])->startOfDay();
        if ($date->isAfter(CarbonImmutable::today())) {
            throw DomainRefusal::forField('date', __('A payment cannot be dated in the future.'));
        }

        $allocations = [];
        foreach ((array) ($pay['allocations'] ?? []) as $itemId => $value) {
            $value = PostingService::amount($value);
            if (bccomp($value, '0', 2) < 0) {
                throw DomainRefusal::forField('allocations', __('An amount against a bill cannot be negative.'));
            }
            if (bccomp($value, '0', 2) > 0) {
                $allocations[(int) $itemId] = $value;
            }
        }

        $allocated = array_reduce($allocations, fn (string $sum, string $v) => bcadd($sum, $v, 2), '0.00');
        if (bccomp($allocated, $amount, 2) > 0) {
            throw DomainRefusal::forField('allocations', __('The bills ticked add up to :allocated, more than the :amount being paid.', [
                'allocated' => self::rupees($allocated), 'amount' => self::rupees($amount),
            ]));
        }

        $advance = bcsub($amount, $allocated, 2);
        $paid = bcsub($amount, $tds, 2);

        return DB::transaction(function () use ($vendor, $through, $date, $amount, $tds, $paid, $allocations, $advance, $pay) {
            // Lock the bills being paid: two accountants paying the same bill
            // at once must not both clear it.
            $items = OpenItem::query()
                ->whereIn('id', array_keys($allocations))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $refs = [];
            foreach ($allocations as $itemId => $value) {
                $item = $items->get($itemId);

                if ($item === null || (int) $item->party_ledger_id !== $vendor->id || $item->kind !== OpenItem::BILL || $item->status !== OpenItem::OPEN) {
                    throw DomainRefusal::forField('allocations', __('One of the bills ticked is not an open bill of :vendor. Reload and try again.', ['vendor' => $vendor->name]));
                }

                $remaining = $this->remaining($item);
                if (bccomp($value, $remaining, 2) > 0) {
                    throw DomainRefusal::forField('allocations', __('Bill :no has only :left left to pay.', ['no' => $item->reference, 'left' => self::rupees($remaining)]));
                }

                $refs[] = $item->reference;
            }

            $narration = trim((string) ($pay['narration'] ?? ''));
            if ($narration === '') {
                $narration = $refs === []
                    ? __('Advance to :vendor', ['vendor' => $vendor->name])
                    : __('Payment to :vendor against bill :bills', ['vendor' => $vendor->name, 'bills' => implode(', ', $refs)]);
            }
            $reference = trim((string) ($pay['reference'] ?? ''));
            if ($reference !== '') {
                $narration .= ' ('.$reference.')';
            }

            $lines = [
                ['ledger_id' => $vendor->id, 'debit' => $amount],
                ['ledger_id' => $through->id, 'credit' => $paid],
            ];
            if (bccomp($tds, '0', 2) > 0) {
                $lines[] = ['ledger' => 'tds_payable', 'credit' => $tds, 'narration' => __('TDS on payment to :vendor', ['vendor' => $vendor->name])];
            }

            $voucher = $this->posting->post([
                'type' => Voucher::PAYMENT,
                'voucher_date' => $date->toDateString(),
                'party_ledger_id' => $vendor->id,
                'narration' => mb_substr($narration, 0, 500),
                'source_type' => 'vendor_payment',
            ], $lines);

            foreach ($allocations as $itemId => $value) {
                $this->settle($items->get($itemId), $value, $voucher->id, $date);
            }

            if (bccomp($advance, '0', 2) > 0) {
                OpenItem::query()->create([
                    'party_ledger_id' => $vendor->id,
                    'voucher_id' => $voucher->id,
                    'kind' => OpenItem::ADVANCE,
                    'item_date' => $date->toDateString(),
                    'reference' => $voucher->number,
                    'amount' => $advance,
                    'status' => OpenItem::OPEN,
                ]);
            }

            return $voucher;
        });
    }

    /**
     * Cancel a vendor payment: reverse its voucher, take its settlements back
     * (negative settlements, append-only) and drop the advance it made.
     * Refused when that advance has since been set against a bill.
     */
    public function cancelPayment(Voucher $payment, string $reason): Voucher
    {
        if ($payment->source_type !== 'vendor_payment') {
            throw new DomainRefusal(__('This is not a vendor payment.'));
        }

        return DB::transaction(function () use ($payment, $reason) {
            $already = Voucher::query()->whereKey($payment->id)->value('status') === Voucher::CANCELLED;
            if (! $already) {
                $this->assertBillwiseReleasable($payment);
            }

            $reversal = $this->posting->cancel($payment, $reason);

            if (! $already) {
                $this->releaseBillwise($payment, $reversal);
            }

            return $reversal;
        });
    }

    /**
     * Set an advance already paid against a bill. No money moves - both sit
     * on the vendor's ledger already - so this writes settlements only.
     */
    public function applyAdvance(OpenItem $advance, OpenItem $bill, string|int|float $amount, CarbonInterface|string|null $on = null): void
    {
        $amount = PostingService::amount($amount);
        $on = CarbonImmutable::parse($on ?? CarbonImmutable::today())->startOfDay();

        if (bccomp($amount, '0', 2) <= 0) {
            throw DomainRefusal::forField('amount', __('Enter the amount to adjust.'));
        }

        DB::transaction(function () use ($advance, $bill, $amount, $on) {
            $items = OpenItem::query()->whereIn('id', [$advance->id, $bill->id])->lockForUpdate()->get()->keyBy('id');
            $adv = $items->get($advance->id);
            $bil = $items->get($bill->id);

            if ($adv === null || $bil === null || $adv->kind !== OpenItem::ADVANCE || $bil->kind !== OpenItem::BILL
                || (int) $adv->party_ledger_id !== (int) $bil->party_ledger_id
                || $adv->status !== OpenItem::OPEN || $bil->status !== OpenItem::OPEN) {
                throw new DomainRefusal(__('Choose an open advance and an open bill of the same vendor.'));
            }

            if (bccomp($amount, $this->remaining($adv), 2) > 0 || bccomp($amount, $this->remaining($bil), 2) > 0) {
                throw DomainRefusal::forField('amount', __('That is more than is left on the advance or the bill.'));
            }

            $this->settle($adv, $amount, null, $on);
            $this->settle($bil, $amount, null, $on);
        });
    }

    /**
     * Set every open advance of a vendor against its oldest open bills.
     * Returns what was adjusted.
     */
    public function applyAdvances(int $vendorId, CarbonInterface|string|null $on = null): string
    {
        $vendor = $this->vendor($vendorId);
        $done = '0.00';

        $items = OpenItem::query()->where('party_ledger_id', $vendor->id)->open()->orderBy('item_date')->orderBy('id')->get();
        $bills = $items->where('kind', OpenItem::BILL)->values();

        foreach ($items->where('kind', OpenItem::ADVANCE) as $advance) {
            foreach ($bills as $bill) {
                $bill->refresh();
                $advance->refresh();

                if ($bill->status !== OpenItem::OPEN || $advance->status !== OpenItem::OPEN) {
                    continue;
                }

                $take = $this->min($this->remaining($advance), $this->remaining($bill));
                if (bccomp($take, '0', 2) > 0) {
                    $this->applyAdvance($advance, $bill, $take, $on);
                    $done = bcadd($done, $take, 2);
                }
            }
        }

        return $done;
    }

    /**
     * Settle what is left on a bill as a discount the vendor gave (M10-42):
     * JV Dr the vendor, Cr Discount received. The caller checks the
     * principal's approval (accounts.approve).
     */
    public function settleWithDiscount(OpenItem $bill, CarbonInterface|string $on, string $reason): Voucher
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why the vendor let the balance go.'));
        }

        $on = CarbonImmutable::parse($on)->startOfDay();

        return DB::transaction(function () use ($bill, $on, $reason) {
            /** @var OpenItem $item */
            $item = OpenItem::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if ($item->kind !== OpenItem::BILL || $item->status !== OpenItem::OPEN) {
                throw new DomainRefusal(__('Only an open bill can be settled with a discount.'));
            }

            $left = $this->remaining($item);
            $vendor = $this->vendor($item->party_ledger_id);

            $voucher = $this->posting->post([
                'type' => Voucher::JOURNAL,
                'voucher_date' => $on->toDateString(),
                'party_ledger_id' => $vendor->id,
                'narration' => mb_substr(__('Discount on bill :no of :vendor: :reason', ['no' => $item->reference, 'vendor' => $vendor->name, 'reason' => $reason]), 0, 500),
                'source_type' => 'vendor_discount',
                'source_id' => $item->id,
            ], [
                ['ledger_id' => $vendor->id, 'debit' => $left],
                ['ledger' => 'discount_received', 'credit' => $left],
            ]);

            $this->settle($item, $left, $voucher->id, $on);

            return $voucher;
        });
    }

    // ------------------------------------------------------ bill-wise (T3)

    /**
     * Bill-wise details of one vendor line of a voucher (M10-68, Tally's
     * New Ref / Agst Ref / Advance), written after the voucher is posted and
     * inside the caller's transaction.
     *
     * The rule follows the side of the vendor's line, never the voucher type,
     * so Payment, Journal, Purchase, Debit Note and Credit Note all share it:
     *
     *   Dr the vendor (a payment, a debit note): Agst Ref settles an open
     *   **bill**; Advance / New Ref - and whatever is left over - becomes an
     *   advance, an open item of its own.
     *
     *   Cr the vendor (a purchase, a credit note): New Ref - and whatever is
     *   left over - becomes a new **bill** (reference: the bill number, else
     *   the voucher number); Agst Ref uses up an open advance.
     *
     * So every rupee on the vendor's ledger stays on an open item, and the
     * outstanding list keeps agreeing with the ledger.
     *
     * $refs: each ['kind' => agst|new|advance, 'open_item_id' => ?int,
     * 'reference' => ?string, 'amount' => string].
     *
     * @param  list<array<string, mixed>>  $refs
     *
     * @throws DomainRefusal
     */
    public function applyBillwise(Voucher $voucher, int $vendorId, string $side, string $lineAmount, array $refs): void
    {
        $vendor = $this->vendor($vendorId);
        $debit = $side === 'Dr';
        $date = CarbonImmutable::parse($voucher->voucher_date)->startOfDay();
        $againstKind = $debit ? OpenItem::BILL : OpenItem::ADVANCE;

        $against = [];
        $fresh = [];
        $total = '0.00';

        foreach (array_values($refs) as $ref) {
            $amount = PostingService::amount($ref['amount'] ?? null);
            if (bccomp($amount, '0', 2) === 0) {
                continue;
            }
            if (bccomp($amount, '0', 2) < 0) {
                throw DomainRefusal::forField('refs', __('A bill-wise amount cannot be negative.'));
            }

            $kind = (string) ($ref['kind'] ?? '');
            if ($kind === 'agst') {
                $id = (int) ($ref['open_item_id'] ?? 0);
                $against[$id] = bcadd($against[$id] ?? '0.00', $amount, 2);
            } elseif ($kind === 'new' || ($kind === 'advance' && $debit)) {
                $fresh[] = ['reference' => trim((string) ($ref['reference'] ?? '')), 'amount' => $amount];
            } else {
                throw DomainRefusal::forField('refs', __('An advance is paid with a debit to :vendor. On the credit side, use New Ref for a bill.', ['vendor' => $vendor->name]));
            }

            $total = bcadd($total, $amount, 2);
        }

        if (bccomp($total, $lineAmount, 2) > 0) {
            throw DomainRefusal::forField('refs', __('The bills for :vendor add up to :allocated, more than the :amount on the line.', [
                'vendor' => $vendor->name, 'allocated' => self::rupees($total), 'amount' => self::rupees($lineAmount),
            ]));
        }

        // Whatever the accountant did not place stays on account.
        $left = bcsub($lineAmount, $total, 2);
        if (bccomp($left, '0', 2) > 0) {
            $fresh[] = ['reference' => '', 'amount' => $left];
        }

        $items = OpenItem::query()->whereIn('id', array_keys($against))->lockForUpdate()->get()->keyBy('id');

        foreach ($against as $id => $amount) {
            $item = $items->get($id);

            if ($item === null || (int) $item->party_ledger_id !== $vendor->id || $item->kind !== $againstKind || $item->status !== OpenItem::OPEN) {
                throw DomainRefusal::forField('refs', $debit
                    ? __('One of the bills picked is not an open bill of :vendor. Reload and try again.', ['vendor' => $vendor->name])
                    : __('One of the advances picked is not an open advance of :vendor. Reload and try again.', ['vendor' => $vendor->name]));
            }

            $remaining = $this->remaining($item);
            if (bccomp($amount, $remaining, 2) > 0) {
                throw DomainRefusal::forField('refs', __(':ref has only :left pending.', ['ref' => $item->reference ?? $voucher->number, 'left' => self::rupees($remaining)]));
            }

            $this->settle($item, $amount, $voucher->id, $date);
        }

        foreach ($fresh as $new) {
            $reference = $new['reference'] !== '' ? mb_substr($new['reference'], 0, 60) : $voucher->number;

            if (! $debit && $new['reference'] !== '') {
                $taken = OpenItem::query()
                    ->where('party_ledger_id', $vendor->id)
                    ->where('kind', OpenItem::BILL)
                    ->where('reference', $reference)
                    ->where('status', '!=', OpenItem::CANCELLED)
                    ->exists();

                if ($taken) {
                    throw DomainRefusal::forField('refs', __('Bill :no of :vendor is already booked.', ['no' => $reference, 'vendor' => $vendor->name]));
                }
            }

            OpenItem::query()->create([
                'party_ledger_id' => $vendor->id,
                'voucher_id' => $voucher->id,
                'kind' => $debit ? OpenItem::ADVANCE : OpenItem::BILL,
                'item_date' => $date->toDateString(),
                'reference' => $reference,
                'amount' => $new['amount'],
                'status' => OpenItem::OPEN,
            ]);
        }
    }

    /**
     * Undo what a voucher did bill-wise, for its cancellation or Alter:
     * negative settlements (append-only) give back what it settled, dated
     * with the reversal, and the bills and advances it opened are cancelled.
     * Refused when one of those has since been paid or used.
     *
     * Call inside the caller's transaction, before or after PostingService
     * cancels the voucher; $reversal is the voucher the take-back is filed
     * under.
     *
     * @throws DomainRefusal
     */
    public function releaseBillwise(Voucher $voucher, Voucher $reversal): void
    {
        $this->assertBillwiseReleasable($voucher);

        $settled = OpenItemSettlement::query()
            ->where('voucher_id', $voucher->id)
            ->selectRaw('open_item_id, SUM(amount) AS total')
            ->groupBy('open_item_id')
            ->toBase()
            ->get();

        foreach ($settled as $row) {
            if (bccomp((string) $row->total, '0', 2) === 0) {
                continue;
            }
            $item = OpenItem::query()->whereKey($row->open_item_id)->lockForUpdate()->firstOrFail();
            $this->settle($item, bcsub('0', (string) $row->total, 2), $reversal->id, CarbonImmutable::parse($reversal->voucher_date));
        }

        OpenItem::query()->where('voucher_id', $voucher->id)->where('status', '!=', OpenItem::CANCELLED)->lockForUpdate()->get()
            ->each(fn (OpenItem $item) => $item->fill(['status' => OpenItem::CANCELLED])->save());
    }

    /**
     * Refuses when a bill or advance this voucher opened has since been paid
     * or used by another entry: undoing it would leave that entry pointing at
     * nothing.
     *
     * @throws DomainRefusal
     */
    public function assertBillwiseReleasable(Voucher $voucher): void
    {
        $opened = OpenItem::query()->where('voucher_id', $voucher->id)->where('status', '!=', OpenItem::CANCELLED)->lockForUpdate()->get();

        foreach ($opened as $item) {
            $byOthers = OpenItemSettlement::query()
                ->where('open_item_id', $item->id)
                ->where(fn ($q) => $q->whereNull('voucher_id')->orWhere('voucher_id', '!=', $voucher->id))
                ->sum('amount');

            if (bccomp((string) $byOthers, '0', 2) !== 0) {
                throw new DomainRefusal($item->kind === OpenItem::ADVANCE
                    ? __('The advance from :number is already set against a bill. Undo that first.', ['number' => $voucher->number])
                    : __('Bill :no from :number has payments against it. Cancel those payments first.', ['no' => $item->reference, 'number' => $voucher->number]));
            }
        }
    }

    /**
     * A vendor's pending bills and advances for the voucher screen, oldest
     * first, each tagged where it came from (Opening, Purchase, Advance).
     *
     * $exceptVoucherId: the voucher being altered - what it settled counts as
     * still pending, and the items it opened are left out, because the Alter
     * undoes both before it posts again.
     *
     * @return list<array{id: int, kind: string, source: string, reference: string, date: string, amount: string, pending: string, this_voucher: string}>
     */
    public function pendingItems(int $vendorId, ?int $exceptVoucherId = null): array
    {
        $items = OpenItem::query()
            ->where('party_ledger_id', $vendorId)
            ->where('status', '!=', OpenItem::CANCELLED)
            ->when($exceptVoucherId !== null, fn ($q) => $q->where('voucher_id', '!=', $exceptVoucherId))
            ->with('voucher:id,source_type')
            ->orderBy('item_date')
            ->orderBy('id')
            ->get();

        $settled = $this->settledByItem($items->modelKeys());
        $mine = $exceptVoucherId === null ? [] : OpenItemSettlement::query()
            ->whereIn('open_item_id', $items->modelKeys())
            ->where('voucher_id', $exceptVoucherId)
            ->selectRaw('open_item_id, SUM(amount) AS total')
            ->groupBy('open_item_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->open_item_id => bcadd((string) $r->total, '0', 2)])
            ->all();

        $out = [];
        foreach ($items as $item) {
            $thisVoucher = $mine[$item->id] ?? '0.00';
            $pending = bcadd(bcsub((string) $item->amount, $settled[$item->id] ?? '0.00', 2), $thisVoucher, 2);

            if (bccomp($pending, '0', 2) <= 0) {
                continue;
            }

            $out[] = [
                'id' => $item->id,
                'kind' => $item->kind,
                'source' => $item->kind === OpenItem::ADVANCE ? 'advance'
                    : ($item->voucher?->source_type === OpeningBalanceService::SOURCE_TYPE ? 'opening' : 'purchase'),
                'reference' => (string) $item->reference,
                'date' => $item->item_date->toDateString(),
                'amount' => bcadd((string) $item->amount, '0', 2),
                'pending' => $pending,
                'this_voucher' => $thisVoucher,
            ];
        }

        return $out;
    }

    /** Is this ledger a vendor (bill-wise is kept for it)? */
    public function isVendor(int $ledgerId): bool
    {
        return $this->vendors()->whereKey($ledgerId)->exists();
    }

    // ------------------------------------------------------------- reading

    /** What has been settled on an item so far (net of cancelled payments). */
    public function settled(OpenItem $item, CarbonInterface|string|null $asOf = null): string
    {
        $sum = OpenItemSettlement::query()
            ->where('open_item_id', $item->id)
            ->when($asOf !== null, fn ($q) => $q->whereDate('settled_on', '<=', CarbonImmutable::parse($asOf)->toDateString()))
            ->sum('amount');

        return bcadd((string) $sum, '0', 2);
    }

    public function remaining(OpenItem $item, CarbonInterface|string|null $asOf = null): string
    {
        return bcsub((string) $item->amount, $this->settled($item, $asOf), 2);
    }

    /**
     * A vendor's open bills and advances across every financial year, oldest
     * first, each with what is left, its age and the year it belongs to.
     *
     * @return list<array{item: OpenItem, settled: string, remaining: string, age_days: int, year: string, previous_year: bool}>
     */
    public function outstanding(int $vendorId, CarbonInterface|string|null $asOf = null): array
    {
        $asOf = CarbonImmutable::parse($asOf ?? CarbonImmutable::today())->startOfDay();
        $currentYear = FinancialYearService::bounds($asOf)[2];

        $items = OpenItem::query()
            ->where('party_ledger_id', $vendorId)
            ->where('status', '!=', OpenItem::CANCELLED)
            ->whereDate('item_date', '<=', $asOf->toDateString())
            ->with('voucher')
            ->orderBy('item_date')
            ->orderBy('id')
            ->get();

        $settled = $this->settledByItem($items->modelKeys(), $asOf);
        $out = [];

        foreach ($items as $item) {
            $paid = $settled[$item->id] ?? '0.00';
            $left = bcsub((string) $item->amount, $paid, 2);

            if (bccomp($left, '0', 2) <= 0) {
                continue;
            }

            $year = FinancialYearService::bounds($item->item_date)[2];
            $out[] = [
                'item' => $item,
                'settled' => $paid,
                'remaining' => $left,
                'age_days' => (int) $item->item_date->diffInDays($asOf),
                'year' => $year,
                'previous_year' => $year !== $currentYear,
            ];
        }

        return $out;
    }

    /**
     * Per vendor: open bills, open advances, net owed, and the oldest open
     * bill's date - for the vendors list, in two queries.
     *
     * @param  list<int>  $vendorIds
     * @return array<int, array{bills: string, advances: string, net: string, oldest: ?string}>
     */
    public function summaries(array $vendorIds): array
    {
        $out = [];
        foreach ($vendorIds as $id) {
            $out[$id] = ['bills' => '0.00', 'advances' => '0.00', 'net' => '0.00', 'oldest' => null];
        }

        if ($vendorIds === []) {
            return $out;
        }

        $items = OpenItem::query()
            ->whereIn('party_ledger_id', $vendorIds)
            ->open()
            ->get(['id', 'party_ledger_id', 'kind', 'item_date', 'amount']);

        $settled = $this->settledByItem($items->modelKeys());

        foreach ($items as $item) {
            $left = bcsub((string) $item->amount, $settled[$item->id] ?? '0.00', 2);
            $row = &$out[$item->party_ledger_id];

            if ($item->kind === OpenItem::BILL) {
                $row['bills'] = bcadd($row['bills'], $left, 2);
                $date = $item->item_date->toDateString();
                $row['oldest'] = $row['oldest'] === null || $date < $row['oldest'] ? $date : $row['oldest'];
            } else {
                $row['advances'] = bcadd($row['advances'], $left, 2);
            }

            $row['net'] = bcsub($row['bills'], $row['advances'], 2);
            unset($row);
        }

        return $out;
    }

    /**
     * Open bills by age as of a date, counted from each bill's own date - a
     * new financial year does not reset it. One vendor, or all of them.
     *
     * @return array{buckets: array<string, string>, total: string}
     */
    public function ageing(?int $vendorId, CarbonInterface|string|null $asOf = null): array
    {
        $asOf = CarbonImmutable::parse($asOf ?? CarbonImmutable::today())->startOfDay();
        $buckets = array_fill_keys(array_keys(self::BUCKETS), '0.00');
        $total = '0.00';

        $items = OpenItem::query()
            ->when($vendorId !== null, fn ($q) => $q->where('party_ledger_id', $vendorId))
            ->where('kind', OpenItem::BILL)
            ->where('status', '!=', OpenItem::CANCELLED)
            ->whereDate('item_date', '<=', $asOf->toDateString())
            ->get(['id', 'item_date', 'amount']);

        $settled = $this->settledByItem($items->modelKeys(), $asOf);

        foreach ($items as $item) {
            $left = bcsub((string) $item->amount, $settled[$item->id] ?? '0.00', 2);
            if (bccomp($left, '0', 2) <= 0) {
                continue;
            }

            $bucket = self::bucket((int) $item->item_date->diffInDays($asOf));
            $buckets[$bucket] = bcadd($buckets[$bucket], $left, 2);
            $total = bcadd($total, $left, 2);
        }

        return ['buckets' => $buckets, 'total' => $total];
    }

    /** The bucket an age in days falls in: '0-30', '31-60', '61-90', '90+'. */
    public static function bucket(int $days): string
    {
        foreach (self::BUCKETS as $key => [$from, $to]) {
            if ($days >= $from && $days <= $to) {
                return $key;
            }
        }

        return '90+';
    }

    /**
     * The vendor's ledger statement (debit positive: a vendor owed money reads
     * as a credit balance).
     *
     * @return array{opening: string, closing: string, rows: list<array<string, mixed>>}
     */
    public function statement(int $vendorId, CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        return $this->balances->statement($this->vendor($vendorId)->id, $from, $to);
    }

    /**
     * The vendor's statement one page at a time (LedgerBalanceService::statementPage()).
     *
     * @return array{opening: string, closing: string, total: int, lines: LengthAwarePaginator}
     */
    public function statementPage(int $vendorId, CarbonInterface|string $from, CarbonInterface|string $to, ?string $search, int $perPage, string $pageName): array
    {
        return $this->balances->statementPage($this->vendor($vendorId)->id, $from, $to, $search, $perPage, $pageName);
    }

    public function balance(int $vendorId): string
    {
        return $this->balances->balance($vendorId);
    }

    /**
     * Ledgers a bill may be booked to: expenses and assets (stock, furniture,
     * computers) - never cash, bank or another party.
     *
     * @return Builder<Ledger>
     */
    public function billLedgers(): Builder
    {
        $this->chart->ensureInstalled();

        return Ledger::query()
            ->active()
            ->ofKind(Ledger::GENERAL)
            ->ofNature(AccountGroup::EXPENSE, AccountGroup::ASSET)
            ->orderBy('name');
    }

    /** The FY name a date falls in: '2025-26'. */
    public static function yearName(CarbonInterface|string $date): string
    {
        return FinancialYearService::bounds($date)[2];
    }

    /** "₹40,000.00", from a two-decimal string. */
    public static function rupees(string $amount): string
    {
        return Money::rupees((float) $amount);
    }

    // ------------------------------------------------------------ internal

    /**
     * Refuses a bill whose date cannot take an entry, with the way out:
     * unlock the month, or - when the year is closed - book it today against
     * Prior period expense, keeping the bill's own date.
     */
    private function assertBillDateOpen(CarbonImmutable $voucherDate, CarbonImmutable $billDate): void
    {
        $year = $this->years->forDate($voucherDate);

        if ($year->status === FinancialYear::CLOSED) {
            throw DomainRefusal::forField('bill_date', __('The financial year :year is closed. Book this bill on today’s date against “Prior period expense”, keeping :date as the bill date.', [
                'year' => $year->name, 'date' => $billDate->format('d/m/Y'),
            ]));
        }

        if ($this->years->isMonthLocked($voucherDate)) {
            throw DomainRefusal::forField('bill_date', __(':month is locked. Ask the principal to unlock it, or book the bill on today’s date against “Prior period expense”.', [
                'month' => $voucherDate->format('F Y'),
            ]));
        }
    }

    /**
     * @param  array<int|string, mixed>  $lines
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private function billLines(array $lines): array
    {
        $allowed = $this->billLedgers()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $out = [];
        $total = '0.00';

        foreach (array_values($lines) as $i => $line) {
            $amount = PostingService::amount($line['amount'] ?? null);
            $ledgerId = (int) ($line['ledger_id'] ?? 0);

            if ($ledgerId === 0 && bccomp($amount, '0', 2) === 0) {
                continue;
            }

            if (! in_array($ledgerId, $allowed, true)) {
                throw DomainRefusal::forField("lines.{$i}.ledger_id", __('Choose what the bill was for — an expense or an asset.'));
            }

            if (bccomp($amount, '0', 2) <= 0) {
                throw DomainRefusal::forField("lines.{$i}.amount", __('Enter an amount more than zero.'));
            }

            $narration = trim((string) ($line['narration'] ?? ''));
            $out[] = ['ledger_id' => $ledgerId, 'debit' => $amount] + ($narration !== '' ? ['narration' => mb_substr($narration, 0, 200)] : []);
            $total = bcadd($total, $amount, 2);
        }

        if ($out === []) {
            throw DomainRefusal::forField('lines', __('Add at least one line: what the bill was for and how much.'));
        }

        return [$out, $total];
    }

    private function settle(OpenItem $item, string $amount, ?int $voucherId, CarbonImmutable $on): void
    {
        OpenItemSettlement::query()->create([
            'open_item_id' => $item->id,
            'voucher_id' => $voucherId,
            'settled_on' => $on->toDateString(),
            'amount' => $amount,
        ]);

        $left = $this->remaining($item);
        $status = bccomp($left, '0', 2) <= 0 ? OpenItem::SETTLED : OpenItem::OPEN;

        if ($item->status !== $status) {
            $item->fill(['status' => $status])->save();
        }
    }

    /**
     * @param  list<int>  $itemIds
     * @return array<int, string>
     */
    private function settledByItem(array $itemIds, ?CarbonImmutable $asOf = null): array
    {
        if ($itemIds === []) {
            return [];
        }

        return OpenItemSettlement::query()
            ->whereIn('open_item_id', $itemIds)
            ->when($asOf !== null, fn ($q) => $q->whereDate('settled_on', '<=', $asOf->toDateString()))
            ->selectRaw('open_item_id, SUM(amount) AS total')
            ->groupBy('open_item_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->open_item_id => bcadd((string) $r->total, '0', 2)])
            ->all();
    }

    /** @param array<string, mixed> $data */
    private function vendorName(array $data, ?int $exceptId): string
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Enter the vendor’s name.'));
        }

        if (mb_strlen($name) > 120) {
            throw DomainRefusal::forField('name', __('Keep the name under 120 characters.'));
        }

        $taken = Ledger::query()->where('name', $name)->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->exists();
        if ($taken) {
            throw DomainRefusal::forField('name', __('A ledger called “:name” already exists. Add something to tell them apart.', ['name' => $name]));
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function profileFields(array $data): array
    {
        $clean = fn (string $key) => ($v = trim((string) ($data[$key] ?? ''))) === '' ? null : $v;
        $rate = $clean('tds_rate');

        if ($rate !== null && (! is_numeric($rate) || (float) $rate < 0 || (float) $rate >= 100)) {
            throw DomainRefusal::forField('tds_rate', __('TDS rate is a percentage between 0 and 100.'));
        }

        return [
            'phone' => $clean('phone'),
            'email' => $clean('email'),
            'address' => $clean('address'),
            'gstin' => ($g = $clean('gstin')) ? strtoupper($g) : null,
            'pan' => ($p = $clean('pan')) ? strtoupper($p) : null,
            'tds_rate' => $rate,
            'notes' => $clean('notes'),
        ];
    }

    private function min(string $a, string $b): string
    {
        return bccomp($a, $b, 2) <= 0 ? $a : $b;
    }
}
