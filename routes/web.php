<?php

use App\Http\Controllers\AdmissionFileController;
use App\Http\Controllers\AdmitCardController;
use App\Http\Controllers\AdmitCardPdfController;
use App\Http\Controllers\Auth\FirstPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OwnerSsoController;
use App\Http\Controllers\AutoBackupController;
use App\Http\Controllers\CharacterCertificateController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ChatLogFileController;
use App\Http\Controllers\ChildLeaveAttachmentController;
use App\Http\Controllers\ComplaintFileController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ExamCardController;
use App\Http\Controllers\ExamExportController;
use App\Http\Controllers\ExamSheetController;
use App\Http\Controllers\FaceKioskController;
use App\Http\Controllers\FacePhotoController;
use App\Http\Controllers\FeeDemandSlipController;
use App\Http\Controllers\FeePaymentTemplateController;
use App\Http\Controllers\FeeReceiptController;
use App\Http\Controllers\FeeSheetTemplateController;
use App\Http\Controllers\GalleryPlayerController;
use App\Http\Controllers\HomeworkAttachmentController;
use App\Http\Controllers\IdCardController;
use App\Http\Controllers\LeaveAttachmentController;
use App\Http\Controllers\LibraryStickerController;
use App\Http\Controllers\LwtcReceiptController;
use App\Http\Controllers\NoticeAttachmentController;
use App\Http\Controllers\PayrollExportController;
use App\Http\Controllers\PayslipController;
use App\Http\Controllers\PrintSettingController;
use App\Http\Controllers\PrintViewController;
use App\Http\Controllers\ProfilePhotoController;
use App\Http\Controllers\PublicAdmissionController;
use App\Http\Controllers\QueueTickController;
use App\Http\Controllers\ReportCardController;
use App\Http\Controllers\ReportCardDesignController;
use App\Http\Controllers\SmartClass\ElibraryBookController;
use App\Http\Controllers\SmartClass\ElibraryDocumentController;
use App\Http\Controllers\SmartClass\ElibraryManageController;
use App\Http\Controllers\SmartClass\ElibrarySubjectIconController;
use App\Http\Controllers\SmartClass\GameManageController;
use App\Http\Controllers\SmartClass\GamePreviewController;
use App\Http\Controllers\StaffAttendanceSampleController;
use App\Http\Controllers\StaffImportController;
use App\Http\Controllers\StudentAttendanceSampleController;
use App\Http\Controllers\StudentHistoryController;
use App\Http\Controllers\StudentImportController;
use App\Http\Controllers\TransferCertificateController;
use App\Http\Controllers\UiTextController;
use App\Http\Controllers\VisitorController;
use App\Http\Middleware\EnsureAnyAbility;
use App\Livewire\Academics;
use App\Livewire\Account\MyProfile;
use App\Livewire\Admissions;
use App\Livewire\Attendance;
use App\Livewire\Chat\ChatPage;
use App\Livewire\Communication;
use App\Livewire\Dashboard;
use App\Livewire\Exams;
use App\Livewire\Fees;
use App\Livewire\FrontDesk;
use App\Livewire\Homework;
use App\Livewire\IdCards;
use App\Livewire\ImportChanges;
use App\Livewire\Library;
use App\Livewire\NotificationCenter;
use App\Livewire\ParentList;
use App\Livewire\Parents;
use App\Livewire\Payroll;
use App\Livewire\Reports;
use App\Livewire\Reports\ElibraryReport;
use App\Livewire\Settings;
use App\Livewire\Settings\AcademicSessionMaster;
use App\Livewire\Settings\BoardProfile;
use App\Livewire\Settings\ClassMaster;
use App\Livewire\Settings\LookupMaster;
use App\Livewire\Settings\RoleMaster;
use App\Livewire\Settings\SchoolProfile;
use App\Livewire\Settings\SectionMaster;
use App\Livewire\Settings\SubjectMaster;
use App\Livewire\SmartClass\ComingSoon;
use App\Livewire\SmartClass\Elibrary;
use App\Livewire\SmartClass\Elibrary\Manage;
use App\Livewire\SmartClass\Games\GamesPage;
use App\Livewire\SmartClass\Games\Manage as ManageGames;
use App\Livewire\Staff;
use App\Livewire\Staff\StaffLogins;
use App\Livewire\StaffForm;
use App\Livewire\StaffImports;
use App\Livewire\StaffList;
use App\Livewire\StudentForm;
use App\Livewire\StudentImports;
use App\Livewire\StudentList;
use App\Livewire\Students;
use App\Livewire\Timetable;
use App\Livewire\TodoList;
use App\Support\Access\SplitPages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

Route::get('/clear-system', function () {

    if (function_exists('opcache_reset')) {
        opcache_reset();
    }

    Artisan::call('optimize:clear');
    Artisan::call('config:cache');
    Artisan::call('route:cache');

    return 'Optimization and cache clearing complete!';
});

Route::get('/', fn () => redirect()->route('dashboard'));

Route::get('/school-logo', [DocumentController::class, 'logo'])->name('files.logo');

// The cron link (owner, 2026-11-18): the host gives FTP only, so an online
// cron service opens this every minute; it moves daily tasks and the queue
// (a big fee payments import) with nobody on the website. The key is the proof.
Route::get('/queue/tick/{key}', QueueTickController::class)
    ->middleware('throttle:30,1')
    ->where('key', '[a-f0-9]{32}')
    ->name('queue.tick');
/*
| /licence and its forms are registered by the insidedigit/erp-licence
| package itself (packages/insidedigit/erp-licence/routes/web.php).
*/

Route::get('/school-print-header', [DocumentController::class, 'printHeader'])->middleware('auth')->name('files.print-header');

Route::get('/public-files/{path}', [DocumentController::class, 'publicFile'])
    ->where('path', '.*')
    ->name('files.public');

Route::get('/homework-files/{homework}', HomeworkAttachmentController::class)
    ->middleware(['signed', 'throttle:60,1'])
    ->name('homework.attachment');

Route::get('/leave-note-files/{note}', ChildLeaveAttachmentController::class)
    ->middleware(['signed', 'throttle:60,1'])
    ->name('child-leave.attachment');

// One child's admit card as a PDF, for the parents' app (AdmitCardService::pdfUrl).
Route::get('/admit-card-files/{exam}/{student}', AdmitCardPdfController::class)
    ->middleware(['signed', 'throttle:60,1'])
    ->whereNumber(['exam', 'student'])
    ->name('admit-card.child-pdf');

