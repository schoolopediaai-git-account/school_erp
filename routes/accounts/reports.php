<?php

// Accounts: reports - trial balance, receipts and payments, income and expenditure, balance sheet (owned by the reports agent).

use App\Http\Controllers\Accounts\AccountReportExportController;
use App\Http\Controllers\Accounts\ConsolidatedReportExportController;
use App\Http\Middleware\EnsureAnyAbility;
use App\Livewire\Accounts\Consolidated;
use App\Livewire\Accounts\Reports;
use App\Support\Access\AccountsAbilities;
use Illuminate\Support\Facades\Route;

Route::get('/accounts/reports', Reports::class)->middleware(EnsureAnyAbility::class.':'.implode(',', array_unique(AccountsAbilities::REPORTS)))->name('accounts.reports');
Route::get('/accounts/reports/export/{format}', AccountReportExportController::class)
    ->middleware('can:accounts.reports')
    ->whereIn('format', ['xlsx', 'pdf'])
    ->name('accounts.reports.export');

// Consolidated (M10-101, multi-company plan §6): several companies side by side, read only.
Route::get('/accounts/consolidated', Consolidated::class)->middleware('can:accounts.report.consolidated')->name('accounts.consolidated');
Route::get('/accounts/consolidated/export/{format}', ConsolidatedReportExportController::class)
    ->middleware('can:accounts.report.consolidated')
    ->whereIn('format', ['xlsx', 'pdf'])
    ->name('accounts.consolidated.export');
