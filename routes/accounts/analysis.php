<?php

// Accounts: analysis - KPI tiles and charts (M10-52), owned by the analysis agent.

use App\Livewire\Accounts\Analysis;
use Illuminate\Support\Facades\Route;

Route::get('/accounts/analysis', Analysis::class)->middleware('can:accounts.analysis')->name('accounts.analysis');
