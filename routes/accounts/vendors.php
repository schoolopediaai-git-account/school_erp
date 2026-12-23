<?php

// Accounts: vendors, vendor bills and payments (owned by the vendors agent).

use App\Livewire\Accounts\OpeningBills;
use App\Livewire\Accounts\SupplierBill;
use App\Livewire\Accounts\Vendors;
use Illuminate\Support\Facades\Route;

Route::get('/accounts/vendors', Vendors::class)->middleware('can:accounts.vendors')->name('accounts.vendors');

// A shop's unpaid bill in three easy steps, for somebody who does not keep accounts.
Route::get('/accounts/supplier-bill', SupplierBill::class)->middleware('can:accounts.supplier-bill')->name('accounts.supplier-bill');

// Go-live opening bills (M10-41): a vendor's opening balance, bill by bill.
Route::get('/accounts/opening-bills', OpeningBills::class)->middleware('can:accounts.opening-bills')->name('accounts.opening-bills');
