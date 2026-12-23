<?php

namespace App\Support\Access;

use App\Models\Accounts\Voucher;

/**
 * Accounts, one tick per page (owner, 2026-12-12): every entry of the Accounts
 * menu - each voucher type, each master, each report, each banking tab and
 * each setup page - is its own page on Settings -> Permissions, with its own
 * Add, Edit and Delete where the page changes something.
 *
 * The broad abilities the module had before (accounts.view, .entry, .journal,
 * .reports, .bank) are no longer ticked. A person holds one of them while
 * they hold any page it covered (derive()), so a check that only asks "may
 * this person enter vouchers at all" keeps working; every page and button
 * asks for its own tick.
 *
 * LEGACY is how the old ticks were turned into the new ones when the school
 * updated (2026_12_12_280000_split_accounts_permissions): nobody's access
 * changed.
 */
class AccountsAbilities
{
    public const GATEWAY = 'accounts.gateway';

    public const DASHBOARD = 'accounts.dashboard';

    public const DAYBOOK = 'accounts.daybook';

    public const LEDGERS = 'accounts.ledgers';

    public const VENDORS = 'accounts.vendors';

    public const BANK_ACCOUNTS = 'accounts.bank-accounts';

    public const OPENING_BALANCES = 'accounts.opening-balances';

    public const OPENING_BILLS = 'accounts.opening-bills';

    public const ASSETS = 'accounts.assets';

    public const BUDGETS = 'accounts.budgets';

    public const SUPPLIER_BILL = 'accounts.supplier-bill';

    public const DONATIONS = 'accounts.donations';

    public const RECURRING = 'accounts.recurring';

    public const ANALYSIS = 'accounts.analysis';

    public const SETTINGS = 'accounts.settings';

    public const YEAREND = 'accounts.yearend';

    public const COMPANIES = 'accounts.companies';

    /** Voucher type => its page. */
    public const VOUCHERS = [
        Voucher::PAYMENT => 'accounts.voucher.payment',
        Voucher::RECEIPT => 'accounts.voucher.receipt',
        Voucher::CONTRA => 'accounts.voucher.contra',
        Voucher::JOURNAL => 'accounts.voucher.journal',
        Voucher::SALES => 'accounts.voucher.sales',
        Voucher::PURCHASE => 'accounts.voucher.purchase',
        Voucher::DEBIT_NOTE => 'accounts.voucher.debit-note',
        Voucher::CREDIT_NOTE => 'accounts.voucher.credit-note',
    ];

    /** The three types the cashier enters; the rest were "Post journal entries". */
    private const CASH_TYPES = [Voucher::PAYMENT, Voucher::RECEIPT, Voucher::CONTRA];

    /**
     * Report key (AccountReportService::REPORTS) => its page. Group Vouchers
     * is reached from Group Summary and rides on it.
     */
    public const REPORTS = [
        'balance' => 'accounts.report.balance',
        'income' => 'accounts.report.income',
        'trial' => 'accounts.report.trial',
        'group' => 'accounts.report.group',
        'group-vouchers' => 'accounts.report.group',
        'cash' => 'accounts.report.cash',
        'bank' => 'accounts.report.bank',
        'ledger' => 'accounts.report.ledger',
        'columnar' => 'accounts.report.columnar',
        'receipts' => 'accounts.report.receipts',
        'payables' => 'accounts.report.payables',
        'receivables' => 'accounts.report.receivables',
        'cashflow' => 'accounts.report.cashflow',
        'fundsflow' => 'accounts.report.fundsflow',
        'ratios' => 'accounts.report.ratios',
        'monthly' => 'accounts.report.monthly',
        'expense' => 'accounts.report.expense',
    ];

    public const BUDGET_ACTUAL = 'accounts.report.budget-actual';

    public const CONSOLIDATED = 'accounts.report.consolidated';

    /** Reports a drill-down lands on: open to anybody who may read a report. */
    public const DRILL_REPORTS = ['ledger', 'group', 'group-vouchers'];

    /** Banking tab (Bank::TABS) => its page. */
    public const BANK_TABS = [
        'closing' => 'accounts.bank.cash-closing',
        'petty' => 'accounts.bank.petty',
        'cheques' => 'accounts.bank.cheques',
        'reconcile' => 'accounts.bank.reconcile',
    ];

    /** The abilities nobody ticks any more: held while any page they covered is (derive()). */
    public const DERIVED = ['accounts.view', 'accounts.entry', 'accounts.journal', 'accounts.reports', 'accounts.bank'];

    public static function voucher(string $type): string
    {
        return self::VOUCHERS[$type] ?? self::VOUCHERS[Voucher::JOURNAL];
    }

    /** The voucher type's Add, Edit or Delete. */
    public static function voucherAction(string $type, string $action): string
    {
        return PageActions::ability(self::voucher($type), $action);
    }

    public static function report(string $key): ?string
    {
        return self::REPORTS[$key] ?? null;
    }

    public static function bankTab(string $tab): ?string
    {
        return self::BANK_TABS[$tab] ?? null;
    }

    /** @return list<string> every report page */
    public static function reportPages(): array
    {
        return array_values(array_unique([...array_values(self::REPORTS), self::BUDGET_ACTUAL, self::CONSOLIDATED]));
    }

