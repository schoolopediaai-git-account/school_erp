<?php

namespace App\Services\Accounts;

use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use Carbon\CarbonImmutable;

/**
 * What the Gateway of Accounts shows beside its menu (Tally plan section
 * 4.1, M10-65): the financial year, the current period, Cash-in-Hand and
 * each bank with its balance in Tally's form ("12,500.00 Dr"), what is owed
 * to Sundry Creditors, today's vouchers and those waiting for approval.
 *
 * Composition only. Balances, pending approvals and the vendors come from
 * AccountSummaryService - the accounts dashboard's and the app's own figures -
 * so the Gateway never shows a third version of a balance.
 */
class GatewayService
{
    public function __construct(
        private readonly AccountSummaryService $summary,
        private readonly FinancialYearService $years,
    ) {}

    /**
     * @return array{
     *     year: array{name: string, starts_on: string, ends_on: string, closed: bool},
     *     period: array{from: string, to: string},
     *     today: string,
     *     month_locked: bool,
     *     cash: list<array{id: int, name: string, balance: string}>,
     *     bank: list<array{id: int, name: string, balance: string}>,
     *     cash_total: string,
     *     bank_total: string,
     *     creditors: string,
     *     creditors_count: int,
     *     vouchers_today: int,
     *     pending: int,
     * }
     */
    public function overview(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $year = $this->years->forDate($today);
        $summary = $this->summary->summary($today);

        $rows = ['cash' => [], 'bank' => []];
        foreach ($summary['money'] as $row) {
            /** @var Ledger $ledger */
            $ledger = $row['ledger'];
            $rows[$ledger->kind === Ledger::CASH ? 'cash' : 'bank'][] = [
                'id' => (int) $ledger->id,
                'name' => (string) $ledger->name,
                'balance' => VoucherEntryService::drCr($row['balance']),
            ];
        }

        return [
            'year' => [
                'name' => (string) $year->name,
                'starts_on' => $year->starts_on->toDateString(),
                'ends_on' => $year->ends_on->toDateString(),
                'closed' => $year->status === FinancialYear::CLOSED,
            ],
            // Tally's "Current Period": the year's first day to today.
            'period' => ['from' => $year->starts_on->toDateString(), 'to' => $today->toDateString()],
            'today' => $today->toDateString(),
            'month_locked' => $this->years->isMonthLocked($today),
            'cash' => $rows['cash'],
            'bank' => $rows['bank'],
            'cash_total' => VoucherEntryService::drCr($summary['cash_total']),
            'bank_total' => VoucherEntryService::drCr($summary['bank_total']),
            // A creditor's balance is a credit: what the school owes reads "Cr",
            // more paid ahead than billed reads "Dr".
            'creditors' => VoucherEntryService::drCr(bcmul($summary['vendors']['payable'], '-1', 2)),
            'creditors_count' => $summary['vendors']['count'],
            'vouchers_today' => Voucher::query()
                ->where('voucher_date', $today->toDateString())
                ->where('status', Voucher::POSTED)
                ->count(),
            'pending' => $summary['pending'],
        ];
    }
}