Route::get('/leave-files/{leaveRequest}', LeaveAttachmentController::class)
    ->middleware(['signed', 'throttle:60,1'])
    ->whereNumber('leaveRequest')
    ->name('leave.attachment');

Route::get('/notice-files/{notice}', NoticeAttachmentController::class)
    ->middleware(['signed', 'throttle:60,1'])
    ->name('notice.attachment');

Route::prefix('admission')->name('admission.')->middleware('throttle:60,1')->group(function () {
    Route::get('/', [PublicAdmissionController::class, 'landing'])->name('landing');
    Route::get('/apply', Admissions\ApplyForm::class)->name('apply');
    Route::get('/status', [PublicAdmissionController::class, 'status'])->name('status');
    Route::get('/acknowledgement', [PublicAdmissionController::class, 'acknowledgement'])->name('acknowledgement');
    Route::get('/paper-form', [PublicAdmissionController::class, 'paperForm'])->name('paper-form');
    Route::get('/documents/{document}', [PublicAdmissionController::class, 'document'])->name('document');
    Route::post('/resume', [PublicAdmissionController::class, 'resumeLookup'])->middleware('throttle:10,1')->name('resume.lookup');
    Route::get('/resume/{token}', [PublicAdmissionController::class, 'resumeLink'])->where('token', '[A-Za-z0-9]{20,80}')->name('resume');
    Route::post('/leave', [PublicAdmissionController::class, 'leave'])->name('leave');
});

// An open page's "am I still signed in?" - outside 'auth', so a signed-out
// page gets a 401 to act on, not a redirect.
Route::get('/session/check', [LoginController::class, 'check'])->middleware('throttle:30,1')->name('session.check');

// One-click sign-in from the Owner Portal: outside 'guest' and 'auth', since
// it replaces whoever is signed in on this browser. CSRF-exempt
// (bootstrap/app.php) - the token's signature is the proof.
Route::post('/sso/owner', OwnerSsoController::class)->middleware('throttle:owner-sso')->name('sso.owner');

// A game's web Preview (smart-class-games-plan.md 9.2a, 9.3): the whole web
// group is taken off - no session, no cookie, no sign-in, no CSRF - so a game
// from outside the school never runs next to the ERP's login. The signed
// token in the address is the proof (GamePreviewToken, which also re-checks
// the games tick, and so the smart_games licence). An inactive licence is
// still refused: the licence package's own route guard steps in for a route
// without its middleware.
Route::get('/smart-class/games/preview/{token}/{path?}', GamePreviewController::class)
    ->where('token', '[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+')
    ->where('path', '.*')
    ->withoutMiddleware('web')
    ->name('smartclass.games.preview');

// The mobile app's Gallery video player (GalleryPlayerController): YouTube
// plays only when a real site embeds it, so the app opens this page in its
// web view. No session, cookie or sign-in - the web group is taken off; the
// licence package's route guard still refuses an inactive licence.
Route::get('/gallery/player/{video}', GalleryPlayerController::class)
    ->where('video', '[A-Za-z0-9_-]{11}')
    ->middleware('throttle:120,1')
    ->withoutMiddleware('web')
    ->name('gallery.player');

