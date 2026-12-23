<?php

use App\Http\Controllers\Api\V1\FeeReliefController;
use Illuminate\Support\Facades\Route;

/*
| Waive off and concession requests above the counter limit, decided on the
| app. Loaded inside the auth:sanctum group of routes/api.php.
|
| fees.relief.approve (director-app-contract.md 3): the principal by default,
| the director, anybody the school ticks; super admin always. The same
| FeeReliefApprovalService as Student fees -> Waive off approvals.
*/

Route::middleware('ability:fees.relief.approve')->group(function () {
    Route::get('/fees/relief-requests', [FeeReliefController::class, 'index'])->name('api.fees.relief-requests');
    Route::post('/fees/relief-requests/{feeReliefRequest}/approve', [FeeReliefController::class, 'approve'])
        ->whereNumber('feeReliefRequest')->name('api.fees.relief-requests.approve');
    Route::post('/fees/relief-requests/{feeReliefRequest}/refuse', [FeeReliefController::class, 'refuse'])
        ->whereNumber('feeReliefRequest')->name('api.fees.relief-requests.refuse');
});
