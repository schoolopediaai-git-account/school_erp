<?php

use App\Http\Controllers\Api\V1\AppearanceController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ExamController;
use App\Http\Controllers\Api\V1\LeaveController;
use App\Http\Controllers\Api\V1\MarksController;
use App\Http\Controllers\Api\V1\NoticeController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\ResultController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\StudentController;
use App\Http\Controllers\Api\V1\TimetableController;
use Illuminate\Support\Facades\Route;

/*
| /api/v1 - the surface the mobile apps will talk to (ADR-002, ADR-003).
|
| The prefix and version live in bootstrap/app.php; a breaking change becomes
| /api/v2 rather than an edit here, because every build already installed on a
| parent's phone keeps calling v1.
|
| Three things are true of every route below:
|
|   - it is authenticated by a **Sanctum token**, never a session cookie. The
|     screens use the session guard and never touch these routes (ADR-003);
|   - it carries the **same ability name the sidebar uses** for the screen that
|     does the same job (Support\Access\Abilities). One vocabulary;
|   - it calls the **same service the Livewire screen calls**. There is no rule
|     in a controller here that is not also enforced for the screens, because
|     it is not written twice (ADR-002, G-3).
|
| Errors are not caught here or in the controllers: Support\Api\
| ApiExceptionRenderer turns every failure into one envelope, in one place.
*/

Route::middleware('throttle:api-login')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);
});

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    // ------------------------------------------------------------- account
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::delete('/auth/logout', [AuthController::class, 'logout']);
    Route::delete('/auth/logout/all', [AuthController::class, 'logoutEverywhere']);

    // Theme & fonts: this person's own theme, sizes and light or dark.
    Route::get('/appearance', [AppearanceController::class, 'show']);
    Route::put('/appearance', [AppearanceController::class, 'update']);
    Route::put('/appearance/mode', [AppearanceController::class, 'mode']);
    // The school's look, for everyone - replacing each person's own.
    Route::put('/appearance/everyone', [AppearanceController::class, 'everyone'])->middleware('ability:settings.appearance.everyone');

    // ------------------------------------------------------------ students
    Route::middleware('ability:students.view')->group(function () {
        Route::get('/students', [StudentController::class, 'index']);
        Route::get('/students/{student}', [StudentController::class, 'show']);
        Route::get('/students/{student}/subjects', [StudentController::class, 'subjects']);
    });

    // --------------------------------------------------------------- staff
    Route::middleware('ability:staff.view')->group(function () {
        Route::get('/staff', [StaffController::class, 'index']);
        Route::get('/staff/{staff}', [StaffController::class, 'show']);
    });

    // ---------------------------------------------------------- attendance
    // The teacher app's core (M05-13). Reading the calendar needs no more
    // than marking does, because you cannot mark without knowing the day.
    Route::get('/attendance/calendar', [AttendanceController::class, 'calendar']);

    Route::middleware('ability:attendance.mark')->group(function () {
        Route::get('/attendance/section', [AttendanceController::class, 'section']);
        Route::post('/attendance/section', [AttendanceController::class, 'saveSection']);
    });

    Route::middleware('ability:attendance.staff.mark')->group(function () {
        Route::get('/attendance/staff', [AttendanceController::class, 'staff']);
        Route::post('/attendance/staff', [AttendanceController::class, 'saveStaff']);
    });

    // -------------------------------------------------------- notice board
    // Read only: writing a notice is a considered act done at a desk, and a
    // phone that could publish to the whole staff is a phone that will.
    Route::middleware('ability:notices.view')->group(function () {
        Route::get('/notices', [NoticeController::class, 'index']);
        Route::get('/notices/upcoming', [NoticeController::class, 'upcoming']);
        Route::get('/notices/{notice}', [NoticeController::class, 'show']);
    });

    // ----------------------------------------------------------- timetable
    Route::middleware('ability:timetable.view')->group(function () {
        Route::get('/timetable/section', [TimetableController::class, 'section']);
        Route::get('/timetable/teacher/{staff}', [TimetableController::class, 'teacher']);
        Route::get('/timetable/mine', [TimetableController::class, 'mine']);
    });

    // ---------------------------------------------------------------- exams
    // The published date sheet. Setting exams up is a desk job on the screens.
    Route::middleware('ability:exams.view')->group(function () {
        Route::get('/exams', [ExamController::class, 'index']);
        Route::get('/exams/{exam}/date-sheet', [ExamController::class, 'dateSheet']);
    });

    // ---------------------------------------------------------- marks entry
    // The same lists and rules as Examination → Marks entry. Reopening stays on the screen.
    Route::middleware('ability:exam.marks.enter')->group(function () {
        Route::get('/marks/sheets', [MarksController::class, 'sheets']);
        Route::get('/marks/sheet', [MarksController::class, 'sheet']);
        Route::post('/marks/sheet', [MarksController::class, 'save']);
        Route::post('/marks/sheet/submit', [MarksController::class, 'submit']);
    });

    // ------------------------------------------------------------- results
    // Published results only; making and publishing them is a desk job.
    Route::middleware('ability:exams.results')->group(function () {
        Route::get('/results', [ResultController::class, 'index']);
        Route::get('/results/{setup}/students/{student}', [ResultController::class, 'show']);
        Route::get('/results/cards/{result}', [ResultController::class, 'card']);
    });

    // --------------------------------------------------------- permissions
    // Read only: handing out access is a desk job (Settings -> Permissions).
    Route::get('/permissions', [PermissionController::class, 'index'])->middleware('ability:settings.permissions');

    // --------------------------------------------------------------- leave
    // Applying is something everybody may do for themselves; deciding is not.
    Route::middleware('ability:leave.apply')->group(function () {
        Route::get('/leave/types', [LeaveController::class, 'types']);
        Route::get('/leave/balances', [LeaveController::class, 'balances']);
        Route::get('/leave/requests', [LeaveController::class, 'index']);
        Route::post('/leave/requests', [LeaveController::class, 'apply']);
        Route::post('/leave/requests/{leaveRequest}/cancel', [LeaveController::class, 'cancel']);
    });

    Route::middleware('ability:leave.approve')->group(function () {
        Route::post('/leave/requests/{leaveRequest}/approve', [LeaveController::class, 'approve']);
        Route::post('/leave/requests/{leaveRequest}/reject', [LeaveController::class, 'reject']);
    });
});
