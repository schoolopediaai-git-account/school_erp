<?php

use Illuminate\Support\Facades\Route;
use Insidedigit\ErpLicence\Http\Controllers\LicenceController;

/*
| /licence: the one page an installation without an active licence answers
| with, and the licence administrator's page (LicenceController). Outside
| every login and ability, because nobody can sign in until the licence is
| active - and exempt from that block itself (`licence.*`, EnforceLicense).
*/
Route::middleware('web')->group(function () {
    Route::get('/licence', [LicenceController::class, 'show'])->name('licence.show');
    Route::post('/licence/sign-in', [LicenceController::class, 'signIn'])->middleware('throttle:erp-licence-sign-in')->name('licence.sign-in');
    Route::post('/licence/sign-out', [LicenceController::class, 'signOut'])->name('licence.sign-out');
    Route::post('/licence/upload', [LicenceController::class, 'upload'])->middleware('throttle:10,1')->name('licence.upload');
    Route::post('/licence/check', [LicenceController::class, 'check'])->middleware('throttle:6,1')->name('licence.check');
});

/*
| The License Admin's "check now" ping. Outside the `web` group on purpose:
| no session and no CSRF token (a server calls it, not a browser), and no
| licence check of its own (`licence.*` is exempt), so it reaches a school
| that is blocked or expired too. It only marks the next check due.
*/
Route::post('/licence/refresh', [LicenceController::class, 'refresh'])->middleware('throttle:6,1')->name('licence.refresh');
