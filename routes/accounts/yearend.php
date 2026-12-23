<?php

// Accounts: the year-end checklist, Close year and Reopen (M10-34). Seeing
// where a year stands needs accounts.view; closing and reopening need
// accounts.lock, checked on the component's actions.

use App\Livewire\Accounts\YearEnd;
use Illuminate\Support\Facades\Route;

Route::get('/accounts/year-end', YearEnd::class)->middleware('can:accounts.yearend')->name('accounts.yearend');
