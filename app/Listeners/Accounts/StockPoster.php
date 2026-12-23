<?php

namespace App\Listeners\Accounts;

use App\Events\StockAdjusted;
use App\Events\StockEntryPosted;
use App\Events\StockHandedOver;
use App\Events\StockIssued;
use App\Events\StockReceived;
use App\Events\StockReturned;
use App\Events\StockReversed;
use App\Events\StockSold;
use App\Events\StockWrittenOff;
use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\PostingService;
use App\Services\Accounts\VendorService;
use App\Support\Accounts\CompanyLedgerMap;
use App\Support\Context\AccountsContext;
use App\Support\License\LicenseModules;
use Illuminate\Support\Facades\DB;
use Insidedigit\ErpLicence\License;

/**
 * Turns the inventory module's events into vouchers (M19-03,
 * inventory-module.md §8, accounts-contract.md §7). Perpetual stock: what is
 * bought sits in the books as an asset ("Stock") until it is used, sold or
 * lost, always at the average cost the stores ledger worked out.
 *
 *   Stock in from a vendor  PU  Dr Stock (per item category)  /  Cr the vendor
 *                               and a vendor's bill (open item) aged from the
 *                               bill date, so Vendors can pay it
 *   Stock in, no vendor     PU  Dr Stock  /  Cr Cash (a cash bill)
 *   Opening stock           nothing - what the stores held on go-live is the
 *                               Stock ledger's opening balance, typed once on
 *                               Accounts -> Opening balances
 *   Store to store          nothing - the same stock in another room
 *   Stock out (issue)       JV  Dr Stores consumed (or the category's expense
 *                               ledger)  /  Cr Stock, at cost
 *   Sold, paid now          SV  Dr cash/bank (by payment mode)  /  Cr Uniform
 *                               and book sale; Dr Cost of store goods sold  /
 *                               Cr Stock, at cost
 *   Sold to the fee dues    JV  cost only. The income arrives with the fee
 *                               receipt: the "Store sale" fee head posts to
 *                               the same Uniform and book sale ledger
 *                               (ChartOfAccountsService::FEE_HEAD_LEDGERS)
 *   Handed over (Dena       JV  cost only - the kit's money came with the fees
 *   baaki), size exchange
 *   Returned by staff or a  JV  Dr Stock  /  Cr Stores consumed (the use is
 *   department                  undone)
 *   Returned by a student   JV  Dr Stock  /  Cr Cost of store goods sold;
 *                           PV  with money back also Dr Uniform and book sale
 *                               /  Cr cash/bank
 *   Returned to a vendor    JV  Dr the vendor (Cash with no vendor)  /  Cr
 *                               Stock, at cost - and a vendor advance (open
 *                               item) the accountant sets against a bill
 *   Damaged or lost         JV  Dr Stock damaged or lost  /  Cr Stock
 *   Count correction        JV  Stock up or down  /  Stock count difference
 *   Correction (reversal)   PostingService::cancel() of what the original
 *                           posted (a vendor's bill through
 *                           VendorService::cancelBill, which refuses once it
 *                           is paid)
 *
 * "Stock" is the item category's own ledger when Setup points the category
 * at an asset ledger, else the chart's `stock`; "Stores consumed" is the
 * category's ledger when it points at an expense ledger, else
 * `stores_consumed`. One voucher per stock entry, keyed
 * `stock_entry:<entry id>`, so a replay - a retried listener, the
 * accounts:post-inventory back-fill - writes nothing twice, and a correction
 * finds exactly what it undoes.
 *
 * Basis: the same in cash and accrual books - a vendor's bill is booked on
 * arrival either way, as Vendors -> Bill does. With Accounts off in the
 * licence (it rides on the `fees` module) nothing posts: there are no books.
 *
 * Reads only the event, never an inventory table (ADR-008). Throws on
 * failure; the listener reports it, the back-fill command lists it.
 */
class StockPoster
{
    /** @var array<string, Ledger|null> "ledger:company" => the category ledger as the posting company has it */
    private array $ledgers = [];

