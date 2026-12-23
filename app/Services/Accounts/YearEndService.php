<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\AccountPeriod;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Services\Inventory\StockCountYearEndCheck;
use App\Support\Context\AccountsContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The year-end close (M10-34, plan §5.7).
 *
 * checklist() says what stands between a financial year and its close:
 * vouchers still waiting for approval, an earlier year left open, a trial
 * balance that does not tally and an income or expense ledger that has been
 * switched off block it; months left unlocked and an uncleared opening
 * difference only warn; vendor bills still open are listed for information
 * and never block - they carry into the next year by themselves (§5.9).
 * "Store count done" (M19-32) only warns: an active store that has held
 * stock and has no passed stock count from 45 days before the year's end
 * (Inventory's StockCountYearEndCheck; left out without the inventory
 * licence). It is the one item with a `link` - to Store → Stock count - and
 * the `link_ability` that page needs.
 *
 * close() posts ONE closing journal dated 31 March: every income and expense
 * ledger's movement for the year is reversed into the `surplus` fund ledger,
 * so the year's result sits in the balance sheet and every income and
 * expense ledger opens the next year at zero. Asset, liability and fund
 * ledgers are not touched: their next-year opening is simply their balance
 * on 31 March (LedgerBalanceService::openingForYear), so there is no
 * "carry forward" entry to go stale.
 *
 * reopen() cancels that journal (a reversal on the same 31 March, so the
 * year reads as it did before the close) and opens the year again; the next
 * year's opening follows by itself.
 *
 * The closing journal is idempotent on source_key `year_close:<year id>`
 * (`year_close:<year id>:<n>` when the year is closed again after a reopen).
 */
class YearEndService
{
    /** source_type of the closing journal; reports leave it out of a year's income and expenditure. */
    public const SOURCE_TYPE = 'year_close';

    public function __construct(
        private readonly FinancialYearService $years,
        private readonly PostingService $posting,
        private readonly LedgerBalanceService $balances,
        private readonly ChartOfAccountsService $chart,
        private readonly VendorService $vendors,
        private readonly StockCountYearEndCheck $storeCount,
    ) {}

