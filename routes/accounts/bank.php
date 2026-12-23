<?php

// Accounts: cash closing, petty cash, cheque register and bank reconciliation (owned by the bank agent).

use App\Http\Middleware\EnsureAnyAbility;
use App\Livewire\Accounts\Bank;
use App\Livewire\Accounts\BankAccounts;
use App\Support\Access\AccountsAbilities;
use Illuminate\Support\Facades\Route;

Route::get('/accounts/bank', Bank::class)->middleware(EnsureAnyAbility::class.':'.implode(',', AccountsAbilities::BANK_TABS))->name('accounts.bank');

// Bank accounts: each account and its balance, and adding one (owner, 2026-10-11).
Route::get('/accounts/bank-accounts', BankAccounts::class)->middleware('can:accounts.bank-accounts')->name('accounts.bank-accounts');
