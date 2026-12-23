<?php

// Accounts: vouchers, day book and the accounts dashboard (owned by the UI agent).

use App\Http\Controllers\Accounts\DayBookExportController;
use App\Http\Controllers\Accounts\VoucherPrintController;
use App\Http\Middleware\EnsureAnyAbility;
use App\Livewire\Accounts\Dashboard as AccountsDashboard;
use App\Livewire\Accounts\DayBook;
use App\Livewire\Accounts\VoucherEntry;
use App\Models\Accounts\Voucher;
use App\Support\Access\AccountsAbilities;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/accounts', AccountsDashboard::class)
    ->middleware('can:accounts.dashboard')->name('accounts.dashboard');

Route::get('/accounts/day-book', DayBook::class)
    ->middleware('can:accounts.daybook')->name('accounts.daybook');
Route::get('/accounts/day-book/export/{format}', DayBookExportController::class)
    ->middleware('can:accounts.daybook')
    ->whereIn('format', ['xlsx', 'pdf'])
    ->name('accounts.daybook.export');

// The old Income / Expense / Transfer / Journal desk (M10-05) is gone from
// the menu (Tally plan section 8 q9): its address now opens the voucher
// screen on the matching type, so old bookmarks and links keep working.
Route::get('/accounts/entry', fn (Request $request) => redirect()->route('accounts.voucher', array_filter([
    'type' => match ($request->query('kind')) {
        'income' => Voucher::RECEIPT,
        'expense' => Voucher::PAYMENT,
        'transfer' => Voucher::CONTRA,
        'journal' => Voucher::JOURNAL,
        default => null,
    },
])))->middleware('can:accounts.entry')->name('accounts.entry');

// Voucher entry, Tally's way (M10-66): Payment / Receipt / Contra need
// accounts.entry, the other types and Alter accounts.journal - the
// component checks each type; every role with journal has entry too.
Route::get('/accounts/voucher', VoucherEntry::class)
    // Any voucher type's page; the screen opens only the types ticked.
    ->middleware(EnsureAnyAbility::class.':'.implode(',', AccountsAbilities::VOUCHERS))->name('accounts.voucher');

Route::get('/accounts/vouchers/{voucher}/print', [VoucherPrintController::class, 'show'])
    ->middleware('can:accounts.view')->name('accounts.voucher.print');