    /**
     * What stands between a year and its close.
     *
     * Each item: key, label, status (ok | warning | blocked | info), count,
     * detail (a sentence), blocking (whether a failing item stops the close);
     * "Store count done" also carries link and link_ability.
     *
     * @return array{items: list<array{key: string, label: string, status: string, count: int, detail: string, blocking: bool, link?: string, link_ability?: string}>, can_close: bool, income: string, expense: string, surplus: string, open_items: list<array<string, mixed>>, closing_voucher: ?Voucher}
     */
    public function checklist(FinancialYear $year): array
    {
        $this->chart->ensureInstalled();

        $start = CarbonImmutable::parse($year->starts_on)->toDateString();
        $end = CarbonImmutable::parse($year->ends_on)->toDateString();
        $closing = $this->closingVoucher($year);
        $items = [];

        // The year must be over: closing April's books in October would sweep
        // half a year into surplus and refuse every entry after.
        $ended = CarbonImmutable::today()->toDateString() > $end;
        $items[] = $this->item('ended', __('The year is over'), $ended ? 'ok' : 'blocked', 0, $ended
            ? __('The year ended on :date.', ['date' => CarbonImmutable::parse($end)->format('d/m/Y')])
            : __('The year runs until :date. It can be closed from the next day.', ['date' => CarbonImmutable::parse($end)->format('d/m/Y')]), true);

        $pending = Voucher::query()->where('financial_year_id', $year->id)->where('status', Voucher::PENDING)->count();
        $items[] = $this->item('pending', __('No vouchers waiting for approval'), $pending === 0 ? 'ok' : 'blocked', $pending, $pending === 0
            ? __('Every voucher of the year is approved or rejected.')
            : trans_choice(':count voucher of this year is waiting for approval. Approve or reject it in the day book first.|:count vouchers of this year are waiting for approval. Approve or reject them in the day book first.', $pending), true);

        $earlier = $this->earlierOpenYears($year);
        $items[] = $this->item('earlier', __('Earlier years closed'), $earlier === [] ? 'ok' : 'blocked', count($earlier), $earlier === []
            ? __('No earlier year with income or expenses is still open.')
            : __('Close :years first: their income and expenses are not in surplus yet.', ['years' => implode(', ', $earlier)]), true);

        $trial = $this->balances->balances(null, $end);
        $difference = array_reduce($trial, fn (string $c, string $b) => bcadd($c, $b, 2), '0.00');
        $tallies = bccomp($difference, '0', 2) === 0;
        $items[] = $this->item('trial', __('Trial Balance tallies'), $tallies ? 'ok' : 'blocked', 0, $tallies
            ? __('Dr equals Cr on :date.', ['date' => CarbonImmutable::parse($end)->format('d/m/Y')])
            : __('Dr and Cr differ by ₹:amount on :date. Trace the voucher before closing.', ['amount' => ltrim($difference, '-'), 'date' => CarbonImmutable::parse($end)->format('d/m/Y')]), true);

        $moves = $this->resultMovements($year);
        $switchedOff = $this->switchedOffLedgers(array_keys($moves));
        $items[] = $this->item('ledgers', __('Income and expense ledgers in use'), $switchedOff === [] ? 'ok' : 'blocked', count($switchedOff), $switchedOff === []
            ? __('Every income and expense ledger with amounts this year is active.')
            : __('Switch these back on under Ledgers before closing — the closing entry has to clear them: :names.', ['names' => implode(', ', $switchedOff)]), true);

        $unlocked = $this->unlockedMonths($year);
        $items[] = $this->item('months', __('Every month locked'), $unlocked === 0 ? 'ok' : 'warning', $unlocked, $unlocked === 0
            ? __('All twelve months are locked after review.')
            : trans_choice(':count month is not locked. Locking each month after review is recommended, but not required.|:count months are not locked. Locking each month after review is recommended, but not required.', $unlocked), false);

        $openingDiff = $this->balances->balance($this->chart->ledgerId('opening_difference'), $end);
        $diffClear = bccomp($openingDiff, '0', 2) === 0;
        $items[] = $this->item('opening_difference', __('Opening difference cleared'), $diffClear ? 'ok' : 'warning', 0, $diffClear
            ? __('Nothing is left in Opening balance difference.')
            : __('₹:amount is still in Opening balance difference. Clear it with a Journal once traced; until then it carries into the next year.', ['amount' => ltrim($openingDiff, '-')]), false);

        // M19-32: the store's yearly count (inventory-module.md §5.6). Warns only.
        $storeCount = $this->storeCount->check($end);
        if ($storeCount !== null) {
            $missing = $storeCount['missing'];
            $items[] = $this->item('store_count', __('Store count done'), $missing === [] ? 'ok' : 'warning', count($missing), $missing === []
                ? __('Every store was counted, and the count passed, on or after :date.', ['date' => CarbonImmutable::parse($storeCount['since'])->format('d/m/Y')])
                : __('Not counted since :date: :stores. Count each store on Store → Stock count and get the count passed. This does not stop the close.', ['date' => CarbonImmutable::parse($storeCount['since'])->format('d/m/Y'), 'stores' => implode(', ', $missing)]), false)
                + ['link' => route('inventory.counts'), 'link_ability' => 'inventory.entry'];
        }

        $openItems = $this->openItems($year);
        $items[] = $this->item('open_items', __('Sundry Creditors: bills pending'), $openItems === [] ? 'ok' : 'info', count($openItems), $openItems === []
            ? __('Every vendor bill of the year is paid.')
            : trans_choice(':count bill or advance is open. It carries into the next year with its own date and is paid there — this does not stop the close.|:count bills or advances are open. They carry into the next year with their own dates and are paid there — this does not stop the close.', count($openItems)), false);

        [$income, $expense] = $this->resultTotals($year, $moves);

        // A closed year has passed already; what it shows is how it stood.
        $canClose = $year->isOpen() && collect($items)->every(fn (array $i) => ! $i['blocking'] || $i['status'] === 'ok');

        return [
            'items' => $items,
            'can_close' => $canClose,
            'income' => $income,
            'expense' => $expense,
            'surplus' => bcsub($income, $expense, 2),
            'open_items' => $openItems,
            'closing_voucher' => $closing,
        ];
    }