    public function __construct(
        private readonly PostingService $posting,
        private readonly ChartOfAccountsService $chart,
        private readonly VendorService $vendors,
        private readonly AccountsContext $companies,
        private readonly CompanyLedgerMap $map,
    ) {}

    /**
     * An entry posts in its own accounts company (stock_entries.
     * account_company_id, multi-company plan §5.5; StoreCompanies says where
     * it comes from) - the default company when it names none, whichever
     * company anybody has open. A reversal goes to the company the original
     * went to.
     *
     * An item category's ledger was picked in one company; posting into
     * another, its equivalent there is found by CompanyLedgerMap - the same
     * system_key, else a copy keyed `mapped:<ledger id>` under the group with
     * the same system_key. Never by name alone.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    private function inCompany(?int $companyId, callable $fn): mixed
    {
        return $this->companies->forCompany($companyId ?? $this->companies->defaultCompanyId(), $fn);
    }

    public static function key(int $entryId): string
    {
        return "stock_entry:{$entryId}";
    }

    /** Whether this school keeps books at all: Accounts is part of the `fees` licence module. */
    public static function accountsOn(): bool
    {
        return ! LicenseModules::isOff('accounts.entry', app(License::class)->current()->disabledModules());
    }

    public function received(StockReceived $event): ?Voucher
    {
        return $this->inCompany($event->accountCompanyId, fn () => $this->postReceived($event));
    }

    private function postReceived(StockReceived $event): ?Voucher
    {
        if (! self::accountsOn() || ! $this->positive($event->amount)) {
            return null;
        }

        $school = $event->schoolId;
        $net = [];
        $split = $event->byLedger !== [] ? $event->byLedger : [0 => $event->amount];
        foreach ($split as $categoryLedger => $amount) {
            $this->add($net, $this->stockLedger((int) $categoryLedger, $school), $amount);
        }

        $vendorId = $event->vendorLedgerId;
        $this->add($net, $vendorId ?? $this->chart->systemLedger('cash', $school)->id, '-'.$this->sum($split));

        $narration = __('Stock in :number', ['number' => $event->number])
            .($event->billNo !== null ? ' - '.__('bill :no', ['no' => $event->billNo]) : '')
            .($vendorId === null ? ' - '.__('cash bill') : '');

        return DB::transaction(function () use ($event, $net, $narration, $vendorId) {
            $voucher = $this->write($event->entryId, Voucher::PURCHASE, $event->date, $narration, $net, $vendorId);

            if ($voucher !== null && $vendorId !== null) {
                $reference = $event->billNo ?? $event->number;
                $this->openItem($voucher, $vendorId, OpenItem::BILL, $event->billDate ?? $event->date, $reference, $this->sum($event->byLedger !== [] ? $event->byLedger : [0 => $event->amount]));
            }

            return $voucher;
        });
    }

    public function issued(StockIssued $event): ?Voucher
    {
        return $this->inCompany($event->accountCompanyId, fn () => $this->postIssued($event));
    }

    private function postIssued(StockIssued $event): ?Voucher
    {
        if (! self::accountsOn() || ! $this->positive($event->amount)) {
            return null;
        }

        $net = [];
        $split = $event->byLedger !== [] ? $event->byLedger : [0 => $event->amount];
        foreach ($split as $categoryLedger => $amount) {
            $this->add($net, $this->useLedger((int) $categoryLedger, $event->schoolId), $amount);
            $this->add($net, $this->stockLedger((int) $categoryLedger, $event->schoolId), '-'.$amount);
        }

        return $this->write($event->entryId, Voucher::JOURNAL, $event->date, __('Stock out :number - used at cost', ['number' => $event->number]), $net);
    }

    /** A sale, a handover, a return, a write-off or a count correction. */
    public function posted(StockEntryPosted $event): ?Voucher
    {
        return $this->inCompany($event->accountCompanyId, fn () => $this->postPosted($event));
    }

