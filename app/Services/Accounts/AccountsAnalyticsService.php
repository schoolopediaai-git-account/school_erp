<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\AnalysisView;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Services\FeeCompanyService;
use App\Services\FeeOverviewService;
use App\Services\FeeReportService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The accounts analysis page (M10-51, plan section 5.11): one method per
 * chart, each returning plain arrays the page hands to <x-chart>.
 *
 * **Chart = report (M10-57).** Every money figure is read through
 * LedgerBalanceService or AccountReportService - the same counted-lines rule
 * the account reports use - so a chart can never disagree with the report it
 * summarises. The fee charts read the fee module's own read services
 * (FeeOverviewService, FeeReportService) through their public methods only.
 * The one direct read is "fee by mode" (chart 5): the money line of each
 * posted fee receipt voucher carries the payment mode, and no report splits
 * receipts by mode yet.
 *
 * Totals are two-decimal strings (for tests and tiles); the series handed to
 * the chart are floats, for drawing only.
 *
 * Filters (normalise()): fy (any date in the financial year), from / to
 * ('Y-m' months inside it), compare (last year beside this one), group (an
 * account group: its ledgers and its sub-groups'), ledger (one income or
 * expense ledger), money (one cash or bank ledger), class, section.
 */
class AccountsAnalyticsService
{
    /** Saved views a person may keep. */
    public const MAX_VIEWS = 30;

    /** @var array<int, ?int>|null group id => parent id */
    private ?array $groupParents = null;

    /**
     * The year-end closing journals, per accounts company, for the life of
     * this instance (one page render): every chart takes them out of its
     * flows, and the page writes no voucher.
     *
     * @var array<string, list<int>>
     */
    private array $closingIds = [];

    /** One per instance, so its active-companies read is made once. */
    private ?FeeCompanyService $feeCompanies = null;

    public function __construct(
        private readonly LedgerBalanceService $balances,
        private readonly AccountReportService $reports,
        private readonly VendorService $vendors,
        private readonly ChartOfAccountsService $chart,
        private readonly SchoolContext $context,
    ) {}

    // ---------------------------------------------------------------- filters