    /**
     * Close the year: one closing journal into surplus, then the year is
     * marked closed. Returns the closing journal, or null when the year had
     * no income or expense to clear.
     *
     * @throws DomainRefusal
     */
    public function close(FinancialYear $year, ?int $userId = null): ?Voucher
    {
        $userId ??= auth()->id();

        return DB::transaction(function () use ($year, $userId) {
            /** @var FinancialYear $fresh */
            $fresh = FinancialYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();

            if (! $fresh->isOpen()) {
                // Pressed twice, or by two people at once: the first one closed it.
                $year->setRawAttributes($fresh->getAttributes(), true);

                return $this->closingVoucher($fresh);
            }

            $check = $this->checklist($fresh);
            if (! $check['can_close']) {
                $first = collect($check['items'])->first(fn (array $i) => $i['blocking'] && $i['status'] !== 'ok');
                throw new DomainRefusal(__('The year :year cannot be closed yet: :reason', ['year' => $fresh->name, 'reason' => $first['detail'] ?? '']));
            }

            $voucher = $this->closingVoucher($fresh) ?? $this->postClosing($fresh, $userId);

            $this->years->close($fresh, $userId);
            $year->setRawAttributes($fresh->getAttributes(), true);

            return $voucher;
        });
    }

    /**
     * Open a closed year again after audit (plan §5.7, point 7): its closing
     * journal is cancelled and the year takes entries again. The next year's
     * opening balances follow by themselves.
     *
     * @throws DomainRefusal
     */
    public function reopen(FinancialYear $year, ?string $reason = null, ?int $userId = null): FinancialYear
    {
        $userId ??= auth()->id();
        $reason = trim((string) $reason) !== '' ? trim((string) $reason) : __('Year :year reopened', ['year' => $year->name]);

        return DB::transaction(function () use ($year, $reason, $userId) {
            /** @var FinancialYear $fresh */
            $fresh = FinancialYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();

            if ($fresh->isOpen()) {
                $year->setRawAttributes($fresh->getAttributes(), true);

                return $year;
            }

            $later = FinancialYear::query()
                ->where('starts_on', '>', CarbonImmutable::parse($fresh->starts_on)->toDateString())
                ->where('status', FinancialYear::CLOSED)
                ->orderBy('starts_on')
                ->value('name');

            if ($later !== null) {
                throw new DomainRefusal(__('Reopen :later first: a year can only be reopened while every year after it is open.', ['later' => $later]));
            }

            // Open first, so the cancellation is dated on the closing journal's
            // own 31 March and the year reads exactly as before the close.
            $this->years->reopen($fresh);

            $closing = $this->closingVoucher($fresh);
            if ($closing !== null) {
                $this->withMonthOpen(CarbonImmutable::parse($fresh->ends_on), fn () => $this->posting->cancel($closing, $reason, $userId));
            }

            $year->setRawAttributes($fresh->getAttributes(), true);

            return $year;
        });
    }

    /** The year's closing journal still in force (posted, not cancelled), if any. */
    public function closingVoucher(FinancialYear $year): ?Voucher
    {
        return Voucher::query()
            ->where('source_type', self::SOURCE_TYPE)
            ->where('source_id', $year->id)
            ->where('status', Voucher::POSTED)
            ->latest('id')
            ->first();
    }

    // ------------------------------------------------------------- closing

    private function postClosing(FinancialYear $year, ?int $userId): ?Voucher
    {
        $moves = $this->resultMovements($year);
        $lines = [];
        $net = '0.00';

        foreach ($moves as $ledgerId => $amount) {
            // Reverse the year's movement: a debit balance is credited back.
            $lines[] = bccomp($amount, '0', 2) > 0
                ? ['ledger_id' => $ledgerId, 'credit' => $amount]
                : ['ledger_id' => $ledgerId, 'debit' => bcsub('0', $amount, 2)];
            $net = bcadd($net, $amount, 2);
        }

        if ($lines === []) {
            return null;
        }

        // Net debit (expenses over income) is a deficit: it debits surplus.
        if (bccomp($net, '0', 2) > 0) {
            $lines[] = ['ledger' => 'surplus', 'debit' => $net, 'narration' => __('Deficit for :year', ['year' => $year->name])];
        } elseif (bccomp($net, '0', 2) < 0) {
            $lines[] = ['ledger' => 'surplus', 'credit' => bcsub('0', $net, 2), 'narration' => __('Surplus for :year', ['year' => $year->name])];
        }

        $end = CarbonImmutable::parse($year->ends_on);
        $previous = Voucher::query()->where('source_type', self::SOURCE_TYPE)->where('source_id', $year->id)->count();

        return $this->withMonthOpen($end, fn () => $this->posting->post([
            'type' => Voucher::JOURNAL,
            'voucher_date' => $end->toDateString(),
            'narration' => __('Year-end close :year: income and expenses transferred to surplus', ['year' => $year->name]),
            'source_key' => self::SOURCE_TYPE.':'.$year->id.($previous > 0 ? ':'.($previous + 1) : ''),
            'source_type' => self::SOURCE_TYPE,
            'source_id' => $year->id,
            'created_by' => $userId,
        ], $lines));
    }

