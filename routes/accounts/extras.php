<?php

// Accounts: budgets, fixed assets, donations, monthly expenses (M10-27, -28, -32, -33).

use App\Http\Controllers\Accounts\DonationReceiptController;
use App\Http\Middleware\EnsureAnyAbility;
use App\Livewire\Accounts\Budgets;
use App\Livewire\Accounts\Donations;
use App\Livewire\Accounts\FixedAssets;
use App\Livewire\Accounts\RecurringExpenses;
use App\Support\Access\AccountsAbilities;
use Illuminate\Support\Facades\Route;

Route::get('/accounts/budgets', Budgets::class)->middleware(EnsureAnyAbility::class.':'.AccountsAbilities::BUDGETS.','.AccountsAbilities::BUDGET_ACTUAL)->name('accounts.budgets');
Route::get('/accounts/fixed-assets', FixedAssets::class)->middleware('can:accounts.assets')->name('accounts.assets');
Route::get('/accounts/donations', Donations::class)->middleware('can:accounts.donations')->name('accounts.donations');
Route::get('/accounts/donations/{donation}/receipt', [DonationReceiptController::class, 'show'])->middleware('can:accounts.donations')->name('accounts.donations.receipt');
Route::get('/accounts/recurring', RecurringExpenses::class)->middleware('can:accounts.recurring')->name('accounts.recurring');