    /**
     * Filters made safe: a real financial year, months inside it in order,
     * ids as ints or null.
     *
     * @param  array<string, mixed>  $f
     * @return array{fy: string, from: string, to: string, compare: bool, group: ?int, ledger: ?int, money: ?int, class: ?int, section: ?int}
     */
    public function normalise(array $f, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $fy = is_string($f['fy'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['fy']) === 1 ? $f['fy'] : $today->toDateString();
        [$start, $end] = FinancialYearService::bounds($fy);

        $months = $this->fyMonths($start);
        $current = $today->format('Y-m');
        $defaultTo = in_array($current, $months, true) ? $current : end($months);
        $from = in_array($f['from'] ?? null, $months, true) ? (string) $f['from'] : $months[0];
        $to = in_array($f['to'] ?? null, $months, true) ? (string) $f['to'] : $defaultTo;

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $id = fn (string $k): ?int => is_numeric($f[$k] ?? null) && (int) $f[$k] > 0 ? (int) $f[$k] : null;

        return [
            'fy' => $start,
            'from' => $from,
            'to' => $to,
            'compare' => (bool) ($f['compare'] ?? false),
            'group' => $id('group'),
            'ledger' => $id('ledger'),
            'money' => $id('money'),
            'class' => $id('class'),
            'section' => $id('class') !== null ? $id('section') : null,
        ];
    }

    /**
     * The explicit date range the filters mean: first day of From to last day of To.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array{0: string, 1: string}
     */
    public function range(array $f, int $yearsBack = 0): array
    {
        $from = CarbonImmutable::parse($f['from'].'-01')->subYears($yearsBack);
        $to = CarbonImmutable::parse($f['to'].'-01')->subYears($yearsBack)->endOfMonth();

        return [$from->toDateString(), $to->toDateString()];
    }

    /** @return list<string> 'Y-m' for April to March */
    public function fyMonths(string $start): array
    {
        $first = CarbonImmutable::parse($start);

        return array_map(fn (int $m) => $first->addMonthsNoOverflow($m)->format('Y-m'), range(0, 11));
    }

    /**
     * Picker lists for the filter bar - all from tables.
     *
     * @return array{years: array<string, string>, groups: array<int, string>, ledgers: array<int, string>, money: array<int, string>, classes: array<int, string>}
     */
    public function options(): array
    {
        $years = [];
        $thisYear = (int) FinancialYearService::bounds(CarbonImmutable::today())[0];
        for ($y = $thisYear; $y >= $thisYear - 4; $y--) {
            [$s, , $name] = FinancialYearService::bounds(sprintf('%04d-04-01', $y));
            $years[$s] = $name;
        }

        $groups = [];
        $ledgers = [];
        foreach ($this->reports->ledgers() as $id => $l) {
            if (in_array($l['nature'], [AccountGroup::INCOME, AccountGroup::EXPENSE], true)) {
                $groups[$l['group_id']] = $l['group'];
                if ($l['alive']) {
                    $ledgers[$id] = $l['name'];
                }
            }
        }
        asort($groups);
        asort($ledgers);

        return [
            'years' => $years,
            'groups' => $groups,
            'ledgers' => $ledgers,
            'money' => $this->reports->ofKind(Ledger::CASH, Ledger::BANK),
            'classes' => app(ClassSectionOptions::class)->classes(),
        ];
    }

    /** @return array<int, string> section id => name, for one class - only the sections still running there */
    public function sectionsOf(?int $classId): array
    {
        return app(ClassSectionOptions::class)->sections($classId);
    }

    // -------------------------------------------------------------- KPI tiles

    /**
     * The tiles: income, expense, surplus, cash + bank, fee collection %,
     * vendors to pay - each with last year's figure for the same months.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array<string, array{now: ?string, before: ?string}>
     */
    public function kpis(array $f): array
    {
        $pair = function (int $back) use ($f): array {
            [$from, $to] = $this->range($f, $back);
            // A balance "as of" a day still to come is today's balance.
            $asOf = min($to, CarbonImmutable::today()->toDateString());
            ['income' => $income, 'expense' => $expense] = $this->natureTotals($f, $from, $to);
            $money = $this->moneyIds($f);
            $cash = array_reduce($money === [] ? [] : $this->balances->balances($money, $asOf), fn (string $c, string $v) => bcadd($c, $v, 2), '0.00');

            return [
                'income' => $income,
                'expense' => $expense,
                'surplus' => bcsub($income, $expense, 2),
                'cash' => $cash,
                'vendors' => $this->vendors->ageing(null, $asOf)['total'],
                'fees' => $this->feeCollectionPercent($f, $back),
            ];
        };

        $now = $pair(0);
        $before = $pair(1);
        $out = [];
        foreach ($now as $key => $value) {
            $out[$key] = ['now' => $value, 'before' => $before[$key]];
        }

        return $out;
    }

    // ------------------------------------------------------- charts 1 and 2

    /**
     * Chart 1 and 2: income and expense month by month, and the surplus or
     * deficit of each month. Last year beside it when compare is on.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array<string, mixed>
     */
    public function incomeExpense(array $f): array
    {
        $months = $this->monthsInRange($f);
        $now = $this->monthly($f, $months, 0);
        $series = [
            ['name' => __('Income'), 'data' => self::floats($now['income']), 'color' => 'copper'],
            ['name' => __('Expense'), 'data' => self::floats($now['expense']), 'color' => 'amber'],
        ];

        $before = null;
        if ($f['compare']) {
            $before = $this->monthly($f, $months, 1);
            $series[] = ['name' => __('Income last year'), 'data' => self::floats($before['income']), 'color' => 'copper', 'dashed' => true];
            $series[] = ['name' => __('Expense last year'), 'data' => self::floats($before['expense']), 'color' => 'amber', 'dashed' => true];
        }

        $surplus = array_map(fn (string $a, string $b) => bcsub($a, $b, 2), $now['income'], $now['expense']);
        $surplusSeries = [['name' => __('Surplus / deficit'), 'data' => self::floats($surplus), 'color' => 'copper', 'signed' => true]];
        if ($before !== null) {
            $surplusSeries[] = ['name' => __('Last year'), 'data' => self::floats(array_map(fn (string $a, string $b) => bcsub($a, $b, 2), $before['income'], $before['expense'])), 'color' => 'stone'];
        }

        $labels = array_map(fn (string $m) => CarbonImmutable::parse($m.'-01')->format('M Y'), $months);

        return [
            'lines' => ['categories' => $labels, 'ids' => $months, 'series' => $series, 'unit' => 'money'],
            'surplus' => ['categories' => $labels, 'ids' => $months, 'series' => $surplusSeries, 'unit' => 'money'],
            'income_total' => self::sum($now['income']),
            'expense_total' => self::sum($now['expense']),
            'surplus_total' => self::sum($surplus),
        ];
    }

    // ---------------------------------------------------------------- chart 3

    /**
     * Chart 3: where the money went - expense groups largest first, or the
     * ledgers of one group once a group is picked. Read from
     * AccountReportService::expenseByCategory().
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array<string, mixed>
     */
    public function expenseCategories(array $f): array
    {
        [$from, $to] = $this->range($f);
        $report = $this->reports->expenseByCategory($from, $to);
        $level = $f['group'] !== null || $f['ledger'] !== null ? 'ledger' : 'group';

        $rows = $this->categoryRows($report, $f, $level);
        $series = [['name' => __('This year'), 'data' => self::floats(array_column($rows, 'amount')), 'color' => 'copper']];

        if ($f['compare']) {
            [$pFrom, $pTo] = $this->range($f, 1);
            $before = collect($this->categoryRows($this->reports->expenseByCategory($pFrom, $pTo), $f, $level))->pluck('amount', 'id');
            $series[] = ['name' => __('Last year'), 'data' => array_map(fn (array $r) => (float) ($before[$r['id']] ?? 0), $rows), 'color' => 'stone'];
        }

        return [
            'categories' => array_column($rows, 'name'),
            'ids' => array_column($rows, 'id'),
            'level' => $level,
            'series' => $series,
            'unit' => 'money',
            'horizontal' => true,
            'total' => self::sum(array_column($rows, 'amount')),
        ];
    }

    // ---------------------------------------------------------------- chart 4

    /**
     * Chart 4: fee billed against fee collected, class by class, with the
     * share collected. The academic session that holds the start of the
     * financial year; FeeOverviewService reads it.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array<string, mixed>
     */
    public function feeByClass(array $f): array
    {
        $session = $this->sessionFor($f['fy']);
        $classes = [];

        if ($session !== null) {
            // One query for the class names, not one per student.
            $known = SchoolClass::query()->get(['id', 'name', 'sequence'])->keyBy('id');
            $classOf = $this->rollClasses($session, $f);

            // Each student's billed and paid in one query - the same figures
            // as Who pays what, without building its rows (owner, 2026-12-04:
            // that took seconds for a whole school).
            foreach ($classOf === [] ? [] : app(FeeOverviewService::class)->studentFigures($session, array_keys($classOf)) as $row) {
                $class = $known->get($classOf[(int) $row->student_id] ?? 0);
                $key = (int) ($class->id ?? 0);
                $classes[$key] ??= ['id' => $key, 'name' => (string) ($class->name ?? __('No class')), 'seq' => (int) ($class->sequence ?? PHP_INT_MAX), 'billed' => '0.00', 'paid' => '0.00'];
                $classes[$key]['billed'] = bcadd($classes[$key]['billed'], self::money($row->billed), 2);
                $classes[$key]['paid'] = bcadd($classes[$key]['paid'], self::money($row->collected), 2);
            }
        }

        usort($classes, fn (array $a, array $b) => [$a['seq'], $a['name']] <=> [$b['seq'], $b['name']]);
        $classes = array_values(array_filter($classes, fn (array $c) => bccomp($c['billed'], '0', 2) !== 0 || bccomp($c['paid'], '0', 2) !== 0));

        return [
            'categories' => array_column($classes, 'name'),
            'ids' => array_column($classes, 'id'),
            'series' => [
                ['name' => __('Billed'), 'data' => self::floats(array_column($classes, 'billed')), 'color' => 'stone'],
                ['name' => __('Collected'), 'data' => self::floats(array_column($classes, 'paid')), 'color' => 'copper'],
                ['name' => __('Collected %'), 'data' => array_map(fn (array $c) => self::percent($c['paid'], $c['billed']), $classes), 'color' => 'ink', 'type' => 'line', 'axis' => 1],
            ],
            'unit' => 'money',
            'session' => $session?->name,
            'billed_total' => self::sum(array_column($classes, 'billed')),
            'paid_total' => self::sum(array_column($classes, 'paid')),
        ];
    }

    // ---------------------------------------------------------------- chart 5

    /**
     * Chart 5: fee received month by month, split by payment mode. The money
     * line of a fee receipt voucher (and of its cancellation) carries the
     * mode; a cancelled receipt nets to zero with its reversal.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array<string, mixed>
     */
    public function feeByMode(array $f): array
    {
        [$from, $to] = $this->range($f);
        $months = $this->monthsInRange($f);
        $money = array_keys($this->reports->ofKind(Ledger::CASH, Ledger::BANK));
        $grid = [];

        if ($money !== []) {
            VoucherLine::query()
                ->join('vouchers', 'vouchers.id', '=', 'voucher_lines.voucher_id')
                ->where('vouchers.company_id', app(AccountsContext::class)->companyId())
                ->leftJoin('vouchers as original', fn ($j) => $j->on('original.id', '=', 'vouchers.reversal_of_id')->where('original.company_id', app(AccountsContext::class)->companyId()))
                ->whereIn('vouchers.status', Voucher::COUNTED)
                ->whereIn('voucher_lines.ledger_id', $money)
                ->whereBetween('voucher_lines.voucher_date', [$from, $to])
                ->where(fn (Builder $q) => $q->where('vouchers.source_type', 'fee_receipt')->orWhere('original.source_type', 'fee_receipt'))
                ->groupBy('ym', 'mode')
                ->selectRaw("DATE_FORMAT(voucher_lines.voucher_date, '%Y-%m') AS ym, COALESCE(voucher_lines.narration, '') AS mode, SUM(voucher_lines.debit_amount) AS dr, SUM(voucher_lines.credit_amount) AS cr")
                ->toBase()
                ->get()
                ->each(function ($r) use (&$grid) {
                    $mode = strtoupper(trim((string) $r->mode)) ?: 'OTHER';
                    $grid[$mode][(string) $r->ym] = bcadd($grid[$mode][(string) $r->ym] ?? '0.00', bcsub((string) $r->dr, (string) $r->cr, 2), 2);
                });
        }

        ksort($grid);
        $palette = ['copper', 'amber', 'stone', 'ink', 'success', 'warning'];
        $series = [];
        $total = '0.00';
        $i = 0;
        foreach ($grid as $mode => $byMonth) {
            $data = array_map(fn (string $m) => $byMonth[$m] ?? '0.00', $months);
            $total = bcadd($total, self::sum($data), 2);
            $series[] = ['name' => $this->modeLabel($mode), 'data' => self::floats($data), 'color' => $palette[$i++ % count($palette)], 'stack' => 'mode'];
        }

        return [
            'categories' => array_map(fn (string $m) => CarbonImmutable::parse($m.'-01')->format('M Y'), $months),
            'ids' => $months,
            'series' => $series,
            'unit' => 'money',
            'total' => $total,
        ];
    }

    // ---------------------------------------------------------------- chart 6

    /**
     * Chart 6: fee still owed, by how long it has been overdue - the dues
     * report's own buckets (FeeReportService), as of the end of the range.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array<string, mixed>
     */
    public function feeAgeing(array $f): array
    {
        $session = $this->sessionFor($f['fy']);
        [, $to] = $this->range($f);
        $on = min($to, CarbonImmutable::today()->toDateString());
        $fees = app(FeeReportService::class);
        $buckets = $session === null ? [] : $fees->aging($fees->dues(['class' => $f['class'], 'section' => $f['section'], 'company' => $this->feeCompanyId()], $on, $session->id));

        $keys = array_keys(FeeReportService::BUCKETS);
        $amounts = array_map(fn (string $k) => self::money($buckets[$k]['total'] ?? 0), $keys);

        return [
            'categories' => array_map(fn (string $k) => __(':b days', ['b' => $k]), $keys),
            'ids' => $keys,
            'series' => [
                ['name' => __('Owed'), 'data' => self::floats($amounts), 'color' => 'amber'],
            ],
            'counts' => array_map(fn (string $k) => (int) ($buckets[$k]['count'] ?? 0), $keys),
            'unit' => 'money',
            'total' => self::sum($amounts),
            'on' => $on,
        ];
    }

    // ---------------------------------------------------------------- chart 7

    /**
     * Chart 7: cash and bank at the close of every day of the range (to
     * today at most) - all money ledgers, or the one picked.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array<string, mixed>
     */
    public function moneyDaily(array $f): array
    {
        [$from, $to] = $this->range($f);
        $end = min($to, CarbonImmutable::today()->toDateString());
        $ids = $this->moneyIds($f);

        if ($end < $from || $ids === []) {
            return ['categories' => [], 'ids' => [], 'series' => [], 'unit' => 'money', 'closing' => '0.00', 'lowest' => null];
        }

        // Every money ledger at once: the balance brought forward, then each
        // day's net - the same sums as adding up their statements.
        $opening = self::sum(array_values($this->balances->balances($ids, CarbonImmutable::parse($from)->subDay())));
        $moves = $this->balances->dailyNet($ids, $from, $end);

        $days = [];
        $values = [];
        $running = $opening;
        $lowest = null;
        for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $end; $d = $d->addDay()) {
            $key = $d->toDateString();
            $running = bcadd($running, $moves[$key] ?? '0.00', 2);
            $days[] = $key;
            $values[] = $running;
            if ($lowest === null || bccomp($running, $lowest['amount'], 2) < 0) {
                $lowest = ['date' => $key, 'amount' => $running];
            }
        }

        return [
            'categories' => array_map(fn (string $d) => CarbonImmutable::parse($d)->format('d/m'), $days),
            'ids' => $days,
            'series' => [['name' => __('Cash + bank'), 'data' => self::floats($values), 'color' => 'copper', 'type' => 'line', 'area' => true]],
            'unit' => 'money',
            'closing' => $running,
            'lowest' => $lowest,
        ];
    }

