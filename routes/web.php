<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DocumentController;
use App\Livewire\Dashboard;
use App\Livewire\Settings\AcademicSessionMaster;
use App\Livewire\Settings\ClassMaster;
use App\Livewire\Settings\LookupMaster;
use App\Livewire\Settings\RoleMaster;
use App\Livewire\Settings\SchoolProfile;
use App\Livewire\Settings\SectionMaster;
use App\Livewire\Settings\SubjectMaster;
use App\Livewire\StaffForm;
use App\Livewire\StaffList;
use App\Livewire\StudentForm;
use App\Livewire\StudentList;
use Illuminate\Support\Facades\Route;

/*
| Authenticated screens. Session guard + CSRF (ADR-003).
| Public/CMS routes will live in routes/public.php when M26 lands.
*/

/*
| Not Route::redirect('/', '/dashboard'). That one hands the destination
| straight to a RedirectResponse - Laravel builds it with absolute: false, so
| it emits `Location: /dashboard` with no base path. Served from a subfolder
| like /school-erp that points at the domain root, and the school lands on a
| 404 the moment they open the app's own address.
|
| redirect()->route() goes through the URL generator, which knows where the
| application actually lives.
*/
Route::get('/', fn () => redirect()->route('dashboard'));

/*
| The school logo is deliberately readable without signing in. It is public
| branding - it prints on every marksheet and TC a parent already holds - and
| the sign-in screen is a guest page that needs it. It still lives on the
| private disk and is streamed by the app; only the auth check is lifted, and
| only for this one file.
*/
Route::get('/school-logo', [DocumentController::class, 'logo'])->name('files.logo');

/*
| The public disk, streamed rather than symlinked. `storage:link` needs a shell
| the school's hosting does not give, and the subfolder .htaccess denies
| /storage in any case. Guest-readable on purpose: a file on the public disk is
| public by definition (config/filesystems.php).
*/
Route::get('/public-files/{path}', [DocumentController::class, 'publicFile'])
    ->where('path', '.*')
    ->name('files.public');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/dashboard', Dashboard::class)->name('dashboard');

    Route::get('/staff', StaffList::class)->name('staff.index');
    Route::get('/staff/create', StaffForm::class)->name('staff.create');
    Route::get('/staff/{staff}/edit', StaffForm::class)->name('staff.edit');

    Route::get('/students', StudentList::class)->name('students.index');
    Route::get('/students/create', StudentForm::class)->name('students.create');
    Route::get('/students/{student}/edit', StudentForm::class)->name('students.edit');

    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/school', SchoolProfile::class)->name('school');
        Route::get('/classes', ClassMaster::class)->name('classes');
        Route::get('/sections', SectionMaster::class)->name('sections');
        Route::get('/subjects', SubjectMaster::class)->name('subjects');
        Route::get('/sessions', AcademicSessionMaster::class)->name('sessions');
        Route::get('/roles', RoleMaster::class)->name('roles');
        Route::get('/lists', LookupMaster::class)->name('lists');
    });

    // Private documents are streamed through the app, never served from public/.
    Route::get('/documents/{document}', [DocumentController::class, 'show'])->name('files.show');
    Route::get('/staff-documents/{document}', [DocumentController::class, 'staffDocument'])->name('files.staff');
});
