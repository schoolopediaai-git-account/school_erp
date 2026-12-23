<?php

namespace App\Services\Accounts;

use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use Carbon\CarbonImmutable;

/**
 * "Collection and expenses" on the school's dashboard and the app's home:
 * fee collected today and this month, other income, expenses and the
 * surplus of the month, cash and bank now, six months of income against
 * expense, and - for the people who act on them - vouchers waiting for
 * approval and vendor bills still to pay.
 *
 * Composition only. **Every income and expense figure is read from
 * AccountReportService::incomeExpenditure()** - the Income & Expenditure
 * report itself, closing journals left out - so the dashboard can never
 * disagree with the report a principal opens next to it.
 *
 * **Fee collected** is the I&E report's own lines for the ledgers under the
 * `fee_income` group (and any sub-group the school made under it): what fee
 * receipts credited there, net of cancelled receipts (a cancellation posts a
 * reversal that debits the same ledgers). A late fine goes to `late_fine`,
 * which is other income, exactly as the report groups it. So fee collected +
 * other income = the report's income total, always.
 *
 * Cash and bank is the balance of the active cash and bank ledgers today -
 * the accounts dashboard's own reading (DayBookService::summary). Vendor
 * bills come from VendorService::ageing(); a bill carries no due date of its
 * own, so "overdue" is a bill more than 30 days old, the ageing's first
 * bucket boundary.
 */
class DashboardMoneyService
{
    /** Months of income against expense on the dashboard's chart. */
    public const TREND_MONTHS = 6;

    /** What summary() can work out; each is asked for only when its card shows. */
    public const TODAY = 'today';

    public const MONTH = 'month';

    public const TREND = 'trend';

    public const MONEY = 'money';

    public const PENDING = 'pending';

    public const VENDORS = 'vendors';

    public const PARTS = [self::TODAY, self::MONTH, self::TREND, self::MONEY, self::PENDING, self::VENDORS];

    public function __construct(
        private readonly AccountReportService $reports,
        private readonly LedgerBalanceService $balances,
        private readonly ChartOfAccountsService $chart,
        private readonly VendorService $vendors,
    ) {}

    /**
     * The section's figures - only the parts asked for (PARTS); the rest come
     * back null, and nothing is read for them. The caller asks for a part
     * only when a card that shows it is on for the person (DashboardSections).
     *
     * Every amount is a two-decimal string.
     *
     * @param  list<string>  $parts
     * @return array{
     *     as_of: string, month: string, month_from: string,
     *     fee_today: ?string, fee_month: ?string, other_income_month: ?string,
     *     income_month: ?string, expense_month: ?string, surplus_month: ?string,
     *     cash: ?string, bank: ?string, cash_bank: ?string,
     *     trend: ?list<array{month: string, label: string, income: string, expense: string}>,
     *     pending: ?int,
     *     vendors: ?array{due: string, overdue: string},
     *     empty: bool
     * }
     */
    public function summary(array $parts = self::PARTS, ?CarbonImmutable $today = null): array
    {
        $this->chart->ensureInstalled();

        $wants = fn (string $part) => in_array($part, $parts, true);
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $monthStart = $today->startOfMonth();
        $feeLedgers = $wants(self::TODAY) || $wants(self::MONTH) || $wants(self::TREND) ? $this->feeLedgerIds() : [];

        $day = $wants(self::TODAY)
            ? $this->split($this->reports->incomeExpenditure($today->toDateString(), $today->toDateString()), $feeLedgers)
            : null;

        // Six months ending with this one; this month's figures are the last.
        $trend = null;
        $month = null;
        if ($wants(self::TREND)) {
            $trend = [];
            for ($back = self::TREND_MONTHS - 1; $back >= 0; $back--) {
                $start = $monthStart->subMonthsNoOverflow($back);
                // The month so far, never a day still to come.
                $end = $back === 0 ? $today : $start->endOfMonth();
                $figures = $this->split($this->reports->incomeExpenditure($start->toDateString(), $end->toDateString()), $feeLedgers);
                $trend[] = [
                    'month' => $start->format('Y-m'),
                    'label' => $start->format('M Y'),
                    'income' => $figures['income'],
                    'expense' => $figures['expense'],
                ];
                $month = $figures;
            }
        }

        if ($wants(self::MONTH) && $month === null) {
            $month = $this->split($this->reports->incomeExpenditure($monthStart->toDateString(), $today->toDateString()), $feeLedgers);
        }

        if (! $wants(self::MONTH)) {
            $month = null;
        }

        [$cash, $bank] = $wants(self::MONEY) ? $this->money($today) : [null, null];

        return [
            'as_of' => $today->toDateString(),
            'month' => $monthStart->format('F Y'),
            'month_from' => $monthStart->toDateString(),
            'fee_today' => $day['fee'] ?? null,
            'fee_month' => $month['fee'] ?? null,
            'other_income_month' => $month['other'] ?? null,
            'income_month' => $month['income'] ?? null,
            'expense_month' => $month['expense'] ?? null,
            'surplus_month' => $month !== null ? bcsub($month['income'], $month['expense'], 2) : null,
            'cash' => $cash,
            'bank' => $bank,
            'cash_bank' => $cash !== null && $bank !== null ? bcadd($cash, $bank, 2) : null,
            'trend' => $trend,
            'pending' => $wants(self::PENDING) ? Voucher::query()->where('status', Voucher::PENDING)->count() : null,
            'vendors' => $wants(self::VENDORS) ? $this->vendorBills($today) : null,
            // Nothing posted at all yet: the screen says how the books fill.
            'empty' => ! Voucher::query()->whereIn('status', Voucher::COUNTED)->exists(),
        ];
    }