    // ---------------------------------------------------------------- chart 8

    /**
     * Chart 8: salary each month and what share of the month's fee income it
     * ate. Salary = the staff expenses group (and its sub-groups); fee income
     * = the fee income group.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array<string, mixed>
     */
    public function salaryRatio(array $f): array
    {
        $months = $this->monthsInRange($f);
        $salaryIds = $this->ledgersUnder('staff_expenses');
        $feeIds = $this->ledgersUnder('fee_income');
        $salary = [];
        $fees = [];

        $flows = $this->monthlyFlows(array_merge($salaryIds, $feeIds), $months);

        foreach ($months as $m) {
            $moves = $flows[$m];
            $salary[] = array_reduce($salaryIds, fn (string $c, int $id) => bcadd($c, $moves[$id]['net'], 2), '0.00');
            $fees[] = array_reduce($feeIds, fn (string $c, int $id) => bcsub($c, $moves[$id]['net'], 2), '0.00');
        }

        $salaryTotal = self::sum($salary);
        $feeTotal = self::sum($fees);

        return [
            'categories' => array_map(fn (string $m) => CarbonImmutable::parse($m.'-01')->format('M Y'), $months),
            'ids' => $months,
            'series' => [
                ['name' => __('Fee income'), 'data' => self::floats($fees), 'color' => 'stone'],
                ['name' => __('Salary'), 'data' => self::floats($salary), 'color' => 'copper'],
                ['name' => __('Salary as % of fees'), 'data' => array_map(fn (string $s, string $fee) => self::percent($s, $fee), $salary, $fees), 'color' => 'ink', 'type' => 'line', 'axis' => 1],
            ],
            'unit' => 'money',
            'salary_total' => $salaryTotal,
            'fee_total' => $feeTotal,
            'ratio' => self::percent($salaryTotal, $feeTotal),
        ];
    }

