<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\OpenItemSettlement;
use App\Models\Accounts\VoucherLine;
use App\Support\Context\AccountsContext;
use App\Support\Fees\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Schema;

/**
 * The account reports in Tally's layout (M10-72 .. M10-76, plan §4.5): a
 * two-sided Balance Sheet and Income & Expenditure, a group-wise Trial
 * Balance, Group Summary, Group Vouchers, the columnar (month by month)
 * ledger or group, Outstandings, Cash Flow, Funds Flow and Ratio Analysis.
 *
 * Pure read, like AccountReportService, whose ledger list, counted-lines rule
 * and closing-journal correction it uses - so a total here is the same total
 * the plain report shows (tests/Feature/Accounts/TallyReportTest.php holds
 * them equal).
 *
 * **Groups are walked by id, never found by name** (plan §3.4a): a ledger
 * sits in a group through `account_group_id`, a group in its parent through
 * `parent_id`, and every tree here is built by walking those - so a report
 * reads the same on the old five-group chart and on Tally's 28 groups. The
 * gross part of Income & Expenditure is the ledgers with a group on their
 * path flagged `affects_gross`. The few groups a ratio needs are found by
 * `system_key`.
 *
 * A tree row carries `depth`, `node` (its own key when it has children) and
 * `parents` (its ancestors' keys) so the screen can fold it (Enter, Alt+F1)
 * and the files can leave the detail out.
 */
class TallyReportService
{
    /** Report keys built here; the titles live in AccountReportService::REPORTS. */
    public const KEYS = ['balance', 'income', 'trial', 'group', 'group-vouchers', 'columnar', 'payables', 'receivables', 'cashflow', 'fundsflow', 'ratios'];

    /** Reports whose rows fold into groups (Alt+F1). */
    public const TREES = ['balance', 'income', 'trial', 'group', 'columnar', 'cashflow'];

    /** The longest month-by-month report: twelve columns and a total. */
    public const MAX_MONTHS = 12;

    /** Natures whose balance reads credit positive (Cr is the normal side). */
    private const CREDIT_NATURES = [AccountGroup::INCOME, AccountGroup::LIABILITY, AccountGroup::FUND];

    /** @var array<int, array{id: int, parent: ?int, name: string, nature: string, order: int, gross: bool, key: ?string, alive: bool}>|null */
    private ?array $groups = null;

    /** The company $groups was read for: one instance may serve several companies. */
    private ?int $groupsCompany = null;

    /** @var array<int, list<int>> */
    private array $chains = [];

    public function __construct(
        private readonly AccountReportService $reports,
        private readonly LedgerBalanceService $balances,
    ) {}

    /**
     * One report's figures.
     *
     * @return array<string, mixed>
     */
    public function report(string $report, string $from, string $to, ?int $ledgerId = null, ?int $groupId = null): array
    {
        return match ($report) {
            'balance' => $this->balanceSheet($to),
            'income' => $this->incomeExpenditure($from, $to),
            'trial' => $this->trialBalance($to),
            'group' => $this->groupSummary($this->requireGroup($groupId), $from, $to),
            'group-vouchers' => $this->groupVouchers($this->requireGroup($groupId), $from, $to),
            'columnar' => $this->columnar($from, $to, $ledgerId, $groupId),
            'payables' => $this->outstandings('payables', $to),
            'receivables' => $this->outstandings('receivables', $to),
            'cashflow' => $this->cashFlow($from, $to),
            'fundsflow' => $this->fundsFlow($from, $to),
            'ratios' => $this->ratios($from, $to),
            default => throw new DomainRefusal(__('There is no report called ":r".', ['r' => $report]), 'report'),
        };
    }

    // ------------------------------------------------------------ balance sheet

    /**
     * Liabilities (with capital and funds) on the left, assets on the right,
     * each as primary groups that open into sub-groups and ledgers. The
     * unclosed income and expense net to one "Income & Expenditure A/c" line
     * on the left, as AccountReportService::balanceSheet() does - the totals
     * are the same.
     *
     * @return array<string, mixed>
     */
    public function balanceSheet(string $asOf): array
    {
        $left = [];
        $right = [];
        $surplus = '0.00';

        foreach ($this->balances->balances(null, $asOf) as $id => $balance) {
            if (bccomp($balance, '0', 2) === 0) {
                continue;
            }

            match ($this->reports->ledgerInfo($id)['nature']) {
                AccountGroup::ASSET => $right[$id] = [$balance],
                AccountGroup::LIABILITY, AccountGroup::FUND => $left[$id] = [bcsub('0', $balance, 2)],
                default => $surplus = bcsub($surplus, $balance, 2),
            };
        }

        $leftTree = $this->tree($left, 1);
        $rightTree = $this->tree($right, 1);
        $leftTotal = bcadd(self::sum($leftTree), $surplus, 2);
        $rightTotal = self::sum($rightTree);

        return [
            'report' => 'balance',
            'as_of' => $asOf,
            'liabilities' => $leftTree,
            'assets' => $rightTree,
            'surplus' => $surplus,
            'liabilities_total' => $leftTotal,
            'assets_total' => $rightTotal,
            'difference' => bcsub($rightTotal, $leftTotal, 2),
            'balanced' => bccomp($rightTotal, $leftTotal, 2) === 0,
        ];
    }

    // --------------------------------------------------- income & expenditure

    /**
     * Tally's Trading and Profit & Loss, in a school's words. First the gross
     * part - Sales and Direct Incomes against Purchase and Direct Expenses
     * (every ledger with an `affects_gross` group on its path) - giving the
     * gross surplus; then the indirect part, which carries the gross surplus
     * in and ends on the net surplus. Gross + indirect = the plain report's
     * surplus. On a chart with no gross groups the first part is empty.
     *
     * @return array<string, mixed>
     */
    public function incomeExpenditure(string $from, string $to): array
    {
        $parts = ['gross_income' => [], 'gross_expense' => [], 'income' => [], 'expense' => []];
        $ids = [];

        foreach ($this->reports->ledgers() as $id => $l) {
            if (in_array($l['nature'], [AccountGroup::INCOME, AccountGroup::EXPENSE], true)) {
                $ids[] = $id;
            }
        }

        $moves = $ids === [] ? [] : $this->reports->withoutClosing($this->balances->movements($ids, $from, $to), $from, $to);

        foreach ($moves as $id => $move) {
            $info = $this->reports->ledgerInfo($id);
            $isIncome = $info['nature'] === AccountGroup::INCOME;
            $amount = $isIncome ? bcsub('0', $move['net'], 2) : $move['net'];

            if (bccomp($amount, '0', 2) === 0) {
                continue;
            }

            $gross = $this->isGross($info['group_id']);
            $parts[($gross ? 'gross_' : '').($isIncome ? 'income' : 'expense')][$id] = [$amount];
        }

        $trees = array_map(fn (array $amounts) => $this->tree($amounts, 1), $parts);
        $totals = array_map(fn (array $tree) => self::sum($tree), $trees);
        $gross = bcsub($totals['gross_income'], $totals['gross_expense'], 2);
        $net = bcsub(bcadd($gross, $totals['income'], 2), $totals['expense'], 2);

        return [
            'report' => 'income',
            'from' => $from,
            'to' => $to,
            'gross_income' => ['nodes' => $trees['gross_income'], 'total' => $totals['gross_income']],
            'gross_expense' => ['nodes' => $trees['gross_expense'], 'total' => $totals['gross_expense']],
            'income' => ['nodes' => $trees['income'], 'total' => $totals['income']],
            'expense' => ['nodes' => $trees['expense'], 'total' => $totals['expense']],
            'has_gross' => $trees['gross_income'] !== [] || $trees['gross_expense'] !== [],
            'gross_surplus' => $gross,
            'income_total' => bcadd($totals['gross_income'], $totals['income'], 2),
            'expense_total' => bcadd($totals['gross_expense'], $totals['expense'], 2),
            'surplus' => $net,
        ];
    }

    // ------------------------------------------------------------ trial balance