    private function postPosted(StockEntryPosted $event): ?Voucher
    {
        if (! self::accountsOn()) {
            return null;
        }

        return match (true) {
            $event instanceof StockSold, $event instanceof StockHandedOver => $this->sale($event),
            $event instanceof StockReturned => $this->returned($event),
            $event instanceof StockWrittenOff => $this->lost($event),
            $event instanceof StockAdjusted => $this->counted($event),
            default => null,
        };
    }

    /** The cancelling voucher, or null when the original never reached the books. */
    public function reversed(StockReversed $event): ?Voucher
    {
        $voucher = $this->posting->bySourceKeyInAnyCompany(self::key($event->originalId));

        if ($voucher === null) {
            return null;
        }

        return $this->companies->forCompany((int) $voucher->company_id, fn () => $this->reverse($event, $voucher));
    }

    private function reverse(StockReversed $event, Voucher $voucher): ?Voucher
    {

        $reason = mb_substr(__(':number corrected by :reversal: :reason', [
            'number' => $event->originalNumber, 'reversal' => $event->reversalNumber, 'reason' => $event->reason,
        ]), 0, 200);

        return DB::transaction(function () use ($voucher, $reason) {
            $item = OpenItem::query()->where('voucher_id', $voucher->id)->first();

            if ($item !== null && $item->kind === OpenItem::BILL) {
                return $this->vendors->cancelBill($item, $reason);
            }

            if ($item !== null && $item->status !== OpenItem::CANCELLED) {
                if (bccomp($this->vendors->settled($item), '0', 2) !== 0) {
                    throw new DomainRefusal(__('The vendor return :ref has been set against a bill. Undo that on Vendors first.', ['ref' => (string) $item->reference]));
                }
                $reversal = $this->posting->cancel($voucher, $reason);
                $item->fill(['status' => OpenItem::CANCELLED])->save();

                return $reversal;
            }

            return $this->posting->cancel($voucher, $reason);
        });
    }

    // --------------------------------------------------------------- kinds

    private function sale(StockEntryPosted $event): ?Voucher
    {
        $school = $event->schoolId;
        $net = [];
        $money = $event->payment === 'now' && $this->positive($event->saleAmount);

        if ($money) {
            $this->add($net, $this->chart->ledgerForPaymentMode($event->paymentModeCode ?? 'CASH', $school)->id, $event->saleAmount);
            $this->add($net, $this->chart->systemLedger('uniform_book_sale', $school)->id, '-'.$event->saleAmount);
        }

        $cogs = $this->chart->systemLedger('cost_of_store_sales', $school)->id;
        foreach ($event->lines as $line) {
            if (bccomp($line['cost'], '0', 2) < 0) {
                $cost = ltrim($line['cost'], '-');
                $this->add($net, $cogs, $cost);
                $this->add($net, $this->stockLedger($line['category_ledger_id'], $school), '-'.$cost);
            }
        }

        $what = match ($event->payment) {
            'fee_dues' => __('Sold :number - added to the fees', ['number' => $event->number]),
            'fees_paid' => __('Handed over :number - paid with the fees', ['number' => $event->number]),
            'exchange' => __('Size exchange :number', ['number' => $event->number]),
            default => __('Sold :number', ['number' => $event->number]).($event->paymentRef ? ' - '.$event->paymentRef : ''),
        };

        return $this->write($event->entryId, $money ? Voucher::SALES : Voucher::JOURNAL, $event->date, $what, $net);
    }