// The same page for an MP4 post: the token is GalleryMedia::playerToken().
Route::get('/gallery/player/file/{media}/{token}', [GalleryPlayerController::class, 'file'])
    ->whereNumber('media')
    ->where('token', '[a-f0-9]{32}')
    ->middleware('throttle:120,1')
    ->withoutMiddleware('web')
    ->name('gallery.player.file');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function () {
    // A report's printable view, kept by a Livewire screen (PrintablePdf::printLater).
    Route::get('/print/{token}', PrintViewController::class)
        ->where('token', '[A-Za-z0-9]{40}')->name('print-view');
    // A report's print settings saved for the school from its print view.
    Route::post('/print-settings', [PrintSettingController::class, 'store'])->name('print-settings.store');

    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/dashboard', Dashboard::class)->name('dashboard');
    Route::get('/todos', TodoList::class)->middleware('can:todo.use')->name('todos.index');
    // Everybody has notifications, so like the dashboard it needs only a login.
    Route::get('/notifications', NotificationCenter::class)->name('notifications.index');
    // Staff chat (staff-chat-plan.md 3.2): staff with chat.use, while the
    // licence has the staff_chat module (LicenseModules).
    Route::get('/chat', ChatPage::class)->middleware('can:chat.use')->name('chat.index');
    // What is new for this person: the Chat page's script asks every few
    // seconds (staff-chat-plan.md 8.1).
    Route::get('/chat/poll', [ChatController::class, 'poll'])->middleware('can:chat.use')->name('chat.poll');
    // Files (staff-chat-plan.md 9): sending needs chat.send_files as well
    // (ChatFiles checks it); a download only for somebody who is or was in
    // that chat. A group's photo the same way.
    Route::post('/chat/conversations/{conversation}/files', [ChatController::class, 'sendFiles'])->middleware('can:chat.use')->whereNumber('conversation')->name('chat.send-files');
    Route::get('/chat/files/{file}', [ChatController::class, 'file'])->middleware('can:chat.use')->whereNumber('file')->name('chat.file');
    Route::get('/chat/groups/{conversation}/photo', [ChatController::class, 'groupPhoto'])->middleware('can:chat.use')->whereNumber('conversation')->name('chat.group-photo');
    // A staff member's photo, for anybody with chat.use (the staff file route needs staff.view).
    Route::get('/chat/people/{user}/photo', [ChatController::class, 'personPhoto'])->middleware('can:chat.use')->whereNumber('user')->name('chat.person-photo');

    /*
    | Entry, reports and set-up are separate screens under separate prefixes on
    | purpose: a teacher marks, the office reads the month, an admin declares
    | holidays. Each is its own menu entry, so a role can be given one without
    | the others when abilities land (M01-09) - a route group per ability.
    */
    // The phone browser kiosk is switched off (staff-face-desk-contract.md 5):
    // face attendance runs on Face Desk (/api/v1/face-desk). The menu's page
    // keeps its tick (attendance.staff.face is ticked on Permissions from it)
    // and says where face attendance went; every other kiosk address is 410.
    Route::prefix('face-kiosk')->name('face-kiosk')->middleware('throttle:240,1')->group(function () {
        Route::get('/', [FaceKioskController::class, 'index'])->middleware('can:attendance.staff.face');
        Route::any('/{any}', [FaceKioskController::class, 'gone'])->where('any', '.*')->name('.gone');
    });

    Route::prefix('attendance')->name('attendance.')->group(function () {
        Route::get('/', Attendance\StudentAttendance::class)->middleware('can:attendance.mark')->name('index');
        Route::get('/staff', Attendance\StaffAttendance::class)->middleware('can:attendance.staff.mark')->name('staff');
        // A staff member's own month on the website, as on the app (owner, 2026-12-15).
        Route::get('/mine', Attendance\MyAttendance::class)->middleware('can:attendance.own')->name('mine');
        // Attendance from Excel (owner, 2026-11-09), each with its sample file.
        Route::get('/import', Attendance\StudentAttendanceImport::class)->middleware('can:attendance.mark')->name('import');
        Route::get('/import/sample', StudentAttendanceSampleController::class)->middleware('can:attendance.mark')->name('import.sample');
        Route::get('/staff/import', Attendance\StaffAttendanceImport::class)->middleware('can:attendance.staff.mark')->name('staff.import');
        Route::get('/staff/import/sample', StaffAttendanceSampleController::class)->middleware('can:attendance.staff.mark')->name('staff.import.sample');
        // Parents' leave notes for their children: the class teacher decides.
        Route::get('/leave-notes', Attendance\ChildLeaveList::class)->middleware('can:attendance.child-leave')->name('child-leave');

        // Face attendance desks (staff-face-desk-contract.md 5): approve or
        // stop the Face Desk computers, and who still has to register a face.
        // The address and the tick kept the old QR page's names.
        Route::get('/face-qr', Attendance\FaceAttendanceQr::class)->middleware('can:attendance.face.qr')->name('face-qr');
        // The photos of the Face attendance log.
        Route::get('/face-photo/{scan}', [FacePhotoController::class, 'scan'])->middleware('can:reports.attendance.face-log')->whereNumber('scan')->name('face-photo');
        Route::get('/face-template-photo/{template}', [FacePhotoController::class, 'template'])
            ->middleware(EnsureAnyAbility::class.':attendance.face.enrol,reports.attendance.face-log')->whereNumber('template')->name('face-template-photo');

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
        // Staff attendance by location: In / out log, Missing check-out, Time outside school.
        // Its own tick, nobody's by default (staff-location-attendance-contract.md 1, 5).
        Route::get('/attendance/location', Reports\StaffLocationReports::class)->middleware('can:reports.attendance.location-log')->name('attendance.location');
        // Staff face attendance log: every kiosk scan with its photo, refused
        // kiosk starts. Its own tick (staff-face-kiosk-contract.md 1, 4).
        if (class_exists(Reports\StaffFaceReports::class)) {
            Route::get('/attendance/face', Reports\StaffFaceReports::class)->middleware('can:reports.attendance.face-log')->name('attendance.face');
        }
        // Receipts over a date range. Rides on Fee dues' ability: whoever may
        // read who owes may read what came in.
        Route::get('/fees/collection', Reports\FeeCollectionReport::class)->middleware('can:fees.dues')->name('fees.collection');
        // Unpaid instalments, and only the late ones: a permission each (owner, 2026-12-03).
        Route::get('/fees/dues', Reports\FeeDuesReport::class)->middleware('can:reports.fees.dues')->name('fees.dues');
        Route::get('/fees/defaulters', Reports\FeeDefaultersReport::class)->middleware('can:reports.fees.defaulters')->name('fees.defaulters');
        // Each student's year: one-time heads, every instalment, balance. Same ability.
        // The same receipts split by fee head, student by student under each class, or class by class. Same ability.
        Route::get('/fees/transactions', Reports\FeeTransactionReport::class)->middleware('can:reports.fees.transactions')->name('fees.transactions');
        Route::get('/fees/head-wise', Reports\FeeHeadWiseCollection::class)->middleware('can:fees.dues')->name('fees.head-wise');
        Route::get('/fees/summary', Reports\FeeCollectionSummary::class)->middleware('can:fees.dues')->name('fees.summary');
        // What the school let students off: concessions and waivers, same ability.
        Route::get('/fees/concessions', Reports\FeeConcessionReport::class)->middleware('can:fees.dues')->name('fees.concessions');
        // Dues closed with "TC taken" on Collect fees, same ability.
        Route::get('/fees/tc-adjustments', Reports\TcFeeAdjustmentReport::class)->middleware('can:fees.dues')->name('fees.tc-adjustments');
        // Receipts whose payment mode was changed after issue (owner, 2026-11-20), same ability.
        Route::get('/fees/mode-changes', Reports\ReceiptModeChanges::class)->middleware('can:fees.dues')->name('fees.mode-changes');
        Route::get('/fees/deleted', Reports\DeletedFees::class)->middleware('can:reports.fees.deleted')->name('fees.deleted');
        // Who asks the chatbot, and how often it could answer.
        // Students split by one detail of Incomplete data, class by class,
        // with a drill-down. Rides on Incomplete data's ability.
        Route::get('/students/class-wise', Reports\StudentClassWiseReport::class)->middleware('can:students.incomplete')->name('students.classwise');
        Route::get('/chatbot-usage', Reports\ChatbotUsageReport::class)->middleware('can:reports.chatbot')->name('chatbot.usage');
        // Which E-library PDFs were opened, how often, by whom (smart-class-elibrary-plan.md 9.5).
        Route::get('/elibrary', ElibraryReport::class)->middleware('can:elibrary.reports')->name('elibrary');
        // Who played which game, how often, best and last score (smart-class-games-plan.md 9.4).
        Route::get('/games', Reports\GameReport::class)->middleware('can:games.report')->name('games');
        Route::get('/attendance', fn () => request('for') === 'staff'
            ? redirect()->route('reports.attendance.staff', request()->except('for', 'report'))
            : redirect()->route('reports.attendance.students', request()->query()))->name('attendance');
    });

    Route::get('/notices', fn (Request $request) => redirect()->route('notifications.index', array_filter([
        'show' => 'notices',
        'notice' => $request->integer('notice') ?: null,
    ])))->middleware('can:notices.view')->name('notices.index');
    Route::get('/communication/notices', Communication\NoticeBoard::class)
        ->middleware('can:notices.manage')
        ->name('communication.notices');
    // Gallery (gallery-plan.md 3): the school's photo and YouTube posts.
    // gallery.view sees the feed and saves posts; gallery.manage adds
    // create, edit and remove (checked again on every action).
    Route::get('/communication/gallery', Communication\Gallery::class)
        ->middleware('can:gallery.view')
        ->name('communication.gallery');

    Route::get('/homework', Homework\HomeworkList::class)
        ->middleware('can:homework.view')
        ->name('homework.index');

    // E-library, the read screen (smart-class-elibrary-plan.md 9.3; E7.1-E7.8).
    // The page needs elibrary.view. A PDF, its viewer and its cover are
    // checked one by one in the controller (ElibraryScope: read it or manage
    // it) - a removed PDF is 404, somebody else's 403.
    Route::get('/smart-class/elibrary', Elibrary::class)
        ->middleware('can:elibrary.view')
        ->name('smartclass.elibrary');
    Route::prefix('smart-class/elibrary/documents/{document}')->whereNumber('document')->name('smartclass.elibrary.')
        ->controller(ElibraryDocumentController::class)->group(function () {
            Route::get('/', 'show')->name('document');
            Route::get('/file', 'file')->middleware('throttle:120,1')->name('file');
            Route::get('/cover', 'cover')->name('cover');
        });

    // Manage E-library (smart-class-elibrary-plan.md 3.3, 9.2; E13.4-E13.6):
    // classes and subjects need smartclass.subjects, class subjects' chapters
    // and PDFs elibrary.manage, general subjects' elibrary.general - the page
    // opens with any and shows only the tab(s) the person has. Its own look
    // at a PDF and its cover is for whoever may manage that PDF (checked in
    // the controller), and is not counted as a read.
    Route::get('/smart-class/elibrary/manage', Manage::class)
        ->middleware(EnsureAnyAbility::class.':elibrary.manage,elibrary.general,smartclass.subjects')
        ->name('smartclass.elibrary.manage');
    Route::prefix('smart-class/elibrary/manage/documents/{document}')->whereNumber('document')->name('smartclass.elibrary.manage.')
        ->middleware(EnsureAnyAbility::class.':elibrary.manage,elibrary.general')
        ->controller(ElibraryManageController::class)->group(function () {
            Route::get('/file', 'file')->name('file');
            Route::get('/cover', 'cover')->name('cover');
        });
    // Book zip upload (elibrary-flipbook-plan.md 5.2, 14.3): the browser opens
    // the zip and sends book.json, then the pages 10 at a time. JSON replies;
    // a refusal is 422 {message, errors}. Whoever may manage the book is
    // checked in ElibraryBooks; the page route feeds the Check contents thumbnails.
    Route::prefix('smart-class/elibrary/manage/books')->name('smartclass.elibrary.manage.books.')
        ->middleware(EnsureAnyAbility::class.':elibrary.manage,elibrary.general')
        ->controller(ElibraryBookController::class)->group(function () {
            Route::post('/', 'start')->middleware('throttle:30,1')->name('start');
            Route::post('/{document}/pages', 'pages')->whereNumber('document')->middleware('throttle:240,1')->name('pages');
            Route::get('/{document}/status', 'status')->whereNumber('document')->name('status');
            Route::post('/{document}/parts', 'parts')->whereNumber('document')->middleware('throttle:30,1')->name('parts');
            Route::get('/{document}/pages/{n}', 'page')->whereNumber(['document', 'n'])->middleware('throttle:600,1')->name('page');
        });

    // A subject's logo (plan 3.3, E14.1): for readers and for whoever
    // manages the E-library; who sees which subject is checked in the
    // controller. 404 when the subject has no logo (the page draws the book).
    Route::get('/smart-class/elibrary/subjects/{subject}/icon', ElibrarySubjectIconController::class)
        ->whereNumber('subject')
        ->middleware(EnsureAnyAbility::class.':elibrary.view,elibrary.manage,elibrary.general,smartclass.subjects')
        ->name('smartclass.elibrary.subject-icon');

    // Smart class -> Subjects was folded into Manage E-library (plan 3.3,
    // E13.6); an old bookmark lands there.
    Route::redirect('/smart-class/subjects', '/smart-class/elibrary/manage');
    // Games (smart-class-games-plan.md 7 Q1, 9.3): "Coming soon" until a
    // game is there for the person, then a page saying games play in the
    // phone app. Games are never played on the website.
    Route::get('/smart-class/games', GamesPage::class)
        ->middleware('can:games.view')
        ->name('smartclass.games');
    // Manage Games: class books need games.manage, general books
    // games.general - the page opens with either and shows only its tab(s).
    Route::get('/smart-class/games/manage', ManageGames::class)
        ->middleware(EnsureAnyAbility::class.':games.manage,games.general')
        ->name('smartclass.games.manage');
    Route::get('/smart-class/games/manage/{game}/cover', [GameManageController::class, 'cover'])
        ->whereNumber('game')
        ->middleware(EnsureAnyAbility::class.':games.manage,games.general')
        ->name('smartclass.games.manage.cover');
    // Quiz: "Coming soon" until there is content (plan 11.0).
    Route::get('/smart-class/quiz', ComingSoon::class)
        ->middleware('can:quiz.view')->defaults('module', 'quiz')
        ->name('smartclass.quiz');

    Route::prefix('exams')->name('exams.')->group(function () {
        Route::get('/', Exams\ExamList::class)->middleware('can:exams.setup')->name('index');
        Route::get('/marks', Exams\MarkDistribution::class)->middleware('can:exams.marks')->name('marks');
        Route::get('/entry', Exams\MarksEntry::class)->middleware('can:exam.marks.enter')->name('entry');
        // The marks register: a section's students down, every subject
        // across - with who is behind (summary) and who typed what (log).
        Route::get('/register', Exams\MarksRegister::class)->middleware('can:exam.marks.register')->name('register');
        Route::get('/register/summary', Exams\MarksRegisterSummary::class)->middleware('can:exam.marks.register')->name('register.summary');
        Route::get('/register/log', Exams\MarksRegisterLog::class)->middleware('can:exam.marks.register')->name('register.log');
        // Days attended out of days counted, for the report card: from Student
        // attendance, corrected by hand where the register is wrong.
        Route::get('/attendance', Exams\AttendanceDays::class)->middleware('can:exam.attendance')->name('attendance');
        Route::get('/subjects', Exams\ExamSubjects::class)->middleware('can:exams.papers')->name('subjects');
        Route::get('/grades', Exams\GradeScales::class)->middleware('can:exams.grades')->name('grades');
        Route::get('/seating', Exams\SeatPlan::class)->middleware('can:exams.seating')->name('seating');
        // Admit cards: each subject's date, time and room for a class and
        // section, and the cards printed from them.
        Route::get('/admit-cards', Exams\AdmitCards::class)->middleware('can:exams.admit-cards')->name('admit-cards');
        Route::get('/admit-cards/print', [AdmitCardController::class, 'print'])->middleware('can:exams.admit-cards')->name('admit-cards.print');
        Route::get('/results', Exams\Results::class)->middleware('can:exams.results')->name('results');
        Route::get('/results/{result}/report-card', [ReportCardController::class, 'show'])->middleware('can:exams.results')->name('results.card');
        Route::get('/results/setups/{setup}/report-cards', [ReportCardController::class, 'bulk'])->middleware('can:exams.results')->name('results.cards');
        // The office's own sheets: the class on one page, and the year on one
        // line a student.
        Route::get('/results/setups/{setup}/tabulation', [ReportCardController::class, 'tabulation'])->middleware('can:exams.results')->name('results.tabulation');
        Route::get('/results/consolidated', [ReportCardController::class, 'consolidated'])->middleware('can:exams.results')->name('results.consolidated');
        // Exam reports (docs/reference/sophia-exam-reports.md): one screen to
        // pick a report, and the prints and downloads it opens - each worked
        // out from the marks by ExamSheetService.
        // A page a report (owner, 2026-09-30): the same screen, told which by
        // `report`. The old single page's address goes to the first.
        Route::redirect('/reports', '/exams/report/all-class')->name('reports');
        foreach (['all-class', 'marksheet', 'ia-9-10', 'combine', 'cards', 'udise', 'toolsheets', 'tabulation', 'notes', 'rules'] as $page) {
            // Each page its own tick (SplitPages, owner 2026-12-12).
            Route::get('/report/'.$page, Exams\ExamReports::class)->middleware('can:'.SplitPages::examPage($page))
                ->defaults('page', $page)->name('report.'.$page);
        }
        // The sheet's own page tick is checked in the controller (SplitPages).
        Route::get('/reports/sheets/{kind}', [ExamSheetController::class, 'show'])
            ->whereIn('kind', ['all-class', 'ia-9-10', 'combine', 'marksheet'])->name('reports.sheet');
        // A report card prints from the layout set for the student's class
        // (Report layouts) - there is no fixed card any more (owner, 2026-09-30).
        Route::get('/reports/cards', [ExamCardController::class, 'show'])->middleware('can:exams.report.cards')->name('reports.card');
        // Report layouts: the school's card uploaded as it is printed, and each
        // value dragged to its place on it. Edit only.
        Route::get('/report/layouts', Exams\ReportLayouts::class)->middleware('can:exams.reports:edit')->name('report.layouts');
        // Report layouts (Edit) and Report cards both show these; checked in the controller.
        Route::get('/report/layouts/{layout}/page/{page}', [ExamCardController::class, 'page'])
            ->whereNumber('page')->name('report.layouts.page');
        // A layout, or a built-in sample, filled with a made-up student.
        Route::get('/report/layouts/{layout}/preview', [ExamCardController::class, 'preview'])
            ->whereNumber('layout')->name('report.layouts.preview');
        Route::get('/report/layouts/samples/{sample}/preview', [ExamCardController::class, 'samplePreview'])
            ->where('sample', '[a-z0-9-]+')->name('report.layouts.sample-preview');
        Route::get('/reports/udise', [ExamExportController::class, 'udise'])->middleware('can:exams.report.udise')->name('reports.udise');
        Route::get('/reports/toolsheet/{kind}', [ExamExportController::class, 'toolsheet'])->middleware('can:exams.report.toolsheets')
            ->whereIn('kind', ['subject', 'grade', 'domain'])->name('reports.toolsheet');
        // The old year toolsheets, Class 9 subject-wise sheet and Students
        // Tabulation Report (owner, 2026-12-04), as PDF or Excel.
        // Tabulation or a toolsheet: the tick is checked in the controller (SplitPages::examPrint).
        Route::get('/reports/print/{kind}', [ExamExportController::class, 'printSheet'])
            ->whereIn('kind', ['year-marks', 'year-grades', 'theory-practical', 'tabulation', 'filled-pt'])->name('reports.print');
        // Monthly sheets a class teacher fills by hand (owner, 2026-12-09):
        // the page to pick the class and month, and the sheet it opens.
        foreach (['academic', 'activity'] as $page) {
            Route::get('/report/'.$page, Exams\MonthlySheets::class)->middleware('can:exams.report.'.$page)
                ->defaults('kind', $page)->name('report.'.$page);
        }
        // The Academic or Activity sheet's tick is checked in the controller.
        Route::get('/reports/monthly/{kind}', [ExamExportController::class, 'monthly'])
            ->whereIn('kind', ['academic', 'activity'])->name('reports.monthly');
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
    // Class and subject teachers of every section: the one place they are set.
    Route::get('/academics/class-teachers', Academics\ClassTeachers::class)->middleware('can:academics.teachers')->name('academics.teachers');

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
    // The export's sheet, read back on the imports queue.
    Route::get('/staff/import', StaffImports::class)->middleware('can:staff.view')->name('staff.import');
    Route::get('/staff/import/{import}/not-imported', [StaffImportController::class, 'rejects'])
        ->middleware(['signed', 'can:staff.view'])
        ->name('staff.import.rejects');
    // Whose data each student or staff import added or changed, and what.
    // Checks students.view or staff.view itself: a tab per register allowed.
    Route::get('/imports/changes', ImportChanges::class)->name('imports.changes');
    // Identity cards (M14-05): the screen, and the PDF it opens.
    Route::get('/staff/id-cards', IdCards\StaffCards::class)->middleware('can:staff.id-cards')->name('staff.id-cards');
    Route::get('/staff/id-cards/print', [IdCardController::class, 'staff'])->middleware('can:staff.id-cards')->name('staff.id-cards.print');
    // What staff records still lack, designation by designation, and the
    // people behind each count, where the gap is filled in.
    Route::get('/staff/order', Staff\StaffOrder::class)->middleware('can:staff.order')->name('staff.order');
    Route::get('/staff/incomplete', Staff\IncompleteData::class)->middleware('can:staff.incomplete')->name('staff.incomplete');
    Route::get('/staff/incomplete/staff', Staff\MissingData::class)->middleware('can:staff.incomplete')->name('staff.incomplete.list');
    Route::get('/staff/{staff}/edit', StaffForm::class)->middleware('can:staff.view')->name('staff.edit');
    // Their sign-in: email, role, password, or no login at all.
    Route::get('/staff/{staff}/login', Staff\LoginAccess::class)->middleware('can:staff.logins')->name('staff.login');

    // Payroll (M16, docs/design/payroll-module.md §16.3). Reading the sheets
    // and payslips is payroll.view; setting salaries and approving the
    // month's deductions are pages of their own, each behind its ability.
    Route::prefix('payroll')->name('payroll.')->group(function () {
        Route::get('/', Payroll\PayrollRuns::class)->middleware('can:payroll.view')->name('index');
        Route::get('/runs/{run}', Payroll\PayrollRunSheet::class)->middleware('can:payroll.view')->name('run');
        Route::get('/runs/{run}/payslips', [PayslipController::class, 'run'])->middleware('can:payroll.view')->name('payslips');
        Route::get('/setup', Payroll\SalarySetup::class)->middleware('can:payroll.structure')->name('setup');
        Route::get('/deductions', Payroll\DeductionApprovals::class)->middleware('can:payroll.approve_deductions')->name('deductions');
        Route::get('/payslips/{line}', [PayslipController::class, 'show'])->middleware('can:payroll.view')->name('payslip');
        // Phase 2 (§17): advances, paying the government, reports and the bank file.
        // Each its own tick since 2026-12-12 (SplitPages).
        Route::get('/advances', Payroll\StaffAdvances::class)->middleware('can:payroll.advances')->name('advances');
        Route::get('/statutory', Payroll\StatutoryDues::class)->middleware('can:payroll.statutory')->name('statutory');
        Route::get('/reports', Payroll\PayrollReports::class)->middleware('can:payroll.reports')->name('reports');
        Route::get('/reports/{report}/export', [PayrollExportController::class, 'report'])->middleware('can:payroll.reports')->name('export');
        Route::get('/runs/{run}/bank-file', [PayrollExportController::class, 'bankFile'])->middleware('can:payroll.pay')->name('bank-file');
    });

    // The front desk (front-desk-module.md §5, §6): the visitor book and
    // complaints. Licence module `front_desk`.
    Route::prefix('front-desk')->name('frontdesk.')->group(function () {
        Route::get('/visitors', FrontDesk\VisitorBook::class)->middleware('can:frontdesk.visitors')->name('visitors');
        Route::get('/visitors/print', [VisitorController::class, 'register'])->middleware('can:frontdesk.visitors')->name('visitors.print');
        // Every visit between two dates (gate visitor, owner 2026-11-11).
        Route::get('/visitors/report', FrontDesk\VisitorReport::class)->middleware('can:frontdesk.visitors.report')->name('visitors.report');
        Route::get('/visitors/{visitor}/photo', [VisitorController::class, 'photo'])->whereNumber('visitor')->middleware('can:frontdesk.visitors')->name('visitors.photo');
        Route::get('/complaints', FrontDesk\ComplaintList::class)->middleware('can:frontdesk.complaints')->name('complaints');
        // The same page for somebody a complaint was given to - often a
        // teacher without frontdesk.complaints - reached from the bell. No
        // `can:` here: ComplaintScope::mayOpen in mount is the check (a 403
        // for anybody never given one), and ComplaintScope::on keeps every
        // read to the complaints given to them.
        Route::get('/complaints/given-to-me', FrontDesk\ComplaintList::class)->name('complaints.mine');
        Route::get('/complaints/files/{file}', ComplaintFileController::class)->whereNumber('file')->name('complaints.file');
        // Parent appointments (appointments-plan.md §5). `?appointment=<id>`
        // opens one - the bell's and the push's link.
        Route::get('/appointments', FrontDesk\AppointmentList::class)->middleware('can:frontdesk.appointments')->name('appointments');
    });

    // The library (LIBRARY_PLAN.md). Each page behind its own ability; which
    // libraries a person sees on it is Support\Access\LibraryScope's answer.
    Route::prefix('library')->name('library.')->group(function () {
        Route::get('/counter', Library\Counter::class)->middleware('can:library.counter')->name('counter');
        Route::get('/books', Library\Books::class)->middleware('can:library.books')->name('books');
        Route::get('/books/import', Library\BookImports::class)->middleware('can:library.books')->name('import');
        Route::get('/books/stickers', LibraryStickerController::class)->middleware('can:library.books')->name('stickers');
        Route::get('/members', Library\Members::class)->middleware('can:library.members')->name('members');
        Route::get('/overdue', Library\OverdueBooks::class)->middleware('can:library.overdue')->name('overdue');
        // The same page for a class teacher: their own class's late books, read only (§12).
        Route::get('/overdue/my-class', Library\OverdueBooks::class)->middleware('can:library.class-late')->name('class-late');
        // A member of staff's own books, read only (owner, 2026-12-31).
        Route::get('/mine', Library\MyBooks::class)->middleware('can:library.own')->name('mine');
        Route::get('/reports', Library\Reports::class)->middleware('can:library.reports')->name('reports');
        Route::get('/setup', Library\LibrarySetup::class)->middleware('can:library.setup')->name('setup');
    });

    Route::get('/students', StudentList::class)->middleware('can:students.view')->name('students.index');
    Route::get('/students/create', StudentForm::class)->middleware('can:students.view')->name('students.create');
    // The export's sheet, read back on the imports queue.
    Route::get('/students/import', StudentImports::class)->middleware('can:students.view')->name('students.import');
    Route::get('/students/import/{import}/not-imported', [StudentImportController::class, 'rejects'])
        ->middleware(['signed', 'can:students.view'])
        ->name('students.import.rejects');
    // What the records lack, class by class, and the students missing one detail.
    Route::get('/students/incomplete', Students\IncompleteData::class)->middleware('can:students.incomplete')->name('students.incomplete');
    Route::get('/students/incomplete/students', Students\MissingData::class)->middleware('can:students.incomplete')->name('students.incomplete.list');
    Route::get('/students/photographs', Students\Photographs::class)->middleware('can:students.photos')->name('students.photos');
    Route::get('/students/id-cards', IdCards\StudentCards::class)->middleware('can:students.id-cards')->name('students.id-cards');
    Route::get('/students/id-cards/print', [IdCardController::class, 'students'])->middleware('can:students.id-cards')->name('students.id-cards.print');
    // Transfer certificates (M14-02): prepare, issue, the register - and the PDF.
    Route::get('/students/transfer-certificates', Students\TransferCertificates::class)->middleware('can:students.tc')->name('students.tc');
    Route::get('/students/transfer-certificates/{tc}/pdf', [TransferCertificateController::class, 'show'])->middleware('can:students.tc')->name('students.tc.print');
    // Character certificates (M14-04): issue, edit, the register - and the PDF.
    Route::get('/students/character-certificates', Students\CharacterCertificates::class)->middleware('can:students.character')->name('students.character');
    Route::get('/students/character-certificates/{certificate}/pdf', [CharacterCertificateController::class, 'show'])->middleware('can:students.character')->name('students.character.print');
    // Student history (owner, 2026-12-06): one student's every year - class,
    // results, fees, attendance, certificates - and the same as a print view.
    // ?student= opens one student straight away.
    Route::get('/students/history', Students\StudentHistory::class)->middleware('can:students.history')->name('students.history');
    Route::get('/students/history/{student}/print', [StudentHistoryController::class, 'print'])->middleware('can:students.history')->name('students.history.print');
    // Bulk edit (owner, 2026-12-08): a class and section's students on one
    // grid, the picked fields only, each row saved as Edit student saves it.
    Route::get('/students/bulk-edit', Students\BulkEdit::class)->middleware('can:students.bulk-edit')->name('students.bulk-edit');
    // Every change to a student's or parent's record, from any screen.
    Route::get('/students/change-log', Students\ChangeLog::class)->middleware('can:students.change-log')->name('students.change-log');
    Route::get('/students/{student}/edit', StudentForm::class)->middleware('can:students.view')->name('students.edit');
    // Online admission, the staff side: the applications, checking one and
    // admitting the child, scanned paper forms, and whether admissions are open.
    Route::prefix('admissions')->name('admissions.')->group(function () {
        Route::get('/', Admissions\ApplicationList::class)->middleware('can:admissions.applications')->name('index');
        // Admission enquiries and their follow ups (front-desk-module.md §4) -
        // before /{application}, which would otherwise take "enquiries".
        Route::get('/enquiries', Admissions\EnquiryList::class)->middleware('can:admissions.enquiries')->name('enquiries');
        Route::get('/enquiries/report', Admissions\EnquiryReport::class)->middleware('can:admissions.enquiries.reports')->name('enquiries.report');
        Route::get('/scan', Admissions\ScanUpload::class)->middleware('can:admissions.scan')->name('scan');
        Route::get('/settings', Admissions\AdmissionSettings::class)->middleware('can:admissions.settings')->name('settings');
        Route::get('/files/documents/{document}', [AdmissionFileController::class, 'document'])->middleware(['signed', 'can:admissions.applications'])->name('files.document');
        Route::get('/files/scans/{page}', [AdmissionFileController::class, 'scan'])->middleware(['signed', 'can:admissions.applications'])->name('files.scan');
        Route::get('/{application}/acknowledgement', [AdmissionFileController::class, 'acknowledgement'])->middleware('can:admissions.applications')->name('acknowledgement');
        Route::get('/{application}', Admissions\ApplicationReview::class)->middleware('can:admissions.applications')->name('review');
    });

    // Parents, one per family: change them once for every child.
    Route::get('/parents', ParentList::class)->middleware('can:parents.view')->name('parents.index');
    // Every parent's login on one page, and one change made to many at once.
    // Before /parents/{family}/login so 'logins' is never read as a family.
    Route::get('/parents/logins', Parents\ParentLogins::class)->middleware('can:parents.logins')->name('parents.logins');
    // A family's parent logins: the father's and the mother's, each on their own.
    Route::get('/parents/{family}/login', Parents\LoginAccess::class)->middleware('can:parents.logins')->name('parents.login');

    // Setting the school's fees up: what it charges for, when it falls due,
    // and how much for whom. Nothing is charged until the last step publishes
    // (M08-22).
    Route::get('/fees/setup', Fees\FeeSetup::class)->middleware('can:fees.setup')->name('fees.setup');

    // Class-wise fees from one Excel sheet: the template, then upload, check
    // and save (M08-47..M08-50).
    Route::get('/fees/setup/import', Fees\FeeSheetImport::class)->middleware('can:fees.setup')->name('fees.setup.import');
    Route::get('/fees/setup/import/template', FeeSheetTemplateController::class)->middleware('can:fees.setup')->name('fees.setup.import.template');

    // Giving the fees of the classes ticked on the class fee chart, and a
    // class's students one by one (?classes=4,5).
    Route::get('/fees/setup/give', Fees\GiveFees::class)->middleware('can:fees.setup')->name('fees.setup.give');

    // Fees taken before the ERP, from Excel (owner, 2026-11-06): the sheet
    // made from Fee setup, then upload, check and import.
    Route::get('/fees/import', Fees\FeePaymentImport::class)->middleware('can:fees.import')->name('fees.import');
    Route::get('/fees/import/template', FeePaymentTemplateController::class)->middleware('can:fees.import')->name('fees.import.template');

    // The counter, and the receipt it hands over.
    Route::get('/fees/collect', Fees\CollectFees::class)->middleware('can:fees.collect')->name('fees.collect');
    // Waive off and concessions above the counter limit, waiting for the
    // principal (owner, 2026-12-07). The counter sees its own; whoever holds
    // fees.relief.approve (and super admin) sees all and decides - without
    // Collect fees too (owner, 2026-12-11).
    Route::get('/fees/approvals', Fees\FeeReliefRequests::class)->middleware(EnsureAnyAbility::class.':fees.collect,fees.relief.approve')->name('fees.relief-requests');
    // Who owes what, and for how long.
    Route::get('/fees/dues', Fees\FeeDues::class)->middleware('can:fees.dues')->name('fees.dues');
    // A row's Actions -> Print demand slip, in a new tab (owner, 2026-12-22).
    Route::get('/fees/dues/{student}/demand-slip', FeeDemandSlipController::class)->middleware('can:reports.fees.demand-slip')->name('fees.demand-slip');
    Route::get('/fees/concessions', Fees\Concessions::class)->middleware('can:fees.concession')->name('fees.concessions');
    // What the government owes for RTE students, session by session (design §5.10).
    Route::get('/fees/rte-claims', Fees\RteClaims::class)->middleware('can:fees.rte')->name('fees.rte');
    // Students who left without a TC: a due typed by hand, money received
    // against it, and the printed receipt (owner, 2026-10-24). The receipt
    // checks students.lwtc or fees.lwtc.collect itself.
    Route::get('/fees/lwtc', Fees\LwtcStudents::class)->middleware('can:students.lwtc')->name('fees.lwtc');
    Route::get('/fees/lwtc/receipts/{receipt}', [LwtcReceiptController::class, 'show'])->name('fees.lwtc.receipt');

    // One student's record, and the four ways to change it: waive, adjust,
    // write off, refund. Each its own ability and its own reason.
    Route::get('/fees/students/{student}', Fees\StudentLedger::class)->middleware('can:fees.dues')->name('fees.student');
    Route::get('/fees/receipts/{receipt}', [FeeReceiptController::class, 'show'])
        ->middleware('can:fees.collect')
        ->name('fees.receipt');
    // One instalment with every payment on it (owner, 2026-11-17).
    Route::get('/fees/instalments/{demand}/print', [FeeReceiptController::class, 'instalment'])
        ->middleware('can:fees.collect')
        ->name('fees.instalment.print');

    // The accounts module (M10): its own file, and a file per screen owner.
    require __DIR__.'/accounts.php';

    // The inventory module (M19): its own file.
    require __DIR__.'/inventory.php';

    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/school', SchoolProfile::class)->middleware('can:settings.school')->name('school');
        // A backup the ERP saved on this server (Auto backup). Super admin only (the controller asks).
        Route::get('/school/auto-backups/{file}', [AutoBackupController::class, 'download'])->middleware('can:settings.school')
            ->where('file', 'backup-[0-9-]+\.zip')->name('school.auto-backup.download');
        // The licence this installation runs under: read-only, with "Check now".
        Route::get('/licence', Settings\Licence::class)->middleware('can:settings.licence')->name('licence');
        // Is push set up, and does it reach one person's phone? Super admin only, like the licence.
        Route::get('/push-test', Settings\PushTest::class)->middleware('can:settings.push-test')->name('push-test');
        // Why pages are slow on this server (PHP, OPcache, caches, database). Super admin only, read-only.
        Route::get('/server-check', Settings\ServerCheck::class)->middleware('can:settings.server-check')->name('server-check');
        Route::get('/classes', ClassMaster::class)->middleware('can:classes.manage')->name('classes');
        Route::get('/sections', SectionMaster::class)->middleware('can:sections.manage')->name('sections');
        Route::get('/subjects', SubjectMaster::class)->middleware('can:subjects.manage')->name('subjects');
        Route::get('/sessions', AcademicSessionMaster::class)->middleware('can:settings.sessions')->name('sessions');
        Route::get('/roles', RoleMaster::class)->middleware('can:settings.roles')->name('roles');
        // Who may open which page. Admin, principal and super admin.
        Route::get('/permissions', Settings\Permissions::class)->middleware('can:settings.permissions')->name('permissions');
        // The order of the pages inside each menu group. Admin and principal (MenuOrder).
        Route::get('/menu-order', Settings\MenuOrderPage::class)->middleware('can:settings.menu-order')->name('menu-order');
        Route::get('/appearance', Settings\Appearance::class)->middleware('can:settings.appearance')->name('appearance');
        Route::get('/lists', LookupMaster::class)->middleware('can:settings.lists')->name('lists');
        // Who did what, when, on which screen. Read-only by construction.
        Route::get('/activity', Settings\ActivityLog::class)->middleware('can:settings.activity')->name('activity');
        // What the chatbot could not answer, and teaching it (docs/design/chatbot-no-ai.md 5).
        Route::get('/bot-training', Settings\BotTraining::class)->middleware('can:chatbot.train')->name('bot-training');
        // Staff chat's file size, file types, group size and edit/delete windows (staff-chat-plan.md 9).
        Route::get('/chat', Settings\ChatSettings::class)->middleware('can:chat.settings')->name('chat');
        // Biggest E-library PDF (never above the server's limit) and allow download (smart-class-elibrary-plan.md 9.4).
        Route::get('/elibrary', Settings\ElibrarySettings::class)->middleware('can:elibrary.settings')->name('elibrary');
        // Biggest game zip (never above the server's limit) - its own page and tick, apart from E-library (smart-class-games-plan.md 7a).
        Route::get('/games', Settings\GameSettings::class)->middleware('can:games.settings')->name('games');
        // Staff attendance by location: the school switch, range, working hours and timings
        // (staff-location-attendance-contract.md 5).
        Route::get('/attendance-location', Settings\LocationAttendanceSettings::class)->middleware('can:attendance.location-settings')->name('attendance-location');
        // Reading any staff chat, read-only, and its files (staff-chat-plan.md 10.3).
        Route::get('/chat-log', Settings\ChatLog::class)->middleware('can:chat.view_logs')->name('chat-log');
        Route::get('/chat-log/files/{file}', ChatLogFileController::class)->middleware('can:chat.view_logs')->whereNumber('file')->name('chat-log.file');
        // Every word the application says. Super admin only, and the component
        // asks the role again for itself (M23-01).
        Route::get('/content', Settings\ContentMaster::class)->middleware('can:settings.content')->name('content');
        // Saving a rewording from the page it is on, rather than from the list.
        Route::post('/content/inline', [UiTextController::class, 'update'])->middleware('can:settings.content')->name('content.inline');
        Route::post('/content/restore', [UiTextController::class, 'restore'])->middleware('can:settings.content')->name('content.restore');
        Route::get('/content/export', [UiTextController::class, 'export'])->middleware('can:settings.content')->name('content.export');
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

    // My profile: everybody's own name, mobile, photo and password. Like the
    // dashboard it needs only a login - the subject is always the signed-in
    // person, never an id in the address (AccountProfileService).
    Route::get('/profile', MyProfile::class)->name('profile');
    Route::get('/profile/photo', ProfilePhotoController::class)->name('profile.photo');
});

// Staff -> Staff logins: every staff member's login on one page, turned on or
// off, made or reset many at a time. The same ability as one person's Login
// access page (staff.login above).
Route::middleware('auth')->group(function () {
    Route::get('/staff/logins', StaffLogins::class)->middleware('can:staff.logins')->name('staff.logins');
});

// "Choose a new password": where a login still on the shared first password
// (config/erp.php) is held until it picks its own (EnsurePasswordChanged).
// 'auth:web' rather than 'auth' on purpose - EnsureAcademicSession only
// redirects pages behind plain 'auth', so it can never bounce somebody off
// this page and back again in a loop.
Route::middleware('auth:web')->group(function () {
    Route::get('/password/first', [FirstPasswordController::class, 'show'])->name('password.change-first');
    Route::post('/password/first', [FirstPasswordController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('password.change-first.update');
});
