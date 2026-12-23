<?php

// Accounts: the Gateway of Accounts, the accountant's first page (Tally plan
// section 4.1, M10-65).

use App\Livewire\Accounts\Gateway;
use Illuminate\Support\Facades\Route;

Route::get('/accounts/gateway', Gateway::class)
    ->middleware('can:accounts.gateway')->name('accounts.gateway');
