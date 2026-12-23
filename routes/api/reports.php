<?php

use App\Http\Controllers\Api\V1\Reports\ReportsController;
use Illuminate\Support\Facades\Route;

/*
| The app's report screens (director view): GET /reports and
| GET /reports/{key}. Loaded inside the auth:sanctum group of routes/api.php.
|
| docs/design/director-app-contract.md §2. Read only. The list needs no
| ability: it holds only the reports this login may open (by ability and
| licence, Support\Api\Reports\Reports::for). Each report is its own route
| with the ability its web page checks (Reports::ABILITIES), so a token
| without it gets 403 missing_ability, as everywhere.
*/

Route::get('/reports', [ReportsController::class, 'index']);

Route::get('/reports/fees-collection', [ReportsController::class, 'show'])->defaults('report', 'fees-collection')->middleware('ability:fees.dues');
Route::get('/reports/fees-concessions', [ReportsController::class, 'show'])->defaults('report', 'fees-concessions')->middleware('ability:fees.dues');
Route::get('/reports/fees-summary', [ReportsController::class, 'show'])->defaults('report', 'fees-summary')->middleware('ability:fees.dues');
Route::get('/reports/fees-dues', [ReportsController::class, 'show'])->defaults('report', 'fees-dues')->middleware('ability:reports.fees.dues');
Route::get('/reports/fees-defaulters', [ReportsController::class, 'show'])->defaults('report', 'fees-defaulters')->middleware('ability:reports.fees.defaulters');
Route::get('/reports/fees-head-wise', [ReportsController::class, 'show'])->defaults('report', 'fees-head-wise')->middleware('ability:fees.dues');
Route::get('/reports/accounts-dashboard', [ReportsController::class, 'show'])->defaults('report', 'accounts-dashboard')->middleware('ability:accounts.view');
Route::get('/reports/staff-attendance', [ReportsController::class, 'show'])->defaults('report', 'staff-attendance')->middleware('ability:reports.attendance.staff');
Route::get('/reports/students-class-wise', [ReportsController::class, 'show'])->defaults('report', 'students-class-wise')->middleware('ability:students.incomplete');
