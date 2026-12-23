<?php

namespace App\Http\Resources\Accounts;

use App\Services\Accounts\LedgerBalanceService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AccountSummaryService::summary() on the wire (M10-08). Balances are
 * debit positive two-decimal strings with their side beside them, as the
 * books write them.
 */
class AccountSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $s */
        $s = $this->resource;

        return [
            'as_of' => $s['as_of'],
            'money' => [
                'cash' => $s['cash_total'],
                'bank' => $s['bank_total'],
                'ledgers' => array_map(fn (array $row) => [
                    'id' => $row['ledger']->id,
                    'name' => $row['ledger']->name,
                    'kind' => $row['ledger']->kind,
                    'balance' => $row['balance'],
                    'side' => LedgerBalanceService::side($row['balance']),
                ], $s['money']),
            ],
            'this_month' => [
                'label' => $s['month'],
                'income' => $s['income'],
                'expense' => $s['expense'],
                'surplus' => $s['surplus'],
            ],
            'pending_approvals' => $s['pending'],
            'vendors' => [
                'payable' => $s['vendors']['payable'],
                'open_bills' => $s['vendors']['bills'],
                'advances' => $s['vendors']['advances'],
                'owed_to' => $s['vendors']['count'],
            ],
        ];
    }
}
