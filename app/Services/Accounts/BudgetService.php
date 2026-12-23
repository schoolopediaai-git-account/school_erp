<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Budget;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The year's budget and how the year is going against it (M10-32).
 *
 * A budget is one amount per income or expense ledger per financial year.
 * The actual is never stored: it is the ledger's movement in the year (up to
 * a date when asked), read from the vouchers by LedgerBalanceService. Every
 * figure leaves here as a positive magnitude - income is a credit in the
 * books, but a principal reads "₹4,20,000 of ₹5,00,000 received".
 *
 * Variance is actual minus budget. For an expense a positive variance is
 * overspending (flagged "over budget"); for income a negative one is a
 * shortfall (flagged "short").
 */
class BudgetService
{
    public function __construct(private readonly LedgerBalanceService $balances) {}

    /**
     * The ledgers a budget is set for: active income and expense ledgers,
     * income first, by group then name.
     *
     * @return Collection<int, Ledger>
     */
    public function ledgers(): Collection
    {
        app(ChartOfAccountsService::class)->ensureInstalled();

        return Ledger::query()->active()->ofNature(AccountGroup::INCOME, AccountGroup::EXPENSE)
            ->with('group:id,name,nature')
            ->get()
            ->sortBy(fn (Ledger $l) => sprintf('%d|%s|%s', $l->group?->nature === AccountGroup::INCOME ? 0 : 1, $l->group?->name, $l->name))
            ->values();
    }

    /**
     * The budget as saved: ledger id => amount.
     *
     * @return array<int, string>
     */
    public function amounts(FinancialYear $year): array
    {
        return Budget::query()->where('financial_year_id', $year->id)->pluck('amount', 'ledger_id')
            ->map(fn ($v) => PostingService::amount($v))->all();
    }

    /**
     * Save the whole year's budget. A blank or zero amount removes that
     * ledger's line. Refused on a closed year.
     *
     * @param  array<int|string, string|int|float|null>  $amounts  ledger id => amount
     *
     * @throws DomainRefusal
     */
    public function save(FinancialYear $year, array $amounts, ?int $userId = null): int
    {
        if (! $year->isOpen()) {
            throw new DomainRefusal(__('The financial year :name is closed; its budget can no longer change.', ['name' => $year->name]));
        }

        $allowed = $this->ledgers()->pluck('id')->all();
        $clean = [];

        foreach ($amounts as $ledgerId => $value) {
            $value = trim((string) $value);
            if ($value === '') {
                $clean[(int) $ledgerId] = null;

                continue;
            }
            if (! in_array((int) $ledgerId, $allowed, true)) {
                throw DomainRefusal::forField("amounts.{$ledgerId}", __('A budget is set for income and expense ledgers only.'));
            }
            if (! is_numeric($value) || bccomp($value, '0', 2) < 0) {
                throw DomainRefusal::forField("amounts.{$ledgerId}", __('Type an amount in rupees, zero or more.'));
            }

            try {
                $amount = PostingService::amount($value);
            } catch (DomainRefusal) {
                throw DomainRefusal::forField("amounts.{$ledgerId}", __('Use at most two decimals (paise).'));
            }

            if (bccomp($amount, '9999999999.99', 2) > 0) {
                throw DomainRefusal::forField("amounts.{$ledgerId}", __('That amount is too large.'));
            }

            $clean[(int) $ledgerId] = bccomp($amount, '0', 2) === 0 ? null : $amount;
        }

        return DB::transaction(function () use ($year, $clean, $userId) {
            $written = 0;
            foreach ($clean as $ledgerId => $amount) {
                if ($amount === null) {
                    Budget::query()->where('financial_year_id', $year->id)->where('ledger_id', $ledgerId)->delete();

                    continue;
                }

                Budget::query()->updateOrCreate(
                    ['financial_year_id' => $year->id, 'ledger_id' => $ledgerId],
                    ['amount' => $amount, 'updated_by' => $userId ?? auth()->id()],
                );
                $written++;
            }

            return $written;
        });
    }

    /** The year before this one, if the books have it. */
    public function previousYear(FinancialYear $year): ?FinancialYear
    {
        return FinancialYear::query()
            ->whereDate('starts_on', CarbonImmutable::parse($year->starts_on)->subYear()->toDateString())
            ->first();
    }

    /**
     * Last year's actual for every budget ledger, as a positive magnitude -
     * the usual starting point for this year's budget.
     *
     * @return array<int, string>
     */
    public function lastYearActuals(FinancialYear $year): array
    {
        $previous = $this->previousYear($year);
        if ($previous === null) {
            return [];
        }

        return array_filter(
            $this->actuals($this->ledgers(), $previous->starts_on, $previous->ends_on),
            fn (string $v) => bccomp($v, '0', 2) > 0,
        );
    }