    /**
     * Every ledger with a balance, under its groups, in a debit or a credit
     * column. A group row adds up its ledgers' debit balances and their
     * credit balances separately, so the columns total exactly what the
     * ledger-wise trial balance totals.
     *
     * @return array<string, mixed>
     */
    public function trialBalance(string $asOf): array
    {
        $values = [];

        foreach ($this->balances->balances(null, $asOf) as $id => $balance) {
            $sign = bccomp($balance, '0', 2);
            if ($sign === 0) {
                continue;
            }

            $this->reports->ledgerInfo($id);
            $values[$id] = $sign > 0 ? [$balance, '0.00'] : ['0.00', bcsub('0', $balance, 2)];
        }

        $tree = $this->tree($values, 2);
        $totals = self::sums($tree, 2);

        return [
            'report' => 'trial',
            'as_of' => $asOf,
            'nodes' => $tree,
            'debit' => $totals[0],
            'credit' => $totals[1],
            'balanced' => bccomp($totals[0], $totals[1], 2) === 0,
        ];
    }

    // ------------------------------------------------------------ group summary

    /**
     * One group opened: its sub-groups and ledgers, each with the balance
     * brought forward, the debits and credits of the period and the closing
     * balance (debit positive). The group's own line is the sum of them.
     *
     * @return array<string, mixed>
     */
    public function groupSummary(int $groupId, string $from, string $to): array
    {
        $ids = $this->ledgersUnder($groupId);
        $opening = $ids === [] ? [] : $this->balances->balances($ids, CarbonImmutable::parse($from)->subDay());
        $moves = $ids === [] ? [] : $this->balances->movements($ids, $from, $to);
        $values = [];

        foreach ($ids as $id) {
            $open = bcadd($opening[$id] ?? '0', '0', 2);
            $dr = $moves[$id]['debit'] ?? '0.00';
            $cr = $moves[$id]['credit'] ?? '0.00';

            if (bccomp($open, '0', 2) === 0 && bccomp($dr, '0', 2) === 0 && bccomp($cr, '0', 2) === 0) {
                continue;
            }

            $values[$id] = [$open, $dr, $cr, bcsub(bcadd($open, $dr, 2), $cr, 2)];
        }

        $tree = $this->tree($values, 4, $groupId);

        return [
            'report' => 'group',
            'from' => $from,
            'to' => $to,
            'group' => $this->groupInfo($groupId),
            'nodes' => $tree,
            'totals' => self::sums($tree, 4),
        ];
    }

    /**
     * Every voucher line on the ledgers under a group for the period, with
     * the group's balance brought forward, a running balance and the closing
     * balance - shaped like a book, so the screen pages it the same way.
     *
     * @return array<string, mixed>
     */
    public function groupVouchers(int $groupId, string $from, string $to): array
    {
        $ids = $this->ledgersUnder($groupId);
        $opening = '0.00';

        foreach ($ids === [] ? [] : $this->balances->balances($ids, CarbonImmutable::parse($from)->subDay()) as $balance) {
            $opening = bcadd($opening, $balance, 2);
        }

        $lines = $ids === [] ? collect() : $this->reports->countedLines()
            ->whereIn('voucher_lines.ledger_id', $ids)
            ->whereBetween('voucher_lines.voucher_date', [$from, $to])
            ->orderBy('voucher_lines.voucher_date')
            ->orderBy('voucher_lines.voucher_id')
            ->orderBy('voucher_lines.id')
            ->select([
                'voucher_lines.ledger_id', 'voucher_lines.voucher_date', 'voucher_lines.voucher_id',
                'voucher_lines.debit_amount', 'voucher_lines.credit_amount', 'voucher_lines.narration AS line_narration',
                'vouchers.number', 'vouchers.type', 'vouchers.status', 'vouchers.narration',
            ])
            ->toBase()
            ->get();

        $running = $opening;
        $debit = '0.00';
        $credit = '0.00';
        $rows = [];

        foreach ($lines as $r) {
            $dr = bcadd((string) $r->debit_amount, '0', 2);
            $cr = bcadd((string) $r->credit_amount, '0', 2);
            $running = bcadd($running, bcsub($dr, $cr, 2), 2);
            $debit = bcadd($debit, $dr, 2);
            $credit = bcadd($credit, $cr, 2);

            $rows[] = [
                'date' => (string) $r->voucher_date,
                'voucher_id' => (int) $r->voucher_id,
                'number' => (string) $r->number,
                'type' => (string) $r->type,
                'status' => (string) $r->status,
                'narration' => $r->line_narration ?? $r->narration,
                'ledger_id' => (int) $r->ledger_id,
                'ledger_name' => $this->reports->ledgerInfo((int) $r->ledger_id)['name'],
                'debit' => $dr,
                'credit' => $cr,
                'balance' => $running,
            ];
        }

        return [
            'report' => 'group-vouchers',
            'from' => $from,
            'to' => $to,
            'group' => $this->groupInfo($groupId),
            'opening' => $opening,
            'debit' => $debit,
            'credit' => $credit,
            'closing' => $running,
            'rows' => $rows,
        ];
    }

    // ----------------------------------------------------------------- columnar

    /**
     * A ledger or a group, month by month across the period (twelve months
     * at most), each figure on the account's normal side: income, liability
     * and fund credit positive, asset and expense debit positive. A group
     * lists its sub-groups and ledgers; a ledger its debits and credits. The
     * last line is the balance at each month's end - for income and expense,
     * the running total from the first month.
     *
     * @return array<string, mixed>
     */
    public function columnar(string $from, string $to, ?int $ledgerId, ?int $groupId): array
    {
        if ($groupId === null && $ledgerId === null) {
            throw new DomainRefusal(__('Pick a group or a ledger to lay out month by month.'), 'group');
        }

        $months = $this->months($from, $to);
        $width = count($months) + 1;

        if ($groupId !== null) {
            $info = $this->groupInfo($groupId);
            $ids = $this->ledgersUnder($groupId);
            $nature = $info['nature'];
            $subject = ['kind' => 'group', 'id' => $groupId, 'name' => $info['name']];
        } else {
            $info = $this->reports->ledgerInfo((int) $ledgerId);
            $ids = [$info['id']];
            $nature = $info['nature'];
            $subject = ['kind' => 'ledger', 'id' => $info['id'], 'name' => $info['name']];
        }

        $sign = in_array($nature, self::CREDIT_NATURES, true) ? '-1' : '1';
        $flow = in_array($nature, [AccountGroup::INCOME, AccountGroup::EXPENSE], true);
        $net = [];
        $debits = array_fill(0, $width, '0.00');
        $credits = array_fill(0, $width, '0.00');
        $closing = [];
        $running = '0.00';

        if (! $flow && $ids !== []) {
            foreach ($this->balances->balances($ids, CarbonImmutable::parse($months[0]['from'])->subDay()) as $balance) {
                $running = bcadd($running, $balance, 2);
            }
        }

        foreach ($months as $m => $month) {
            $moves = $ids === [] ? [] : $this->balances->movements($ids, $month['from'], $month['to']);
            $moves = $flow ? $this->reports->withoutClosing($moves, $month['from'], $month['to']) : $moves;

            foreach ($moves as $id => $move) {
                $net[$id] ??= array_fill(0, $width, '0.00');
                $value = bcmul($move['net'], $sign, 2);
                $net[$id][$m] = $value;
                $net[$id][$width - 1] = bcadd($net[$id][$width - 1], $value, 2);
                $debits[$m] = bcadd($debits[$m], $move['debit'], 2);
                $credits[$m] = bcadd($credits[$m], $move['credit'], 2);
                $running = bcadd($running, $move['net'], 2);
            }

            $closing[$m] = bcmul($running, $sign, 2);
        }

        $debits[$width - 1] = array_reduce(array_slice($debits, 0, -1), fn (string $c, string $v) => bcadd($c, $v, 2), '0.00');
        $credits[$width - 1] = array_reduce(array_slice($credits, 0, -1), fn (string $c, string $v) => bcadd($c, $v, 2), '0.00');
        $closing[$width - 1] = $closing[$width - 2] ?? '0.00';

        $values = array_filter($net, fn (array $v) => count(array_filter($v, fn (string $x) => bccomp($x, '0', 2) !== 0)) > 0);
        $tree = $groupId !== null ? $this->tree($values, $width, $groupId) : [];
        $totals = $groupId !== null ? self::sums($tree, $width) : ($net[$ledgerId] ?? array_fill(0, $width, '0.00'));

        return [
            'report' => 'columnar',
            'from' => $from,
            'to' => $to,
            'subject' => $subject,
            'credit_side' => $sign === '-1',
            'months' => array_column($months, 'label'),
            'nodes' => $tree,
            'debits' => $debits,
            'credits' => $credits,
            'totals' => $totals,
            'closing' => $closing,
        ];
    }

