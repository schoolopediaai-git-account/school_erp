<?php

namespace App\Services\Accounts;

use App\Models\Accounts\Ledger;
use Carbon\CarbonImmutable;

/**
 * The accounts at a glance, for the principal's and the accountant's app
 * (M10-08): money in hand and in the bank today, this month's income against
 * its expense, vouchers waiting for approval and what the school owes its
 * vendors.
 *
 * Composition only. The money and the month come from DayBookService (the
 * accounts dashboard's own figures), the vendors from VendorService - so the
 * app and the dashboard can never show two different balances.
 */
class AccountSummaryService
{
    public function __construct(
        private readonly DayBookService $dayBook,
        private readonly VendorService $vendors,
    ) {}

    /**
     * @return array{as_of: string, month: string, money: list<array{ledger: Ledger, balance: string}>, cash_total: string, bank_total: string, income: string, expense: string, surplus: string, pending: int, vendors: array{payable: string, bills: string, advances: string, count: int}}
     */
    public function summary(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $day = $this->dayBook->summary($today);

        $cash = '0.00';
        $bank = '0.00';
        foreach ($day['money'] as $row) {
            if ($row['ledger']->kind === Ledger::CASH) {
                $cash = bcadd($cash, $row['balance'], 2);
            } else {
                $bank = bcadd($bank, $row['balance'], 2);
            }
        }

        return [
            'as_of' => $today->toDateString(),
            'month' => $day['month'],
            'money' => $day['money'],
            'cash_total' => $cash,
            'bank_total' => $bank,
            'income' => $day['income'],
            'expense' => $day['expense'],
            'surplus' => bcsub($day['income'], $day['expense'], 2),
            'pending' => $day['pending'],
            'vendors' => $this->payable(),
        ];
    }

    /**
     * What is owed to vendors on open items: bills left to pay, advances paid
     * ahead, and the net - from VendorService::summaries(), as the vendors
     * list shows it.
     *
     * @return array{payable: string, bills: string, advances: string, count: int}
     */
    public function payable(): array
    {
        $ids = $this->vendors->vendors()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $bills = '0.00';
        $advances = '0.00';
        $owing = 0;

        foreach ($this->vendors->summaries($ids) as $row) {
            $bills = bcadd($bills, $row['bills'], 2);
            $advances = bcadd($advances, $row['advances'], 2);
            if (bccomp($row['bills'], '0', 2) > 0) {
                $owing++;
            }
        }

        return ['payable' => bcsub($bills, $advances, 2), 'bills' => $bills, 'advances' => $advances, 'count' => $owing];
    }
}