    private function returned(StockEntryPosted $event): ?Voucher
    {
        $school = $event->schoolId;
        $net = [];

        if ($event->returnFrom === 'vendor') {
            $vendorId = $event->vendorLedgerId;
            $total = '0.00';
            foreach ($event->lines as $line) {
                if (bccomp($line['cost'], '0', 2) < 0) {
                    $cost = ltrim($line['cost'], '-');
                    $this->add($net, $this->stockLedger($line['category_ledger_id'], $school), '-'.$cost);
                    $total = bcadd($total, $cost, 2);
                }
            }
            $this->add($net, $vendorId ?? $this->chart->systemLedger('cash', $school)->id, $total);

            return DB::transaction(function () use ($event, $net, $vendorId, $total) {
                $voucher = $this->write($event->entryId, Voucher::JOURNAL, $event->date, __('Returned to the vendor :number, at cost', ['number' => $event->number]), $net, $vendorId);

                if ($voucher !== null && $vendorId !== null) {
                    $this->openItem($voucher, $vendorId, OpenItem::ADVANCE, $event->date, $event->number, $total);
                }

                return $voucher;
            });
        }

        $student = $event->returnFrom === 'student';
        $against = $student ? $this->chart->systemLedger('cost_of_store_sales', $school)->id : null;

        foreach ($event->lines as $line) {
            if (bccomp($line['cost'], '0', 2) > 0) {
                $this->add($net, $this->stockLedger($line['category_ledger_id'], $school), $line['cost']);
                $this->add($net, $against ?? $this->useLedger($line['category_ledger_id'], $school), '-'.$line['cost']);
            }
        }

        $refund = $student && $event->payment === 'refund' && $this->positive($event->saleAmount);
        if ($refund) {
            $this->add($net, $this->chart->systemLedger('uniform_book_sale', $school)->id, $event->saleAmount);
            $this->add($net, $this->chart->ledgerForPaymentMode($event->paymentModeCode ?? 'CASH', $school)->id, '-'.$event->saleAmount);
        }

        $what = $refund
            ? __('Returned :number - money given back', ['number' => $event->number])
            : __('Returned :number, at cost', ['number' => $event->number]);

        return $this->write($event->entryId, $refund ? Voucher::PAYMENT : Voucher::JOURNAL, $event->date, $what, $net);
    }

    private function lost(StockEntryPosted $event): ?Voucher
    {
        $school = $event->schoolId;
        $loss = $this->chart->systemLedger('stock_written_off', $school)->id;
        $net = [];

        foreach ($event->lines as $line) {
            if (bccomp($line['cost'], '0', 2) < 0) {
                $cost = ltrim($line['cost'], '-');
                $this->add($net, $loss, $cost);
                $this->add($net, $this->stockLedger($line['category_ledger_id'], $school), '-'.$cost);
            }
        }

        return $this->write($event->entryId, Voucher::JOURNAL, $event->date, __('Damaged or lost :number, at cost', ['number' => $event->number]), $net);
    }

    private function counted(StockEntryPosted $event): ?Voucher
    {
        $school = $event->schoolId;
        $difference = $this->chart->systemLedger('stock_count_difference', $school)->id;
        $net = [];

        foreach ($event->lines as $line) {
            if (bccomp($line['cost'], '0', 2) !== 0) {
                $this->add($net, $this->stockLedger($line['category_ledger_id'], $school), $line['cost']);
                $this->add($net, $difference, $this->negate($line['cost']));
            }
        }

        return $this->write($event->entryId, Voucher::JOURNAL, $event->date, __('Count correction :number, at cost', ['number' => $event->number]), $net);
    }

    // ----------------------------------------------------------- internals

    /**
     * Post the netted lines as one voucher, or nothing when every ledger
     * nets to zero (a free sample, a count with no difference).
     *
     * @param  array<int, string>  $net  ledger id => signed amount, debit positive
     */
    private function write(int $entryId, string $type, string $date, string $narration, array $net, ?int $partyLedgerId = null): ?Voucher
    {
        $lines = [];
        foreach ($net as $ledgerId => $amount) {
            $cmp = bccomp($amount, '0', 2);
            if ($cmp !== 0) {
                $lines[] = ['ledger_id' => $ledgerId, $cmp > 0 ? 'debit' : 'credit' => ltrim($amount, '-')];
            }
        }

        if ($lines === []) {
            return null;
        }

        return $this->posting->post([
            'type' => $type,
            'voucher_date' => $date,
            'narration' => mb_substr($narration, 0, 500),
            'party_ledger_id' => $partyLedgerId,
            'source_key' => self::key($entryId),
            'source_type' => 'stock_entry',
            'source_id' => $entryId,
        ], $lines);
    }

