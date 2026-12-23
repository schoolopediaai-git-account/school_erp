<?php

use Illuminate\Support\Facades\Route;

/*
| The accounts module's screens (M10). Required from routes/web.php inside
| the authenticated group, so everything here already needs a signed-in user;
| each route still names its own ability with `can:`.
|
| One file per owner, so parallel work never touches the same file:
|   accounts/entries.php   vouchers, day book, ledgers, dashboard (UI)
|   accounts/reports.php   account reports
|   accounts/vendors.php   vendors, bills, payments
|   accounts/settings.php  accounts settings (UI)
|   accounts/yearend.php   year-end checklist and close
|   accounts/bank.php      cash closing, cheques, bank reconciliation
|   accounts/extras.php    budgets, fixed assets, donations, recurring expenses
|   accounts/analysis.php  charts
|   accounts/gateway.php   the Gateway of Accounts (the accountant's first page)
|   accounts/companies.php Setup › Companies (multi-company)
|
| Route names start with "accounts." (see Support\Navigation\Menu).
*/

// accounts.company: every page here reads the books of the company the user
// has open (AccountsContext::followUser), not the default company.
Route::middleware('accounts.company')->group(function () {
    foreach (['entries', 'reports', 'vendors', 'settings', 'yearend', 'bank', 'extras', 'analysis', 'gateway', 'companies'] as $part) {
        $file = __DIR__.'/accounts/'.$part.'.php';

        if (is_file($file)) {
            require $file;
        }
    }
});
