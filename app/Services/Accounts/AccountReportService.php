<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Support\Content\Words;
use App\Support\Context\AccountsContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The account reports (M10-06, M10-30, M10-31): cash book, bank book, ledger
 * statement, income and expenditure, receipts and payments, trial balance,
 * balance sheet, twelve months side by side and expense by category.
 *
 * Pure read. Every figure comes from the voucher lines through
 * LedgerBalanceService or the same counted-lines rule (Voucher::COUNTED), and
 * every amount returned is a two-decimal string, debit positive unless a key
 * says otherwise.
 *
 * Income and expense ledgers carry a running total until their year is
 * closed (M10-34, YearEndService), when one closing journal on 31 March moves
 * the year's result into the `surplus` fund ledger. So: income and
 * expenditure for a period reads movements() with the closing journals left
 * out (else a closed year would read as nil); the balance sheet shows
 * `surplus` among the funds (closed years) and the net of every income and
 * expense ledger still unclosed as "Surplus / deficit to date" - the two
 * never overlap, since a close zeroes the ledgers it moves into surplus.
 *
 * report() returns the domain figures; table() flattens them into one shape
 * (columns, rows, summary) that the screen, the Excel sheet and the PDF all
 * draw from, so the three can never disagree.
 */
class AccountReportService
{
    /** Report key => title, in the picker's order. */
    #[Words]
    public const REPORTS = [
        'cash' => 'Cash Book',
        'bank' => 'Bank Book',
        'ledger' => 'Ledger Vouchers',
        'income' => 'Income & Expenditure',
        'receipts' => 'Receipts & Payments',
        'trial' => 'Trial Balance',
        'balance' => 'Balance Sheet',
        'monthly' => 'Month-wise comparison',
        'expense' => 'Expense by category',
        // Tally's own reports (M10-73 .. M10-76), drawn by TallyReportService.
        'group' => 'Group Summary',
        'group-vouchers' => 'Group Vouchers',
        'columnar' => 'Columnar (month by month)',
        'payables' => 'Outstanding payables',
        'receivables' => 'Outstanding receivables',
        'cashflow' => 'Cash Flow',
        'fundsflow' => 'Funds Flow',
        'ratios' => 'Ratio Analysis',
    ];

    /** Reports read as of the to-date rather than over the range. */
    public const AS_OF = ['trial', 'balance', 'payables', 'receivables'];

    /** Reports whose lines are one per voucher line (paged on screen). */
    public const LINE_REPORTS = ['cash', 'bank', 'ledger', 'group-vouchers'];

    /** The longest range a report reads, so a typo cannot ask for a century. */
    public const MAX_DAYS = 3700;

    /** Natures in the order a trial balance lists them. */
    private const NATURE_ORDER = [AccountGroup::ASSET, AccountGroup::LIABILITY, AccountGroup::FUND, AccountGroup::INCOME, AccountGroup::EXPENSE];

    /** @var array<int, array{id: int, name: string, kind: string, system_key: ?string, group_id: int, group: string, group_order: int, nature: string, alive: bool}>|null */
    private ?array $ledgers = null;

    /** The company $ledgers was read for: one instance may serve several companies (dashboard "All", consolidated). */
    private ?int $ledgersCompany = null;

    private ?TallyReportService $tally = null;

    public function __construct(
        private readonly LedgerBalanceService $balances,
        private readonly ChartOfAccountsService $chart,
    ) {}

    /**
     * One report's figures.
     *
     * @return array<string, mixed>
     */
    public function report(string $report, string $from, string $to, ?int $ledgerId = null, ?int $groupId = null): array
    {
        [$from, $to] = self::range($from, $to);

        // The year's accounts read in Tally's layout (M10-72, M10-73); the
        // plain figures (incomeExpenditure(), trialBalance(), balanceSheet())
        // stay for the dashboard and the tests that hold the two equal.
        if (in_array($report, TallyReportService::KEYS, true)) {
            return $this->tally()->report($report, $from, $to, $ledgerId, $groupId);
        }

        return match ($report) {
            'cash' => $this->cashBook($from, $to, $ledgerId),
            'bank' => $this->bankBook($from, $to, $ledgerId),
            'ledger' => $this->ledgerStatement($this->requireLedger($ledgerId), $from, $to),
            'receipts' => $this->receiptsPayments($from, $to),
            'monthly' => $this->monthWise($from),
            'expense' => $this->expenseByCategory($from, $to),
            default => throw new DomainRefusal(__('There is no report called ":r".', ['r' => $report]), 'report'),
        };
    }

    /** The Tally-layout reports, sharing this service's ledger list. */
    public function tally(): TallyReportService
    {
        return $this->tally ??= new TallyReportService($this, $this->balances);
    }

    /**
     * A checked date range: both real dates, from on or before to, and not
     * longer than MAX_DAYS. Refuses with the field the fault is in.
     *
     * @return array{0: string, 1: string}
     */
    public static function range(string $from, string $to): array
    {
        $parse = function (string $value, string $field): CarbonImmutable {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
                throw new DomainRefusal(__('Pick a real date.'), $field);
            }

            return CarbonImmutable::parse($value);
        };

        $a = $parse($from, 'from');
        $b = $parse($to, 'to');

