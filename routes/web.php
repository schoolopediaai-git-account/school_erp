<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\FeeReceiptController;
use App\Http\Controllers\IdCardController;
use App\Http\Controllers\ReportCardController;
use App\Http\Controllers\ReportCardDesignController;
use App\Http\Controllers\UiTextController;
use App\Livewire\Academics;
use App\Livewire\Attendance;
use App\Livewire\Communication;
use App\Livewire\Dashboard;
use App\Livewire\Exams;
use App\Livewire\Fees;
use App\Livewire\IdCards;
use App\Livewire\NotificationCenter;
use App\Livewire\ParentList;
use App\Livewire\Reports;
use App\Livewire\Settings;
use App\Livewire\Settings\AcademicSessionMaster;
use App\Livewire\Settings\BoardProfile;
use App\Livewire\Settings\ClassMaster;
use App\Livewire\Settings\LookupMaster;
use App\Livewire\Settings\RoleMaster;
use App\Livewire\Settings\SchoolProfile;
use App\Livewire\Settings\SectionMaster;
use App\Livewire\Settings\SubjectMaster;
use App\Livewire\Staff;
use App\Livewire\StaffForm;
use App\Livewire\StaffList;
use App\Livewire\StudentForm;
use App\Livewire\StudentList;
use App\Livewire\Timetable;
use App\Livewire\TodoList;
use Illuminate\Http\Request;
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
Route::get('/school-print-header', [DocumentController::class, 'printHeader'])->middleware('auth')->name('files.print-header');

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
    Route::get('/todos', TodoList::class)->middleware('can:todo.use')->name('todos.index');
    // Everybody has notifications, so like the dashboard it needs only a login.
    Route::get('/notifications', NotificationCenter::class)->name('notifications.index');

    /*
    | Entry, reports and set-up are separate screens under separate prefixes on
    | purpose: a teacher marks, the office reads the month, an admin declares
    | holidays. Each is its own menu entry, so a role can be given one without
    | the others when abilities land (M01-09) - a route group per ability.
    */
    Route::prefix('attendance')->name('attendance.')->group(function () {
        Route::get('/', Attendance\StudentAttendance::class)->middleware('can:attendance.mark')->name('index');
        Route::get('/staff', Attendance\StaffAttendance::class)->middleware('can:attendance.staff.mark')->name('staff');

        // Old addresses from before the split, still in bookmarks.
        Route::get('/register', fn () => redirect()->route('reports.attendance.students', request()->query()));
        Route::get('/holidays', fn () => redirect()->route('settings.holidays'));
    });

    // Student and staff reports are separate screens, so a role can read one
    // without the other. The old combined address sends staff links to the
    // staff screen and everything else to the students'.
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/attendance/students', Reports\StudentAttendanceReports::class)->middleware('can:reports.attendance.students')->name('attendance.students');
        Route::get('/attendance/staff', Reports\StaffAttendanceReports::class)->middleware('can:reports.attendance.staff')->name('attendance.staff');
        Route::get('/attendance', fn () => request('for') === 'staff'
            ? redirect()->route('reports.attendance.staff', request()->except('for', 'report'))
            : redirect()->route('reports.attendance.students', request()->query()))->name('attendance');
    });

    // What the school tells its own staff. Everybody reads on /notices - the
    // bell and the dashboard link there; only the admin and the principal
    // write on the notice board.
    // Reading now lives on the Notices tab of Notifications. The old address
    // stays, because notifications already sent and bookmarks still point here.
    Route::get('/notices', fn (Request $request) => redirect()->route('notifications.index', array_filter([
        'show' => 'notices',
        'notice' => $request->integer('notice') ?: null,
    ])))->middleware('can:notices.view')->name('notices.index');
    Route::get('/communication/notices', Communication\NoticeBoard::class)
        ->middleware('can:notices.manage')
        ->name('communication.notices');

    // Exams this session, each paper's marks and dates, the grade scales,
    // and marks entry - which has its own ability (exam.marks.enter).
    Route::prefix('exams')->name('exams.')->group(function () {
        Route::get('/', Exams\ExamList::class)->middleware('can:exams.setup')->name('index');
        Route::get('/marks', Exams\MarkDistribution::class)->middleware('can:exams.marks')->name('marks');
        Route::get('/entry', Exams\MarksEntry::class)->middleware('can:exam.marks.enter')->name('entry');
        Route::get('/subjects', Exams\ExamSubjects::class)->middleware('can:exams.papers')->name('subjects');
        Route::get('/grades', Exams\GradeScales::class)->middleware('can:exams.grades')->name('grades');
        Route::get('/attendance', Exams\Attendance::class)->middleware('can:exams.attendance')->name('attendance');
        Route::get('/seating', Exams\SeatPlan::class)->middleware('can:exams.seating')->name('seating');
        Route::get('/results', Exams\Results::class)->middleware('can:exams.results')->name('results');
        Route::get('/results/{result}/report-card', [ReportCardController::class, 'show'])->middleware('can:exams.results')->name('results.card');
        Route::get('/results/setups/{setup}/report-cards', [ReportCardController::class, 'bulk'])->middleware('can:exams.results')->name('results.cards');
        // The office's own sheets: the class on one page, and the year on one
        // line a student.
        Route::get('/results/setups/{setup}/tabulation', [ReportCardController::class, 'tabulation'])->middleware('can:exams.results')->name('results.tabulation');
        Route::get('/results/consolidated', [ReportCardController::class, 'consolidated'])->middleware('can:exams.results')->name('results.consolidated');
        // Report card designs (M12-06): the designer, and its preview.
        Route::get('/report-card-designs', Exams\ReportCardDesigns::class)->middleware('can:results.manage')->name('report-card-designs');
        Route::get('/report-card-designs/{template}/preview', [ReportCardDesignController::class, 'preview'])->middleware('can:results.manage')->name('report-card-designs.preview');
        // Built on the reports queue; the link is signed and expires.
        Route::get('/results/files/{file}', [ReportCardController::class, 'file'])
            ->middleware(['signed', 'can:exams.results'])
            ->name('results.file');
    });

    // Which subjects a student chooses rather than simply takes.
    Route::get('/academics/optional-subjects', Academics\OptionalSubjects::class)->middleware('can:academics.optionals')->name('academics.optionals');

    // The end of the year: the whole school moves up a class, and the year
    // that is finished is closed behind it.
    Route::get('/academics/promotion', Academics\Rollover::class)->middleware('can:sessions.rollover')->name('academics.rollover');

    // What a timetable is built from, one screen per job: the subjects and
    // teachers of each class, and each teacher's load. Bell timings and rooms
    // are school set-up, under settings.
    Route::prefix('timetable')->name('timetable.')->group(function () {
        Route::get('/', Timetable\Routine::class)->middleware('can:timetable.view')->name('routine');
        // Generating rewrites the whole school's week: set-up, not reading.
        Route::get('/generate', Timetable\RoutineGenerator::class)->middleware('can:timetable.setup')->name('generate');
        Route::get('/setup', Timetable\TimetableSetup::class)->middleware('can:timetable.setup')->name('setup');
        Route::get('/teachers', Timetable\TeacherLoads::class)->middleware('can:timetable.teachers')->name('teachers');
    });

    Route::get('/staff', StaffList::class)->middleware('can:staff.view')->name('staff.index');
    // Applications, balances and the kinds of leave the school gives - one
    // screen, because the office does all three in the same sitting.
    Route::get('/staff/leave', Staff\Leave::class)->middleware('can:leave.manage')->name('staff.leave');
    Route::get('/staff/create', StaffForm::class)->middleware('can:staff.view')->name('staff.create');
    // Identity cards (M14-05): the screen, and the PDF it opens.
    Route::get('/staff/id-cards', IdCards\StaffCards::class)->middleware('can:staff.id-cards')->name('staff.id-cards');
    Route::get('/staff/id-cards/print', [IdCardController::class, 'staff'])->middleware('can:staff.id-cards')->name('staff.id-cards.print');
    Route::get('/staff/{staff}/edit', StaffForm::class)->middleware('can:staff.view')->name('staff.edit');

    Route::get('/students', StudentList::class)->middleware('can:students.view')->name('students.index');
    Route::get('/students/create', StudentForm::class)->middleware('can:students.view')->name('students.create');
    Route::get('/students/id-cards', IdCards\StudentCards::class)->middleware('can:students.id-cards')->name('students.id-cards');
    Route::get('/students/id-cards/print', [IdCardController::class, 'students'])->middleware('can:students.id-cards')->name('students.id-cards.print');
    Route::get('/students/{student}/edit', StudentForm::class)->middleware('can:students.view')->name('students.edit');
    // Parents, one per family: change them once for every child.
    Route::get('/parents', ParentList::class)->middleware('can:parents.view')->name('parents.index');

    // Setting the school's fees up: what it charges for, when it falls due,
    // and how much for whom. Nothing is charged until the last step publishes
    // (M08-22).
    Route::get('/fees/setup', Fees\FeeSetup::class)->middleware('can:fees.setup')->name('fees.setup');

    // The counter, and the receipt it hands over.
    Route::get('/fees/collect', Fees\CollectFees::class)->middleware('can:fees.collect')->name('fees.collect');
    // Who owes what, and for how long.
    Route::get('/fees/dues', Fees\FeeDues::class)->middleware('can:fees.dues')->name('fees.dues');
    Route::get('/fees/concessions', Fees\Concessions::class)->middleware('can:fees.concession')->name('fees.concessions');

    // One student's record, and the four ways to change it: waive, adjust,
    // write off, refund. Each its own ability and its own reason.
    Route::get('/fees/students/{student}', Fees\StudentLedger::class)->middleware('can:fees.dues')->name('fees.student');
    Route::get('/fees/receipts/{receipt}', [FeeReceiptController::class, 'show'])
        ->middleware('can:fees.collect')
        ->name('fees.receipt');

    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/school', SchoolProfile::class)->middleware('can:settings.school')->name('school');
        Route::get('/classes', ClassMaster::class)->middleware('can:classes.manage')->name('classes');
        Route::get('/sections', SectionMaster::class)->middleware('can:sections.manage')->name('sections');
        Route::get('/subjects', SubjectMaster::class)->middleware('can:subjects.manage')->name('subjects');
        Route::get('/sessions', AcademicSessionMaster::class)->middleware('can:settings.sessions')->name('sessions');
        Route::get('/roles', RoleMaster::class)->middleware('can:settings.roles')->name('roles');
        // Who may open which page. Admin, principal and super admin.
        Route::get('/permissions', Settings\Permissions::class)->middleware('can:settings.permissions')->name('permissions');
        Route::get('/appearance', Settings\Appearance::class)->middleware('can:settings.appearance')->name('appearance');
        Route::get('/lists', LookupMaster::class)->middleware('can:settings.lists')->name('lists');
        // Who did what, when, on which screen. Read-only by construction.
        Route::get('/activity', Settings\ActivityLog::class)->middleware('can:settings.activity')->name('activity');
        // Every word the application says. Super admin only, and the component
        // asks the role again for itself (M23-01).
        Route::get('/content', Settings\ContentMaster::class)->middleware('can:settings.content')->name('content');
        // Saving a rewording from the page it is on, rather than from the list.
        Route::post('/content/inline', [UiTextController::class, 'update'])->middleware('can:settings.content')->name('content.inline');
        Route::post('/content/restore', [UiTextController::class, 'restore'])->middleware('can:settings.content')->name('content.restore');
        // What the board means for results, dated (M01-05, ADR-019).
        Route::get('/board', BoardProfile::class)->middleware('can:settings.board')->name('board');
        Route::get('/holidays', Attendance\HolidayList::class)->middleware('can:settings.holidays')->name('holidays');
        Route::get('/bell-timings', Timetable\BellTimings::class)->middleware('can:settings.bell-timings')->name('bell-timings');
        Route::get('/rooms', Timetable\RoomList::class)->middleware('can:settings.rooms')->name('rooms');
    });

    // Private documents are streamed through the app, never served from public/.
    Route::get('/documents/{document}', [DocumentController::class, 'show'])->middleware('can:students.view')->name('files.show');
    // Checks parents.view or students.view itself: either page shows the face.
    Route::get('/guardian-photos/{guardian}', [DocumentController::class, 'guardianPhoto'])->name('files.guardian');
    Route::get('/staff-documents/{document}', [DocumentController::class, 'staffDocument'])->middleware('can:staff.view')->name('files.staff');
});
