<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\OpenItemSettlement;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Support\Accounts\ListSearch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Go-live opening balances, bill-wise (M10-41, plan §5.9).
 *
 * The opening journal (OpeningBalanceService) carries one credit per vendor:
 * what the school owed them on the go-live day. That figure is made of real
 * unpaid bills - each with its own number and date - and those bills are
 * what the accountant pays later and what ageing counts from. This service
 * records them as open items (kind `bill`) on the opening journal itself, so
 * no second voucher is posted: the money is already in the books, only its
 * break-up is added.
 *
 * The rule: a vendor's opening bills add up to exactly that vendor's opening
 * credit. Anything else is refused, because the vendor's ledger and its open
 * bills would then disagree for ever.
 *
 * A vendor's list is saved whole. Saving again replaces it (the earlier items
 * are cancelled, never edited or deleted) - but only while nothing has been
 * paid against any of them; after that the bills belong to Pay vendor.
 */
class OpeningBillService
{
    /** The longest list of opening bills one vendor is given in one go. */
    public const MAX_BILLS = 200;

    public function __construct(
        private readonly VendorService $vendors,
    ) {}

    /** The posted opening journal, or null when none is posted. */
    public function journal(): ?Voucher
    {
        return Voucher::query()
            ->where('source_type', OpeningBalanceService::SOURCE_TYPE)
            ->where('status', Voucher::POSTED)
            ->first();
    }

    /** The go-live day: the opening journal's date plus one. */
    public function goLiveOn(): ?CarbonImmutable
    {
        $journal = $this->journal();

        if ($journal === null) {
            $date = AccountSetting::current()->getAttribute('go_live_on');

            return $date === null ? null : CarbonImmutable::parse($date)->startOfDay();
        }

        return CarbonImmutable::parse($journal->voucher_date)->addDay()->startOfDay();
    }