    /**
     * Run a posting on a day whose month may be locked. A reviewed March is
     * usually locked by the time the year is closed, and the closing entry
     * belongs on 31 March all the same: the lock is lifted for this one
     * entry and put back exactly as it was (same time, same person), inside
     * the caller's transaction with the period row held, so no other entry
     * can slip into the month meanwhile. A plain query update: this is not
     * an unlock anybody did, so it is not recorded as one.
     *
     * @template T
     *
     * @param  Closure(): T  $post
     * @return T
     */
    private function withMonthOpen(CarbonImmutable $day, Closure $post): mixed
    {
        $period = AccountPeriod::query()
            ->whereDate('month_start', $day->startOfMonth()->toDateString())
            ->lockForUpdate()
            ->first();

        if ($period === null || ! $period->isLocked()) {
            return $post();
        }

        $lockedAt = $period->getRawOriginal('locked_at');
        $lockedBy = $period->getRawOriginal('locked_by');

        AccountPeriod::query()->whereKey($period->id)->toBase()->update(['locked_at' => null]);

        try {
            return $post();
        } finally {
            AccountPeriod::query()->whereKey($period->id)->toBase()->update(['locked_at' => $lockedAt, 'locked_by' => $lockedBy]);
        }
    }

    // -------------------------------------------------------------- reading