    // ------------------------------------------------------------- outstandings

    /**
     * Bill by bill, what is owed (payables: Sundry Creditors and every party
     * with vendor bills) or owed to the school (receivables: Sundry Debtors,
     * the RTE receivable), as at the date. A bill is aged from its own date
     * into 0-30, 31-60, 61-90 and over 90 days; an advance paid ahead stands
     * against the bills; whatever of the ledger's balance no bill explains
     * is "On account", so a party's lines add up to its ledger balance.
     *
     * @return array<string, mixed>
     */
    public function outstandings(string $side, string $asOf): array
    {
        $day = CarbonImmutable::parse($asOf)->startOfDay();
        $payables = $side === 'payables';
        $partyIds = $this->outstandingParties($payables);
        $items = $partyIds === [] ? new EloquentCollection : OpenItem::query()
            ->whereIn('party_ledger_id', $partyIds)
            ->where('status', '!=', OpenItem::CANCELLED)
            ->whereDate('item_date', '<=', $day->toDateString())
            ->orderBy('item_date')
            ->orderBy('id')
            ->get(['id', 'party_ledger_id', 'kind', 'item_date', 'reference', 'amount', 'voucher_id']);

        $settled = [];
        foreach ($items->modelKeys() === [] ? [] : array_chunk($items->modelKeys(), 1000) as $chunk) {
            OpenItemSettlement::query()
                ->whereIn('open_item_id', $chunk)
                ->whereDate('settled_on', '<=', $day->toDateString())
                ->groupBy('open_item_id')
                ->selectRaw('open_item_id, SUM(amount) AS paid')
                ->toBase()
                ->get()
                ->each(function ($r) use (&$settled) {
                    $settled[(int) $r->open_item_id] = bcadd((string) $r->paid, '0', 2);
                });
        }

        $balances = $partyIds === [] ? [] : $this->balances->balances($partyIds, $day);
        $buckets = array_keys(VendorService::BUCKETS);
        $parties = [];
        $totals = ['bills' => '0.00', 'advances' => '0.00', 'on_account' => '0.00', 'net' => '0.00'] + array_fill_keys($buckets, '0.00');

        foreach ($partyIds as $partyId) {
            $lines = [];
            $bills = '0.00';
            $advances = '0.00';

            foreach ($items->where('party_ledger_id', $partyId) as $item) {
                /** @var OpenItem $item */
                $left = bcsub((string) $item->amount, $settled[$item->id] ?? '0.00', 2);
                if (bccomp($left, '0', 2) <= 0) {
                    continue;
                }

                $age = (int) $item->item_date->diffInDays($day);
                $isBill = $item->kind === OpenItem::BILL;
                $bucket = $isBill ? VendorService::bucket($age) : null;

                $lines[] = [
                    'kind' => $item->kind,
                    'date' => $item->item_date->toDateString(),
                    'reference' => $item->reference,
                    'voucher_id' => (int) $item->voucher_id,
                    'amount' => bcadd((string) $item->amount, '0', 2),
                    'pending' => $isBill ? $left : bcsub('0', $left, 2),
                    'age' => $age,
                    'bucket' => $bucket,
                ];

                if ($isBill) {
                    $bills = bcadd($bills, $left, 2);
                    $totals[$bucket] = bcadd($totals[$bucket], $left, 2);
                } else {
                    $advances = bcadd($advances, $left, 2);
                }
            }

            $balance = $balances[$partyId] ?? '0.00';
            $owed = $payables ? bcsub('0', $balance, 2) : bcadd($balance, '0', 2);
            $onAccount = bcsub($owed, bcsub($bills, $advances, 2), 2);

            if ($lines === [] && bccomp($onAccount, '0', 2) === 0) {
                continue;
            }

            $parties[] = [
                'id' => $partyId,
                'name' => $this->reports->ledgerInfo($partyId)['name'],
                'lines' => $lines,
                'bills' => $bills,
                'advances' => $advances,
                'on_account' => $onAccount,
                'net' => $owed,
            ];

            $totals['bills'] = bcadd($totals['bills'], $bills, 2);
            $totals['advances'] = bcadd($totals['advances'], $advances, 2);
            $totals['on_account'] = bcadd($totals['on_account'], $onAccount, 2);
            $totals['net'] = bcadd($totals['net'], $owed, 2);
        }

        usort($parties, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return ['report' => $side, 'as_of' => $day->toDateString(), 'parties' => $parties, 'totals' => $totals];
    }

    /**
     * Payables: ledgers under the Sundry Creditors group (`vendors`) and any
     * ledger with a vendor bill or advance. Receivables: ledgers under Sundry
     * Debtors (`tally_sundry_debtors`) and the RTE receivable.
     *
     * @return list<int>
     */
    private function outstandingParties(bool $payables): array
    {
        $groupId = $this->groupByKey($payables ? 'vendors' : 'tally_sundry_debtors');
        $ids = $groupId === null ? [] : $this->ledgersUnder($groupId);

        if ($payables) {
            $ids = array_merge($ids, OpenItem::query()->distinct()->pluck('party_ledger_id')->map(fn ($id) => (int) $id)->all());
        } else {
            foreach ($this->reports->ledgers() as $id => $l) {
                if ($l['system_key'] === 'rte_receivable') {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique(array_filter($ids, fn (int $id) => isset($this->reports->ledgers()[$id]))));
    }

    // ---------------------------------------------------------------- cash flow

    /**
     * Where the cash and bank money came from and went to, month by month:
     * every voucher touching a cash or bank ledger is read whole, and each of
     * its other lines is an inflow (a credit) or an outflow (a debit) under
     * that ledger's group. A contra between two money ledgers has no other
     * line, so it drops out; a cancelled voucher and its reversal in the same
     * month drop out together. Each month: opening + inflow - outflow =
     * closing.
     *
     * @return array<string, mixed>
     */
    public function cashFlow(string $from, string $to): array
    {
        $months = $this->months($from, $to);
        $width = count($months) + 1;
        $money = array_keys($this->reports->ofKind(Ledger::CASH, Ledger::BANK));
        $in = [];
        $out = [];
        $opening = [];
        $closing = [];

        foreach ($months as $m => $month) {
            $opening[$m] = self::total($money === [] ? [] : $this->balances->balances($money, CarbonImmutable::parse($month['from'])->subDay()));
            $closing[$m] = self::total($money === [] ? [] : $this->balances->balances($money, $month['to']));

            $voucherIds = $money === [] ? [] : $this->reports->countedLines()
                ->whereIn('voucher_lines.ledger_id', $money)
                ->whereBetween('voucher_lines.voucher_date', [$month['from'], $month['to']])
                ->distinct()
                ->pluck('voucher_lines.voucher_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            foreach (array_chunk($this->reports->withoutCancelledPairs($voucherIds), 1000) as $chunk) {
                VoucherLine::query()
                    ->whereIn('voucher_id', $chunk)
                    ->whereNotIn('ledger_id', $money)
                    ->toBase()
                    ->get(['ledger_id', 'debit_amount', 'credit_amount'])
                    ->each(function ($l) use (&$in, &$out, $m, $width) {
                        self::addAt($in, (int) $l->ledger_id, $m, $width, (string) $l->credit_amount);
                        self::addAt($out, (int) $l->ledger_id, $m, $width, (string) $l->debit_amount);
                    });
            }
        }

        $inTree = $this->tree($in, $width);
        $outTree = $this->tree($out, $width);
        $inTotals = self::sums($inTree, $width);
        $outTotals = self::sums($outTree, $width);
        $opening[$width - 1] = $opening[0] ?? '0.00';
        $closing[$width - 1] = $closing[$width - 2] ?? '0.00';

        $reconciles = true;
        for ($i = 0; $i < $width; $i++) {
            $reconciles = $reconciles && bccomp(bcsub(bcadd($opening[$i], $inTotals[$i], 2), $outTotals[$i], 2), $closing[$i], 2) === 0;
        }

        return [
            'report' => 'cashflow',
            'from' => $from,
            'to' => $to,
            'months' => array_column($months, 'label'),
            'opening' => $opening,
            'inflow' => ['nodes' => $inTree, 'totals' => $inTotals],
            'outflow' => ['nodes' => $outTree, 'totals' => $outTotals],
            'net' => array_map(fn (string $a, string $b) => bcsub($a, $b, 2), $inTotals, $outTotals),
            'closing' => $closing,
            'reconciles' => $reconciles,
        ];
    }

    // --------------------------------------------------------------- funds flow

    /**
     * Sources and applications of funds over the period: how each primary
     * group's balance moved (year-end closing journals left out on every
     * ledger, so they do not show as a movement), with cash and bank taken
     * out on a line of their own and income and expense netted to the
     * period's surplus or deficit. A balance going up on the debit side is an
     * application, on the credit side a source - so the two always agree.
     *
     * @return array<string, mixed>
     */
    public function fundsFlow(string $from, string $to): array
    {
        $ledgers = $this->reports->ledgers();
        $moves = $this->reports->withoutClosing($this->balances->movements(array_keys($ledgers), $from, $to), $from, $to);
        $groups = [];
        $money = '0.00';
        $surplus = '0.00';

        foreach ($moves as $id => $move) {
            $l = $ledgers[$id];

            if (in_array($l['kind'], [Ledger::CASH, Ledger::BANK], true)) {
                $money = bcadd($money, $move['net'], 2);
            } elseif (in_array($l['nature'], [AccountGroup::INCOME, AccountGroup::EXPENSE], true)) {
                $surplus = bcsub($surplus, $move['net'], 2);
            } else {
                $root = $this->chain($l['group_id'])[0] ?? 0;
                $groups[$root] = bcadd($groups[$root] ?? '0.00', $move['net'], 2);
            }
        }

        $sources = [];
        $applications = [];
        $add = function (string $change, array $line) use (&$sources, &$applications) {
            // Debit positive: a debit increase uses funds, a credit increase brings them.
            if (bccomp($change, '0', 2) > 0) {
                $applications[] = $line + ['amount' => $change];
            } elseif (bccomp($change, '0', 2) < 0) {
                $sources[] = $line + ['amount' => bcsub('0', $change, 2)];
            }
        };

        $add(bcsub('0', $surplus, 2), ['name' => bccomp($surplus, '0', 2) >= 0 ? __('Surplus for the period') : __('Deficit for the period'), 'group_id' => null]);

        uksort($groups, fn (int $a, int $b) => $this->groupSort($a) <=> $this->groupSort($b));
        foreach ($groups as $gid => $change) {
            $add($change, ['name' => $this->groups()[$gid]['name'] ?? __('Ungrouped'), 'group_id' => $gid > 0 ? $gid : null]);
        }

        $add($money, ['name' => bccomp($money, '0', 2) >= 0 ? __('Increase in cash and bank') : __('Decrease in cash and bank'), 'group_id' => null]);

        $total = fn (array $lines) => array_reduce($lines, fn (string $c, array $l) => bcadd($c, $l['amount'], 2), '0.00');

        return [
            'report' => 'fundsflow',
            'from' => $from,
            'to' => $to,
            'sources' => $sources,
            'applications' => $applications,
            'sources_total' => $total($sources),
            'applications_total' => $total($applications),
            'surplus' => $surplus,
        ];
    }

    // ----------------------------------------------------------- ratio analysis

    /**
     * The ratios a school's management reads (plan §4.5): salary as a share
     * of fee income, the current ratio, how many months of expenses the cash
     * and bank would cover, the surplus as a share of income, and fee income
     * as a share of all income. A ratio whose group is missing from the chart
     * or whose base is nil reads "—" rather than a made-up figure.
     *
     * @return array<string, mixed>
     */
    public function ratios(string $from, string $to): array
    {
        $ie = $this->incomeExpenditure($from, $to);
        $flows = $this->reports->withoutClosing($this->balances->movements(array_keys($this->reports->ledgers()), $from, $to), $from, $to);
        $flowOf = function (?int $groupId, bool $credit) use ($flows): ?string {
            if ($groupId === null) {
                return null;
            }

            $sum = '0.00';
            foreach ($this->ledgersUnder($groupId) as $id) {
                $sum = bcadd($sum, $flows[$id]['net'] ?? '0', 2);
            }

            return $credit ? bcsub('0', $sum, 2) : $sum;
        };
        $balanceOf = function (?int $groupId, bool $credit) use ($to): ?string {
            if ($groupId === null) {
                return null;
            }

            $ids = $this->ledgersUnder($groupId);
            $sum = self::total($ids === [] ? [] : $this->balances->balances($ids, $to));

            return $credit ? bcsub('0', $sum, 2) : $sum;
        };

        $fees = $flowOf($this->groupByKey('fee_income'), true);
        $salary = $flowOf($this->groupByKey('staff_expenses'), false);
        $currentAssets = $balanceOf($this->groupByKey('current_assets'), false);
        $currentLiabilities = $balanceOf($this->groupByKey('current_liabilities'), true);
        $money = array_keys($this->reports->ofKind(Ledger::CASH, Ledger::BANK));
        $cashBank = self::total($money === [] ? [] : $this->balances->balances($money, $to));
        $days = (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
        // An average month: 365.25 / 12 days.
        $monthsInPeriod = bcdiv((string) $days, '30.4375', 4);
        $monthlyExpense = bccomp($monthsInPeriod, '0', 4) > 0 ? bcdiv($ie['expense_total'], $monthsInPeriod, 2) : '0.00';

        return [
            'report' => 'ratios',
            'from' => $from,
            'to' => $to,
            'fee_income' => $fees,
            'salary' => $salary,
            'income' => $ie['income_total'],
            'expense' => $ie['expense_total'],
            'surplus' => $ie['surplus'],
            'current_assets' => $currentAssets,
            'current_liabilities' => $currentLiabilities,
            'cash_bank' => $cashBank,
            'monthly_expense' => $monthlyExpense,
            'salary_to_fees' => self::ratio($salary, $fees, '100', 1),
            'current_ratio' => self::ratio($currentAssets, $currentLiabilities, '1', 2),
            'months_covered' => self::ratio($cashBank, $monthlyExpense, '1', 1),
            'surplus_to_income' => self::ratio($ie['surplus'], $ie['income_total'], '100', 1),
            'fees_to_income' => self::ratio($fees, $ie['income_total'], '100', 1),
            'working_capital' => $currentAssets !== null && $currentLiabilities !== null ? bcsub($currentAssets, $currentLiabilities, 2) : null,
        ];
    }

    /** a ÷ b × scale, rounded; null when either is missing or b is nil. */
    private static function ratio(?string $a, ?string $b, string $scale, int $places): ?string
    {
        if ($a === null || $b === null || bccomp($b, '0', 2) === 0) {
            return null;
        }

        return self::round(bcdiv(bcmul($a, $scale, 6), $b, $places + 2), $places);
    }

    /** Half-up rounding of a bcmath string. */
    private static function round(string $value, int $places): string
    {
        $nudge = '0.'.str_repeat('0', $places).'5';

        return bccomp($value, '0', $places + 2) >= 0 ? bcadd($value, $nudge, $places) : bcsub($value, $nudge, $places);
    }

    // ------------------------------------------------------------------ table

    /**
     * The report flattened for drawing (AccountReportService::table() adds the
     * title and the period). A two-sided report also carries `tform`: its
     * parts, each a left and a right side with their rows and total, which
     * the screen and the PDF lay side by side; `rows` is the same content one
     * side under the other, for the Excel sheet and the app.
     *
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    public function table(array $d): array
    {
        return match ((string) $d['report']) {
            'balance' => $this->balanceTable($d),
            'income' => $this->incomeTable($d),
            'trial' => $this->trialTable($d),
            'group' => $this->groupTable($d),
            'group-vouchers' => $this->groupVouchersTable($d),
            'columnar' => $this->columnarTable($d),
            'payables', 'receivables' => $this->outstandingTable($d),
            'cashflow' => $this->cashFlowTable($d),
            'fundsflow' => $this->fundsFlowTable($d),
            default => $this->ratiosTable($d),
        };
    }

    /**
     * A title's suffix: the group or ledger the report is about.
     *
     * @param  array<string, mixed>  $d
     */
    public function subject(array $d): ?string
    {
        return match ((string) $d['report']) {
            'group', 'group-vouchers' => $d['group']['name'],
            'columnar' => $d['subject']['name'],
            default => null,
        };
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function balanceTable(array $d): array
    {
        $money = [self::col(__('Particulars')), self::col(__('Amount'), true)];
        $cells = fn (array $n) => [$n['name'], $n['values'][0]];

        $left = $this->flatten($d['liabilities'], $cells);
        $left[] = self::row('group', [__('Income & Expenditure A/c'), (string) $d['surplus']], note: __('Surplus / deficit to date'));
        $right = $this->flatten($d['assets'], $cells);

        $tform = [[
            'left' => ['label' => __('Liabilities'), 'rows' => $left, 'total' => (string) $d['liabilities_total']],
            'right' => ['label' => __('Assets'), 'rows' => $right, 'total' => (string) $d['assets_total']],
        ]];

        return [
            'columns' => $money,
            'rows' => self::tformRows($tform),
            'tform' => $tform,
            'summary' => [
                self::tile(__('Liabilities and funds'), (string) $d['liabilities_total']),
                self::tile(__('Assets'), (string) $d['assets_total']),
                self::tile(__('Surplus / deficit to date'), (string) $d['surplus'], bccomp((string) $d['surplus'], '0', 2) >= 0 ? 'success' : 'error'),
                self::note(__('Check'), $d['balanced'] ? __('Both sides agree') : __('Out by :amount', ['amount' => self::abs((string) $d['difference'])]), $d['balanced'] ? 'success' : 'error'),
            ],
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function incomeTable(array $d): array
    {
        $cells = fn (array $n) => [$n['name'], $n['values'][0]];
        $gross = (string) $d['gross_surplus'];
        $net = (string) $d['surplus'];
        $grossUp = bccomp($gross, '0', 2) >= 0;
        $tform = [];

        if ($d['has_gross']) {
            $left = $this->flatten($d['gross_expense']['nodes'], $cells);
            $right = $this->flatten($d['gross_income']['nodes'], $cells);

            if (bccomp($gross, '0', 2) > 0) {
                $left[] = self::row('subtotal', [__('Gross surplus c/o'), $gross]);
            } elseif (bccomp($gross, '0', 2) < 0) {
                $right[] = self::row('subtotal', [__('Gross deficit c/o'), self::abs($gross)]);
            }

            $side = bccomp($d['gross_income']['total'], $d['gross_expense']['total'], 2) >= 0 ? $d['gross_income']['total'] : $d['gross_expense']['total'];
            $tform[] = [
                'left' => ['label' => __('Direct expenditure'), 'rows' => $left, 'total' => $side],
                'right' => ['label' => __('Direct income'), 'rows' => $right, 'total' => $side],
            ];
        }

        $left = [];
        $right = [];
        if ($d['has_gross'] && bccomp($gross, '0', 2) < 0) {
            $left[] = self::row('subtotal', [__('Gross deficit b/f'), self::abs($gross)]);
        }
        if ($d['has_gross'] && bccomp($gross, '0', 2) > 0) {
            $right[] = self::row('subtotal', [__('Gross surplus b/f'), $gross]);
        }
        array_push($left, ...$this->flatten($d['expense']['nodes'], $cells));
        array_push($right, ...$this->flatten($d['income']['nodes'], $cells));

        if (bccomp($net, '0', 2) > 0) {
            $left[] = self::row('total', [__('Surplus (income over expenditure)'), $net]);
        } elseif (bccomp($net, '0', 2) < 0) {
            $right[] = self::row('total', [__('Deficit (expenditure over income)'), self::abs($net)]);
        }

        $leftTotal = bcadd(bcadd($d['expense']['total'], $grossUp ? '0' : self::abs($gross), 2), bccomp($net, '0', 2) > 0 ? $net : '0', 2);
        $rightTotal = bcadd(bcadd($d['income']['total'], $grossUp ? $gross : '0', 2), bccomp($net, '0', 2) < 0 ? self::abs($net) : '0', 2);

        $tform[] = [
            'left' => ['label' => $d['has_gross'] ? __('Indirect expenditure') : __('Expenditure'), 'rows' => $left, 'total' => $leftTotal],
            'right' => ['label' => $d['has_gross'] ? __('Indirect income') : __('Income'), 'rows' => $right, 'total' => $rightTotal],
        ];

        $summary = [
            self::tile(__('Income'), (string) $d['income_total']),
            self::tile(__('Expenditure'), (string) $d['expense_total']),
        ];
        if ($d['has_gross']) {
            $summary[] = self::tile($grossUp ? __('Gross surplus') : __('Gross deficit'), self::abs($gross), $grossUp ? 'success' : 'error');
        }
        $summary[] = self::tile(bccomp($net, '0', 2) >= 0 ? __('Surplus') : __('Deficit'), self::abs($net), bccomp($net, '0', 2) >= 0 ? 'success' : 'error');

        return [
            'columns' => [self::col(__('Particulars')), self::col(__('Amount'), true)],
            'rows' => self::tformRows($tform),
            'tform' => $tform,
            'summary' => $summary,
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function trialTable(array $d): array
    {
        $rows = $this->flatten($d['nodes'], fn (array $n) => [$n['name'], self::blank($n['values'][0]), self::blank($n['values'][1])]);
        $rows[] = self::row('total', [__('Grand total'), (string) $d['debit'], (string) $d['credit']]);

        return [
            'columns' => [self::col(__('Particulars')), self::col(__('Debit'), true), self::col(__('Credit'), true)],
            'rows' => $rows,
            'summary' => [
                self::tile(__('Debit total'), (string) $d['debit']),
                self::tile(__('Credit total'), (string) $d['credit']),
                self::note(__('Check'), $d['balanced'] ? __('Debit equals credit') : __('Out by :amount', ['amount' => self::abs(bcsub((string) $d['debit'], (string) $d['credit'], 2))]), $d['balanced'] ? 'success' : 'error'),
            ],
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function groupTable(array $d): array
    {
        $rows = $this->flatten($d['nodes'], fn (array $n) => [$n['name'], $n['values'][0], self::blank($n['values'][1]), self::blank($n['values'][2]), $n['values'][3]]);
        $t = $d['totals'];

        if ($rows === []) {
            $rows[] = self::row('note', [__('Nothing under this group in these dates.'), null, null, null, null]);
        }
        $rows[] = self::row('total', [__('Grand total'), $t[0], $t[1], $t[2], $t[3]]);

        return [
            'columns' => [self::col(__('Particulars')), self::col(__('Opening'), balance: true), self::col(__('Debit'), true), self::col(__('Credit'), true), self::col(__('Closing'), balance: true)],
            'rows' => $rows,
            'summary' => [
                self::tile(__('Opening'), $t[0], side: true),
                self::tile(__('Debit'), $t[1]),
                self::tile(__('Credit'), $t[2]),
                self::tile(__('Closing'), $t[3], 'copper', true),
            ],
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function groupVouchersTable(array $d): array
    {
        $columns = [self::col(__('Date')), self::col(__('Voucher')), self::col(__('Type')), self::col(__('Particulars')), self::col(__('Narration')), self::col(__('Debit'), true), self::col(__('Credit'), true), self::col(__('Balance'), balance: true)];
        $rows = [self::row('note', [__('Opening balance'), null, null, null, null, null, null, (string) $d['opening']])];

        foreach ($d['rows'] as $r) {
            $rows[] = self::row('row', [
                AccountReportService::show($r['date']),
                $r['number'].($r['status'] === 'cancelled' ? ' ('.__('cancelled').')' : ''),
                $r['type'],
                $r['ledger_name'],
                $r['narration'],
                self::blank($r['debit']),
                self::blank($r['credit']),
                $r['balance'],
            ], $r['ledger_id'], $r['status'], voucherId: $r['voucher_id'], date: $r['date']);
        }

        $rows[] = self::row('subtotal', [__('Total for the period'), null, null, null, null, (string) $d['debit'], (string) $d['credit'], null]);
        $rows[] = self::row('total', [__('Closing balance'), null, null, null, null, null, null, (string) $d['closing']]);

        return [
            'columns' => $columns,
            'rows' => $rows,
            'summary' => [
                self::tile(__('Opening'), (string) $d['opening'], side: true),
                self::tile(__('Debit'), (string) $d['debit']),
                self::tile(__('Credit'), (string) $d['credit']),
                self::tile(__('Closing'), (string) $d['closing'], 'copper', true),
            ],
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function columnarTable(array $d): array
    {
        $columns = [self::col(__('Particulars'))];
        foreach ($d['months'] as $label) {
            $columns[] = self::col($label, true);
        }
        $columns[] = self::col(__('Total'), true);

        $blank = fn (array $values) => array_map(fn (string $v) => self::blank($v), $values);

        if ($d['subject']['kind'] === 'group') {
            $rows = $this->flatten($d['nodes'], fn (array $n) => array_merge([$n['name']], $blank($n['values'])));
            $rows[] = self::row('subtotal', array_merge([__('Net for the month')], $d['totals']));
        } else {
            $rows = [
                self::row('row', array_merge([__('Debit')], $blank($d['debits']))),
                self::row('row', array_merge([__('Credit')], $blank($d['credits']))),
                self::row('subtotal', array_merge([__('Net for the month')], $d['totals'])),
            ];
        }

        $rows[] = self::row('total', array_merge([__('Closing balance')], $d['closing']));
        $total = $d['totals'][count($d['totals']) - 1];

        return [
            'columns' => $columns,
            'rows' => $rows,
            'summary' => [
                self::tile(__('Net for the period'), $total),
                self::tile(__('Closing balance'), $d['closing'][count($d['closing']) - 1], 'copper'),
                self::note(__('Shown as'), $d['credit_side'] ? __('Credit side positive') : __('Debit side positive'), 'ink'),
            ],
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function outstandingTable(array $d): array
    {
        $buckets = array_keys(VendorService::BUCKETS);
        $columns = [self::col(__('Date')), self::col(__('Ref. no.')), self::col(__('Party')), self::col(__('Bill amount'), true), self::col(__('Pending'), true), self::col(__('Age (days)'), false, 'right')];
        foreach ($buckets as $b) {
            $columns[] = self::col($b === '90+' ? __('Over 90') : __(':range days', ['range' => $b]), true);
        }

        $rows = [];
        foreach ($d['parties'] as $p) {
            foreach ($p['lines'] as $l) {
                $cells = [AccountReportService::show($l['date']), $l['kind'] === OpenItem::ADVANCE ? __('Advance') : ($l['reference'] ?? '—'), $p['name'], $l['amount'], $l['pending'], (string) $l['age']];
                foreach ($buckets as $b) {
                    $cells[] = $l['bucket'] === $b ? $l['pending'] : null;
                }
                $rows[] = self::row('row', $cells, $p['id'], voucherId: $l['voucher_id'], date: $l['date']);
            }

            if (bccomp($p['on_account'], '0', 2) !== 0) {
                $rows[] = self::row('row', array_merge([null, __('On account'), $p['name'], null, $p['on_account'], null], array_fill(0, count($buckets), null)), $p['id']);
            }

            if (count($p['lines']) + (bccomp($p['on_account'], '0', 2) !== 0 ? 1 : 0) > 1) {
                $rows[] = self::row('subtotal', array_merge([null, null, __('Total :party', ['party' => $p['name']]), null, $p['net'], null], array_fill(0, count($buckets), null)));
            }
        }

        if ($rows === []) {
            $rows[] = self::row('note', array_merge([__('Nothing outstanding on this date.')], array_fill(0, 5 + count($buckets), null)));
        }

        $t = $d['totals'];
        $total = [__('Total'), null, null, null, $t['net'], null];
        foreach ($buckets as $b) {
            $total[] = $t[$b];
        }
        $rows[] = self::row('total', $total);

        $summary = [self::tile($d['report'] === 'payables' ? __('Total payable') : __('Total receivable'), $t['net'], 'copper')];
        foreach ($buckets as $b) {
            $summary[] = self::tile($b === '90+' ? __('Over 90 days') : __(':range days', ['range' => $b]), $t[$b], $b === '90+' && bccomp($t[$b], '0', 2) > 0 ? 'error' : 'ink');
        }
        $summary[] = self::tile(__('Advances and on account'), bcsub($t['on_account'], $t['advances'], 2));

        return ['columns' => $columns, 'rows' => $rows, 'summary' => $summary];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function cashFlowTable(array $d): array
    {
        $columns = [self::col(__('Particulars'))];
        foreach ($d['months'] as $label) {
            $columns[] = self::col($label, true);
        }
        $columns[] = self::col(__('Total'), true);
        $width = count($d['months']) + 1;
        $blank = fn (array $values) => array_map(fn (string $v) => self::blank($v), $values);
        $cells = fn (array $n) => array_merge([$n['name']], $blank($n['values']));

        $rows = [self::row('note', array_merge([__('Opening cash and bank')], $d['opening']))];
        $rows[] = self::row('heading', array_pad([__('Inflow')], $width + 1, null));
        array_push($rows, ...$this->flatten($d['inflow']['nodes'], $cells));
        $rows[] = self::row('subtotal', array_merge([__('Total inflow')], $d['inflow']['totals']));
        $rows[] = self::row('heading', array_pad([__('Outflow')], $width + 1, null));
        array_push($rows, ...$this->flatten($d['outflow']['nodes'], $cells));
        $rows[] = self::row('subtotal', array_merge([__('Total outflow')], $d['outflow']['totals']));
        $rows[] = self::row('subtotal', array_merge([__('Net flow')], $d['net']));
        $rows[] = self::row('total', array_merge([__('Closing cash and bank')], $d['closing']));

        $last = $width - 1;

        return [
            'columns' => $columns,
            'rows' => $rows,
            'summary' => [
                self::tile(__('Opening cash + bank'), $d['opening'][$last]),
                self::tile(__('Inflow'), $d['inflow']['totals'][$last]),
                self::tile(__('Outflow'), $d['outflow']['totals'][$last]),
                self::tile(__('Closing cash + bank'), $d['closing'][$last], 'copper'),
                self::note(__('Check'), $d['reconciles'] ? __('Opening + inflow − outflow = closing') : __('Does not reconcile'), $d['reconciles'] ? 'success' : 'error'),
            ],
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function fundsFlowTable(array $d): array
    {
        $line = fn (array $l) => self::row($l['group_id'] !== null ? 'group' : 'row', [$l['name'], $l['amount']], groupId: $l['group_id']);
        $left = array_map($line, $d['applications']);
        $right = array_map($line, $d['sources']);

        $tform = [[
            'left' => ['label' => __('Application of funds'), 'rows' => $left, 'total' => (string) $d['applications_total']],
            'right' => ['label' => __('Sources of funds'), 'rows' => $right, 'total' => (string) $d['sources_total']],
        ]];
        $agree = bccomp((string) $d['sources_total'], (string) $d['applications_total'], 2) === 0;

        return [
            'columns' => [self::col(__('Particulars')), self::col(__('Amount'), true)],
            'rows' => self::tformRows($tform),
            'tform' => $tform,
            'summary' => [
                self::tile(__('Sources of funds'), (string) $d['sources_total']),
                self::tile(__('Application of funds'), (string) $d['applications_total']),
                self::note(__('Check'), $agree ? __('Both sides agree') : __('Does not reconcile'), $agree ? 'success' : 'error'),
            ],
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function ratiosTable(array $d): array
    {
        $rupees = fn (?string $v) => $v === null ? '—' : Money::rupees((float) $v);
        $pct = fn (?string $v) => $v === null ? '—' : $v.'%';

        $rows = [
            self::row('row', [__('Salary to fee income'), $pct($d['salary_to_fees']), __(':a staff expenses ÷ :b fee income', ['a' => $rupees($d['salary']), 'b' => $rupees($d['fee_income'])])]),
            self::row('row', [__('Current ratio'), $d['current_ratio'] === null ? '—' : $d['current_ratio'].' : 1', __(':a current assets ÷ :b current liabilities', ['a' => $rupees($d['current_assets']), 'b' => $rupees($d['current_liabilities'])])]),
            self::row('row', [__('Working capital'), $rupees($d['working_capital']), __('Current assets less current liabilities')]),
            self::row('row', [__('Months of expenses in cash and bank'), $d['months_covered'] === null ? '—' : __(':n months', ['n' => $d['months_covered']]), __(':a cash and bank ÷ :b average monthly expenditure', ['a' => $rupees($d['cash_bank']), 'b' => $rupees($d['monthly_expense'])])]),
            self::row('row', [__('Surplus to income'), $pct($d['surplus_to_income']), __(':a surplus ÷ :b total income', ['a' => $rupees($d['surplus']), 'b' => $rupees($d['income'])])]),
            self::row('row', [__('Fee income to total income'), $pct($d['fees_to_income']), __(':a fee income ÷ :b total income', ['a' => $rupees($d['fee_income']), 'b' => $rupees($d['income'])])]),
        ];

        return [
            'columns' => [self::col(__('Ratio')), self::col(__('Value'), false, 'right'), self::col(__('Worked out from'))],
            'rows' => $rows,
            'summary' => [
                self::note(__('Salary to fee income'), $pct($d['salary_to_fees']), 'ink'),
                self::note(__('Current ratio'), $d['current_ratio'] === null ? '—' : $d['current_ratio'].' : 1', 'ink'),
                self::note(__('Months of expenses in cash and bank'), $d['months_covered'] ?? '—', 'ink'),
                self::note(__('Surplus to income'), $pct($d['surplus_to_income']), 'ink'),
            ],
        ];
    }

    // ------------------------------------------------------------------- trees

    /**
     * Ledger figures folded into their groups. Each ledger carries a vector
     * of `$width` amounts; a group's vector is the sum of everything under
     * it. Groups come in the chart's order, then ledgers by name. With
     * `$under`, only what sits below that group, its children at the top.
     *
     * @param  array<int, list<string>>  $values  ledger_id => vector
     * @return list<array{type: string, id: int, name: string, values: list<string>, children: list<array<string, mixed>>}>
     */
    public function tree(array $values, int $width, ?int $under = null): array
    {
        $nodes = [];
        $top = ['groups' => [], 'ledgers' => []];

        foreach ($values as $ledgerId => $vector) {
            $chain = $this->chain($this->reports->ledgerInfo($ledgerId)['group_id']);

            if ($under !== null) {
                $at = array_search($under, $chain, true);
                if ($at === false) {
                    continue;
                }
                $chain = array_slice($chain, $at + 1);
            }

            $parent = null;
            foreach ($chain as $gid) {
                $nodes[$gid] ??= ['values' => array_fill(0, $width, '0.00'), 'groups' => [], 'ledgers' => []];
                $nodes[$gid]['values'] = self::plus($nodes[$gid]['values'], $vector);

                if ($parent === null) {
                    $top['groups'][$gid] = true;
                } else {
                    $nodes[$parent]['groups'][$gid] = true;
                }
                $parent = $gid;
            }

            if ($parent === null) {
                $top['ledgers'][] = $ledgerId;
            } else {
                $nodes[$parent]['ledgers'][] = $ledgerId;
            }
        }

        $build = function (array $groupIds, array $ledgerIds) use (&$build, $nodes, $values): array {
            $groupIds = array_keys($groupIds);
            usort($groupIds, fn (int $a, int $b) => $this->groupSort($a) <=> $this->groupSort($b));
            usort($ledgerIds, fn (int $a, int $b) => strcasecmp($this->reports->ledgerInfo($a)['name'], $this->reports->ledgerInfo($b)['name']));

            $out = [];
            foreach ($groupIds as $gid) {
                $out[] = ['type' => 'group', 'id' => $gid, 'name' => $this->groups()[$gid]['name'], 'values' => $nodes[$gid]['values'], 'children' => $build($nodes[$gid]['groups'], $nodes[$gid]['ledgers'])];
            }
            foreach ($ledgerIds as $id) {
                $out[] = ['type' => 'ledger', 'id' => $id, 'name' => $this->reports->ledgerInfo($id)['name'], 'values' => array_values($values[$id]), 'children' => []];
            }

            return $out;
        };

        return $build($top['groups'], $top['ledgers']);
    }

    /**
     * A tree as table rows, depth first. A group row drills into its Group
     * Summary (group_id), a ledger row into its statement (ledger_id).
     *
     * @param  list<array<string, mixed>>  $nodes
     * @param  callable(array<string, mixed>): list<?string>  $cells
     * @param  list<string>  $parents
     * @return list<array<string, mixed>>
     */
    private function flatten(array $nodes, callable $cells, int $depth = 0, array $parents = []): array
    {
        $rows = [];

        foreach ($nodes as $n) {
            $isGroup = $n['type'] === 'group';
            $key = 'g'.$n['id'];
            $rows[] = self::row(
                $isGroup ? 'group' : 'row',
                $cells($n),
                $isGroup ? null : $n['id'],
                groupId: $isGroup ? $n['id'] : null,
                depth: $depth,
                node: $isGroup && $n['children'] !== [] ? $key : null,
                parents: $parents,
            );

            if ($isGroup) {
                array_push($rows, ...$this->flatten($n['children'], $cells, $depth + 1, [...$parents, $key]));
            }
        }

        return $rows;
    }

    /**
     * A two-sided report's parts, one side under the other.
     *
     * @param  list<array{left: array{label: string, rows: list<array<string, mixed>>, total: string}, right: array{label: string, rows: list<array<string, mixed>>, total: string}}>  $tform
     * @return list<array<string, mixed>>
     */
    private static function tformRows(array $tform): array
    {
        $rows = [];
        foreach ($tform as $part) {
            foreach ([$part['left'], $part['right']] as $side) {
                $rows[] = self::row('heading', [$side['label'], null]);
                array_push($rows, ...$side['rows']);
                $rows[] = self::row('subtotal', [__('Total :what', ['what' => mb_strtolower($side['label'])]), $side['total']]);
            }
        }

        return $rows;
    }

    // ------------------------------------------------------------------ groups

    /**
     * Every group of the school, removed ones too (a removed group can still
     * hold a ledger with history).
     *
     * @return array<int, array{id: int, parent: ?int, name: string, nature: string, order: int, gross: bool, key: ?string, alive: bool}>
     */
    public function groups(): array
    {
        $companyId = app(AccountsContext::class)->companyId();

        if ($this->groups !== null && $this->groupsCompany === $companyId) {
            return $this->groups;
        }

        $this->groupsCompany = $companyId;
        $this->reports->ledgers();

        // A school whose database has not had the Tally columns yet (update
        // SQL pending) reads as a chart with no gross groups.
        $columns = ['id', 'parent_id', 'name', 'nature', 'sort_order', 'system_key', 'deleted_at'];
        if (Schema::hasColumn('account_groups', 'affects_gross')) {
            $columns[] = 'affects_gross';
        }

        return $this->groups = AccountGroup::withTrashed()
            ->get($columns)
            ->mapWithKeys(fn (AccountGroup $g) => [$g->id => [
                'id' => $g->id,
                'parent' => $g->parent_id !== null ? (int) $g->parent_id : null,
                'name' => (string) $g->name,
                'nature' => (string) $g->nature,
                'order' => (int) $g->sort_order,
                'gross' => (bool) $g->affects_gross,
                'key' => $g->system_key,
                'alive' => $g->deleted_at === null,
            ]])
            ->all();
    }

    /**
     * Group id => its path ("Current Assets › Bank Accounts"), in tree order,
     * for a group picker. Removed groups are left out.
     *
     * @return array<int, string>
     */
    public function groupPickList(): array
    {
        $children = [];
        foreach ($this->groups() as $id => $g) {
            if ($g['alive']) {
                $children[$g['parent'] !== null && isset($this->groups()[$g['parent']]) ? $g['parent'] : 0][] = $id;
            }
        }

        $out = [];
        $walk = function (int $parent, string $prefix) use (&$walk, &$out, $children) {
            $ids = $children[$parent] ?? [];
            usort($ids, fn (int $a, int $b) => $this->groupSort($a) <=> $this->groupSort($b));

            foreach ($ids as $id) {
                if (isset($out[$id])) {
                    continue;
                }
                $out[$id] = $prefix.$this->groups()[$id]['name'];
                $walk($id, $out[$id].' › ');
            }
        };
        $walk(0, '');

        return $out;
    }

    /** @return array{id: int, parent: ?int, name: string, nature: string, order: int, gross: bool, key: ?string, alive: bool} */
    public function groupInfo(int $id): array
    {
        return $this->groups()[$id] ?? throw new DomainRefusal(__('That group is not in this school\'s chart of accounts.'), 'group');
    }

    private function requireGroup(?int $id): int
    {
        if ($id === null) {
            throw new DomainRefusal(__('Pick a group.'), 'group');
        }

        return $this->groupInfo($id)['id'];
    }

    /** The group's id by its system key, or null when this chart has none. */
    public function groupByKey(string $key): ?int
    {
        foreach ($this->groups() as $id => $g) {
            if ($g['key'] === $key && $g['alive']) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Group ids from the root down to this group, walking parent_id. A loop
     * or a missing parent ends the walk rather than spinning.
     *
     * @return list<int>
     */
    public function chain(int $groupId): array
    {
        if (isset($this->chains[$groupId])) {
            return $this->chains[$groupId];
        }

        $groups = $this->groups();
        $chain = [];
        $id = $groupId;

        while ($id !== null && isset($groups[$id]) && ! in_array($id, $chain, true) && count($chain) < 32) {
            array_unshift($chain, $id);
            $id = $groups[$id]['parent'];
        }

        return $this->chains[$groupId] = $chain;
    }

    /** True when the group or one above it sits before the gross surplus (Sales, Purchase, Direct). */
    public function isGross(int $groupId): bool
    {
        foreach ($this->chain($groupId) as $id) {
            if ($this->groups()[$id]['gross']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every ledger in this group or any group below it.
     *
     * @return list<int>
     */
    public function ledgersUnder(int $groupId): array
    {
        $ids = [];
        foreach ($this->reports->ledgers() as $id => $l) {
            if (in_array($groupId, $this->chain($l['group_id']), true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @return array{0: int, 1: string} */
    private function groupSort(int $id): array
    {
        $g = $this->groups()[$id] ?? null;

        return [$g['order'] ?? PHP_INT_MAX, $g['name'] ?? ''];
    }

    /**
     * The calendar months the range touches, each clipped to the range.
     *
     * @return list<array{from: string, to: string, label: string}>
     */
    private function months(string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        $months = [];

        for ($m = $start->startOfMonth(); $m->lte($end); $m = $m->addMonthNoOverflow()) {
            if (count($months) === self::MAX_MONTHS) {
                throw new DomainRefusal(__('Pick twelve months or less for a month-by-month report.'), 'from');
            }

            $months[] = [
                'from' => ($m->lt($start) ? $start : $m)->toDateString(),
                'to' => ($m->endOfMonth()->gt($end) ? $end : $m->endOfMonth())->toDateString(),
                'label' => $m->format('M y'),
            ];
        }

        return $months;
    }

    // ----------------------------------------------------------------- helpers

    /**
     * Adds a positive amount to a ledger's month and to its total (the last cell).
     *
     * @param  array<int, list<string>>  $side
     */
    private static function addAt(array &$side, int $ledgerId, int $month, int $width, string $amount): void
    {
        if (bccomp($amount, '0', 2) <= 0) {
            return;
        }

        $side[$ledgerId] ??= array_fill(0, $width, '0.00');
        $side[$ledgerId][$month] = bcadd($side[$ledgerId][$month], $amount, 2);
        $side[$ledgerId][$width - 1] = bcadd($side[$ledgerId][$width - 1], $amount, 2);
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<string>
     */
    private static function plus(array $a, array $b): array
    {
        foreach ($b as $i => $v) {
            $a[$i] = bcadd($a[$i] ?? '0', $v, 2);
        }

        return array_values($a);
    }

    /** @param list<array<string, mixed>> $tree */
    private static function sum(array $tree): string
    {
        return self::sums($tree, 1)[0];
    }

    /**
     * @param  list<array<string, mixed>>  $tree
     * @return list<string>
     */
    private static function sums(array $tree, int $width): array
    {
        $total = array_fill(0, $width, '0.00');
        foreach ($tree as $node) {
            $total = self::plus($total, $node['values']);
        }

        return $total;
    }

    /** @param array<int, string> $amounts */
    private static function total(array $amounts): string
    {
        return array_reduce($amounts, fn (string $c, string $v) => bcadd($c, $v, 2), '0.00');
    }

    /** @return array{label: string, align: string, money: bool, balance: bool} */
    private static function col(string $label, bool $money = false, ?string $align = null, bool $balance = false): array
    {
        return ['label' => $label, 'align' => $align ?? ($money || $balance ? 'right' : 'left'), 'money' => $money, 'balance' => $balance];
    }

    /**
     * A table row. Beyond AccountReportService's four keys: group_id (drills
     * into Group Summary), voucher_id and date (opens the voucher), depth,
     * node and parents (folding), note (a second line under the first cell).
     *
     * @param  list<?string>  $cells
     * @param  list<string>  $parents
     * @return array<string, mixed>
     */
    private static function row(string $kind, array $cells, ?int $ledgerId = null, ?string $status = null, ?int $groupId = null, ?int $voucherId = null, ?string $date = null, int $depth = 0, ?string $node = null, array $parents = [], ?string $note = null): array
    {
        return [
            'kind' => $kind, 'cells' => array_values($cells), 'ledger_id' => $ledgerId, 'status' => $status,
            'group_id' => $groupId, 'voucher_id' => $voucherId, 'date' => $date,
            'depth' => $depth, 'node' => $node, 'parents' => $parents, 'note' => $note,
        ];
    }

    /** @return array{label: string, amount: ?string, text: ?string, tone: string, side: bool} */
    private static function tile(string $label, string $amount, string $tone = 'ink', bool $side = false): array
    {
        return ['label' => $label, 'amount' => $side ? self::abs($amount) : $amount, 'text' => $side ? LedgerBalanceService::side($amount) : null, 'tone' => $tone, 'side' => $side];
    }

    /** @return array{label: string, amount: ?string, text: ?string, tone: string, side: bool} */
    private static function note(string $label, string $text, string $tone): array
    {
        return ['label' => $label, 'amount' => null, 'text' => $text, 'tone' => $tone, 'side' => false];
    }

    private static function abs(string $amount): string
    {
        return ltrim(bcadd($amount, '0', 2), '-');
    }

    private static function blank(string $amount): ?string
    {
        return bccomp($amount, '0', 2) === 0 ? null : $amount;
    }
}