    /**
     * Last year's budget, as it was saved.
     *
     * @return array<int, string>
     */
    public function lastYearBudget(FinancialYear $year): array
    {
        $previous = $this->previousYear($year);

        return $previous ? $this->amounts($previous) : [];
    }

    /**
     * Budget against actual, ledger by ledger and group by group, for the
     * year up to $upTo (inclusive; null = the whole year).
     *
     * @return array{
     *     from: string, to: string,
     *     rows: list<array{ledger_id: int, name: string, nature: string, group: string, budget: string, actual: string, variance: string, percent: ?float, flag: ?string}>,
     *     groups: list<array{name: string, nature: string, budget: string, actual: string, variance: string, percent: ?float, flag: ?string}>,
     *     totals: array<string, array{budget: string, actual: string, variance: string, percent: ?float, flag: ?string}>
     * }
     */
    public function report(FinancialYear $year, ?string $upTo = null): array
    {
        $from = CarbonImmutable::parse($year->starts_on)->toDateString();
        $end = CarbonImmutable::parse($year->ends_on)->toDateString();
        $to = $upTo !== null && $upTo >= $from && $upTo <= $end ? $upTo : $end;

        $ledgers = $this->ledgers();
        $budget = $this->amounts($year);
        $actual = $this->actuals($ledgers, $from, $to);

        $rows = [];
        $groups = [];
        $totals = [];

        foreach ($ledgers as $ledger) {
            $b = $budget[$ledger->id] ?? '0.00';
            $a = $actual[$ledger->id] ?? '0.00';

            // A ledger with neither a budget nor a rupee against it is noise.
            if (bccomp($b, '0', 2) === 0 && bccomp($a, '0', 2) === 0) {
                continue;
            }

            $nature = (string) $ledger->group?->nature;
            $group = (string) $ledger->group?->name;
            $rows[] = ['ledger_id' => $ledger->id, 'name' => $ledger->name, 'nature' => $nature, 'group' => $group] + $this->compare($nature, $b, $a);

            $key = $nature.'|'.$group;
            $groups[$key] ??= ['name' => $group, 'nature' => $nature, 'budget' => '0.00', 'actual' => '0.00'];
            $groups[$key]['budget'] = bcadd($groups[$key]['budget'], $b, 2);
            $groups[$key]['actual'] = bcadd($groups[$key]['actual'], $a, 2);

            $totals[$nature] ??= ['budget' => '0.00', 'actual' => '0.00'];
            $totals[$nature]['budget'] = bcadd($totals[$nature]['budget'], $b, 2);
            $totals[$nature]['actual'] = bcadd($totals[$nature]['actual'], $a, 2);
        }

        $compared = [];
        foreach ($totals as $nature => $t) {
            $compared[$nature] = $this->compare($nature, $t['budget'], $t['actual']);
        }

        return [
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'groups' => array_values(array_map(fn ($g) => ['name' => $g['name'], 'nature' => $g['nature']] + $this->compare($g['nature'], $g['budget'], $g['actual']), $groups)),
            'totals' => $compared,
        ];
    }

    /**
     * @return array{budget: string, actual: string, variance: string, percent: ?float, flag: ?string}
     */
    private function compare(string $nature, string $budget, string $actual): array
    {
        $variance = bcsub($actual, $budget, 2);
        $percent = bccomp($budget, '0', 2) > 0 ? round((float) bcdiv(bcmul($actual, '100', 4), $budget, 4), 1) : null;

        $flag = match (true) {
            $nature === AccountGroup::EXPENSE && bccomp($variance, '0', 2) > 0 => 'over',
            $nature === AccountGroup::INCOME && bccomp($budget, '0', 2) > 0 && bccomp($variance, '0', 2) < 0 => 'short',
            default => null,
        };

        return ['budget' => $budget, 'actual' => $actual, 'variance' => $variance, 'percent' => $percent, 'flag' => $flag];
    }

    /**
     * Each ledger's movement in the range as a positive figure for its
     * nature: income is credit minus debit, expense debit minus credit.
     *
     * @param  Collection<int, Ledger>  $ledgers
     * @return array<int, string>
     */
    private function actuals(Collection $ledgers, mixed $from, mixed $to): array
    {
        if ($ledgers->isEmpty()) {
            return [];
        }

        // A closed year's closing journal empties every income and expense
        // ledger on 31 March; the actuals are what happened before it.
        $moves = app(AccountReportService::class)->withoutClosing(
            $this->balances->movements($ledgers->pluck('id')->all(), $from, $to),
            CarbonImmutable::parse($from)->toDateString(),
            CarbonImmutable::parse($to)->toDateString(),
        );
        $out = [];

        foreach ($ledgers as $ledger) {
            $net = $moves[$ledger->id]['net'] ?? '0.00';
            $out[$ledger->id] = $ledger->group?->nature === AccountGroup::INCOME ? bcmul($net, '-1', 2) : bcadd($net, '0', 2);
        }

        return $out;
    }
}