    /**
     * Every vendor the opening journal credits, with what it opened at, what
     * its opening bills add up to and the difference - for the page's list.
     *
     * @return list<array{vendor: Ledger, opening: string, entered: string, difference: string, bills: int, locked: bool, bill_nos: list<string>, bill_amounts: list<string>}>
     */
    public function vendors(): array
    {
        $journal = $this->journal();

        if ($journal === null) {
            return [];
        }

        $openings = $this->openingCredits($journal);

        if ($openings === []) {
            return [];
        }

        $vendors = $this->vendors->vendors()->whereIn('id', array_keys($openings))->orderBy('name')->get();
        $items = $this->items($journal, array_keys($openings));
        $paid = $this->paidItemIds($items->modelKeys());

        $out = [];
        foreach ($vendors as $vendor) {
            $mine = $items->where('party_ledger_id', $vendor->id);
            $entered = '0.00';
            foreach ($mine as $item) {
                $entered = bcadd($entered, (string) $item->amount, 2);
            }

            $out[] = [
                'vendor' => $vendor,
                'opening' => $openings[$vendor->id],
                'entered' => $entered,
                'difference' => bcsub($openings[$vendor->id], $entered, 2),
                'bills' => $mine->count(),
                'locked' => $mine->contains(fn (OpenItem $i) => isset($paid[$i->id])),
                'bill_nos' => $mine->map(fn (OpenItem $i) => (string) $i->reference)->values()->all(),
                'bill_amounts' => $mine->map(fn (OpenItem $i) => (string) $i->amount)->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * The rows of vendors() the search box keeps: the vendor's name, a bill
     * number, or an amount - the opening balance, the bills' total or one
     * bill's amount.
     *
     * @param  list<array{vendor: Ledger, opening: string, entered: string, difference: string, bills: int, locked: bool, bill_nos: list<string>, bill_amounts: list<string>}>  $rows
     * @return list<array{vendor: Ledger, opening: string, entered: string, difference: string, bills: int, locked: bool, bill_nos: list<string>, bill_amounts: list<string>}>
     */
    public function matching(array $rows, ?string $search): array
    {
        $term = ListSearch::clean($search);

        if ($term === '') {
            return $rows;
        }

        $amount = ListSearch::amount($term);

        return array_values(array_filter($rows, fn (array $row) => ListSearch::textHas($term, $row['vendor']->name, ...$row['bill_nos'])
            || ListSearch::amountIs($amount, $row['opening'], $row['entered'], ...$row['bill_amounts'])));
    }

    /** What a vendor owed on the go-live day, from the opening journal ('0.00' when nothing). */
    public function openingFor(int $vendorId): string
    {
        $journal = $this->journal();

        return $journal === null ? '0.00' : ($this->openingCredits($journal)[$vendorId] ?? '0.00');
    }

    /**
     * A vendor's opening bills as saved, oldest first.
     *
     * @return list<array{id: int, bill_no: string, bill_date: string, amount: string, paid: bool}>
     */
    public function bills(int $vendorId): array
    {
        $journal = $this->journal();

        if ($journal === null) {
            return [];
        }

        $items = $this->items($journal, [$vendorId]);
        $paid = $this->paidItemIds($items->modelKeys());

        return $items->map(fn (OpenItem $i) => [
            'id' => $i->id,
            'bill_no' => (string) $i->reference,
            'bill_date' => $i->item_date->toDateString(),
            'amount' => (string) $i->amount,
            'paid' => isset($paid[$i->id]),
        ])->values()->all();
    }

    /**
     * Save a vendor's opening bills: `[{bill_no, bill_date, amount}]`.
     * Replaces whatever was saved for this vendor before.
     *
     * @param  list<array{bill_no?: mixed, bill_date?: mixed, amount?: mixed}>  $bills
     * @return list<OpenItem>
     *
     * @throws DomainRefusal
     */
    public function save(int $vendorId, array $bills): array
    {
        $vendor = $this->vendors->vendor($vendorId);
        $journal = $this->journal();

        if ($journal === null) {
            throw new DomainRefusal(__('Post the opening balances first. Opening bills break up a vendor’s opening balance.'));
        }

        $opening = $this->openingCredits($journal)[$vendor->id] ?? '0.00';

        if (bccomp($opening, '0', 2) <= 0) {
            throw new DomainRefusal(__(':vendor has no opening credit balance in :number, so there are no opening bills to enter.', ['vendor' => $vendor->name, 'number' => $journal->number]));
        }

        if ($bills === []) {
            throw DomainRefusal::forField('bills', __('Enter at least one bill.'));
        }

        if (count($bills) > self::MAX_BILLS) {
            throw DomainRefusal::forField('bills', __('Enter at most :n bills at a time.', ['n' => self::MAX_BILLS]));
        }

        $goLive = CarbonImmutable::parse($journal->voucher_date)->addDay()->startOfDay();
        $clean = [];
        $total = '0.00';
        $seen = [];

        foreach (array_values($bills) as $i => $bill) {
            $no = trim((string) ($bill['bill_no'] ?? ''));
            if ($no === '') {
                throw DomainRefusal::forField("bills.$i.bill_no", __('Enter the vendor’s bill number.'));
            }
            if (mb_strlen($no) > 60) {
                throw DomainRefusal::forField("bills.$i.bill_no", __('A bill number is at most 60 characters.'));
            }
            $key = mb_strtolower($no);
            if (isset($seen[$key])) {
                throw DomainRefusal::forField("bills.$i.bill_no", __('Bill :no is in the list twice.', ['no' => $no]));
            }
            $seen[$key] = true;

            $date = $this->date($bill['bill_date'] ?? null);
            if ($date === null) {
                throw DomainRefusal::forField("bills.$i.bill_date", __('Enter the date printed on the bill.'));
            }
            if (! $date->lt($goLive)) {
                throw DomainRefusal::forField("bills.$i.bill_date", __('An opening bill is dated before the go-live day (:date). A later bill is recorded on the Vendors page.', ['date' => $goLive->format('d/m/Y')]));
            }

            try {
                $amount = PostingService::amount($bill['amount'] ?? '');
            } catch (DomainRefusal) {
                throw DomainRefusal::forField("bills.$i.amount", __('Type an amount in rupees, like 12000 or 12000.50.'));
            }
            if (bccomp($amount, '0', 2) <= 0) {
                throw DomainRefusal::forField("bills.$i.amount", __('A bill’s amount is more than zero.'));
            }

            $total = bcadd($total, $amount, 2);
            $clean[] = ['bill_no' => $no, 'date' => $date, 'amount' => $amount];
        }

        $difference = bcsub($opening, $total, 2);
        if (bccomp($difference, '0', 2) !== 0) {
            throw DomainRefusal::forField('bills', __('The bills add up to :total but :vendor opened at :opening — :diff :way. They must match exactly.', [
                'total' => VendorService::rupees($total),
                'vendor' => $vendor->name,
                'opening' => VendorService::rupees($opening),
                'diff' => VendorService::rupees(ltrim($difference, '-')),
                'way' => bccomp($difference, '0', 2) > 0 ? __('short') : __('over'),
            ]));
        }

        return DB::transaction(function () use ($vendor, $journal, $clean) {
            // One save at a time per vendor: two accountants on the same
            // vendor must not both replace the list.
            Ledger::query()->whereKey($vendor->id)->lockForUpdate()->first();

            // This journal's earlier list, and any left on an opening journal
            // since cancelled (its credit is reversed, so its bills go too).
            $earlier = OpenItem::query()
                ->where('party_ledger_id', $vendor->id)
                ->whereIn('voucher_id', Voucher::query()->where('source_type', OpeningBalanceService::SOURCE_TYPE)->select('id'))
                ->where('kind', OpenItem::BILL)
                ->where('status', '!=', OpenItem::CANCELLED)
                ->lockForUpdate()
                ->get();

            if ($this->paidItemIds($earlier->modelKeys()) !== []) {
                throw new DomainRefusal(__('Some of :vendor’s opening bills are already paid or adjusted, so the list can no longer be replaced. Settle the rest on the Vendors page.', ['vendor' => $vendor->name]));
            }

            foreach ($clean as $i => $bill) {
                $clash = OpenItem::query()
                    ->where('party_ledger_id', $vendor->id)
                    ->where('kind', OpenItem::BILL)
                    ->where('status', '!=', OpenItem::CANCELLED)
                    ->whereNotIn('id', $earlier->modelKeys())
                    ->where('reference', $bill['bill_no'])
                    ->exists();

                if ($clash) {
                    throw DomainRefusal::forField("bills.$i.bill_no", __('Bill :no of :vendor is already booked.', ['no' => $bill['bill_no'], 'vendor' => $vendor->name]));
                }
            }

            foreach ($earlier as $item) {
                $item->update(['status' => OpenItem::CANCELLED]);
            }

            $made = [];
            foreach ($clean as $bill) {
                $made[] = OpenItem::query()->create([
                    'party_ledger_id' => $vendor->id,
                    'voucher_id' => $journal->id,
                    'kind' => OpenItem::BILL,
                    'item_date' => $bill['date']->toDateString(),
                    'reference' => $bill['bill_no'],
                    'amount' => $bill['amount'],
                    'status' => OpenItem::OPEN,
                ]);
            }

            return $made;
        });
    }

    // ------------------------------------------------------------- private

    /**
     * Vendor ledger id => its net credit on the opening journal, for every
     * vendor the journal credits.
     *
     * @return array<int, string>
     */
    private function openingCredits(Voucher $journal): array
    {
        $vendorIds = $this->vendors->vendors()->pluck('id')->all();

        if ($vendorIds === []) {
            return [];
        }

        $out = [];
        $lines = VoucherLine::query()
            ->where('voucher_id', $journal->id)
            ->whereIn('ledger_id', $vendorIds)
            ->get(['ledger_id', 'debit_amount', 'credit_amount']);

        foreach ($lines as $line) {
            $net = bcsub((string) $line->getAttribute('credit_amount'), (string) $line->getAttribute('debit_amount'), 2);
            $out[$line->ledger_id] = bcadd($out[$line->ledger_id] ?? '0.00', $net, 2);
        }

        return array_filter($out, fn (string $v) => bccomp($v, '0', 2) > 0);
    }

    /**
     * Live opening bills on this journal for these vendors, oldest first.
     *
     * @param  list<int>  $vendorIds
     * @return Collection<int, OpenItem>
     */
    private function items(Voucher $journal, array $vendorIds)
    {
        return OpenItem::query()
            ->where('voucher_id', $journal->id)
            ->whereIn('party_ledger_id', $vendorIds)
            ->where('kind', OpenItem::BILL)
            ->where('status', '!=', OpenItem::CANCELLED)
            ->orderBy('item_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * The items among these that anything has been settled against.
     *
     * @param  array<int, int|string>  $itemIds
     * @return array<int, true>
     */
    private function paidItemIds(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return OpenItemSettlement::query()
            ->whereIn('open_item_id', $itemIds)
            ->groupBy('open_item_id')
            ->havingRaw('SUM(amount) <> 0')
            ->pluck('open_item_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1
            || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return null;
        }

        return CarbonImmutable::parse($value)->startOfDay();
    }
}
