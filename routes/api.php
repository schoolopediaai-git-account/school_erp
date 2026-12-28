<?php

use App\Http\Controllers\Api\V1\Accounts\AccountsController;
use App\Http\Controllers\Api\V1\AdmitCardController;
use App\Http\Controllers\Api\V1\AppearanceController;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\AssignedController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\Chat as ChatApi;
use App\Http\Controllers\Api\V1\ChatbotController;
use App\Http\Controllers\Api\V1\ChildLeaveController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\Elibrary as ElibraryApi;
use App\Http\Controllers\Api\V1\ExamController;
use App\Http\Controllers\Api\V1\FaceDeskController;
use App\Http\Controllers\Api\V1\FeeSplitController;
use App\Http\Controllers\Api\V1\FrontDeskAppointmentController;
use App\Http\Controllers\Api\V1\FrontDeskVisitorController;
use App\Http\Controllers\Api\V1\GalleryController;
use App\Http\Controllers\Api\V1\Games as GamesApi;
use App\Http\Controllers\Api\V1\HolidayController;
use App\Http\Controllers\Api\V1\HomeworkController;
use App\Http\Controllers\Api\V1\Inventory as InventoryApi;
use App\Http\Controllers\Api\V1\InventoryApprovalController;
use App\Http\Controllers\Api\V1\LeaveController;
use App\Http\Controllers\Api\V1\LibraryController;
use App\Http\Controllers\Api\V1\MarksController;
use App\Http\Controllers\Api\V1\MeProfileController;
use App\Http\Controllers\Api\V1\NoticeController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PayslipController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ResultController;
use App\Http\Controllers\Api\V1\SessionController;
use App\Http\Controllers\Api\V1\SignInController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\StaffLocationAttendanceController;
use App\Http\Controllers\Api\V1\StudentAttendanceController;
use App\Http\Controllers\Api\V1\StudentController;
use App\Http\Controllers\Api\V1\StudentFeeController;
use App\Http\Controllers\Api\V1\TimetableController;
use App\Http\Controllers\Api\V1\TransferCertificateController;
use App\Http\Controllers\ChatController;
use App\Http\Middleware\ApplyViewAs;
use App\Http\Middleware\EnsureLicensedModule;
use Illuminate\Support\Facades\Route;