    // ---------------------------------------------------------------- chart 9

    /**
     * Chart 9: expense head by head against a yardstick. There are no budgets
     * yet, so the yardstick is last year's spend on the same head for the
     * same months - the page says so in words.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array<string, mixed>
     */
    public function expenseVsYardstick(array $f): array
    {
        [$from, $to] = $this->range($f);
        [$pFrom, $pTo] = $this->range($f, 1);
        $now = $this->natureAmounts(AccountGroup::EXPENSE, $f, $from, $to);
        $before = $this->natureAmounts(AccountGroup::EXPENSE, $f, $pFrom, $pTo);

        $ids = array_keys($now + $before);
        usort($ids, fn (int $a, int $b) => bccomp($now[$b] ?? '0', $now[$a] ?? '0', 2));
        $ids = array_slice($ids, 0, 15);

        return [
            'categories' => array_map(fn (int $id) => $this->reports->ledgerInfo($id)['name'], $ids),
            'ids' => $ids,
            'series' => [
                ['name' => __('This year'), 'data' => array_map(fn (int $id) => (float) ($now[$id] ?? 0), $ids), 'color' => 'copper'],
                ['name' => __('Last year (yardstick)'), 'data' => array_map(fn (int $id) => (float) ($before[$id] ?? 0), $ids), 'color' => 'ink', 'type' => 'marker'],
            ],
            'over' => array_values(array_filter($ids, fn (int $id) => bccomp($now[$id] ?? '0', $before[$id] ?? '0', 2) > 0 && isset($before[$id]))),
            'unit' => 'money',
            'horizontal' => true,
            'total' => self::sum(array_values($now)),
        ];
    }