    /**
     * Every income and expense ledger's net movement in the year (debit
     * positive), the closing journal itself left out, zeros dropped.
     *
     * @return array<int, string>
     */
    private function resultMovements(FinancialYear $year): array
    {
        $ids = $this->resultLedgerIds();
        if ($ids === []) {
            return [];
        }

        $rows = VoucherLine::query()
            ->join('vouchers', 'vouchers.id', '=', 'voucher_lines.voucher_id')
            ->where('vouchers.company_id', app(AccountsContext::class)->companyId())
            ->whereIn('vouchers.status', Voucher::COUNTED)
            ->whereIn('voucher_lines.ledger_id', $ids)
            ->whereBetween('voucher_lines.voucher_date', [CarbonImmutable::parse($year->starts_on)->toDateString(), CarbonImmutable::parse($year->ends_on)->toDateString()])
            ->whereNotIn('vouchers.id', $this->closingVoucherIds())
            ->groupBy('voucher_lines.ledger_id')
            ->selectRaw('voucher_lines.ledger_id, SUM(voucher_lines.debit_amount) AS dr, SUM(voucher_lines.credit_amount) AS cr')
            ->toBase()
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $net = bcsub((string) $r->dr, (string) $r->cr, 2);
            if (bccomp($net, '0', 2) !== 0) {
                $out[(int) $r->ledger_id] = $net;
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * Income (credit positive) and expense totals of the year.
     *
     * @param  array<int, string>  $moves
     * @return array{0: string, 1: string}
     */
    private function resultTotals(FinancialYear $year, array $moves): array
    {
        $income = array_flip($this->resultLedgerIds(AccountGroup::INCOME));
        $in = '0.00';
        $out = '0.00';

        foreach ($moves as $id => $net) {
            if (isset($income[$id])) {
                $in = bcsub($in, $net, 2);
            } else {
                $out = bcadd($out, $net, 2);
            }
        }

        return [$in, $out];
    }

    /**
     * Ids of every closing journal and its cancellation, so a year's own
     * result can be read without them.
     *
     * @return list<int>
     */
    private function closingVoucherIds(): array
    {
        $closing = Voucher::query()->where('source_type', self::SOURCE_TYPE)->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($closing === []) {
            return [0];
        }

        $reversals = Voucher::query()->whereIn('reversal_of_id', $closing)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_merge($closing, $reversals);
    }

    /**
     * Income and expense ledgers, removed ones included (their lines still count).
     *
     * @return list<int>
     */
    private function resultLedgerIds(string ...$natures): array
    {
        return Ledger::query()
            ->withTrashed()
            ->ofNature(...($natures === [] ? [AccountGroup::INCOME, AccountGroup::EXPENSE] : $natures))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Names of ledgers among these that cannot be posted to.
     *
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function switchedOffLedgers(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Ledger::query()
            ->withTrashed()
            ->whereIn('id', $ids)
            ->where(fn ($q) => $q->where('is_active', false)->orWhereNotNull('deleted_at'))
            ->orderBy('name')
            ->pluck('name')
            ->all();
    }

    /**
     * Earlier years still open that carry income or expenses: their result
     * is not in surplus yet, and closing a later year over them would leave
     * it stranded in the income and expense ledgers.
     *
     * @return list<string>
     */
    private function earlierOpenYears(FinancialYear $year): array
    {
        $earlier = FinancialYear::query()
            ->where('starts_on', '<', CarbonImmutable::parse($year->starts_on)->toDateString())
            ->where('status', FinancialYear::OPEN)
            ->orderBy('starts_on')
            ->get(['id', 'name']);

        $ids = $this->resultLedgerIds();
        if ($earlier->isEmpty() || $ids === []) {
            return [];
        }

        $withResult = VoucherLine::query()
            ->join('vouchers', 'vouchers.id', '=', 'voucher_lines.voucher_id')
            ->where('vouchers.company_id', app(AccountsContext::class)->companyId())
            ->whereIn('vouchers.status', Voucher::COUNTED)
            ->whereIn('voucher_lines.financial_year_id', $earlier->modelKeys())
            ->whereIn('voucher_lines.ledger_id', $ids)
            ->distinct()
            ->pluck('voucher_lines.financial_year_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $earlier->filter(fn (FinancialYear $y) => in_array($y->id, $withResult, true))->pluck('name')->values()->all();
    }

    private function unlockedMonths(FinancialYear $year): int
    {
        $locked = AccountPeriod::query()
            ->where('financial_year_id', $year->id)
            ->whereNotNull('locked_at')
            ->count();

        return max(0, 12 - $locked);
    }

    /**
     * Vendor bills and advances dated in or before the year and still open
     * at its end, oldest first.
     *
     * @return list<array{vendor_id: int, vendor: string, kind: string, reference: ?string, date: string, amount: string, remaining: string, year: string}>
     */
    private function openItems(FinancialYear $year): array
    {
        $end = CarbonImmutable::parse($year->ends_on)->toDateString();

        $vendorIds = OpenItem::query()
            ->where('status', '!=', OpenItem::CANCELLED)
            ->whereDate('item_date', '<=', $end)
            ->distinct()
            ->pluck('party_ledger_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($vendorIds === []) {
            return [];
        }

        $names = Ledger::query()->withTrashed()->whereIn('id', $vendorIds)->pluck('name', 'id');
        $out = [];

        foreach ($vendorIds as $vendorId) {
            foreach ($this->vendors->outstanding($vendorId, $end) as $row) {
                $out[] = [
                    'vendor_id' => $vendorId,
                    'vendor' => (string) $names->get($vendorId),
                    'kind' => $row['item']->kind,
                    'reference' => $row['item']->reference,
                    'date' => $row['item']->item_date->toDateString(),
                    'amount' => bcadd((string) $row['item']->amount, '0', 2),
                    'remaining' => $row['remaining'],
                    'year' => $row['year'],
                ];
            }
        }

        usort($out, fn (array $a, array $b) => [$a['date'], $a['vendor']] <=> [$b['date'], $b['vendor']]);

        return $out;
    }

    /** @return array{key: string, label: string, status: string, count: int, detail: string, blocking: bool} */
    private function item(string $key, string $label, string $status, int $count, string $detail, bool $blocking): array
    {
        return compact('key', 'label', 'status', 'count', 'detail', 'blocking');
    }
}