    /**
     * One I&E report split into fee income, other income and expense.
     *
     * @param  array<string, mixed>  $report  AccountReportService::incomeExpenditure()
     * @param  array<int, true>  $feeLedgers
     * @return array{fee: string, other: string, income: string, expense: string}
     */
    private function split(array $report, array $feeLedgers): array
    {
        $fee = '0.00';
        foreach ($report['income']['groups'] as $group) {
            foreach ($group['ledgers'] as $ledger) {
                if (isset($feeLedgers[(int) $ledger['id']])) {
                    $fee = bcadd($fee, $ledger['amount'], 2);
                }
            }
        }

        $income = bcadd($report['income']['total'], '0', 2);

        return [
            'fee' => $fee,
            'other' => bcsub($income, $fee, 2),
            'income' => $income,
            'expense' => bcadd($report['expense']['total'], '0', 2),
        ];
    }

    /**
     * Ledgers under the fee income group and any group nested in it,
     * removed ones too (a removed ledger can still carry this year's lines).
     *
     * @return array<int, true>
     */
    private function feeLedgerIds(): array
    {
        // Read rather than chart->group(): a school without its books set up
        // yet (or with the group removed) reads as no fee income, not an error.
        $root = AccountGroup::withTrashed()->where('system_key', 'fee_income')->value('id');
        if ($root === null) {
            return [];
        }

        $parents = AccountGroup::withTrashed()->pluck('parent_id', 'id')->all();
        $tree = [(int) $root => true];

        do {
            $grew = false;
            foreach ($parents as $id => $parent) {
                if ($parent !== null && isset($tree[(int) $parent]) && ! isset($tree[(int) $id])) {
                    $tree[(int) $id] = true;
                    $grew = true;
                }
            }
        } while ($grew);

        $out = [];
        foreach ($this->reports->ledgers() as $id => $ledger) {
            if (isset($tree[$ledger['group_id']])) {
                $out[(int) $id] = true;
            }
        }

        return $out;
    }

    /**
     * Cash in hand and money in the bank today, over the active cash and
     * bank ledgers - as the accounts dashboard reads them.
     *
     * @return array{0: string, 1: string}
     */
    private function money(CarbonImmutable $today): array
    {
        $ledgers = Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->get(['id', 'kind']);
        $balances = $ledgers->isEmpty() ? [] : $this->balances->balances($ledgers->modelKeys(), $today);
        $cash = '0.00';
        $bank = '0.00';

        foreach ($ledgers as $ledger) {
            $amount = $balances[$ledger->id] ?? '0.00';
            if ($ledger->kind === Ledger::CASH) {
                $cash = bcadd($cash, $amount, 2);
            } else {
                $bank = bcadd($bank, $amount, 2);
            }
        }

        return [$cash, $bank];
    }

    /**
     * Vendor bills still open today, and the part of them more than 30 days
     * old.
     *
     * @return array{due: string, overdue: string}
     */
    private function vendorBills(CarbonImmutable $today): array
    {
        $ageing = $this->vendors->ageing(null, $today);
        $overdue = '0.00';

        foreach ($ageing['buckets'] as $bucket => $amount) {
            if ($bucket !== '0-30') {
                $overdue = bcadd($overdue, $amount, 2);
            }
        }

        return ['due' => $ageing['total'], 'overdue' => $overdue];
    }
}
