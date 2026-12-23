<?php

// Accounts: the chart of accounts (ledgers), opening balances, and settings -
// basis, limits, payment mode ledgers, month locks (owned by the UI agent).

use App\Livewire\Accounts\AccountSettings;
use App\Livewire\Accounts\Ledgers;
use App\Livewire\Accounts\OpeningBalances;
use Illuminate\Support\Facades\Route;

Route::get('/accounts/ledgers', Ledgers::class)->middleware('can:accounts.ledgers')->name('accounts.ledgers');
Route::get('/accounts/opening-balances', OpeningBalances::class)->middleware('can:accounts.opening-balances')->name('accounts.opening-balances');
Route::get('/accounts/settings', AccountSettings::class)->middleware('can:accounts.settings')->name('accounts.settings');