    // --------------------------------------------------------------- chart 10

    /**
     * Chart 10: the ten vendors paid the most in the range - billed, paid,
     * and what is still owed to each as of the end of the range - and every
     * open vendor bill by age.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array{top: array<string, mixed>, ageing: array<string, mixed>}
     */
    public function vendorsChart(array $f): array
    {
        [$from, $to] = $this->range($f);
        $vendorIds = $this->vendors->vendors()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $moves = $vendorIds === [] ? [] : $this->balances->movements($vendorIds, $from, $to);

        uasort($moves, fn (array $a, array $b) => bccomp($b['debit'], $a['debit'], 2) ?: bccomp($b['credit'], $a['credit'], 2));
        $moves = array_slice(array_filter($moves, fn (array $m) => bccomp($m['debit'], '0', 2) > 0 || bccomp($m['credit'], '0', 2) > 0), 0, 10, true);

        $asOf = min($to, CarbonImmutable::today()->toDateString());
        $owed = [];
        foreach (array_keys($moves) as $id) {
            $owed[$id] = array_reduce(
                $this->vendors->outstanding($id, $asOf),
                fn (string $c, array $o) => $o['item']->kind === OpenItem::BILL ? bcadd($c, $o['remaining'], 2) : bcsub($c, $o['remaining'], 2),
                '0.00',
            );
        }

        $ageing = $this->vendors->ageing(null, $asOf);

        return [
            'top' => [
                'categories' => array_map(fn (int $id) => $this->reports->ledgerInfo($id)['name'], array_keys($moves)),
                'ids' => array_keys($moves),
                'series' => [
                    ['name' => __('Billed'), 'data' => array_map(fn (array $m) => (float) $m['credit'], array_values($moves)), 'color' => 'stone'],
                    ['name' => __('Paid'), 'data' => array_map(fn (array $m) => (float) $m['debit'], array_values($moves)), 'color' => 'copper'],
                    ['name' => __('Still owed'), 'data' => self::floats(array_values($owed)), 'color' => 'amber'],
                ],
                'unit' => 'money',
                'horizontal' => true,
                'paid_total' => self::sum(array_column($moves, 'debit')),
            ],
            'ageing' => [
                'categories' => array_map(fn (string $k) => __(':b days', ['b' => $k]), array_keys($ageing['buckets'])),
                'ids' => array_keys($ageing['buckets']),
                'series' => [['name' => __('Open bills'), 'data' => self::floats(array_values($ageing['buckets'])), 'color' => 'amber']],
                'unit' => 'money',
                'total' => $ageing['total'],
            ],
        ];
    }

    // --------------------------------------------------------------- chart 13