        if ($a->gt($b)) {
            throw new DomainRefusal(__('The From date must be on or before the To date.'), 'to');
        }

        if ($a->diffInDays($b) > self::MAX_DAYS) {
            throw new DomainRefusal(__('Pick a range of ten years or less.'), 'from');
        }

        return [$a->toDateString(), $b->toDateString()];
    }

    // ------------------------------------------------------------------ books

    /**
     * Every line on the cash ledgers - one, or all of them together - with the
     * balance brought forward, a running balance and the closing balance.
     *
     * @return array<string, mixed>
     */
    public function cashBook(string $from, string $to, ?int $ledgerId = null): array
    {
        $cash = $this->ofKind(Ledger::CASH);
        $ids = $ledgerId !== null && isset($cash[$ledgerId]) ? [$ledgerId] : array_keys($cash);

        return $this->book('cash', $ids, $from, $to, count($ids) > 1 || $ledgerId === null);
    }

    /**
     * Every line on one bank ledger (the first bank ledger when none is
     * picked), as cashBook().
     *
     * @return array<string, mixed>
     */
    public function bankBook(string $from, string $to, ?int $ledgerId = null): array
    {
        $banks = $this->ofKind(Ledger::BANK);

        if ($banks === []) {
            return $this->book('bank', [], $from, $to, false);
        }

        $id = $ledgerId !== null && isset($banks[$ledgerId]) ? $ledgerId : (int) array_key_first($banks);

        return $this->book('bank', [$id], $from, $to, false);
    }

    /**
     * Any ledger's statement for the range (LedgerBalanceService::statement),
     * each line with the ledgers on the other side of its voucher.
     *
     * @return array<string, mixed>
     */
    public function ledgerStatement(int $ledgerId, string $from, string $to): array
    {
        $statement = $this->balances->statement($ledgerId, $from, $to);
        $counter = $this->counterLedgers(array_column($statement['rows'], 'voucher_id'));

        $debit = '0.00';
        $credit = '0.00';
        $rows = [];

        foreach ($statement['rows'] as $row) {
            $debit = bcadd($debit, $row['debit'], 2);
            $credit = bcadd($credit, $row['credit'], 2);
            $rows[] = $row + $this->particulars($counter, $row['voucher_id'], $ledgerId, bccomp($row['debit'], '0', 2) > 0) + ['ledger_id' => $ledgerId];
        }

        return [
            'report' => 'ledger',
            'from' => $from,
            'to' => $to,
            'ledger' => $this->ledgerInfo($ledgerId),
            'ledgers' => [$ledgerId],
            'combined' => false,
            'opening' => $statement['opening'],
            'debit' => $debit,
            'credit' => $credit,
            'closing' => $statement['closing'],
            'rows' => $rows,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function book(string $report, array $ids, string $from, string $to, bool $combined): array
    {
        $opening = '0.00';
        foreach ($this->balances->balances($ids, CarbonImmutable::parse($from)->subDay()) as $balance) {
            $opening = bcadd($opening, $balance, 2);
        }

        $lines = $ids === [] ? collect() : $this->countedLines()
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

        $counter = $this->counterLedgers($lines->pluck('voucher_id')->map(fn ($id) => (int) $id)->all());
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
            $ledgerId = (int) $r->ledger_id;

            $rows[] = [
                'date' => (string) $r->voucher_date,
                'voucher_id' => (int) $r->voucher_id,
                'number' => (string) $r->number,
                'type' => (string) $r->type,
                'status' => (string) $r->status,
                'narration' => $r->line_narration ?? $r->narration,
                'debit' => $dr,
                'credit' => $cr,
                'balance' => $running,
                'ledger_id' => $ledgerId,
                'ledger_name' => $this->name($ledgerId),
            ] + $this->particulars($counter, (int) $r->voucher_id, $ledgerId, bccomp($dr, '0', 2) > 0);
        }

        return [
            'report' => $report,
            'from' => $from,
            'to' => $to,
            'ledger' => count($ids) === 1 ? $this->ledgerInfo($ids[0]) : null,
            'ledgers' => $ids,
            'combined' => $combined,
            'opening' => $opening,
            'debit' => $debit,
            'credit' => $credit,
            'closing' => $running,
            'rows' => $rows,
        ];
    }

    // ------------------------------------------------- income and expenditure

    /**
     * Income and expense ledgers grouped by their account group, with what
     * moved on each between the two dates. Income is shown credit positive.
     *
     * @return array{report: string, from: string, to: string, income: array{groups: list<array<string, mixed>>, total: string}, expense: array{groups: list<array<string, mixed>>, total: string}, surplus: string}
     */
    public function incomeExpenditure(string $from, string $to): array
    {
        $income = $this->natureMovements(AccountGroup::INCOME, $from, $to);
        $expense = $this->natureMovements(AccountGroup::EXPENSE, $from, $to);

        return [
            'report' => 'income',
            'from' => $from,
            'to' => $to,
            'income' => $income,
            'expense' => $expense,
            'surplus' => bcsub($income['total'], $expense['total'], 2),
        ];
    }

    /**
     * @return array{groups: list<array<string, mixed>>, total: string}
     */
    private function natureMovements(string $nature, string $from, string $to): array
    {
        $ids = array_keys($this->ofNature($nature));
        $moves = $ids === [] ? [] : $this->withoutClosing($this->balances->movements($ids, $from, $to), $from, $to);
        $amounts = [];

        foreach ($moves as $id => $move) {
            // Income reads credit positive, expense debit positive.
            $amount = $nature === AccountGroup::INCOME ? bcsub('0', $move['net'], 2) : $move['net'];

            if (bccomp($amount, '0', 2) !== 0) {
                $amounts[$id] = $amount;
            }
        }

        return $this->grouped($amounts);
    }

    // ---------------------------------------------------- receipts & payments

    /**
     * Opening cash and bank, what came in and went out grouped by the ledger
     * on the other side, and closing cash and bank.
     *
     * Every voucher with a line on a cash or bank ledger is read whole: each
     * of its other lines is a receipt (a credit) or a payment (a debit) under
     * its own ledger. A contra between two money ledgers has no other lines,
     * so it drops out by itself. A cancelled voucher whose reversal falls in
     * the same range is left out with its reversal (they net to zero) rather
     * than shown as a receipt and a payment of the same money.
     *
     * Always holds: opening + receipts - payments = closing.
     *
     * @return array<string, mixed>
     */
    public function receiptsPayments(string $from, string $to): array
    {
        $money = array_keys($this->ofKind(Ledger::CASH, Ledger::BANK));
        $day = CarbonImmutable::parse($from)->subDay();
        $openingBy = $money === [] ? [] : $this->balances->balances($money, $day);
        $closingBy = $money === [] ? [] : $this->balances->balances($money, $to);

        $voucherIds = $money === [] ? [] : $this->countedLines()
            ->whereIn('voucher_lines.ledger_id', $money)
            ->whereBetween('voucher_lines.voucher_date', [$from, $to])
            ->distinct()
            ->pluck('voucher_lines.voucher_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $voucherIds = $this->withoutCancelledPairs($voucherIds);
        $receipts = [];
        $payments = [];

        foreach (array_chunk($voucherIds, 1000) as $chunk) {
            VoucherLine::query()
                ->whereIn('voucher_id', $chunk)
                ->whereNotIn('ledger_id', $money)
                ->toBase()
                ->get(['ledger_id', 'debit_amount', 'credit_amount'])
                ->each(function ($l) use (&$receipts, &$payments) {
                    $id = (int) $l->ledger_id;
                    if (bccomp((string) $l->credit_amount, '0', 2) > 0) {
                        $receipts[$id] = bcadd($receipts[$id] ?? '0', (string) $l->credit_amount, 2);
                    }
                    if (bccomp((string) $l->debit_amount, '0', 2) > 0) {
                        $payments[$id] = bcadd($payments[$id] ?? '0', (string) $l->debit_amount, 2);
                    }
                });
        }

        $opening = $this->moneyLines($money, $openingBy);
        $closing = $this->moneyLines($money, $closingBy);
        $in = $this->grouped($receipts);
        $out = $this->grouped($payments);

        return [
            'report' => 'receipts',
            'from' => $from,
            'to' => $to,
            'opening' => $opening,
            'receipts' => $in,
            'payments' => $out,
            'closing' => $closing,
            'reconciles' => bccomp(bcsub(bcadd($opening['total'], $in['total'], 2), $out['total'], 2), $closing['total'], 2) === 0,
        ];
    }

    /**
     * @param  list<int>  $money
     * @param  array<int, string>  $balances
     * @return array{rows: list<array{id: int, name: string, amount: string}>, total: string}
     */
    private function moneyLines(array $money, array $balances): array
    {
        $rows = [];
        $total = '0.00';

        foreach ($money as $id) {
            $amount = $balances[$id] ?? '0.00';
            $total = bcadd($total, $amount, 2);

            if (bccomp($amount, '0', 2) !== 0 || ($this->ledgers()[$id]['alive'] ?? false)) {
                $rows[] = ['id' => $id, 'name' => $this->name($id), 'amount' => bcadd($amount, '0', 2)];
            }
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Drops every cancelled voucher whose reversal is in the same list, and
     * that reversal.
     *
     * @param  list<int>  $voucherIds
     * @return list<int>
     */
    public function withoutCancelledPairs(array $voucherIds): array
    {
        if ($voucherIds === []) {
            return [];
        }

        $set = array_flip($voucherIds);
        $drop = [];

        foreach (array_chunk($voucherIds, 1000) as $chunk) {
            Voucher::query()
                ->whereIn('reversal_of_id', $chunk)
                ->toBase()
                ->get(['id', 'reversal_of_id'])
                ->each(function ($v) use (&$drop, $set) {
                    if (isset($set[(int) $v->reversal_of_id], $set[(int) $v->id])) {
                        $drop[(int) $v->id] = true;
                        $drop[(int) $v->reversal_of_id] = true;
                    }
                });
        }

        return array_values(array_filter($voucherIds, fn (int $id) => ! isset($drop[$id])));
    }

    // ---------------------------------------------------------- trial balance

    /**
     * Every ledger with a balance at the end of the day, in a debit or a
     * credit column. The two totals are always equal.
     *
     * @return array{report: string, as_of: string, rows: list<array<string, mixed>>, debit: string, credit: string, balanced: bool}
     */
    public function trialBalance(string $asOf): array
    {
        $rows = [];
        $debit = '0.00';
        $credit = '0.00';

        foreach ($this->balances->balances(null, $asOf) as $id => $balance) {
            if (bccomp($balance, '0', 2) === 0) {
                continue;
            }

            $info = $this->ledgerInfo($id);
            $dr = bccomp($balance, '0', 2) > 0 ? $balance : '0.00';
            $cr = bccomp($balance, '0', 2) < 0 ? bcsub('0', $balance, 2) : '0.00';
            $debit = bcadd($debit, $dr, 2);
            $credit = bcadd($credit, $cr, 2);

            $rows[] = [
                'id' => $id,
                'name' => $info['name'],
                'group' => $info['group'],
                'nature' => $info['nature'],
                'debit' => $dr,
                'credit' => $cr,
                'sort' => [array_search($info['nature'], self::NATURE_ORDER, true), $info['group_order'], $info['group'], $info['name']],
            ];
        }

        usort($rows, fn (array $a, array $b) => $a['sort'] <=> $b['sort']);

        return [
            'report' => 'trial',
            'as_of' => $asOf,
            'rows' => array_map(function (array $r) {
                unset($r['sort']);

                return $r;
            }, $rows),
            'debit' => $debit,
            'credit' => $credit,
            'balanced' => bccomp($debit, $credit, 2) === 0,
        ];
    }

    // ---------------------------------------------------------- balance sheet

    /**
     * Assets against liabilities and funds at the end of the day. Closed
     * years' results sit in the `surplus` fund ledger; the net of every income
     * and expense ledger not yet closed is shown as "Surplus / deficit to
     * date" on the funds side, which is what makes the two sides equal. No
     * double count: a close moves an amount out of those ledgers into surplus.
     *
     * @return array<string, mixed>
     */
    public function balanceSheet(string $asOf): array
    {
        $assets = [];
        $liabilities = [];
        $funds = [];
        $surplus = '0.00';

        foreach ($this->balances->balances(null, $asOf) as $id => $balance) {
            $nature = $this->ledgerInfo($id)['nature'];

            match ($nature) {
                AccountGroup::ASSET => $assets[$id] = $balance,
                AccountGroup::LIABILITY => $liabilities[$id] = bcsub('0', $balance, 2),
                AccountGroup::FUND => $funds[$id] = bcsub('0', $balance, 2),
                default => $surplus = bcsub($surplus, $balance, 2),
            };
        }

        $nonZero = fn (array $a) => array_filter($a, fn (string $v) => bccomp($v, '0', 2) !== 0);
        $assets = $this->grouped($nonZero($assets));
        $liabilities = $this->grouped($nonZero($liabilities));
        $funds = $this->grouped($nonZero($funds));
        $right = bcadd(bcadd($liabilities['total'], $funds['total'], 2), $surplus, 2);

        return [
            'report' => 'balance',
            'as_of' => $asOf,
            'assets' => $assets,
            'liabilities' => $liabilities,
            'funds' => $funds,
            'surplus' => $surplus,
            'liabilities_total' => $right,
            'difference' => bcsub($assets['total'], $right, 2),
            'balanced' => bccomp($assets['total'], $right, 2) === 0,
        ];
    }

    // ----------------------------------------------------------- month-wise

    /**
     * The financial year holding $date, April to March, for every income and
     * expense ledger that moved in it.
     *
     * @return array<string, mixed>
     */
    public function monthWise(string $date): array
    {
        [$start, $end, $name] = FinancialYearService::bounds($date);
        $first = CarbonImmutable::parse($start);
        $income = array_keys($this->ofNature(AccountGroup::INCOME));
        $isIncome = array_flip($income);
        $expense = array_keys($this->ofNature(AccountGroup::EXPENSE));
        $ids = array_merge($income, $expense);
        $months = [];
        $grid = [];

        for ($m = 0; $m < 12; $m++) {
            $month = $first->addMonthsNoOverflow($m);
            $months[] = $month->format('Y-m');

            foreach ($ids === [] ? [] : $this->withoutClosing($this->balances->movements($ids, $month, $month->endOfMonth()), $month->toDateString(), $month->endOfMonth()->toDateString()) as $id => $move) {
                $grid[$id][$m] = isset($isIncome[$id]) ? bcsub('0', $move['net'], 2) : $move['net'];
            }
        }

        $side = function (array $ledgerIds) use ($grid): array {
            $rows = [];
            $totals = array_fill(0, 12, '0.00');

            foreach ($ledgerIds as $id) {
                $cells = $grid[$id] ?? array_fill(0, 12, '0.00');
                $total = array_reduce($cells, fn (string $c, string $v) => bcadd($c, $v, 2), '0.00');

                if (bccomp($total, '0', 2) === 0 && count(array_filter($cells, fn (string $v) => bccomp($v, '0', 2) !== 0)) === 0) {
                    continue;
                }

                foreach ($cells as $i => $v) {
                    $totals[$i] = bcadd($totals[$i], $v, 2);
                }

                $info = $this->ledgerInfo($id);
                $rows[] = ['id' => $id, 'name' => $info['name'], 'group' => $info['group'], 'months' => array_values($cells), 'total' => $total, 'sort' => [$info['group_order'], $info['name']]];
            }

            usort($rows, fn (array $a, array $b) => $a['sort'] <=> $b['sort']);

            return [
                'rows' => array_map(function (array $r) {
                    unset($r['sort']);

                    return $r;
                }, $rows),
                'months' => $totals,
                'total' => array_reduce($totals, fn (string $c, string $v) => bcadd($c, $v, 2), '0.00'),
            ];
        };

        $in = $side($income);
        $out = $side($expense);

        return [
            'report' => 'monthly',
            'from' => $start,
            'to' => $end,
            'year' => $name,
            'months' => $months,
            'income' => $in,
            'expense' => $out,
            'surplus' => array_map(fn (string $a, string $b) => bcsub($a, $b, 2), $in['months'], $out['months']),
            'surplus_total' => bcsub($in['total'], $out['total'], 2),
        ];
    }

    // --------------------------------------------------- expense by category

    /**
     * Expense groups and their ledgers for the range, largest first, each
     * with its share of the whole.
     *
     * @return array<string, mixed>
     */
    public function expenseByCategory(string $from, string $to): array
    {
        $expense = $this->natureMovements(AccountGroup::EXPENSE, $from, $to);
        $total = $expense['total'];
        $share = fn (string $amount) => bccomp($total, '0', 2) === 0 ? '0.0' : bcdiv(bcmul($amount, '100', 4), $total, 1);

        $groups = array_map(function (array $g) use ($share) {
            $ledgers = array_map(fn (array $l) => $l + ['share' => $share($l['amount'])], $g['ledgers']);
            usort($ledgers, fn (array $a, array $b) => bccomp($b['amount'], $a['amount'], 2));

            return ['ledgers' => $ledgers, 'share' => $share($g['total'])] + $g;
        }, $expense['groups']);

        usort($groups, fn (array $a, array $b) => bccomp($b['total'], $a['total'], 2));

        return ['report' => 'expense', 'from' => $from, 'to' => $to, 'groups' => $groups, 'total' => $total];
    }

    // ---------------------------------------------------------------- table

    /**
     * Any report flattened for drawing: a title, the period, summary figures,
     * the columns and the rows. Row kinds: heading (a section), group (a
     * group inside one), row, subtotal, total, note. A row naming a ledger
     * carries its id in `ledger_id` for a drill-down; money cells are
     * two-decimal strings.
     *
     * Tally-layout reports add to a row: group_id (a group, drilled into
     * its Group Summary), voucher_id and date (opens the voucher), depth,
     * node and parents (folding); a column may be `balance` (a debit-positive
     * amount shown with Dr / Cr); a two-sided report adds `tform`
     * (TallyReportService::table()).
     *
     * @param  array<string, mixed>  $data  report()
     * @return array{title: string, period: string, columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, summary: list<array<string, mixed>>, tform?: list<array<string, mixed>>}
     */
    public function table(array $data): array
    {
        $report = (string) $data['report'];
        $title = __(self::REPORTS[$report]);
        $period = in_array($report, self::AS_OF, true)
            ? __('As of :date', ['date' => self::show((string) $data['as_of'])])
            : __(':from to :to', ['from' => self::show((string) $data['from']), 'to' => self::show((string) $data['to'])]);

        if (in_array($report, TallyReportService::KEYS, true)) {
            $subject = $this->tally()->subject($data);

            return ['title' => $title.($subject !== null ? ' — '.$subject : ''), 'period' => $period] + $this->tally()->table($data);
        }

        if (in_array($report, self::LINE_REPORTS, true) && $data['ledger'] !== null && ! $data['combined']) {
            $title .= ' — '.$data['ledger']['name'];
        }

        if ($report === 'monthly') {
            $title .= ' — '.__('FY :year', ['year' => $data['year']]);
        }

        return ['title' => $title, 'period' => $period] + match ($report) {
            'cash', 'bank', 'ledger' => $this->bookTable($data),
            'receipts' => $this->receiptsTable($data),
            'monthly' => $this->monthlyTable($data),
            default => $this->expenseTable($data),
        };
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function bookTable(array $d): array
    {
        $combined = (bool) $d['combined'];
        $columns = [self::col(__('Date')), self::col(__('Voucher'))];
        if ($combined) {
            $columns[] = self::col(__('Ledger'));
        }
        array_push($columns, self::col(__('Particulars')), self::col(__('Narration')), self::col(__('Debit'), true), self::col(__('Credit'), true), self::col(__('Balance'), true), self::col(__('Dr/Cr')));
        $width = count($columns);

        $line = function (string $label, string $balance, string $kind) use ($width): array {
            $cells = array_fill(0, $width, null);
            $cells[0] = $label;
            $cells[$width - 2] = self::abs($balance);
            $cells[$width - 1] = LedgerBalanceService::side($balance);

            return self::row($kind, $cells);
        };

        $rows = [$line(__('Opening balance'), (string) $d['opening'], 'note')];

        foreach ($d['rows'] as $r) {
            $cells = [self::show($r['date']), $r['number'].($r['status'] === Voucher::CANCELLED ? ' ('.__('cancelled').')' : '')];
            if ($combined) {
                $cells[] = $r['ledger_name'];
            }
            array_push($cells, $r['particulars'], $r['narration'], self::blank($r['debit']), self::blank($r['credit']), self::abs($r['balance']), LedgerBalanceService::side($r['balance']));
            $rows[] = self::row('row', $cells, $r['counter_id'], $r['status'], ['voucher_id' => $r['voucher_id'], 'date' => $r['date']]);
        }

        $totals = array_fill(0, $width, null);
        $totals[0] = __('Total for the period');
        $totals[$width - 4] = (string) $d['debit'];
        $totals[$width - 3] = (string) $d['credit'];
        $rows[] = self::row('subtotal', $totals);
        $rows[] = $line(__('Closing balance'), (string) $d['closing'], 'total');

        return [
            'columns' => $columns,
            'rows' => $rows,
            'summary' => [
                self::tile(__('Opening'), (string) $d['opening'], side: true),
                self::tile(__('Debit (in)'), (string) $d['debit']),
                self::tile(__('Credit (out)'), (string) $d['credit']),
                self::tile(__('Closing'), (string) $d['closing'], 'copper', true),
            ],
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function receiptsTable(array $d): array
    {
        $rows = [self::row('heading', [__('Opening balance'), null])];
        foreach ($d['opening']['rows'] as $r) {
            $rows[] = self::row('row', [$r['name'], $r['amount']], $r['id']);
        }
        $rows[] = self::row('subtotal', [__('Total opening cash and bank'), $d['opening']['total']]);

        foreach (['receipts' => __('Receipts'), 'payments' => __('Payments')] as $key => $label) {
            $rows[] = self::row('heading', [$label, null]);
            array_push($rows, ...$this->groupRows($d[$key]['groups']));
            $rows[] = self::row('subtotal', [__('Total :what', ['what' => mb_strtolower($label)]), $d[$key]['total']]);
        }

        $rows[] = self::row('heading', [__('Closing balance'), null]);
        foreach ($d['closing']['rows'] as $r) {
            $rows[] = self::row('row', [$r['name'], $r['amount']], $r['id']);
        }
        $rows[] = self::row('total', [__('Total closing cash and bank'), $d['closing']['total']]);

        return [
            'columns' => [self::col(__('Particulars')), self::col(__('Amount'), true)],
            'rows' => $rows,
            'summary' => [
                self::tile(__('Opening cash + bank'), $d['opening']['total']),
                self::tile(__('Receipts'), $d['receipts']['total']),
                self::tile(__('Payments'), $d['payments']['total']),
                self::tile(__('Closing cash + bank'), $d['closing']['total'], 'copper'),
                self::note(__('Check'), $d['reconciles'] ? __('Opening + receipts − payments = closing') : __('Does not reconcile'), $d['reconciles'] ? 'success' : 'error'),
            ],
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function monthlyTable(array $d): array
    {
        $columns = [self::col(__('Ledger'))];
        foreach ($d['months'] as $month) {
            $columns[] = self::col(CarbonImmutable::parse($month.'-01')->format('M y'), true);
        }
        $columns[] = self::col(__('Total'), true);

        $rows = [];
        foreach (['income' => __('Income'), 'expense' => __('Expenditure')] as $key => $label) {
            $rows[] = self::row('heading', array_pad([$label], 14, null));
            foreach ($d[$key]['rows'] as $r) {
                $rows[] = self::row('row', array_merge([$r['name']], array_map(fn (string $v) => self::blank($v), $r['months']), [$r['total']]), $r['id']);
            }
            $rows[] = self::row('subtotal', array_merge([__('Total :what', ['what' => mb_strtolower($label)])], $d[$key]['months'], [$d[$key]['total']]));
        }
        $rows[] = self::row('total', array_merge([__('Surplus / deficit')], $d['surplus'], [$d['surplus_total']]));

        return [
            'columns' => $columns,
            'rows' => $rows,
            'summary' => [
                self::tile(__('Income'), $d['income']['total']),
                self::tile(__('Expenditure'), $d['expense']['total']),
                self::tile(__('Surplus / deficit'), (string) $d['surplus_total'], bccomp((string) $d['surplus_total'], '0', 2) >= 0 ? 'success' : 'error'),
            ],
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function expenseTable(array $d): array
    {
        $rows = [];
        foreach ($d['groups'] as $g) {
            $rows[] = self::row('group', [$g['name'], $g['total'], $g['share'].'%']);
            foreach ($g['ledgers'] as $l) {
                $rows[] = self::row('row', [$l['name'], $l['amount'], $l['share'].'%'], $l['id']);
            }
        }
        $rows[] = self::row('total', [__('Total expenditure'), $d['total'], bccomp($d['total'], '0', 2) === 0 ? null : '100.0%']);

        $top = $d['groups'][0] ?? null;

        return [
            'columns' => [self::col(__('Category / ledger')), self::col(__('Amount'), true), self::col(__('Share'), false, 'right')],
            'rows' => $rows,
            'summary' => array_values(array_filter([
                self::tile(__('Total expenditure'), $d['total']),
                $top === null ? null : self::note(__('Largest category'), $top['name'].' — '.$top['share'].'%', 'copper'),
            ])),
        ];
    }

    /**
     * A section's groups as rows: the group's name, its ledgers, its total.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return list<array{kind: string, cells: list<?string>, ledger_id: ?int, status: ?string}>
     */
    private function groupRows(array $groups): array
    {
        $rows = [];
        foreach ($groups as $g) {
            $rows[] = self::row('group', [$g['name'], null]);
            foreach ($g['ledgers'] as $l) {
                $rows[] = self::row('row', [$l['name'], $l['amount']], $l['id']);
            }
            if (count($g['ledgers']) > 1) {
                $rows[] = self::row('subtotal', [__('Total :group', ['group' => $g['name']]), $g['total']]);
            }
        }

        return $rows;
    }

    // ------------------------------------------------------------- helpers

    /**
     * Ledger amounts grouped under their immediate account group, groups in
     * the chart's order, ledgers by name.
     *
     * @param  array<int, string>  $amounts  ledger_id => amount
     * @return array{groups: list<array{id: int, name: string, ledgers: list<array{id: int, name: string, amount: string}>, total: string}>, total: string}
     */
    private function grouped(array $amounts): array
    {
        $groups = [];
        $total = '0.00';

        foreach ($amounts as $id => $amount) {
            $info = $this->ledgerInfo($id);
            $g = $info['group_id'];
            $groups[$g] ??= ['id' => $g, 'name' => $info['group'], 'order' => $info['group_order'], 'ledgers' => [], 'total' => '0.00'];
            $groups[$g]['ledgers'][] = ['id' => $id, 'name' => $info['name'], 'amount' => bcadd($amount, '0', 2)];
            $groups[$g]['total'] = bcadd($groups[$g]['total'], $amount, 2);
            $total = bcadd($total, $amount, 2);
        }

        usort($groups, fn (array $a, array $b) => [$a['order'], $a['name']] <=> [$b['order'], $b['name']]);

        return [
            'groups' => array_map(function (array $g) {
                usort($g['ledgers'], fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));
                unset($g['order']);

                return $g;
            }, $groups),
            'total' => $total,
        ];
    }

    /**
     * Every ledger of the school, removed ones too (a removed ledger can
     * still carry history), with its group.
     *
     * @return array<int, array{id: int, name: string, kind: string, system_key: ?string, group_id: int, group: string, group_order: int, nature: string, alive: bool}>
     */
    public function ledgers(): array
    {
        $companyId = app(AccountsContext::class)->companyId();

        if ($this->ledgers !== null && $this->ledgersCompany === $companyId) {
            return $this->ledgers;
        }

        $this->ledgersCompany = $companyId;
        $this->chart->ensureInstalled();

        $groups = AccountGroup::withTrashed()->get(['id', 'name', 'nature', 'sort_order', 'parent_id'])->keyBy('id');

        return $this->ledgers = Ledger::withTrashed()
            ->orderBy('name')
            ->get(['id', 'name', 'kind', 'system_key', 'account_group_id', 'is_active', 'deleted_at'])
            ->mapWithKeys(function (Ledger $l) use ($groups) {
                /** @var AccountGroup|null $group */
                $group = $groups->get($l->account_group_id);

                return [$l->id => [
                    'id' => $l->id,
                    'name' => (string) $l->name,
                    'kind' => (string) $l->kind,
                    'system_key' => $l->system_key,
                    'group_id' => (int) $l->account_group_id,
                    'group' => (string) ($group->name ?? ''),
                    'group_order' => (int) ($group->sort_order ?? 0),
                    'nature' => (string) ($group->nature ?? AccountGroup::ASSET),
                    'alive' => $l->deleted_at === null && (bool) $l->is_active,
                ]];
            })
            ->all();
    }

    /**
     * Ledgers of these kinds, alive ones and any removed one that has lines.
     *
     * @return array<int, string> id => name
     */
    public function ofKind(string ...$kinds): array
    {
        $out = [];
        foreach ($this->ledgers() as $id => $l) {
            if (in_array($l['kind'], $kinds, true)) {
                $out[$id] = $l['name'];
            }
        }

        return $out;
    }

    /** @return array<int, string> id => name */
    private function ofNature(string $nature): array
    {
        $out = [];
        foreach ($this->ledgers() as $id => $l) {
            if ($l['nature'] === $nature) {
                $out[$id] = $l['name'];
            }
        }

        return $out;
    }

    /** Ledger id => "Name (Group)" for a ledger picker, by group then name. @return array<int, string> */
    public function pickList(): array
    {
        $ledgers = $this->ledgers();
        uasort($ledgers, fn (array $a, array $b) => [array_search($a['nature'], self::NATURE_ORDER, true), $a['group_order'], $a['name']] <=> [array_search($b['nature'], self::NATURE_ORDER, true), $b['group_order'], $b['name']]);

        return array_map(fn (array $l) => $l['name'].' ('.$l['group'].')', $ledgers);
    }

    /** @return array{id: int, name: string, kind: string, system_key: ?string, group_id: int, group: string, group_order: int, nature: string, alive: bool} */
    public function ledgerInfo(int $id): array
    {
        return $this->ledgers()[$id] ?? throw new DomainRefusal(__('That ledger is not in this school\'s chart of accounts.'), 'ledger');
    }

    private function requireLedger(?int $id): int
    {
        if ($id === null) {
            throw new DomainRefusal(__('Pick a ledger.'), 'ledger');
        }

        return $this->ledgerInfo($id)['id'];
    }

    private function name(int $id): string
    {
        return $this->ledgers()[$id]['name'] ?? '#'.$id;
    }

    /**
     * For each voucher, its lines: ledger and side.
     *
     * @param  list<int>  $voucherIds
     * @return array<int, list<array{ledger_id: int, debit: bool}>>
     */
    private function counterLedgers(array $voucherIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($voucherIds)), 1000) as $chunk) {
            VoucherLine::query()
                ->whereIn('voucher_id', $chunk)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->toBase()
                ->get(['voucher_id', 'ledger_id', 'debit_amount'])
                ->each(function ($l) use (&$out) {
                    $out[(int) $l->voucher_id][] = ['ledger_id' => (int) $l->ledger_id, 'debit' => bccomp((string) $l->debit_amount, '0', 2) > 0];
                });
        }

        return $out;
    }

    /**
     * The ledgers on the other side of a line in its voucher: "Electricity",
     * or "Tuition fee + 2 more". counter_id is set when there is exactly one,
     * for a drill-down.
     *
     * @param  array<int, list<array{ledger_id: int, debit: bool}>>  $counter
     * @return array{particulars: string, counter_id: ?int}
     */
    private function particulars(array $counter, int $voucherId, int $ledgerId, bool $isDebit): array
    {
        $lines = $counter[$voucherId] ?? [];
        $others = array_values(array_unique(array_map(
            fn (array $l) => $l['ledger_id'],
            array_filter($lines, fn (array $l) => $l['ledger_id'] !== $ledgerId && $l['debit'] !== $isDebit),
        )));

        if ($others === []) {
            $others = array_values(array_unique(array_map(fn (array $l) => $l['ledger_id'], array_filter($lines, fn (array $l) => $l['ledger_id'] !== $ledgerId))));
        }

        $text = $others === [] ? '' : $this->name($others[0]).(count($others) > 1 ? ' '.__('+ :n more', ['n' => count($others) - 1]) : '');

        return ['particulars' => $text, 'counter_id' => count($others) === 1 ? $others[0] : null];
    }

    /**
     * Movements with the year-end closing journals (and their cancellations)
     * taken back out, so a closed year's income and expenditure reads what
     * happened in it rather than nil. Public because every income/expense
     * figure (budgets, charts) needs the same correction.
     *
     * @param  array<int, array{debit: string, credit: string, net: string}>  $moves
     * @param  list<int>|null  $closing  closingVoucherIds(), when the caller already has them
     * @return array<int, array{debit: string, credit: string, net: string}>
     */
    public function withoutClosing(array $moves, string $from, string $to, ?array $closing = null): array
    {
        $closing ??= $this->closingVoucherIds();

        if ($closing === [] || $moves === []) {
            return $moves;
        }

        $this->countedLines()
            ->where(fn (Builder $q) => $q->whereIn('vouchers.id', $closing)->orWhereIn('vouchers.reversal_of_id', $closing))
            ->whereIn('voucher_lines.ledger_id', array_keys($moves))
            ->whereBetween('voucher_lines.voucher_date', [$from, $to])
            ->groupBy('voucher_lines.ledger_id')
            ->selectRaw('voucher_lines.ledger_id, SUM(voucher_lines.debit_amount) AS dr, SUM(voucher_lines.credit_amount) AS cr')
            ->toBase()
            ->get()
            ->each(function ($r) use (&$moves) {
                $id = (int) $r->ledger_id;
                $debit = bcsub($moves[$id]['debit'], (string) $r->dr, 2);
                $credit = bcsub($moves[$id]['credit'], (string) $r->cr, 2);
                $moves[$id] = ['debit' => $debit, 'credit' => $credit, 'net' => bcsub($debit, $credit, 2)];
            });

        return $moves;
    }

    /**
     * The year-end closing journals of the open company - what
     * withoutClosing() takes back out. Read fresh on every call.
     *
     * @return list<int>
     */
    public function closingVoucherIds(): array
    {
        return Voucher::query()->where('source_type', YearEndService::SOURCE_TYPE)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Voucher lines that count in a balance, joined to their voucher. @return Builder<VoucherLine> */
    public function countedLines(): Builder
    {
        return VoucherLine::query()
            ->join('vouchers', 'vouchers.id', '=', 'voucher_lines.voucher_id')
            ->where('vouchers.company_id', app(AccountsContext::class)->companyId())
            ->whereIn('vouchers.status', Voucher::COUNTED);
    }

    /** @return array{label: string, align: string, money: bool} */
    private static function col(string $label, bool $money = false, ?string $align = null): array
    {
        return ['label' => $label, 'align' => $align ?? ($money ? 'right' : 'left'), 'money' => $money];
    }

    /**
     * @param  list<?string>  $cells
     * @param  array<string, mixed>  $extra  voucher_id and date on a book line (opens the voucher)
     * @return array<string, mixed>
     */
    private static function row(string $kind, array $cells, ?int $ledgerId = null, ?string $status = null, array $extra = []): array
    {
        return ['kind' => $kind, 'cells' => array_values($cells), 'ledger_id' => $ledgerId, 'status' => $status] + $extra;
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

    /** Zero as an empty cell, so a book's debit and credit columns read cleanly. */
    private static function blank(string $amount): ?string
    {
        return bccomp($amount, '0', 2) === 0 ? null : $amount;
    }

    /** 2026-09-30 -> 30/09/2026 */
    public static function show(string $date): string
    {
        return CarbonImmutable::parse($date)->format('d/m/Y');
    }
}
