<?php

namespace App\Livewire\Accounts;

use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\GatewayService;
use App\Support\Access\AccountsAbilities;
use App\Support\Content\Words;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The Gateway of Accounts (Tally plan section 4.1, M10-65): the accountant's
 * first page, laid out like Tally's Gateway.
 *
 * On the left a menu worked from the keyboard - up and down arrows, Enter,
 * or the item's highlighted letter (V Vouchers, D Day Book, B Balance Sheet
 * ...), the way an accountant who knows Tally already works. On the right
 * the financial year, the current period, Cash-in-Hand and each bank in
 * Dr / Cr, today's vouchers and what waits for approval.
 *
 * The component holds nothing but the menu: the figures come from
 * GatewayService.
 */
class Gateway extends Component
{
    use UsesAccountsCompany;

    /**
     * The menu, Tally's order: masters, transactions, reports. Each item has
     * its letter (the key that opens it, shown highlighted in the label), the
     * page behind it and the ability that page needs - an item somebody may
     * not open is left out, so a key never leads to a 403.
     *
     * @var array<string, list<array{key: string, label: string, route: string, params?: array<string, string>, ability: string}>>
     */
    #[Words]
    private const MENU = [
        'Masters' => [
            ['key' => 'H', 'label' => 'Chart of Accounts', 'route' => 'accounts.ledgers', 'ability' => 'accounts.ledgers'],
        ],
        'Transactions' => [
            ['key' => 'V', 'label' => 'Vouchers', 'route' => 'accounts.voucher', 'ability' => AccountsAbilities::VOUCHERS],
            ['key' => 'D', 'label' => 'Day Book', 'route' => 'accounts.daybook', 'ability' => 'accounts.daybook'],
        ],
        'Reports' => [
            ['key' => 'B', 'label' => 'Balance Sheet', 'route' => 'accounts.reports', 'params' => ['report' => 'balance'], 'ability' => 'accounts.report.balance'],
            ['key' => 'I', 'label' => 'Income & Expenditure', 'route' => 'accounts.reports', 'params' => ['report' => 'income'], 'ability' => 'accounts.report.income'],
            ['key' => 'T', 'label' => 'Trial Balance', 'route' => 'accounts.reports', 'params' => ['report' => 'trial'], 'ability' => 'accounts.report.trial'],
            ['key' => 'L', 'label' => 'Ledger', 'route' => 'accounts.reports', 'params' => ['report' => 'ledger'], 'ability' => 'accounts.report.ledger'],
            ['key' => 'G', 'label' => 'Group Summary', 'route' => 'accounts.reports', 'params' => ['report' => 'group'], 'ability' => 'accounts.report.group'],
            ['key' => 'O', 'label' => 'Outstandings', 'route' => 'accounts.reports', 'params' => ['report' => 'payables'], 'ability' => 'accounts.report.payables'],
            ['key' => 'R', 'label' => 'Bank Reconciliation', 'route' => 'accounts.bank', 'params' => ['tab' => 'reconcile'], 'ability' => 'accounts.bank.reconcile'],
        ],
    ];

    public function mount(): void
    {
        abort_unless(Gate::allows('accounts.gateway'), 403);
    }

    /**
     * The menu this person may open, each item with its address and the
     * label split round its letter: [before, letter, after].
     *
     * @return array<string, list<array{key: string, label: string, parts: array{0: string, 1: string, 2: string}, href: string}>>
     */
    public function menu(): array
    {
        $menu = [];

        foreach (self::MENU as $heading => $items) {
            foreach ($items as $item) {
                if (! Gate::any(array_values((array) $item['ability']))) {
                    continue;
                }

                $label = __($item['label']);
                // The letter as it falls in the (translated) label; a label
                // without it shows the letter apart, as Tally does.
                $at = mb_stripos($label, $item['key']);
                $parts = $at === false
                    ? ['', '', $label]
                    : [mb_substr($label, 0, $at), mb_substr($label, $at, 1), mb_substr($label, $at + 1)];

                $menu[__($heading)][] = [
                    'key' => $item['key'],
                    'label' => $label,
                    'parts' => $parts,
                    'href' => route($item['route'], $item['params'] ?? []),
                ];
            }
        }

        return $menu;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.accounts.gateway', [
            'menu' => $this->menu(),
            'overview' => app(GatewayService::class)->overview(CarbonImmutable::parse(app(AccountsSessionWindow::class)->defaultDate())),
            'canReports' => Gate::allows('accounts.reports'),
        ]);
    }
}