    /** @return list<string> every accounts page, in no particular order */
    public static function pages(): array
    {
        return array_values(array_unique([
            self::GATEWAY, self::DASHBOARD, self::DAYBOOK,
            ...array_values(self::VOUCHERS),
            self::SUPPLIER_BILL, self::DONATIONS, self::RECURRING,
            self::LEDGERS, self::VENDORS, self::BANK_ACCOUNTS, self::OPENING_BALANCES, self::OPENING_BILLS, self::ASSETS, self::BUDGETS,
            ...self::reportPages(),
            self::ANALYSIS,
            ...array_values(self::BANK_TABS),
            self::SETTINGS, self::YEAREND, self::COMPANIES,
        ]));
    }

    /** @return array<string, list<string>> derived ability => the pages that give it */
    public static function covers(): array
    {
        $cash = array_map(fn (string $t) => self::VOUCHERS[$t], self::CASH_TYPES);
        $journal = array_values(array_diff(array_values(self::VOUCHERS), $cash));

        return [
            'accounts.view' => self::pages(),
            'accounts.entry' => [...$cash, self::DONATIONS, self::RECURRING],
            'accounts.journal' => [...$journal, self::OPENING_BALANCES, self::OPENING_BILLS],
            'accounts.reports' => self::reportPages(),
            'accounts.bank' => array_values(self::BANK_TABS),
        ];
    }

    /**
     * The held abilities, with each derived one added while any page it
     * covers is held.
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    public static function derive(array $abilities): array
    {
        $held = array_flip($abilities);

        foreach (self::covers() as $derived => $pages) {
            if (isset($held[$derived])) {
                continue;
            }

            foreach ($pages as $page) {
                if (isset($held[$page])) {
                    $abilities[] = $derived;
                    break;
                }
            }
        }

        return $abilities;
    }

    /**
     * Old tick => the new ticks it became, actions included - what the
     * school's roles and people were given on the update, and what the
     * shipped defaults are written in.
     *
     * @return array<string, list<string>>
     */
    public static function legacy(): array
    {
        $all = fn (string $page) => [$page, ...PageActions::forPages([$page])];
        $add = fn (string $page) => [$page, PageActions::ability($page, PageActions::ADD)];

        $cash = array_map(fn (string $t) => self::VOUCHERS[$t], self::CASH_TYPES);
        $journal = array_values(array_diff(array_values(self::VOUCHERS), $cash));

        return [
            // Every page that was on accounts.view, read only.
            'accounts.view' => [self::GATEWAY, self::DASHBOARD, self::DAYBOOK, self::LEDGERS, self::BANK_ACCOUNTS, self::ASSETS, self::YEAREND],
            // Payment, Receipt and Contra could be entered; altering and
            // cancelling were "Post journal entries".
            'accounts.entry' => [
                ...array_merge(...array_map($add, $cash)),
                ...$add(self::DONATIONS),
                ...$all(self::RECURRING),
            ],
            'accounts.journal' => [
                ...array_merge(...array_map($all, $journal)),
                ...array_map(fn (string $p) => PageActions::ability($p, PageActions::EDIT), $cash),
                ...array_map(fn (string $p) => PageActions::ability($p, PageActions::DELETE), $cash),
                ...$all(self::OPENING_BALANCES),
                ...$all(self::OPENING_BILLS),
                // Depreciation and the asset register's changes.
                ...PageActions::forPages([self::ASSETS]),
            ],
            'accounts.reports' => self::reportPages(),
            'accounts.bank' => array_merge(...array_map($all, array_values(self::BANK_TABS))),
            'accounts.vendors' => [...$all(self::VENDORS), ...$add(self::SUPPLIER_BILL)],
            // Ledgers, bank accounts and budgets were changed with Settings.
            'accounts.settings' => [
                ...$all(self::SETTINGS),
                ...$all(self::LEDGERS),
                ...PageActions::forPages([self::BANK_ACCOUNTS]),
                ...$all(self::BUDGETS),
            ],
            'accounts.companies' => $all(self::COMPANIES),
        ];
    }

    /**
     * Stored ticks with any old broad one (DERIVED) still among them read as
     * the ticks it became - for files uploaded before the update SQL ran.
     * Permissions never saves those ticks again, so this only bridges.
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    public static function upgrade(array $abilities): array
    {
        $old = array_intersect($abilities, self::DERIVED);

        return $old === [] ? $abilities : array_values(array_unique([...$abilities, ...self::expand(array_values($old))]));
    }

    /**
     * A person's own ticks (ability => given), the same way.
     *
     * @param  array<string, bool>  $overrides
     * @return array<string, bool>
     */
    public static function upgradeOverrides(array $overrides): array
    {
        $legacy = self::legacy();

        foreach (self::DERIVED as $old) {
            if (! array_key_exists($old, $overrides)) {
                continue;
            }

            foreach ($legacy[$old] ?? [] as $new) {
                $overrides[$new] ??= $overrides[$old];
            }
        }

        return $overrides;
    }

    /**
     * The new ticks for a list written in the old ones (the shipped defaults).
     *
     * @param  list<string>  $old
     * @return list<string>
     */
    public static function expand(array $old): array
    {
        $legacy = self::legacy();

        return array_values(array_unique(array_merge(...array_map(fn (string $a) => $legacy[$a] ?? [$a], $old))));
    }
}