    /**
     * The vendor's bill (or, for a return, the advance the vendor now owes
     * back) beside its voucher, once - a replay finds it already there.
     * Refuses a bill number the accountant already booked by hand on
     * Vendors: booking it twice would double what the school owes.
     */
    private function openItem(Voucher $voucher, int $vendorId, string $kind, string $date, string $reference, string $amount): void
    {
        if (OpenItem::query()->where('voucher_id', $voucher->id)->exists()) {
            return;
        }

        $reference = mb_substr($reference, 0, 60);

        if ($kind === OpenItem::BILL) {
            $duplicate = OpenItem::query()
                ->where('party_ledger_id', $vendorId)->where('kind', OpenItem::BILL)
                ->where('reference', $reference)->where('status', '!=', OpenItem::CANCELLED)
                ->exists();

            if ($duplicate) {
                throw new DomainRefusal(__('Bill :no of this vendor is already booked in Accounts, so this Stock in was not booked again. Cancel one of the two, then run accounts:post-inventory.', ['no' => $reference]));
            }
        }

        OpenItem::query()->create([
            'school_id' => $voucher->school_id,
            'party_ledger_id' => $vendorId,
            'voucher_id' => $voucher->id,
            'kind' => $kind,
            'item_date' => min($date, $voucher->voucher_date->toDateString()),
            'reference' => $reference,
            'amount' => $amount,
            'status' => OpenItem::OPEN,
        ]);
    }

    /** Where stock of this category sits: the category's own asset ledger, else Stock. */
    private function stockLedger(?int $categoryLedgerId, int $schoolId): int
    {
        $own = $this->categoryLedger($categoryLedgerId);

        return $own !== null && $own->group?->nature === AccountGroup::ASSET
            ? $own->id
            : $this->chart->systemLedger('stock', $schoolId)->id;
    }

    /** What using this category costs: the category's own expense ledger, else Stores consumed. */
    private function useLedger(?int $categoryLedgerId, int $schoolId): int
    {
        $own = $this->categoryLedger($categoryLedgerId);

        return $own !== null && $own->group?->nature === AccountGroup::EXPENSE
            ? $own->id
            : $this->chart->systemLedger('stores_consumed', $schoolId)->id;
    }

    /**
     * The category's ledger in the company being posted in: itself when it is
     * that company's, else its equivalent there (CompanyLedgerMap). Null for
     * no ledger or a switched-off one - the chart's Stock / Stores consumed.
     */
    private function categoryLedger(?int $id): ?Ledger
    {
        if ($id === null || $id === 0) {
            return null;
        }

        $company = $this->companies->companyId();
        $memo = $id.':'.$company;

        if (! array_key_exists($memo, $this->ledgers)) {
            // scope-exempt: the category's ledger may be in another company of this school; the school scope still applies.
            $source = Ledger::query()->withoutGlobalScope('company')->find($id);

            $ledger = null;
            if ($source !== null && $source->is_active) {
                $ledger = (int) $source->company_id === $company
                    ? Ledger::query()->with('group')->find($id)
                    : Ledger::query()->with('group')->find($this->map->inCompany($id, $company));
            }

            $this->ledgers[$memo] = $ledger !== null && $ledger->is_active ? $ledger : null;
        }

        return $this->ledgers[$memo];
    }

    /** @param  array<int, string>  $net */
    private function add(array &$net, int $ledgerId, string $signed): void
    {
        $net[$ledgerId] = bcadd($net[$ledgerId] ?? '0.00', $signed, 2);
    }

    /** @param  array<int|string, string>  $amounts */
    private function sum(array $amounts): string
    {
        return array_reduce($amounts, fn (string $carry, string $a) => bcadd($carry, $a, 2), '0.00');
    }

    private function negate(string $amount): string
    {
        return bcsub('0', $amount, 2);
    }

    private function positive(string $amount): bool
    {
        return bccomp($amount, '0', 2) > 0;
    }
}
