<?php

// Accounts: Setup › Companies - the companies that keep separate books, and
// the school's multi-company settings (multi-company plan §6). Admin and
// principal only.

use App\Livewire\Accounts\Companies;
use Illuminate\Support\Facades\Route;

Route::get('/accounts/companies', Companies::class)
    ->middleware('can:accounts.companies')->name('accounts.companies');