/*
| /api/v1 - the surface the mobile apps will talk to (ADR-002, ADR-003).
|
| The prefix and version live in bootstrap/app.php; a breaking change becomes
| /api/v2 rather than an edit here, because every build already installed on a
| parent's phone keeps calling v1.
|
| Three things are true of every route in the token group below (sign-in and
| the sign-in screen come before there is a token):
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

// The sign-in screen itself: shown before there is a token, so public, and
// holding nothing a stranger may not see - it is what the web's sign-in page
// already shows anybody who opens it.
Route::middleware('throttle:api')->group(function () {
    Route::get('/sign-in', [SignInController::class, 'show']);
    Route::get('/sign-in/logo', [SignInController::class, 'logo'])->name('api.sign-in.logo');
});

// ApplyViewAs: a member of staff linked to a parent record may use the app as
// a parent (X-View: parent) - after auth:sanctum, so the login is known.
Route::middleware(['auth:sanctum', 'throttle:api', ApplyViewAs::class])->group(function () {
    // ------------------------------------------------------------- account
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::delete('/auth/logout', [AuthController::class, 'logout']);
    // The same for Face Desk, which signs out with a POST (staff-face-desk-contract.md 2).
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::delete('/auth/logout/all', [AuthController::class, 'logoutEverywhere']);

    // This phone, for push notifications. No ability: any signed-in login
    // registers and forgets its own phones, and only its own (DeviceController).
    Route::post('/devices', [DeviceController::class, 'store']);
    Route::delete('/devices/{token}', [DeviceController::class, 'destroy'])->where('token', '[^/]{1,512}');

    // Their own staff file, and their own photograph. No ability: staff.view
    // is the directory - everybody else's record - and a teacher never has
    // it, yet their own file is theirs to read. There is no id in either
    // address, so there is nothing to tamper with (ProfileController).
    Route::get('/auth/profile', [ProfileController::class, 'show']);
    Route::get('/auth/profile/photo', [ProfileController::class, 'photo'])->name('api.profile.photo');

    // Their own payslips (M16-15). No ability, like the profile: being that
    // staff member is the permission, and StaffSelfScope keeps every lookup
    // to their own lines on approved or paid sheets - another person's
    // payslip id is a 404, whoever asks. Everybody's payslips are the web's,
    // behind payroll.view.
    Route::get('/payslips', [PayslipController::class, 'index']);
    Route::get('/payslips/{payslip}', [PayslipController::class, 'show'])->whereNumber('payslip');
    Route::get('/payslips/{payslip}/pdf', [PayslipController::class, 'pdf'])->whereNumber('payslip')->name('api.payslips.pdf');

    // The session switch, as on the web top bar. No ability: every signed-in
    // login (staff and parents) works in some session, and switching moves
    // only their own view (SessionController).
    Route::get('/sessions', [SessionController::class, 'index']);
    Route::post('/sessions/switch', [SessionController::class, 'switch']);

    // ----------------------------------------------------------- dashboard
    // The app's home, in one request. dashboard.view is in Abilities::ALWAYS,
    // so every token carries it; the blocks inside are each gated by the
    // ability that owns the screen behind them.
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('ability:dashboard.view');

    // Theme & fonts: this person's own theme, sizes and light or dark.
    Route::get('/appearance', [AppearanceController::class, 'show']);
    Route::put('/appearance', [AppearanceController::class, 'update']);
    Route::put('/appearance/mode', [AppearanceController::class, 'mode']);
    // The school's look, for everyone - replacing each person's own.
    Route::put('/appearance/everyone', [AppearanceController::class, 'everyone'])->middleware('ability:settings.appearance.everyone');

    // ------------------------------------------------------------ students
    Route::middleware('ability:students.view')->group(function () {
        Route::get('/students', [StudentController::class, 'index']);
        // Before {student}, or "filters" and "form" are looked up as an id.
        Route::get('/students/filters', [StudentController::class, 'filters']);
        Route::get('/students/form', [StudentController::class, 'form'])->middleware('ability:students.view:add');
        Route::get('/students/form/districts', [StudentController::class, 'districts'])->middleware('ability:students.view:add');
        // Admitting is the page's Add (Settings -> Permissions), reading its
        // View - the same pair the admission form is behind on the screens.
        Route::post('/students', [StudentController::class, 'store'])->middleware('ability:students.view:add');
        Route::get('/students/{student}', [StudentController::class, 'show']);
        Route::get('/students/{student}/subjects', [StudentController::class, 'subjects']);
        Route::get('/students/{student}/photo', [StudentController::class, 'photo'])->name('api.students.photo');

        // One child's records, for the parent app (Concerns\ReadsOneStudent).
        // students.view is the route's ability because a parent's role
        // carries it: a parent reads only their own children (ParentScope),
        // staff the classes they teach (TeachingScope) and only with the
        // ability of the matching desk screen - attendance.mark or
        // reports.attendance.students, timetable.view, exams.view,
        // exams.results, fees.collect or fees.dues. A parent needs the screen's
        // own tick too: attendance.child, timetable.child, exams.child,
        // results.child or fees.child (Abilities::PARENT_APP). A module the
        // licence switches off is 403 forbidden for everybody. Read only throughout.
        Route::get('/students/{student}/attendance', [StudentAttendanceController::class, 'month']);
        Route::get('/students/{student}/timetable', [TimetableController::class, 'student']);
        Route::get('/students/{student}/exams', [ExamController::class, 'student']);
        Route::get('/students/{student}/results', [ResultController::class, 'student']);
        Route::get('/students/{student}/results/{result}/card', [ResultController::class, 'studentCard'])->whereNumber('result')->name('api.students.results.card');
        Route::get('/students/{student}/fees', [StudentFeeController::class, 'index']);
        Route::get('/students/{student}/fees/receipts/{receipt}/pdf', [StudentFeeController::class, 'receipt'])->whereNumber('receipt')->name('api.students.fees.receipt');
    });

    // ------------------------------------------------------ pay monthly
    // One parent pays a quarter month by month (owner 2026-10-13). The
    // same service as the fee record and Collect fees (FeeSplitController).
    Route::middleware('ability:fees.split')->group(function () {
        Route::get('/students/{student}/fees/split', [FeeSplitController::class, 'preview']);
        Route::post('/students/{student}/fees/split', [FeeSplitController::class, 'store']);
        Route::get('/students/{student}/fees/splits', [FeeSplitController::class, 'index']);
        Route::post('/fees/splits/{split}/undo', [FeeSplitController::class, 'undo'])->whereNumber('split');
    });

    // ------------------------------------------------ transfer certificates
    // The register and the PDF are the page's View; preparing is Add,
    // correcting and issuing Edit, cancelling Delete - as on the screen.
    Route::middleware('ability:students.tc')->group(function () {
        Route::get('/transfer-certificates', [TransferCertificateController::class, 'index']);
        Route::get('/transfer-certificates/{transferCertificate}', [TransferCertificateController::class, 'show']);
        Route::get('/transfer-certificates/{transferCertificate}/pdf', [TransferCertificateController::class, 'pdf']);
        Route::post('/students/{student}/transfer-certificate', [TransferCertificateController::class, 'store'])->middleware('ability:students.tc:add');
        Route::put('/transfer-certificates/{transferCertificate}', [TransferCertificateController::class, 'update'])->middleware('ability:students.tc:edit');
        Route::post('/transfer-certificates/{transferCertificate}/issue', [TransferCertificateController::class, 'issue'])->middleware('ability:students.tc:edit');
        Route::post('/transfer-certificates/{transferCertificate}/cancel', [TransferCertificateController::class, 'cancel'])->middleware('ability:students.tc:delete');
    });

    // --------------------------------------------------------------- staff
    // A staff photograph: any staff login, no ability (the app shows them on
    // leave, timetables, homework and notices); a parent's login is refused.
    Route::get('/staff/{staff}/photo', [StaffController::class, 'photo'])->whereNumber('staff')->name('api.staff.photo');

    Route::middleware('ability:staff.view')->group(function () {
        Route::get('/staff', [StaffController::class, 'index']);
        Route::get('/staff/{staff}', [StaffController::class, 'show']);
    });

    // ---------------------------------------------------------- attendance
    // The teacher app's core (M05-13). Reading the calendar needs no more
    // than marking does, because you cannot mark without knowing the day.
    Route::get('/attendance/calendar', [AttendanceController::class, 'calendar']);

    Route::middleware('ability:attendance.mark')->group(function () {
        // The classes and sections this person may take on a day, with how
        // far each has got - the list the phone's class picker is built from.
        Route::get('/attendance/registers', [AttendanceController::class, 'registers']);
        Route::get('/attendance/section', [AttendanceController::class, 'section']);
        // Marking is the page's Edit (Settings -> Permissions), reading its View.
        Route::post('/attendance/section', [AttendanceController::class, 'saveSection'])->middleware('ability:attendance.mark:edit');
    });

    Route::middleware('ability:attendance.staff.mark')->group(function () {
        Route::get('/attendance/staff', [AttendanceController::class, 'staff']);
        Route::post('/attendance/staff', [AttendanceController::class, 'saveStaff'])->middleware('ability:attendance.staff.mark:edit');
    });

    // Staff attendance by location (staff-location-attendance-contract.md 4).
    // The config and the events need no ability: every staff member logged
    // in on the app is marked by where their phone is. The events are
    // throttled on their own too (30 a minute). My attendance is
    // attendance.own, and only the token's own staff record.
    Route::middleware(EnsureLicensedModule::class.':attendance.own')->group(function () {
        Route::get('/attendance/location/config', [StaffLocationAttendanceController::class, 'config']);
        Route::post('/attendance/location/events', [StaffLocationAttendanceController::class, 'events'])->middleware('throttle:30,1');
        Route::get('/attendance/own', [StaffLocationAttendanceController::class, 'own'])->middleware('ability:attendance.own');
    });

    // Face Desk, the staff face attendance app on the office computer
    // (staff-face-desk-contract.md 4). Under the Attendance licence module
    // like the other face pages. No `ability:` here: FaceDeskService checks
    // attendance.staff.face (and attendance.face.enrol for Register faces)
    // on every call and answers the contract's own codes (forbidden,
    // desk_pending, desk_stopped, face_off).
    Route::middleware(EnsureLicensedModule::class.':attendance.staff.face')->prefix('face-desk')->group(function () {
        Route::post('/device', [FaceDeskController::class, 'register']);
        Route::get('/device', [FaceDeskController::class, 'show']);
        Route::post('/scan', [FaceDeskController::class, 'scan']);
        Route::post('/check', [FaceDeskController::class, 'check']);
        Route::get('/today', [FaceDeskController::class, 'today']);
        Route::get('/staff', [FaceDeskController::class, 'staff']);
        Route::post('/enrol', [FaceDeskController::class, 'enrol']);
        Route::delete('/enrol/{staff}', [FaceDeskController::class, 'remove'])->whereNumber('staff');
    });

    // -------------------------------------------------------- notice board
    // Read by everybody it is for; written only by whoever runs the board.
    Route::middleware('ability:notices.view')->group(function () {
        Route::get('/notices', [NoticeController::class, 'index']);
        Route::get('/notices/upcoming', [NoticeController::class, 'upcoming']);
        Route::get('/notices/{notice}', [NoticeController::class, 'show'])->whereNumber('notice');
    });

    Route::middleware('ability:notices.manage')->group(function () {
        Route::get('/notices/staff', [NoticeController::class, 'staff']);
        Route::post('/notices', [NoticeController::class, 'store']);
    });

    // ------------------------------------------------------------ homework
    // A teacher sets it to a section they teach; a parent reads their
    // children's. Reading is the page's View, setting its Add, changing its
    // Edit, removing its Delete - as on the screen. Changing is POST, not
    // PUT, because the file travels as multipart.
    Route::middleware('ability:homework.view')->group(function () {
        // Before {homework}, or "form" is looked up as an id.
        Route::get('/homework/form', [HomeworkController::class, 'form']);
        Route::get('/homework', [HomeworkController::class, 'index']);
        Route::get('/homework/{homework}', [HomeworkController::class, 'show'])->whereNumber('homework');
        Route::post('/homework', [HomeworkController::class, 'store'])->middleware('ability:homework.view:add');
        Route::post('/homework/{homework}', [HomeworkController::class, 'update'])->whereNumber('homework')->middleware('ability:homework.view:edit');
        Route::delete('/homework/{homework}', [HomeworkController::class, 'destroy'])->whereNumber('homework')->middleware('ability:homework.view:delete');

        // "Done": a parent marks it for their own child, and the teacher who
        // set it is told; staff read who has done it. Who may do which is
        // HomeworkService's answer, so View is the only ability asked here.
        Route::get('/homework/{homework}/done', [HomeworkController::class, 'doneList'])->whereNumber('homework');
        Route::post('/homework/{homework}/done', [HomeworkController::class, 'done'])->whereNumber('homework');
        Route::delete('/homework/{homework}/done', [HomeworkController::class, 'undo'])->whereNumber('homework');
    });

    // ------------------------------------------------------- notifications
    // This person's own inbox - the rows the web's bell reads. No ability,
    // like one's own profile: it is theirs by being signed in, and every
    // lookup goes through their own notifications.
    Route::get('/notifications', [NotificationController::class, 'index']);
    // Before {id}, or "read-all" would be looked up as an id.
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'read']);

    // ------------------------------------------------------------ assigned
    // The enquiries, parent meetings and complaints given to this member of
    // staff. No ability, like the inbox; a parent gets 403 in the controller.
    Route::get('/assigned', [AssignedController::class, 'index']);
    Route::post('/assigned/seen', [AssignedController::class, 'seen']);
    // One item given to them, and its action - anybody else's is 404.
    Route::get('/assigned/enquiries/{id}', [AssignedController::class, 'enquiry'])->whereNumber('id');
    Route::post('/assigned/enquiries/{id}/follow-ups', [AssignedController::class, 'followUp'])->whereNumber('id');
    Route::get('/assigned/appointments/{id}', [AssignedController::class, 'appointment'])->whereNumber('id');
    Route::post('/assigned/appointments/{id}/done', [AssignedController::class, 'appointmentDone'])->whereNumber('id');
    Route::get('/assigned/complaints/{id}', [AssignedController::class, 'complaint'])->whereNumber('id');
    Route::post('/assigned/complaints/{id}/updates', [AssignedController::class, 'complaintUpdate'])->whereNumber('id');

    // ----------------------------------------------------------- timetable
    Route::middleware('ability:timetable.view')->group(function () {
        Route::get('/timetable/classes', [TimetableController::class, 'classes']);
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
    // Asked as Marks register (exam.marks.register), the tick the school sees
    // on Settings -> Permissions: Marks entry's own ability is hidden there
    // since 2026-10-22 (Abilities::HIDDEN), so it could not be switched off.
    Route::middleware('ability:exam.marks.register')->group(function () {
        // Class first (2026-12-09): Class → Section → Stream → Exam → Marks of.
        Route::get('/marks/classes', [MarksController::class, 'classes']);
        Route::get('/marks/streams', [MarksController::class, 'streams']);
        // Only the exams with a list of this person's; with class= only that class's (2026-12-09).
        Route::get('/marks/exams', [MarksController::class, 'exams']);
        // The "Marks of" dropdown, as on the web's Marks register.
        Route::get('/marks/parts', [MarksController::class, 'parts']);
        Route::get('/marks/sheets', [MarksController::class, 'sheets']);
        Route::get('/marks/sheet', [MarksController::class, 'sheet']);
        Route::post('/marks/sheet', [MarksController::class, 'save'])->middleware('ability:exam.marks.register:edit');
        Route::post('/marks/sheet/submit', [MarksController::class, 'submit'])->middleware('ability:exam.marks.register:edit');
    });

    // ------------------------------------------------------------- results
    // Published results only; making and publishing them is a desk job.
    Route::middleware('ability:exams.results')->group(function () {
        Route::get('/results', [ResultController::class, 'index']);
        Route::get('/results/{setup}/filters', [ResultController::class, 'filters'])->whereNumber('setup');
        Route::get('/results/{setup}/students', [ResultController::class, 'students'])->whereNumber('setup');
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
        Route::post('/leave/types', [LeaveController::class, 'addType']);
        Route::get('/leave/balances', [LeaveController::class, 'balances']);
        Route::get('/leave/requests', [LeaveController::class, 'index']);
        Route::post('/leave/requests', [LeaveController::class, 'apply']);
        Route::post('/leave/requests/{leaveRequest}/cancel', [LeaveController::class, 'cancel']);
    });

    Route::middleware('ability:leave.approve')->group(function () {
        // Everybody's applications, for the person who decides them.
        Route::get('/leave/approvals', [LeaveController::class, 'approvals']);
        Route::post('/leave/requests/{leaveRequest}/approve', [LeaveController::class, 'approve']);
        Route::post('/leave/requests/{leaveRequest}/reject', [LeaveController::class, 'reject']);
    });

    // --------------------------------------------------------- child leave
    // A parent's leave note for their own child; the class teacher decides.
    // The list answers either token - a parent's own children, or the notes
    // a teacher may decide (ChildLeaveService says which).
    Route::get('/child-leave', [ChildLeaveController::class, 'index'])
        ->middleware('ability:attendance.child-leave,attendance.child-leave.ask');
    Route::get('/child-leave/form', [ChildLeaveController::class, 'form'])
        ->middleware('ability:attendance.child-leave,attendance.child-leave.ask');
    // One note's details - the parent's own child's, or one the teacher may see.
    Route::get('/child-leave/{childLeave}', [ChildLeaveController::class, 'show'])
        ->whereNumber('childLeave')
        ->middleware('ability:attendance.child-leave,attendance.child-leave.ask');
    Route::middleware('ability:attendance.child-leave.ask')->group(function () {
        Route::post('/child-leave', [ChildLeaveController::class, 'store']);
        Route::post('/child-leave/{childLeave}/cancel', [ChildLeaveController::class, 'cancel'])->whereNumber('childLeave');
    });
    Route::middleware('ability:attendance.child-leave')->group(function () {
        Route::post('/child-leave/{childLeave}/approve', [ChildLeaveController::class, 'approve'])->whereNumber('childLeave');
        Route::post('/child-leave/{childLeave}/reject', [ChildLeaveController::class, 'reject'])->whereNumber('childLeave');
    });

    // --------------------------------------------------------- admit cards
    // A parent's children's admit cards, once the office shows them to the
    // class on Admit cards (owner, 2026-11-12). Only their own children; a
    // card not shown, or somebody else's child, is 404.
    Route::middleware('ability:admit-cards.child')->group(function () {
        Route::get('/admit-cards', [AdmitCardController::class, 'index']);
        Route::get('/admit-cards/{exam}', [AdmitCardController::class, 'show'])->whereNumber('exam');
    });

    // -------------------------------------------------------- appointments
    // A parent asks to meet the school (appointments-plan.md §10): only for
    // their own children (ParentScope, in AppointmentService).
    Route::middleware('ability:appointments.child')->group(function () {
        Route::get('/appointments/options', [AppointmentController::class, 'options']);
        Route::get('/appointments', [AppointmentController::class, 'index']);
        Route::post('/appointments', [AppointmentController::class, 'store']);
        Route::post('/appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])->whereNumber('appointment');
    });

    // The desk answers, from the staff app as from the Appointments page.
    // Reading is the page; acting is its Edit, as on the page.
    Route::middleware('ability:frontdesk.appointments')->group(function () {
        Route::get('/frontdesk/appointments', [FrontDeskAppointmentController::class, 'index']);
        Route::get('/frontdesk/appointments/{appointment}', [FrontDeskAppointmentController::class, 'show'])->whereNumber('appointment');
    });
    Route::middleware('ability:frontdesk.appointments:edit')->group(function () {
        Route::post('/frontdesk/appointments/{appointment}/confirm', [FrontDeskAppointmentController::class, 'confirm'])->whereNumber('appointment');
        Route::post('/frontdesk/appointments/{appointment}/decline', [FrontDeskAppointmentController::class, 'decline'])->whereNumber('appointment');
        Route::post('/frontdesk/appointments/{appointment}/done', [FrontDeskAppointmentController::class, 'done'])->whereNumber('appointment');
    });
    // Removing one is its own tick (admin and principal by default).
    Route::middleware('ability:frontdesk.appointments:delete')->group(function () {
        Route::delete('/frontdesk/appointments/{appointment}', [FrontDeskAppointmentController::class, 'destroy'])->whereNumber('appointment');
    });

    // ------------------------------------------------------- visitor book
    // The gate app (gate visitor, owner 2026-11-11): the same VisitorService
    // as Front desk -> Visitor book. Reading is the page, writing a visitor
    // in its Add, marking one out its Edit - as on the page.
    Route::middleware('ability:frontdesk.visitors')->group(function () {
        Route::get('/frontdesk/visitors', [FrontDeskVisitorController::class, 'index']);
        // Before {visitor}: these words are not ids.
        Route::get('/frontdesk/visitors/form-options', [FrontDeskVisitorController::class, 'formOptions']);
        Route::get('/frontdesk/visitors/sections', [FrontDeskVisitorController::class, 'sections']);
        Route::get('/frontdesk/visitors/students', [FrontDeskVisitorController::class, 'students']);
        Route::get('/frontdesk/visitors/returning', [FrontDeskVisitorController::class, 'returning']);
        Route::get('/frontdesk/visitors/{visitor}/photo', [FrontDeskVisitorController::class, 'photo'])->whereNumber('visitor')->name('api.frontdesk.visitors.photo');
    });
    Route::post('/frontdesk/visitors', [FrontDeskVisitorController::class, 'store'])->middleware('abilities:frontdesk.visitors,frontdesk.visitors:add');
    Route::post('/frontdesk/visitors/{visitor}/out', [FrontDeskVisitorController::class, 'out'])->whereNumber('visitor')->middleware('abilities:frontdesk.visitors,frontdesk.visitors:edit');

    // ------------------------------------------------------------ holidays
    // The school's holidays for students, for anybody signed in - a parent's
    // calendar needs them and the list holds nothing private. Staff-only
    // holidays are left out. Licence without attendance: 403 forbidden.
    // A parent needs holidays.view (403 missing_ability without it).
    Route::get('/holidays', [HolidayController::class, 'index']);

    // ------------------------------------------------------------- library
    // The parent app's library (L-18): each child's books still out, or a
    // staff member's own, and the catalogue of the library they borrow from.
    // No ability, like /payslips: being the parent (ParentScope) or the staff
    // member is the permission, and every lookup is limited to the token's
    // own children or own staff record. Licence off: 403 forbidden. A parent
    // needs library.child (403 missing_ability without it).
    Route::get('/library/my-issues', [LibraryController::class, 'myIssues']);
    Route::get('/library/books', [LibraryController::class, 'books']);

    // ------------------------------------------------------------ accounts
    // Read only, for the principal's and the accountant's app (M10-08).
    // Entering, approving and cancelling vouchers stay at the desk. The
    // licence takes accounts.* away with the fees module, so a school
    // without fees gets 403 missing_ability here (LicenseModules).
    Route::middleware('ability:accounts.view')->group(function () {
        Route::get('/accounts/summary', [AccountsController::class, 'summary']);
        Route::get('/accounts/vouchers', [AccountsController::class, 'vouchers']);
        Route::get('/accounts/vouchers/{voucher}', [AccountsController::class, 'voucher'])->whereNumber('voucher');
    });
    Route::get('/accounts/reports/{report}', [AccountsController::class, 'report'])->middleware('ability:accounts.reports');
    Route::get('/accounts/vendors', [AccountsController::class, 'vendors'])->middleware('ability:accounts.vendors');

    // --------------------------------------------------------------- store
    // The store (inventory) on the app (M19-14): read only. Stock in, stock
    // out, selling and giving stay at the desk, where the size is chosen
    // against what is on the shelf. The same abilities as the screens: the
    // Stock page is inventory.view, Returns and Still to give are
    // inventory.entry. What stock is worth is sent only with
    // inventory.reports (StockRowResource). The licence's `inventory` module
    // takes inventory.* away, so a school without it gets 403 missing_ability.
    Route::middleware('ability:inventory.view')->group(function () {
        Route::get('/inventory/stock', [InventoryApi\StockController::class, 'index']);
        Route::get('/inventory/stock/low', [InventoryApi\StockController::class, 'low']);
        Route::get('/inventory/stock/items/{variant}/movements', [InventoryApi\StockController::class, 'movements'])->whereNumber('variant');
    });
    Route::middleware('ability:inventory.entry')->group(function () {
        Route::get('/inventory/still-out', [InventoryApi\StillOutController::class, 'index']);
        Route::get('/inventory/still-to-give', [InventoryApi\StillToGiveController::class, 'index']);
    });
    // Asking the store for items (M19-31): the asker's own requests only.
    // Giving and refusing stay on Store -> Asked for.
    Route::middleware('ability:inventory.request')->group(function () {
        Route::get('/inventory/my-asks', [InventoryApi\AskController::class, 'index']);
        // Before {stockRequest}, or "items" is looked up as an id.
        Route::get('/inventory/my-asks/items', [InventoryApi\AskController::class, 'items']);
        Route::post('/inventory/my-asks', [InventoryApi\AskController::class, 'store']);
        Route::post('/inventory/my-asks/{stockRequest}/cancel', [InventoryApi\AskController::class, 'cancel'])->whereNumber('stockRequest');
    });

    // ---------------------------------------------------------- my profile
    // Everybody's own name, mobile, photo and password - the web's My
    // profile, through the same AccountProfileService. No ability, like
    // /auth/me: the subject is always the token's own user, never an id.
    // Not /auth/profile, which is the read-only staff file.
    Route::get('/me/profile', [MeProfileController::class, 'show']);
    Route::patch('/me/profile', [MeProfileController::class, 'update']);
    Route::get('/me/profile/photo', [MeProfileController::class, 'showPhoto'])->name('api.me.profile.photo');
    // POST, not PUT: the photograph travels as multipart.
    Route::post('/me/profile/photo', [MeProfileController::class, 'photo']);
    Route::delete('/me/profile/photo', [MeProfileController::class, 'removePhoto']);
    Route::post('/me/password', [MeProfileController::class, 'password']);

    // --------------------------------------------------- smart class / e-library
    // docs/design/smart-class-elibrary-plan.md 10B. The Smart class tile:
    // the sub-modules this person may use, ready or coming soon - no ability,
    // a sub-module they may not use is simply left out (SmartClassModules).
    Route::get('/smart-class/modules', [ElibraryApi\SmartClassModulesController::class, 'index']);

    // The E-library, read only. The licence first (403 module_disabled with
    // smart_class or smart_elibrary off), then elibrary.view (staff,
    // students) or elibrary.child (parents); the controller asks the role
    // too. Every reader sees every E-library class (plan 3.3); a class, PDF,
    // subject, chapter or topic they may not open is 404.
    Route::middleware([EnsureLicensedModule::class.':elibrary.view', 'ability:elibrary.view,elibrary.child'])->prefix('elibrary')->group(function () {
        Route::get('/home', [ElibraryApi\ElibraryController::class, 'home']);
        Route::get('/classes', [ElibraryApi\ElibraryController::class, 'classes']);
        Route::get('/subjects', [ElibraryApi\ElibraryController::class, 'subjects']);
        Route::get('/subjects/{subject}/chapters', [ElibraryApi\ElibraryController::class, 'chapters'])->whereNumber('subject');
        Route::get('/subjects/{subject}/documents', [ElibraryApi\ElibraryController::class, 'subjectDocuments'])->whereNumber('subject');
        Route::get('/subjects/{subject}/icon', [ElibraryApi\ElibraryFileController::class, 'subjectIcon'])->whereNumber('subject')->name('api.elibrary.subjects.icon');
        Route::get('/chapters/{chapter}/documents', [ElibraryApi\ElibraryController::class, 'chapterDocuments'])->whereNumber('chapter');
        Route::get('/topics/{topic}/documents', [ElibraryApi\ElibraryController::class, 'topicDocuments'])->whereNumber('topic');
        Route::get('/documents/{document}/file', [ElibraryApi\ElibraryFileController::class, 'file'])->whereNumber('document')->name('api.elibrary.documents.file');
        Route::get('/documents/{document}/cover', [ElibraryApi\ElibraryFileController::class, 'cover'])->whereNumber('document')->name('api.elibrary.documents.cover');
        // Flip books (docs/design/elibrary-flipbook-plan.md 8): the manifest logs the open; pages do not.
        Route::get('/documents/{document}/book', [ElibraryApi\ElibraryBookController::class, 'book'])->whereNumber('document')->name('api.elibrary.documents.book');
        Route::get('/documents/{document}/pages/{page}', [ElibraryApi\ElibraryBookController::class, 'page'])->whereNumber(['document', 'page'])->name('api.elibrary.documents.page');
    });

    // Games (docs/design/smart-class-games-plan.md 9.4), played on the app
    // only. The licence first (403 module_disabled with smart_class or
    // smart_games off), then games.view (staff, students) or games.child
    // (parents); the controller asks the role too. A class, book or game
    // the person may not play is 404. A play is saved only for a parent's
    // own child (201), anybody else's play is not kept (204).
    Route::middleware([EnsureLicensedModule::class.':games.view', 'ability:games.view,games.child'])->prefix('games')->group(function () {
        Route::get('/home', [GamesApi\GameController::class, 'home']);
        Route::get('/books', [GamesApi\GameController::class, 'books']);
        Route::get('/books/{subject}/chapters', [GamesApi\GameController::class, 'chapters'])->whereNumber('subject');
        Route::get('/books/{subject}/icon', [GamesApi\GameFileController::class, 'bookIcon'])->whereNumber('subject')->name('api.games.books.icon');
        Route::get('/', [GamesApi\GameController::class, 'index']);
        Route::get('/{game}', [GamesApi\GameController::class, 'show'])->whereNumber('game')->name('api.games.show');
        Route::get('/{game}/zip', [GamesApi\GameFileController::class, 'zip'])->whereNumber('game')->name('api.games.zip');
        Route::get('/{game}/cover', [GamesApi\GameFileController::class, 'cover'])->whereNumber('game')->name('api.games.cover');
        // 30 a minute per login (plan 9.2a): a game can only report a score.
        Route::post('/{game}/plays', [GamesApi\GamePlayController::class, 'store'])->whereNumber('game')->middleware('throttle:30,1')->name('api.games.plays');
    });

    // ------------------------------------------------------------- gallery
    // docs/design/gallery-plan.md 4 - the app's Gallery tab, over the same
    // GalleryService the web's Gallery page calls. The licence first (403
    // module_disabled with the paid `gallery` add-on off), then gallery.view,
    // which every app audience (parent, student, staff) has by default.
    // Read and save only: posting is the website's (gallery.manage). Saves
    // are each person's own; a removed or unknown post is 404.
    Route::middleware([EnsureLicensedModule::class.':gallery.view', 'ability:gallery.view'])->prefix('gallery')->group(function () {
        Route::get('/', [GalleryController::class, 'index']);
        // Before {post}, or "saved" would be looked up as an id.
        Route::get('/saved', [GalleryController::class, 'saved']);
        Route::post('/{post}/save', [GalleryController::class, 'save'])->whereNumber('post');
        Route::delete('/{post}/save', [GalleryController::class, 'unsave'])->whereNumber('post');
    });

    // ----------------------------------------------------- school assistant
    // The chatbot (docs/design/chatbot-rag-plan.md section 11): the same
    // ChatbotService the web's chat window asks, so the phone gets the same
    // answers - text, or a table for a data answer. chatbot.use on the token
    // and on the role (the school's switch); the chatbot licence module.
    Route::middleware([EnsureLicensedModule::class.':chatbot.use', 'ability:chatbot.use', 'can:chatbot.use'])->prefix('chatbot')->group(function () {
        Route::post('/ask', [ChatbotController::class, 'ask'])->middleware('throttle:30,1');
        Route::post('/pick', [ChatbotController::class, 'pick'])->middleware('throttle:30,1');
        Route::post('/feedback', [ChatbotController::class, 'feedback']);
    });

    // ---------------------------------------------------------- staff chat
    // docs/design/staff-chat-plan.md 12 - the app's Chat tab, over the same
    // ChatService / ChatFeed the web's Chat page calls. chat.use is staff
    // only (Abilities::STAFF_ONLY), so a parent's or student's token is a
    // 403 missing_ability; ChatScope then refuses any chat the person was
    // never in. can:chat.use as well: the token may predate chat.use being
    // taken away (or be forged for a parent) - the role decides, not the token.
    // The staff_chat licence module takes chat.* away.
    // ------------------------------------------------------ store approvals
    // What waits in the store for this person, and acting on it from the
    // phone (owner, 2026-12-13): orders to pass, write-offs and counts
    // (inventory.approve), items asked for (inventory.entry). The licence's
    // inventory module answers 403 module_disabled first.
    Route::middleware([EnsureLicensedModule::class.':inventory.approve', 'ability:inventory.approve,inventory.entry'])->prefix('inventory/approvals')->group(function () {
        Route::get('/', [InventoryApprovalController::class, 'index']);
        Route::middleware('ability:inventory.approve')->group(function () {
            Route::post('/orders/{order}/pass', [InventoryApprovalController::class, 'passOrder'])->whereNumber('order');
            Route::post('/orders/{order}/refuse', [InventoryApprovalController::class, 'refuseOrder'])->whereNumber('order');
            Route::post('/write-offs/{entry}/approve', [InventoryApprovalController::class, 'approveWriteOff'])->whereNumber('entry');
            Route::post('/write-offs/{entry}/reject', [InventoryApprovalController::class, 'rejectWriteOff'])->whereNumber('entry');
            Route::post('/counts/{count}/approve', [InventoryApprovalController::class, 'approveCount'])->whereNumber('count');
            Route::post('/counts/{count}/reject', [InventoryApprovalController::class, 'rejectCount'])->whereNumber('count');
        });
        Route::middleware('ability:inventory.entry')->group(function () {
            Route::post('/requests/{stockRequest}/give', [InventoryApprovalController::class, 'give'])->whereNumber('stockRequest');
            Route::post('/requests/{stockRequest}/refuse', [InventoryApprovalController::class, 'refuseRequest'])->whereNumber('stockRequest');
        });
    });

    Route::middleware(['ability:chat.use', 'can:chat.use'])->prefix('chat')->group(function () {
        Route::get('/conversations', [ChatApi\ConversationController::class, 'index']);
        // Before {conversation}, or "direct" is looked up as an id.
        Route::post('/conversations/direct', [ChatApi\ConversationController::class, 'direct']);
        Route::get('/conversations/{conversation}', [ChatApi\ConversationController::class, 'show'])->whereNumber('conversation');
        Route::get('/conversations/{conversation}/messages', [ChatApi\MessageController::class, 'index'])->whereNumber('conversation');
        Route::post('/conversations/{conversation}/messages', [ChatApi\MessageController::class, 'store'])->whereNumber('conversation');
        Route::post('/conversations/{conversation}/read', [ChatApi\ConversationController::class, 'read'])->whereNumber('conversation');
        Route::post('/conversations/{conversation}/mute', [ChatApi\ConversationController::class, 'mute'])->whereNumber('conversation');
        Route::post('/conversations/{conversation}/pin', [ChatApi\ConversationController::class, 'pin'])->whereNumber('conversation');
        Route::post('/conversations/{conversation}/unread', [ChatApi\ConversationController::class, 'unread'])->whereNumber('conversation');
        Route::post('/conversations/{conversation}/clear', [ChatApi\ConversationController::class, 'clear'])->whereNumber('conversation');

        Route::get('/messages/{message}/info', [ChatApi\MessageController::class, 'info'])->whereNumber('message');
        Route::patch('/messages/{message}', [ChatApi\MessageController::class, 'update'])->whereNumber('message');
        Route::delete('/messages/{message}', [ChatApi\MessageController::class, 'destroy'])->whereNumber('message');

        Route::get('/poll', [ChatApi\SyncController::class, 'poll']);
        Route::post('/delivered', [ChatApi\SyncController::class, 'delivered']);
        Route::get('/staff', [ChatApi\StaffController::class, 'index']);
        Route::get('/limits', [ChatApi\FileController::class, 'limits']);

        // Groups (GroupService). Making one asks chat.create_group; changing
        // one asks being its admin, which GroupService checks.
        Route::post('/conversations/group', [ChatApi\GroupController::class, 'store'])->middleware('ability:chat.create_group');
        Route::patch('/conversations/{conversation}', [ChatApi\GroupController::class, 'update'])->whereNumber('conversation');
        Route::get('/conversations/{conversation}/members', [ChatApi\GroupController::class, 'show'])->whereNumber('conversation');
        Route::post('/conversations/{conversation}/members', [ChatApi\GroupController::class, 'add'])->whereNumber('conversation');
        Route::delete('/conversations/{conversation}/members/{user}', [ChatApi\GroupController::class, 'remove'])->whereNumber(['conversation', 'user']);
        Route::get('/conversations/{conversation}/candidates', [ChatApi\GroupController::class, 'candidates'])->whereNumber('conversation');
        Route::post('/conversations/{conversation}/admins/{user}', [ChatApi\GroupController::class, 'makeAdmin'])->whereNumber(['conversation', 'user']);
        Route::delete('/conversations/{conversation}/admins/{user}', [ChatApi\GroupController::class, 'removeAdmin'])->whereNumber(['conversation', 'user']);
        Route::post('/conversations/{conversation}/leave', [ChatApi\GroupController::class, 'leave'])->whereNumber('conversation');
        // POST, not PUT: the photograph travels as multipart.
        Route::post('/conversations/{conversation}/photo', [ChatApi\GroupController::class, 'photo'])->whereNumber('conversation');
        Route::delete('/conversations/{conversation}/photo', [ChatApi\GroupController::class, 'removePhoto'])->whereNumber('conversation');
        // The web's own doors (ChatController), for the token too: one place streams chat files.
        Route::get('/conversations/{conversation}/photo', [ChatController::class, 'groupPhoto'])->whereNumber('conversation');
        // A staff member's photo; every photo_url of a person in /chat answers points here.
        Route::get('/people/{user}/photo', [ChatController::class, 'personPhoto'])->whereNumber('user')->name('api.chat.person-photo');

        // Files (ChatFiles).
        Route::post('/conversations/{conversation}/files', [ChatApi\FileController::class, 'store'])->whereNumber('conversation')->middleware('ability:chat.send_files');
        Route::get('/files/{file}', [ChatController::class, 'file'])->whereNumber('file');
    });

    // The director's app: reports, and waive off / concession approvals.
    require __DIR__.'/api/reports.php';
    require __DIR__.'/api/fee-approvals.php';
});