    /**
     * Chart 13: the next three months, estimated. Money in = the average
     * monthly income of the last three complete months; money out = the same
     * average of salary and of every other expense; and cash + bank carried
     * forward from today's balance. A plain trailing average - said so on
     * the page - not a promise.
     *
     * @return array<string, mixed>
     */
    public function forecast(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $salaryIds = $this->ledgersUnder('staff_expenses');
        $income = array_keys($this->natureLedgers(AccountGroup::INCOME));
        $expense = array_keys($this->natureLedgers(AccountGroup::EXPENSE));
        $isSalary = array_flip($salaryIds);

        $base = $today->startOfMonth()->subMonthsNoOverflow(3);
        $moves = $this->flows(array_merge($income, $expense), $base->toDateString(), $today->startOfMonth()->subDay()->toDateString());
        $in = '0.00';
        $salary = '0.00';
        $other = '0.00';
        foreach ($moves as $id => $m) {
            if (in_array($id, $income, true)) {
                $in = bcsub($in, $m['net'], 2);
            } elseif (isset($isSalary[$id])) {
                $salary = bcadd($salary, $m['net'], 2);
            } else {
                $other = bcadd($other, $m['net'], 2);
            }
        }

        [$in, $salary, $other] = array_map(fn (string $v) => bcdiv($v, '3', 2), [$in, $salary, $other]);
        $money = array_keys($this->reports->ofKind(Ledger::CASH, Ledger::BANK));
        $cash = array_reduce($money === [] ? [] : $this->balances->balances($money, $today), fn (string $c, string $v) => bcadd($c, $v, 2), '0.00');

        $months = [];
        $balance = [];
        $running = $cash;
        for ($i = 1; $i <= 3; $i++) {
            $months[] = $today->startOfMonth()->addMonthsNoOverflow($i)->format('Y-m');
            $running = bcsub(bcadd($running, $in, 2), bcadd($salary, $other, 2), 2);
            $balance[] = $running;
        }

        return [
            'categories' => array_map(fn (string $m) => CarbonImmutable::parse($m.'-01')->format('M Y'), $months),
            'ids' => $months,
            'series' => [
                ['name' => __('Expected in'), 'data' => [(float) $in, (float) $in, (float) $in], 'color' => 'copper'],
                ['name' => __('Salary'), 'data' => [(float) $salary, (float) $salary, (float) $salary], 'color' => 'amber', 'stack' => 'out'],
                ['name' => __('Other expenses'), 'data' => [(float) $other, (float) $other, (float) $other], 'color' => 'stone', 'stack' => 'out'],
                ['name' => __('Cash + bank after'), 'data' => self::floats($balance), 'color' => 'ink', 'type' => 'line', 'axis' => 1],
            ],
            'unit' => 'money',
            // The balance runs far above a month's flows: its own money axis.
            'unit2' => 'money',
            'basis' => [$base->toDateString(), $today->startOfMonth()->subDay()->toDateString()],
            'cash_now' => $cash,
            'short' => collect($balance)->contains(fn (string $b) => bccomp($b, '0', 2) < 0),
        ];
    }

    // ------------------------------------------------------------ saved views

    /** @return Collection<int, AnalysisView> the signed-in person's views, by name */
    public function views(int $userId): Collection
    {
        return AnalysisView::query()->where('user_id', $userId)->orderBy('name')->get();
    }

