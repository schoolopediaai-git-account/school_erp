<?php

namespace App\Services\Accounts;

use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the day book and the accounts dashboard read (M10-05, M10-35).
 *
 * Read-only: every figure comes from the voucher lines through
 * LedgerBalanceService, so a balance shown here is the same one every report
 * shows. Nothing is stored or cached.
 */
class DayBookService
{
    public function __construct(
        private readonly LedgerBalanceService $balances,
        private readonly ChartOfAccountsService $chart,
    ) {}

    /**
     * The vouchers of a date range, newest first, with the filters the day
     * book offers. Every status is listed - a cancelled voucher stays in the
     * book, marked, and so does its reversal.
     *
     * @param  array{from?: ?string, to?: ?string, type?: ?string, ledger?: ?int, status?: ?string, by?: ?int}  $filters
     * @return Builder<Voucher>
     */
    public function vouchers(array $filters): Builder
    {
        $from = $this->date($filters['from'] ?? null) ?? CarbonImmutable::today();
        $to = $this->date($filters['to'] ?? null) ?? $from;

        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }

        return Voucher::query()
            ->with('creator:id,name')
            ->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()])
            ->when(in_array($filters['type'] ?? null, Voucher::TYPES, true), fn (Builder $q) => $q->where('type', $filters['type']))
            ->when(in_array($filters['status'] ?? null, [Voucher::POSTED, Voucher::PENDING, Voucher::REJECTED, Voucher::CANCELLED], true), fn (Builder $q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['by']), fn (Builder $q) => $q->where('created_by', (int) $filters['by']))
            ->when(! empty($filters['ledger']), fn (Builder $q) => $q->whereHas('lines', fn (Builder $l) => $l->where('ledger_id', (int) $filters['ledger'])))
            ->search($filters['search'] ?? null)
            ->orderByDesc('voucher_date')
            ->orderByDesc('id');
    }

    /**
     * The people who have entered vouchers, for the "entered by" filter.
     *
     * @return Collection<int, string> id => name
     */
    public function enteredBy(): Collection
    {
        $ids = Voucher::query()->whereNotNull('created_by')->distinct()->pluck('created_by');

        return User::query()->whereIn('id', $ids)->orderBy('name')->pluck('name', 'id');
    }

    /**
     * The dashboard's figures.
     *
     * @return array{money: list<array{ledger: Ledger, balance: string}>, income: string, expense: string, pending: int, recent: Collection<int, Voucher>, month: string}
     */
    public function summary(?CarbonImmutable $today = null): array
    {
        $this->chart->ensureInstalled();

        $today ??= CarbonImmutable::today();
        $monthStart = $today->startOfMonth();

        $moneyLedgers = Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->orderBy('kind')->orderBy('name')->get();
        $balances = $this->balances->balances($moneyLedgers->modelKeys(), $today);

        $incomeIds = Ledger::query()->ofNature('income')->pluck('id')->all();
        $expenseIds = Ledger::query()->ofNature('expense')->pluck('id')->all();

        $income = '0.00';
        foreach ($incomeIds === [] ? [] : $this->balances->movements($incomeIds, $monthStart, $today) as $m) {
            // Income is a credit: its net comes out negative.
            $income = bcsub($income, $m['net'], 2);
        }

        $expense = '0.00';
        foreach ($expenseIds === [] ? [] : $this->balances->movements($expenseIds, $monthStart, $today) as $m) {
            $expense = bcadd($expense, $m['net'], 2);
        }

        return [
            'money' => $moneyLedgers->map(fn (Ledger $l) => ['ledger' => $l, 'balance' => $balances[$l->id] ?? '0.00'])->all(),
            'income' => $income,
            'expense' => $expense,
            'pending' => Voucher::query()->where('status', Voucher::PENDING)->count(),
            'recent' => Voucher::query()->with('creator:id,name')->orderByDesc('id')->limit(10)->get(),
            'month' => $monthStart->format('F Y'),
        ];
    }

    private function date(?string $value): ?CarbonImmutable
    {
        if ($value === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)?->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