    /**
     * Save the filters under a name; the same name again overwrites that view.
     *
     * @param  array<string, mixed>  $filters
     */
    public function saveView(int $userId, string $name, array $filters): AnalysisView
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60) {
            throw new DomainRefusal(__('Give the view a name of up to 60 characters.'), 'viewName');
        }

        $existing = AnalysisView::query()->where('user_id', $userId)->where('name', $name)->first();
        if ($existing === null && AnalysisView::query()->where('user_id', $userId)->count() >= self::MAX_VIEWS) {
            throw new DomainRefusal(__('You can keep up to :n saved views. Delete one first.', ['n' => self::MAX_VIEWS]), 'viewName');
        }

        $view = $existing ?? new AnalysisView(['user_id' => $userId, 'name' => $name]);
        $view->filters = $this->normalise($filters);
        $view->save();

        return $view;
    }

    /** One of this person's views, or null - another person's view is never found. */
    public function view(int $userId, int $viewId): ?AnalysisView
    {
        return AnalysisView::query()->where('user_id', $userId)->find($viewId);
    }

    public function deleteView(int $userId, int $viewId): bool
    {
        return (bool) AnalysisView::query()->where('user_id', $userId)->whereKey($viewId)->delete();
    }

    // -------------------------------------------------------------- internals

    /**
     * Income and expense for each month asked for, with the ledger filters.
     *
     * @param  array<string, mixed>  $f
     * @param  list<string>  $months
     * @return array{income: list<string>, expense: list<string>}
     */
    private function monthly(array $f, array $months, int $back): array
    {
        $income = [];
        $expense = [];
        $incomeIds = array_keys($this->natureLedgers(AccountGroup::INCOME, $f));
        $expenseIds = array_keys($this->natureLedgers(AccountGroup::EXPENSE, $f));
        $flows = $this->monthlyFlows(array_merge($incomeIds, $expenseIds), $months, $back);
        foreach ($months as $m) {
            $totals = self::natureSplit($incomeIds, $expenseIds, $flows[$m]);
            $income[] = $totals['income'];
            $expense[] = $totals['expense'];
        }

        return ['income' => $income, 'expense' => $expense];
    }

    /**
     * Income (credit positive) and expense (debit positive) for the range,
     * filtered - natureAmounts() of each, summed, from one read of the flows.
     *
     * @param  array<string, mixed>  $f
     * @return array{income: string, expense: string}
     */
    private function natureTotals(array $f, string $from, string $to): array
    {
        $income = array_keys($this->natureLedgers(AccountGroup::INCOME, $f));
        $expense = array_keys($this->natureLedgers(AccountGroup::EXPENSE, $f));

        return self::natureSplit($income, $expense, $this->flows(array_merge($income, $expense), $from, $to));
    }

    /**
     * @param  list<int>  $income
     * @param  list<int>  $expense
     * @param  array<int, array{debit: string, credit: string, net: string}>  $moves  flows() of both
     * @return array{income: string, expense: string}
     */
    private static function natureSplit(array $income, array $expense, array $moves): array
    {
        return [
            'income' => self::sum(array_map(fn (int $id) => bcsub('0', $moves[$id]['net'], 2), $income)),
            'expense' => self::sum(array_map(fn (int $id) => $moves[$id]['net'], $expense)),
        ];
    }

    /**
     * Per ledger of one nature, filtered: what moved in the range, signed so
     * income reads credit positive. Zeros left out.
     *
     * @param  array<string, mixed>  $f
     * @return array<int, string>
     */
    private function natureAmounts(string $nature, array $f, string $from, string $to): array
    {
        $ids = array_keys($this->natureLedgers($nature, $f));
        $out = [];
        foreach ($ids === [] ? [] : $this->flows($ids, $from, $to) as $id => $move) {
            $amount = $nature === AccountGroup::INCOME ? bcsub('0', $move['net'], 2) : $move['net'];
            if (bccomp($amount, '0', 2) !== 0) {
                $out[$id] = $amount;
            }
        }

        return $out;
    }

    /**
     * Ledgers of a nature, narrowed by the group and ledger filters.
     *
     * @param  array<string, mixed>  $f
     * @return array<int, string> id => name
     */
    private function natureLedgers(string $nature, array $f = []): array
    {
        $groups = ($f['group'] ?? null) !== null ? $this->groupTree((int) $f['group']) : null;
        $out = [];
        foreach ($this->reports->ledgers() as $id => $l) {
            if ($l['nature'] !== $nature) {
                continue;
            }
            if ($groups !== null && ! isset($groups[$l['group_id']])) {
                continue;
            }
            if (($f['ledger'] ?? null) !== null && $id !== (int) $f['ledger']) {
                continue;
            }
            $out[$id] = $l['name'];
        }

        return $out;
    }

    /**
     * Expense rows for chart 3 at group or ledger level.
     *
     * @param  array<string, mixed>  $report  expenseByCategory()
     * @param  array<string, mixed>  $f
     * @return list<array{id: int, name: string, amount: string}>
     */
    private function categoryRows(array $report, array $f, string $level): array
    {
        $groups = $f['group'] !== null ? $this->groupTree((int) $f['group']) : null;
        $rows = [];

        foreach ($report['groups'] as $g) {
            if ($level === 'group') {
                $rows[] = ['id' => (int) $g['id'], 'name' => (string) $g['name'], 'amount' => (string) $g['total']];

                continue;
            }

            if ($groups !== null && ! isset($groups[(int) $g['id']])) {
                continue;
            }

            foreach ($g['ledgers'] as $l) {
                if ($f['ledger'] === null || (int) $l['id'] === $f['ledger']) {
                    $rows[] = ['id' => (int) $l['id'], 'name' => (string) $l['name'], 'amount' => (string) $l['amount']];
                }
            }
        }

        usort($rows, fn (array $a, array $b) => bccomp($b['amount'], $a['amount'], 2));

        return $rows;
    }

    /**
     * What moved on income and expense ledgers, leaving out the year-end
     * closing entry (and its reversal) exactly as the reports do - else a
     * closed year's income and expense would read zero.
     *
     * @param  list<int>  $ids
     * @return array<int, array{debit: string, credit: string, net: string}>
     */
    private function flows(array $ids, string $from, string $to): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->reports->withoutClosing($this->balances->movements($ids, $from, $to), $from, $to, $this->closingIds());
    }

    /**
     * flows() of each month asked for ('Y-m', $back years earlier), the
     * movements read in one query for all of them.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $months
     * @return array<string, array<int, array{debit: string, credit: string, net: string}>> month asked for => flows
     */
    private function monthlyFlows(array $ids, array $months, int $back = 0): array
    {
        if ($months === []) {
            return [];
        }

        $first = CarbonImmutable::parse(min($months).'-01')->subYears($back);
        $last = CarbonImmutable::parse(max($months).'-01')->subYears($back)->endOfMonth();
        $byMonth = $ids === [] ? [] : $this->balances->monthlyMovements($ids, $first, $last);
        $out = [];
        foreach ($months as $m) {
            $start = CarbonImmutable::parse($m.'-01')->subYears($back);
            $moves = $byMonth[$start->format('Y-m')] ?? [];
            $out[$m] = $moves === [] ? [] : $this->reports->withoutClosing($moves, $start->toDateString(), $start->endOfMonth()->toDateString(), $this->closingIds());
        }

        return $out;
    }

    /** @return list<int> the open company's year-end closing journals, read once per instance */
    private function closingIds(): array
    {
        return $this->closingIds[(string) app(AccountsContext::class)->companyId()] ??= $this->reports->closingVoucherIds();
    }

    /** @return array<int, true> a group and every group under it */
    private function groupTree(int $groupId): array
    {
        $this->groupParents ??= AccountGroup::withTrashed()->pluck('parent_id', 'id')->map(fn ($p) => $p === null ? null : (int) $p)->all();
        $tree = [$groupId => true];
        $grew = true;
        while ($grew) {
            $grew = false;
            foreach ($this->groupParents as $id => $parent) {
                if ($parent !== null && isset($tree[$parent]) && ! isset($tree[$id])) {
                    $tree[$id] = true;
                    $grew = true;
                }
            }
        }

        return $tree;
    }

    /** @return list<int> ledgers in a system group and its sub-groups */
    private function ledgersUnder(string $groupKey): array
    {
        $tree = $this->groupTree($this->chart->group($groupKey)->id);

        return array_values(array_map('intval', array_keys(array_filter($this->reports->ledgers(), fn (array $l) => isset($tree[$l['group_id']])))));
    }

    /** @return list<int> the picked money ledger, or every cash and bank ledger */
    private function moneyIds(array $f): array
    {
        $all = $this->reports->ofKind(Ledger::CASH, Ledger::BANK);

        if (($f['money'] ?? null) !== null) {
            return isset($all[$f['money']]) ? [(int) $f['money']] : [];
        }

        return array_keys($all);
    }

    /** @return list<string> 'Y-m' months from From to To */
    private function monthsInRange(array $f): array
    {
        return array_values(array_filter($this->fyMonths($f['fy']), fn (string $m) => $m >= $f['from'] && $m <= $f['to']));
    }

    /** The academic session holding a date, else the current one. */
    private function sessionFor(string $date): ?AcademicSession
    {
        return AcademicSession::query()
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->first() ?? ($this->context->session() !== null && $date === FinancialYearService::bounds(CarbonImmutable::today())[0] ? $this->context->session() : null);
    }

    /** Fee collected as a share of fee billed, for the session of this year (or the one before). */
    private function feeCollectionPercent(array $f, int $back): ?string
    {
        $session = $this->sessionFor(CarbonImmutable::parse($f['fy'])->subYears($back)->toDateString());
        if ($session === null) {
            return null;
        }

        // The roll's billed and collected in one query (rollFigures) - the
        // same figures as Who pays what's totals, in a fraction of the time.
        $totals = app(FeeOverviewService::class)->rollFigures($session, array_keys($this->rollClasses($session, $f)));
        $billed = self::money($totals['billed']);

        return bccomp($billed, '0', 2) === 0 ? null : bcdiv(bcmul(self::money($totals['collected']), '100', 4), $billed, 1);
    }

    /**
     * The students on the roll the fee charts count, with their class: the
     * class and section filters, and the open accounts company's students
     * where the school has more than one - as Who pays what reads them.
     *
     * @param  array<string, mixed>  $f  normalise()
     * @return array<int, int> student id => class id
     */
    private function rollClasses(AcademicSession $session, array $f): array
    {
        $companies = $this->feeCompanies();
        $companyId = $companies->validFilter($this->feeCompanyId());

        return Enrollment::query()
            ->onRoll($session->id)
            ->when($companyId !== null, fn ($q) => $companies->constrainStudents($q, 'enrollments.student_id', [(int) $companyId]))
            ->when($f['class'], fn ($q) => $q->where('school_class_id', $f['class']))
            ->when($f['section'], fn ($q) => $q->where('section_id', $f['section']))
            ->whereHas('student')
            ->pluck('school_class_id', 'student_id')
            ->mapWithKeys(fn ($classId, $studentId) => [(int) $studentId => (int) $classId])
            ->all();
    }

    private function modeLabel(string $code): string
    {
        return app(LookupCatalogue::class)->labelFor('payment_mode', $code) ?? ucfirst(strtolower($code));
    }

    /** A float from the fee services as a two-decimal string. */
    private static function money(float|int|string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /** @param list<string> $values */
    private static function sum(array $values): string
    {
        return array_reduce($values, fn (string $c, $v) => bcadd($c, (string) $v, 2), '0.00');
    }

    /**
     * @param  list<string>  $values
     * @return list<float>
     */
    private static function floats(array $values): array
    {
        return array_map(fn ($v) => (float) $v, array_values($values));
    }

    /** $part as a percentage of $whole, one decimal; null when the whole is zero. */
    private static function percent(string $part, string $whole): ?float
    {
        return bccomp($whole, '0', 2) === 0 ? null : (float) bcdiv(bcmul($part, '100', 4), $whole, 1);
    }

    /**
     * The fee figures of the company open in Accounts (multi-company plan
     * §4.4): its students only while the school has two or more active
     * companies; null - every student - with one.
     */
    private function feeCompanyId(): ?int
    {
        return $this->feeCompanies()->isMulti() ? app(AccountsContext::class)->companyId() : null;
    }

    private function feeCompanies(): FeeCompanyService
    {
        return $this->feeCompanies ??= app(FeeCompanyService::class);
    }
}
