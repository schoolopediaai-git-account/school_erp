<?php

namespace App\Support\Access;

use App\Models\User;
use App\Support\Content\Words;
use App\Support\Dashboard\DashboardSections;
use App\Support\License\LicenseModules;
use App\Support\Navigation\Menu;
use App\Support\Navigation\MenuOrder;
use Illuminate\Support\Str;
use Insidedigit\ErpLicence\License;

/**
 * What each role may do, named once (ADR-004).
 *
 * The names are **the sidebar's own**: every page is its menu entry's
 * `ability` (Support\Navigation\Menu), and that one name is also the `can:`
 * middleware on its route and the Sanctum token ability for the same job over
 * the API. A role that cannot see Leave in the sidebar cannot open its address
 * either, and cannot approve a leave from a phone.
 *
 * Two layers, and the difference matters:
 *
 *   - **the defaults below** are what the application ships with, and what a
 *     role follows until the school changes it;
 *   - **what the school decided** lives in `role_abilities`, edited on
 *     Settings → Permissions, and once a role has been edited it is the whole
 *     answer for that role (Support\Access\RoleAbilities).
 *
 * This class keeps its static face so every caller stayed as it was
 * (`Abilities::for`, `Abilities::allows`); the reading is done by the
 * per-request RoleAbilities registry, which remembers each role once.
 */
class Abilities
{
    /**
     * Pages nobody can be kept out of. Every sign-in lands on the dashboard,
     * so taking it away would turn a login into an error page; Theme & fonts
     * is each person's own look, a preference rather than a permission; and
     * everybody has notifications of their own. These are not offered as a
     * tick box at all.
     */
    public const ALWAYS = ['dashboard.view', 'settings.appearance', 'notifications.view'];

    /**
     * Pages left off the permission screens (Settings -> Permissions and a
     * person's Login access) - nobody ticks them there. The ability itself
     * stays: what a role already holds still opens the page and the app.
     *
     * Marks entry (owner, 2026-10-22): Marks register enters the same marks.
     * Menu order is a tick like any System page since 2026-12-11 (owner:
     * whoever is given a permission can use it).
     * All marksheet (owner, 2026-12-14): off the menu, so off the list too.
     */
    public const HIDDEN = ['exam.marks.enter', 'exams.report.marksheet'];

    /**
     * System pages that are super admin's alone (owner, 2026-12-07): no role
     * and no person's tick gives them to anybody else (RoleAbilities), and
     * the permission screens do not offer them.
     */
    public const SUPER_ADMIN_ONLY = [
        'settings.licence',
        'settings.push-test',
        // Why pages are slow on this server (Settings\ServerCheck).
        'settings.server-check',
        'settings.activity',
        'chatbot.train',
        'chat.settings',
        'games.settings',
        'elibrary.settings',
        'settings.content',
    ];

    /**
     * The rest of the System group's own pages (owner, 2026-12-07): only the
     * principal starts with them (and super admin always has them); super
     * admin or the principal gives them to any other role or person on
     * Settings -> Permissions. Holding one shows the System group in the
     * sidebar (seesSystem). Bank accounts is Accounts' page and stays with it.
     */
    public const SYSTEM_PAGES = [
        'settings.school',
        'settings.board',
        'settings.sessions',
        'settings.holidays',
        'settings.bell-timings',
        'settings.rooms',
        'settings.roles',
        'settings.permissions',
        'settings.lists',
        'chat.view_logs',
        // Staff attendance by location: its settings page (owner, 2026-12-12).
        'attendance.location-settings',
    ];

    /** The one role that starts with the System pages. */
    public const SYSTEM_ROLE = 'principal';

    /**
     * Who sees and hands out the System ticks on the permission screens
     * (managesSystem). It was the principal's role alone; since 2026-12-11
     * (owner) it is a tick - the principal's by default - so any role or
     * person can be given it. It is a System tick itself: only somebody who
     * already holds it (or super admin) can give it.
     */
    public const SYSTEM_GRANT = 'settings.permissions.system';

    /**
     * Seeing every accounts company, and needing no company ticks of one's
     * own (AccountsContext, FeeCompanyService, CompanySetupService). It was
     * the admin's role alone; a tick since 2026-12-11 (owner), the admin's
     * by default.
     */
    public const ALL_COMPANIES = 'accounts.companies.all';

    /**
     * The roles that start with every Add, Edit and Delete of their pages.
     * Everybody else starts at View (PageActions).
     */
    public const FULL_ACTIONS = ['admin', 'principal'];

    /** The roles that do not start with "Can be given tasks" (todo.receive). */
    private const NOT_TASKED = ['super_admin', 'admin', 'principal', 'parent', 'student'];

    /**
     * A parent's screens on the mobile app, one tick each on Settings ->
     * Permissions (owner, 2026-11-07: every app menu follows a permission,
     * except Home, More, Settings and My profile). Each is only ever about the
     * parent's own children (ParentScope); students.view stays what lets a
     * parent's login reach their children at all.
     */
    public const CHILD_ATTENDANCE = 'attendance.child';

    public const CHILD_FEES = 'fees.child';

    /**
     * The fee receipts on a parent's Fees screen (owner, 2026-12-21). Without
     * it the parent sees only what was paid and what is still due - no
     * receipt list and no receipt PDF. Needs Fees of my children as well.
     */
    public const CHILD_FEE_RECEIPTS = 'fees.child-receipts';

    /**
     * Changing one's own name, mobile and photo from My profile on the app
     * (owner, 2026-12-21). Staff and parents alike; nobody's to start with.
     * Without it My profile is read only. The password can always be changed.
     */
    public const PROFILE_APP_EDIT = 'profile.app-edit';

    public const CHILD_TIMETABLE = 'timetable.child';

    public const CHILD_EXAMS = 'exams.child';

    public const CHILD_RESULTS = 'results.child';

    public const CHILD_LIBRARY = 'library.child';

    /**
     * A member of staff's own library books (owner, 2026-12-31): Library ->
     * My library books on the website and Library Books on the app. The tick
     * opens it; the menu shows it only to a member of a library.
     */
    public const OWN_LIBRARY = 'library.own';

    public const HOLIDAYS = 'holidays.view';

    /** Asking the school for an appointment (appointments-plan.md §8). */
    public const CHILD_APPOINTMENTS = 'appointments.child';

    /** The admit cards the office has shown to parents (owner, 2026-11-12). */
    public const CHILD_ADMIT_CARDS = 'admit-cards.child';

    /**
     * Smart class on a parent's app (smart-class-elibrary-plan.md 8, 11.0):
     * E-library of each child's class plus every general subject, and the
     * Games and Quiz tiles ("Coming soon" until there is something to open).
     */
    public const CHILD_ELIBRARY = 'elibrary.child';

    public const CHILD_GAMES = 'games.child';

    public const CHILD_QUIZ = 'quiz.child';

    /** @var list<string> */
    public const PARENT_APP = [
        self::CHILD_ATTENDANCE, self::CHILD_FEES, self::CHILD_FEE_RECEIPTS, self::CHILD_TIMETABLE, self::CHILD_EXAMS,
        self::CHILD_RESULTS, self::CHILD_LIBRARY, self::HOLIDAYS, self::CHILD_APPOINTMENTS,
        self::CHILD_ADMIT_CARDS, self::CHILD_ELIBRARY, self::CHILD_GAMES, self::CHILD_QUIZ,
    ];

    /**
     * Smart class reading (smart-class-elibrary-plan.md 8, 11.0): the
     * E-library read screen, and the Games and Quiz items. Every staff role
     * and the student role start with them; Games and Quiz follow E-library.
     *
     * @var list<string>
     */
    public const SMART_CLASS_READ = ['elibrary.view', 'games.view', 'quiz.view'];

    /**
     * Running the E-library (plan 8): class subjects' chapters, topics and
     * PDFs, general subjects' PDFs, and the report of who opened what. The
     * heads start with all three; teachers get manage only, librarians
     * general and reports.
     */
    private const ELIBRARY_DESK = ['elibrary.manage', 'elibrary.general', 'elibrary.reports'];

    /**
     * Staff chat (staff-chat-plan.md 3.1): staff only, whatever is ticked.
     * A parent's or a student's login never holds these - not from the role,
     * not from a person's own ticks (RoleAbilities), and their permission
     * screens do not offer them (catalogue()).
     */
    public const STAFF_ONLY = ['chat.*'];

    /** Every chat tick is boxed together on the permission screens. */
    #[Words]
    private const CHAT_GROUP = 'Chat';

    /**
     * Where each action inside a page is listed (owner, 2026-12-10): right
     * under the page it works on, in that page's own menu group, so the page
     * and everything it lets a person do are read together. An action whose
     * page is not on the list stays in "Actions inside pages".
     *
     * action ability => page ability
     */
    private const ACTION_PAGE = [
        'notices.view' => 'notices.manage',
        'notices.all' => 'notices.manage',
        'todo.assign' => 'todo.use',
        'todo.receive' => 'todo.use',
        'students.all' => 'students.view',
        'students.export' => 'students.view',
        'students.erase' => 'students.view',
        'students.tc.dues' => 'students.tc',
        'staff.export' => 'staff.view',
        'leave.apply' => 'leave.manage',
        'leave.attach' => 'leave.manage',
        'leave.approve' => 'leave.manage',
        'attendance.child-leave.ask' => 'attendance.child-leave',
        'attendance.child-leave.attach' => 'attendance.child-leave',
        'exams.view' => 'exams.setup',
        'exams.admit-cards.release' => 'exams.admit-cards',
        'exam.marks.all' => 'exam.marks.register',
        'exam.marks.reopen' => 'exam.marks.register',
        'results.manage' => 'exams.results',
        'results.remarks' => 'exams.results',
        'subjects.result' => 'subjects.manage',
        'session.reopen' => 'settings.sessions',
        // Approving sits with the Day Book, where vouchers wait for it;
        // locking months with Year-end (owner, 2026-12-12).
        'accounts.approve' => 'accounts.daybook',
        'accounts.lock' => 'accounts.yearend',
        'payroll.structure' => 'payroll.view',
        'payroll.approve_deductions' => 'payroll.view',
        'payroll.prepare' => 'payroll.view',
        'payroll.approve' => 'payroll.view',
        'payroll.pay' => 'payroll.view',
        'inventory.reports' => 'inventory.view',
        'frontdesk.complaints.resolve' => 'frontdesk.complaints',
        // Gallery is a page of Front desk (owner, 2026-12-30).
        'gallery.manage' => 'gallery.view',
        'settings.appearance.everyone' => 'settings.appearance',
        'settings.permissions.system' => 'settings.permissions',
        'accounts.companies.all' => 'accounts.companies',
        // Staff attendance by location (staff-location-attendance-contract.md
        // 1): read with the staff register it writes into, and its reports.
        'attendance.own' => 'attendance.staff.mark',
        'reports.attendance.location-log' => 'reports.attendance.staff',
        // Staff face attendance (staff-face-desk-contract.md 2): Register
        // faces is a screen of Face Desk, which needs Face attendance: staff.
        'attendance.face.enrol' => 'attendance.staff.face',
        'attendance.staff.arrival-push' => 'attendance.staff.mark',
        // The three buttons on a student's Collect fees panel (owner,
        // 2026-12-22): listed under Collect fees, where they are pressed.
        'fees.split' => 'fees.collect',
        'fees.previous_dues' => 'fees.collect',
        'fees.transport' => 'fees.collect',
        // Printed from Fee dues and Fee defaulters (owner, 2026-12-22).
        'reports.fees.demand-slip' => 'reports.fees.dues',
    ];

    /** Anybody on the staff with a login. */
    private const BASE = [
        'todo.use',
        // Everybody reads the board; putting a notice up is the school speaking.
        'notices.view',
        'leave.apply',
        // A photo or a PDF with their own leave - a doctor's note (owner, 2026-11-12).
        'leave.attach',
        // Every section of the dashboard. Each still shows only with the page
        // behind it (Support\Dashboard\DashboardSections), so a teacher's
        // dashboard is what it always was: no fee panel without the fee pages.
        'dashboard.welcome',
        ...DashboardSections::FIGURES,
        // Follow ups today (M23-25) - shows only with Enquiries behind it;
        // Leave notes waiting - only with Leave notes behind it.
        ...DashboardSections::LATER_FIGURES,
        'dashboard.attendance-chart',
        'dashboard.to-mark',
        'dashboard.fees',
        'dashboard.receipts',
        'dashboard.admissions',
        'dashboard.leave',
        'dashboard.periods',
        'dashboard.notices',
        'dashboard.events',
        'dashboard.todos',
        'dashboard.quick-services',
        'dashboard.children',
        // The child's attendance today (2026-12-23) - parents' logins only,
        // and not in the parent role's defaults.
        DashboardSections::CHILD_TODAY,
        // A parent's fees and homework cards - parents' logins only.
        ...DashboardSections::CHILD_CARDS,
        // The library's figures - shows only with a library page behind it.
        'dashboard.library',
        // Low stock (M19-29) - shows only with the Stock page behind it.
        'dashboard.inventory',
        // Store: waiting for you (owner, 2026-12-13) - shows only with
        // inventory.approve or inventory.entry behind it.
        'dashboard.store-waiting',
        // Today's appointments and the waiting ones - shows only with
        // Appointments behind it (appointments-plan.md §7).
        'dashboard.appointments',
        // A parent's next appointment - parents' logins only, like the cards above.
        'dashboard.child-appointments',
        // Asking the school assistant (the chat button on every page). It
        // answers only from what the person may already open, so it gives
        // nobody anything new. Parents get it too, on their own list below:
        // it answers them about their own children only (ParentIntents).
        'chatbot.use',
        // Staff chat (staff-chat-plan.md 3.1; owner, Q1 and Q2): every staff
        // role chats and sends files. Never a parent's - see STAFF_ONLY.
        'chat.use',
        'chat.send_files',
        // Smart class (smart-class-elibrary-plan.md 8): every staff role
        // reads the E-library and sees Games and Quiz.
        ...self::SMART_CLASS_READ,
        // Gallery (gallery-plan.md 7, Q3): every post goes to everyone.
        'gallery.view',
        // Their own attendance, read only, on the mobile app
        // (staff-location-attendance-plan.md 3.4). Marking it by location
        // needs no tick at all; changing it is never their own.
        'attendance.own',
        // The library books they have out themselves - shown to a library
        // member only (LibraryMembershipService::isMemberAnywhere).
        self::OWN_LIBRARY,
    ];

    private const TEACHER = [
        ...self::BASE,
        'students.view',
        // Their parents, kept once per family (the Parents page).
        'parents.view',
        'timetable.view',
        'attendance.mark',
        'academics.optionals',
        // The published date sheet - on the app.
        'exams.view',
        // Their own subjects' marks (the lists they teach). An absence is
        // typed there as A / AB - there is no separate exam attendance.
        'exam.marks.enter',
        // The same marks a class at a time - every subject across, one part
        // of the result - with its summary and log (Marks register).
        'exam.marks.register',
        // The days attended out of days counted for an exam - their own
        // class as class teacher (Exam attendance).
        'exam.attendance',
        // Typing each subject's date, time and room for a class and section,
        // and printing the students' admit cards - their own classes only
        // (TeachingScope); the office desk every class.
        'exams.admit-cards',
        // Setting homework to the sections they teach - web and app.
        'homework.view',
    ];

    private const OFFICE = [
        ...self::TEACHER,
        'staff.view',
        // The staff directory as a spreadsheet - with the directory itself.
        'staff.export',
        // Every student's details and their parents', in one spreadsheet.
        'students.export',
        // The gaps in the records, class by class (Students -> Incomplete data).
        'students.incomplete',
        // Students' and parents' photographs, class by class (Students -> Photographs).
        'students.photos',
        // Printing identity cards is the office's (M14-05).
        'students.id-cards',
        // One student's every year (Students -> Student history). A class
        // teacher sees only students who were once in their class
        // (StudentHistoryService::visible); the plain teacher gets it below.
        'students.history',
        'staff.id-cards',
        'attendance.staff.mark',
        'reports.attendance.students',
        'reports.attendance.staff',
        'timetable.teachers',
    ];

    /**
     * The office desk: everything the office does, for every class. A
     * teacher - even a class teacher - sees only the classes they teach
     * (Support/Access/TeachingScope).
     */
    private const OFFICE_DESK = [
        ...self::OFFICE,
        'students.all',
        // The gaps in the staff records, designation by designation
        // (Staff -> Staff incomplete data): the office's, not a teacher's.
        'staff.incomplete',
        // Departments and designations in order, for the Staff directory
        // (Staff -> Staff order): read by the office, changed by the head.
        'staff.order',
    ];

    private const HEAD = [
        ...self::OFFICE_DESK,
        'leave.manage',
        'leave.approve',
        // Parents' leave notes for their children - every section, since a
        // head sees every class (students.all).
        'attendance.child-leave',
        'classes.manage',
        'sections.manage',
        'subjects.manage',
        // Class and subject teachers of every section (Academics -> Class teachers).
        'academics.teachers',
        'timetable.setup',
        'exam.marks.enter',
        // Every class's marks lists; unlocking a submitted one is the
        // principal's alone (owner, 2026-12-30).
        'exam.marks.all',
        // Reading results, and the remark on them.
        'exams.results',
        // The exam reports: class sheets, report cards, UDISE, toolsheets.
        'exams.reports',
        'results.remarks',
        // Transfer certificates: the register, and printing (M14-02).
        'students.tc',
        // Character certificates: the register, and printing (M14-04).
        'students.character',
        // The front desk, which source brings admissions, and resolving or
        // closing a complaint (front-desk-module.md §7).
        ...self::FRONT_DESK,
        'admissions.enquiries.reports',
        'frontdesk.complaints.resolve',
        // Smart class -> E-library: chapters, topics, PDFs of both kinds of
        // subject, and the report (smart-class-elibrary-plan.md 8).
        ...self::ELIBRARY_DESK,
    ];

    private const ADMIN = [
        ...self::HEAD,
        // Collection and expenses, a card at a time (DashboardSections).
        ...DashboardSections::MONEY,
        // Many students' details changed on one grid, class by class
        // (Students -> Bulk edit, owner 2026-12-08): admin and principal,
        // others when ticked on Settings -> Permissions.
        'students.bulk-edit',
        // Every change to a student's or parent's record - who, when, which
        // screen, old and new value (Students -> Student change log).
        'students.change-log',
        // Writing a notice is the school speaking: admin and principal.
        'notices.manage',
        // Every notice on the board, with who sent it and when; without it a
        // sender sees only their own (owner, 2026-12-04).
        'notices.all',
        // Handing a task to a teacher or another member of staff.
        'todo.assign',
        // Deciding who may do what: admin and principal (super admin always).
        'settings.permissions',
        // Giving a member of staff a login, resetting it, taking it away.
        'staff.logins',
        // The same for a parent (Parents -> Login access).
        'parents.logins',
        // Whether a subject is marked, graded, or marked and shown as a grade.
        'subjects.result',
        // Setting exams up, and every paper's marks and dates: admin and principal.
        'exams.setup',
        'exams.marks',
        'exams.papers',
        'exams.grades',
        'exams.seating',
        // Showing an exam's admit cards to a class's parents on the app.
        'exams.admit-cards.release',
        // Making and publishing results.
        'results.manage',
        // Moving the whole school up a class, and closing the year behind it.
        'sessions.rollover',
        'session.reopen',
        'settings.school',
        // The board's rules for results (M01-05).
        'settings.board',
        'settings.sessions',
        'settings.holidays',
        'settings.bell-timings',
        'settings.rooms',
        'settings.roles',
        'settings.lists',
        // Who did what, when, on which screen (M22-06).
        'settings.activity',
        // Teaching the chatbot what staff asked and it could not answer.
        'chatbot.train',
        // Who uses the chatbot, and how much (Reports -> Chatbot usage).
        'reports.chatbot',
        // Fee heads, plans and price lists: the setup wizard.
        'fees.setup',
        'fees.collect',
        // Who owes what: the dues and defaulter lists.
        'fees.dues',
        'reports.fees.transactions',
        'reports.fees.dues',
        'reports.fees.defaulters',
        // Fee defaulters report: send the ticked dues to the parents.
        'fees.defaulters.notify',
        // Fee dues and Fee defaulters: print the ticked dues as a fee demand
        // slip for the parent, three copies a page (owner, 2026-12-22).
        'reports.fees.demand-slip',
        // Relief. These are listed in ACTIONS as well, and they have to be:
        // all() is built from the menu's pages plus ACTIONS, while this list
        // is what the role starts with. A relief action is not a page, so it
        // would exist in neither place if it were only named here.
        'fees.concession',
        'fees.concession.approve',
        'fees.waive',
        'fees.adjust',
        // Writing a balance off and handing money back are the principal's,
        // per question 9a of the rules the school is signing.
        'fees.writeoff',
        'fees.refund',
        // Refunding ticked instalments, with a deduction (owner, 2026-11-19):
        // its own permission, admin and principal only to start with.
        'fees.refund.instalment',
        // "TC taken" on Collect fees: close the dues of a student who took a
        // TC without paying, and Undo it (owner, 2026-11-19).
        'fees.tc_adjust',
        'fees.receipt.cancel',
        // Deleting a fee entry: admin and principal only (owner, 2026-12-02).
        'fees.entry.delete',
        'reports.fees.deleted',
        // One parent pays a quarter month by month (owner, 2026-10-13).
        'fees.split',
        // RTE claims, and marking what the government pays on Collect fees (design §5.10).
        'fees.rte',
        // Students who left without a TC: the list, and money received from
        // them (owner, 2026-10-24). Cancelling a wrong receive is
        // fees.receipt.cancel.
        'students.lwtc',
        'fees.lwtc.collect',
        // What a student owes from an earlier year, added to this year's
        // fees on Collect fees (owner, 2026-10-24). Collecting it is
        // fees.collect.
        'fees.previous_dues',
        // The Transport fees button on Collect fees: give a student a
        // transport fee at their own amount and take it off (owner,
        // 2026-12-22). It went with Fee setup's Add and Delete before.
        'fees.transport',
        // Fees taken before the ERP, brought in from Excel as receipts (owner,
        // 2026-11-06). A concession or discount on a row still needs what the
        // counter needs (fees.concession:add, fees.waive).
        'fees.import',
        // Online admission: the applications, scanned paper forms, and
        // whether admissions are open.
        'admissions.applications',
        'admissions.scan',
        'admissions.settings',
        // A TC although fees are outstanding, with a reason (M14-03).
        'students.tc.dues',
        // The books (M10-36). Admin and principal hold every accounts
        // ability; the accountant all but locking a month.
        ...self::ACCOUNTS,
        'accounts.lock',
        // Companies setup and every multi-company setting (multi-company
        // plan §5.6): admin and principal only, never the accountant.
        'accounts.companies',
        // Payroll (docs/design/payroll-module.md §11): every part of it.
        // Approving the month's cuts and the sheet itself stay with admin
        // and principal; the accountant gets the rest (PAYROLL_DESK).
        ...self::PAYROLL_DESK,
        'payroll.approve_deductions',
        'payroll.approve',
        'messages.send',
        // The library (LIBRARY_PLAN.md §12): every page, and making the
        // libraries themselves - their classes, librarians and rules.
        ...self::LIBRARY_DESK,
        'library.setup',
        // Inventory (inventory-module.md §3, M19-17): everything, with
        // approving large write-offs and setting inventory up.
        ...self::INVENTORY_DESK,
        'inventory.approve',
        'inventory.reports',
        'inventory.settings',
        // Asking the store for items (M19-31) - the "Ask for items" page.
        'inventory.request',
        // Parents' appointments (appointments-plan.md §8): every action, and
        // told of every request. Not in FRONT_DESK - the clerk and the other
        // heads get it only when the school ticks it on Permissions.
        'frontdesk.appointments',
        // Smart class (smart-class-elibrary-plan.md 8): the subject list and
        // the E-library settings, besides the heads' E-library desk.
        'smartclass.subjects',
        'elibrary.settings',
        // Smart class -> Games (smart-class-games-plan.md 7 Q9, 7a): Manage
        // Games for both kinds of book, the Game report and Games settings.
        // Every other role is given them on Settings -> Permissions.
        'games.manage',
        'games.general',
        'games.report',
        'games.settings',
        // Gallery (gallery-plan.md 7, Q1): posting. Anybody else - a teacher
        // too - is given it on Settings -> Permissions.
        'gallery.manage',
        // Staff attendance by location (staff-location-attendance-contract.md
        // 1): its settings - a System page, so only the principal keeps this
        // default (Abilities::defaults). The In / out log (reports.attendance.location-log)
        // shows phones and IPs, so it is nobody's by default - only ever a
        // tick on Permissions (super admin always has it).
        'attendance.location-settings',
    ];

    /**
     * The store a store keeper runs: the stock, and stock in and out. No
     * money reports (inventory-module.md §3).
     */
    /**
     * The front desk (docs/design/front-desk-module.md §7): admission
     * enquiries and their follow ups, the visitor book, and complaints.
     * Resolving or closing a complaint is the heads' (frontdesk.complaints.resolve).
     */
    private const FRONT_DESK = [
        'admissions.enquiries',
        'frontdesk.visitors',
        // Who came over a range of days (Front desk -> Visitor report) - the
        // desk's, never the gate's (security keeps the visitor book only).
        'frontdesk.visitors.report',
        'frontdesk.complaints',
    ];

    private const INVENTORY_DESK = [
        'inventory.view',
        'inventory.entry',
    ];

    /**
     * The library a librarian runs: the counter, the books, the members,
     * the late list and the reports - of their own libraries only
     * (Support\Access\LibraryScope). Library setup stays with admin and
     * principal.
     */
    private const LIBRARY_DESK = [
        'library.counter',
        'library.books',
        'library.members',
        'library.overdue',
        'library.reports',
    ];

    /**
     * The payroll an accountant runs: reading the sheets, setting salaries,
     * preparing the month and paying it. Approving the cuts and the sheet is
     * the principal's (payroll design §11).
     */
    private const PAYROLL_DESK = [
        'payroll.view',
        'payroll.structure',
        'payroll.prepare',
        'payroll.pay',
    ];

    /**
     * The accounts abilities an accountant starts with: everything but
     * accounts.lock, which stays with the principal (plan §3).
     */
    private const ACCOUNTS = [
        'accounts.view',
        'accounts.entry',
        'accounts.approve',
        'accounts.journal',
        'accounts.bank',
        'accounts.reports',
        'accounts.settings',
        'accounts.analysis',
        'accounts.vendors',
    ];

    /**
     * What each role starts with. Super admin is absent on purpose - it always
     * has everything and is never read from here. Students do not sign in
     * yet; their role starts with Smart class reading only, ready for the day
     * they do (smart-class-elibrary-plan.md 8).
     *
     * A parent starts with their children's records; the school gives more on
     * Settings -> Permissions. Whatever it gives, a parent sees only their own
     * children on it (Support\Access\ParentScope).
     *
     * @var array<string, list<string>>
     */
    private const DEFAULTS = [
        // Making one look the whole school's replaces what everyone chose for
        // themselves: the admin only (owner, 2026-09-14). Super admin always.
        // Erasing a student for good is the admin's too (owner, 2026-10-09).
        // Every accounts company (ALL_COMPANIES): the admin's by default.
        'admin' => [...self::ADMIN, 'settings.appearance.everyone', 'students.erase', self::ALL_COMPANIES],
        // Making chat groups (owner, Q2): principal, class teacher, teacher
        // and accountant; reading the chat log (Q3) and Chat settings (owner,
        // 2026-11-13): the principal. Super admin always has all three.
        // Approving a waive off or concession above the counter limit
        // (fees.relief.approve): the principal's by default (owner,
        // 2026-12-07), a tick of its own since 2026-12-11.
        // Giving System ticks (SYSTEM_GRANT) and Menu order: the principal's
        // by default, ticks of their own since 2026-12-11 (owner).
        // A push when each staff member comes in (owner, 2026-12-15): the principal's.
        // The Waive off approvals card (owner, 2026-12-23): the principal's
        // and the accountant's (DashboardSections::ACCOUNTANT), not the director's.
        // Opening a submitted marks list again (exam.marks.reopen): the
        // principal's only, besides the super admin (owner, 2026-12-30).
        'principal' => [...self::ADMIN, 'exam.marks.reopen', 'chat.create_group', 'chat.view_logs', 'chat.settings', 'fees.relief.approve', self::SYSTEM_GRANT, MenuOrder::ABILITY, 'attendance.staff.arrival-push', DashboardSections::RELIEF],
        // The Director (owner, 2026-12-11, director-app-contract.md 1): the
        // fee reports, the accounts dashboard and staff attendance to read,
        // waive offs to approve, chat and notices - mostly on the app.
        // Existing installs get the role and these ticks from
        // 2026_12_11_120000_add_director_role.
        'director' => [
            ...self::ALWAYS,
            'notices.view', 'chat.use', 'chat.send_files', self::OWN_LIBRARY,
            'fees.dues', 'reports.fees.dues', 'reports.fees.defaulters', 'accounts.dashboard',
            'reports.attendance.staff', 'students.incomplete', 'fees.relief.approve',
            'dashboard.welcome', 'dashboard.quick-services', 'dashboard.notices',
            // Collection and expenses and this month's salary, every finance
            // card (owner, 2026-12-23).
            ...DashboardSections::MONEY,
        ],
        // The vice principal shows admit cards to parents too (owner, 2026-11-12).
        'vice_principal' => [...self::HEAD, 'exams.admit-cards.release'],
        'coordinator' => self::HEAD,
        // Heads, class teachers, teachers and lab assistants ask the store
        // for what they need (inventory.request, M19-31).
        'head_of_department' => [...self::HEAD, 'inventory.request'],
        // The class teacher reads the class's results and writes the remarks.
        // Both read their own class's late library books (LIBRARY_PLAN.md §12) -
        // only for the sections they are class teacher of (TeachingScope).
        // Both decide the parents' leave notes for the sections they are
        // class teacher of, and only those (ChildLeaveService).
        // Both upload E-library PDFs for the class subjects of every
        // E-library class - no own-class limit (ElibraryScope;
        // smart-class-elibrary-plan.md 3.3).
        'class_teacher' => [...self::OFFICE, 'exams.results', 'results.remarks', 'library.class-late', 'inventory.request', 'attendance.child-leave', 'chat.create_group', 'elibrary.manage'],
        'teacher' => [...self::TEACHER, 'students.history', 'library.class-late', 'inventory.request', 'attendance.child-leave', 'chat.create_group', 'elibrary.manage'],
        // The E-library's general subjects (novels, story books) and its report.
        'librarian' => [...self::OFFICE_DESK, ...self::LIBRARY_DESK, 'elibrary.general', 'elibrary.reports'],
        'counsellor' => self::TEACHER,
        'lab_assistant' => [...self::TEACHER, 'inventory.request'],
        // RTE claims and marking what the government pays: the claim is the accountant's to keep (design §5.10).
        'accountant' => [...self::OFFICE_DESK, 'fees.setup', 'fees.collect', 'fees.dues', 'reports.fees.transactions', 'reports.fees.dues', 'reports.fees.defaulters', 'fees.defaulters.notify', 'reports.fees.demand-slip', 'fees.concession', 'fees.waive', 'fees.adjust', 'fees.receipt.cancel', 'fees.split', 'fees.rte', 'fees.rte:edit', 'students.lwtc', 'fees.lwtc.collect', 'fees.previous_dues', 'fees.import', ...self::ACCOUNTS, ...self::PAYROLL_DESK, 'inventory.view', 'inventory.reports', 'chat.create_group'],
        // The office prepares TCs; issuing needs Edit, given on Permissions.
        // Character certificates the same: the register and reprints; issuing
        // needs Add.
        // No Accounts (Tally plan section 8 q5, owner 2026-10-14): Accounts is
        // the accountant's, the principal's and the auditor's; the clerk
        // keeps Fees collect. Existing clerk roles lose it in
        // 2026_10_14_400000_revoke_accounts_entry_from_clerk.
        // The LWTC list too (mark, type the due, make active again); taking
        // the money is the accountant's (fees.lwtc.collect).
        'clerk' => [...self::OFFICE_DESK, 'students.tc', 'students.character', 'students.lwtc', 'admissions.applications', 'admissions.scan', ...self::FRONT_DESK],
        // The front desk hands out and takes in paper admission forms, and
        // keeps the enquiries, the visitor book and the complaints.
        // Parents' appointments too: answering them, and told of each one.
        'receptionist' => [...self::OFFICE_DESK, 'admissions.applications', 'admissions.scan', ...self::FRONT_DESK, 'frontdesk.appointments'],
        'nurse' => self::TEACHER,
        'transport_incharge' => self::BASE,
        'hostel_warden' => self::BASE,
        // The gate: the visitor book and nothing else of the front desk.
        'security' => [...self::BASE, 'frontdesk.visitors'],
        'support_staff' => self::BASE,
        // The stock, and stock in and out (M19-17).
        'store_keeper' => [...self::BASE, ...self::INVENTORY_DESK],
        // Reads every report and voucher, enters nothing.
        'auditor' => [...self::BASE, 'accounts.view', 'accounts.reports', 'accounts.analysis'],
        // Their children's homework, read on the app; and the notices
        // addressed to them or their children - only those (NoticeService).
        // A leave note for one of their children, from the app.
        // The school assistant, answering about their own children only -
        // attendance, fees, homework, notices (Chatbot\ParentIntents). Given
        // to roles already edited by 2026_10_16_200000_grant_chatbot_to_parents.
        // The school's Gallery on the app, like every other app user (gallery-plan.md 7, Q3).
        'parent' => ['students.view', 'homework.view', 'notices.view', 'attendance.child-leave.ask', 'attendance.child-leave.attach', ...self::PARENT_APP, 'chatbot.use', ...DashboardSections::PARENT, 'gallery.view'],
        // Their own class's E-library and every general subject (ElibraryScope),
        // and the school's Gallery.
        'student' => [...self::SMART_CLASS_READ, 'gallery.view'],
    ];

    /**
     * Sensitive fields a role sees in full by default (PageActions::SEE_*):
     * the office, which deals with the documents and the families, and the
     * teachers, who ring the parents. Admin and principal have them as every
     * action of their pages (FULL_ACTIONS). Nobody else does until the school
     * ticks it on Settings -> Permissions (docs/design/chatbot-no-ai.md 3.1).
     *
     * @var array<string, list<string>>
     */
    private const SEES = [
        'clerk' => ['students.view:aadhaar', 'students.view:contact'],
        'receptionist' => ['students.view:aadhaar', 'students.view:contact'],
        'accountant' => ['students.view:contact'],
        'class_teacher' => ['students.view:contact'],
        'teacher' => ['students.view:contact'],
    ];

    /**
     * Things a role can be allowed to do that are not a page of their own.
     *
     * @var array<string, array{0: string, 1: string}> ability => [label, what it means]
     */
    #[Words]
    private const ACTIONS = [
        // Was the Notices menu entry; reading is now the Notices tab of
        // Notifications, and still what the API token checks.
        'notices.view' => ['Read notices', 'The Notices tab on Notifications, notices on the dashboard, and on the app.'],
        'leave.apply' => ['My leave', 'Apply for their own leave. From the mobile app, for themselves only.'],
        'leave.attach' => ['My leave: attach a document', 'From the mobile app, and on Staff leave when applying for someone: one photo (up to 2 MB) or PDF (up to 3 MB), like a doctor’s note. Without it, leave is sent without a file.'],
        'notices.all' => ['See every notice sent', 'On Notice board: every notice, with who sent it and when. Without it a person sees only the notices they wrote or put up.'],
        'todo.assign' => ['Assign tasks to staff', 'On To-do: give a task to a member of staff who can be given tasks, and follow it until it is done. Needs To-do as well.'],
        'todo.receive' => ['Can be given tasks', 'On To-do: others can hand this person a task, and it shows under Given to you. Every staff role has it to start with, except admin and principal.'],
        'parents.logins' => ['Manage parent logins', 'Parent logins page, and Login access on Parents: give a father or mother a login, turn it on or off, reset the password, choose their pages, or take it away. A parent sees only their own children.'],
        'staff.logins' => ['Manage staff logins', 'Staff logins page, and Login access on the Staff directory: give staff logins, turn them on or off, reset passwords, or take a login away.'],
        'students.all' => ['See every class', 'For the Teacher and Class teacher roles: students, parents, attendance, ID cards and results of every class. Without it they see only the classes they teach - as class teacher or subject teacher, set on Timetable setup. Every other staff role already sees every class on the pages it is given.'],
        'students.erase' => ['Erase students for good', 'On Students: delete a student entered by mistake, with their documents - only one nothing else points at yet (no fees, attendance, marks, certificates or library books). It cannot be undone. Needs Students as well.'],
        'students.export' => ['Export students to Excel', 'On Students: every detail of the students listed, with their parents, in one spreadsheet. Aadhaar is masked. Needs Students as well.'],
        'staff.export' => ['Export staff to Excel', 'On the Staff directory: every detail of the staff listed, salary and bank included, in one spreadsheet. Aadhaar, PAN and the bank account number are masked. Needs Staff directory as well.'],
        'leave.approve' => ['Staff leave: approve or refuse', 'On the Staff leave page and on the app. Needs Staff leave as well to do it on screen.'],
        'attendance.child-leave.ask' => ['Student leave: send a request', 'Parents, from the mobile app: ask for leave for their own child, see the answer, and take back a request that is still waiting. The class teacher decides it on Student leave.'],
        'attendance.child-leave.attach' => ['Student leave: attach a document', 'Parents, from the mobile app: one photo (up to 2 MB) or PDF (up to 3 MB) with the leave request, like a doctor’s note. Without it, the request is sent without a file.'],
        // A parent's app, a screen at a time (PARENT_APP).
        'attendance.child' => ['Attendance of my children', 'Parents, on the mobile app: each child’s attendance month by month. Without it the Attendance tab is not shown.'],
        'fees.child' => ['Fees of my children', 'Parents, on the mobile app: what is due for each child, what is late, and what was paid. Without it the Fees menu and the fees card on the home screen are not shown.'],
        'profile.app-edit' => ['Edit their own profile on the app', 'Staff and parents, on the mobile app: change their own name, mobile and photo on My profile. Without it My profile is read only. The password can always be changed.'],
        'fees.child-receipts' => ['Fee receipts of my children', 'Parents, on the mobile app: the Receipts tab on Fees, and each receipt to open as a PDF. Without it a parent sees only what was paid and what is still due. Needs Fees of my children as well.'],
        'timetable.child' => ['Timetable of my children', 'Parents, on the mobile app: each child’s class timetable.'],
        'admit-cards.child' => ['Admit cards of my children', 'Parents, on the mobile app: each child’s admit card for an exam, once the school shows it to parents on Admit cards - the same card the school prints, to open or save as a PDF.'],
        'exams.child' => ['Exams of my children', 'Parents, on the mobile app: the date sheet of each child’s exams.'],
        'results.child' => ['Results of my children', 'Parents, on the mobile app: each child’s published results and report cards.'],
        'library.child' => ['Library books of my children', 'Parents, on the mobile app: the library books each child has taken, and the late ones. The button shows only for a child who is a library member.'],
        // Also a menu page of its own (Library -> My library books); this is
        // the hint under its tick.
        'library.own' => ['My library books', 'Library -> My library books on the website, and Library Books on the mobile app: the books they have taken from the school library, and when to return them. Read only. Shown only to staff who are library members.'],
        'holidays.view' => ['Holidays', 'Parents, on the mobile app: the school’s holiday list.'],
        'appointments.child' => ['Appointments', 'Parents, on the mobile app: ask to meet the front office, the accounts or the principal on a day and time, see the school’s answer, and cancel. The front desk answers on Appointments. Without it the Appointments menu and its card on the home screen are not shown.'],
        'exams.admit-cards.release' => ['Show admit cards to parents', 'On Admit cards: let the parents of a class see an exam’s admit card on the mobile app, and hide it again. Parents get a message when it is shown. Needs Admit cards as well.'],
        'exams.view' => ['Read the exam date sheet', 'Published exams, their subjects and dates, on the mobile app.'],
        'exam.marks.all' => ['Enter marks for every class', 'On Marks entry: every subject list, not only the ones the person teaches.'],
        'exam.marks.reopen' => ['Reopen submitted marks', 'Unlock a subject list a teacher has submitted, or close and open a whole exam’s marks entry. The principal has it to start with, and the super admin always.'],
        'results.manage' => ['Make and publish results', 'On Results: set a result up, make it, and publish it. Needs Results as well.'],
        'results.remarks' => ['Write result remarks', 'On Results: the remark on each student’s report card — for the sections the person is class teacher of. Needs Results as well.'],
        'session.reopen' => ['Reopen a closed session', 'A closed year’s marks and results cannot change. This opens one again — a correction after the year is shut.'],
        'subjects.result' => ['Decide marks or grade', 'On Subjects: whether a subject gets marks, a grade, or marks shown as a grade. Needs Subjects as well.'],
        'fees.relief.approve' => ['Approve waive off and concession', 'On Waive off approvals and on the mobile app: approve or refuse a waive off, a typed concession or a late fee waiver that went above the counter limit, and hear of each new one on the bell and the dashboard. Super admin always can.'],
        'fees.concession.approve' => ['Approve a concession', 'A concession that needs approving reduces nobody’s bill until somebody with this says so.'],
        'fees.waive' => ['Waive a late fee', 'On a student’s fee record: give up a fine that has already fallen due. The fee itself is untouched, and the reason is kept.'],
        'fees.adjust' => ['Correct a bill line', 'On a student’s fee record: a correction that is neither a concession nor a waiver — up or down, always with a reason.'],
        'fees.writeoff' => ['Write off a balance', 'Give up everything a student still owes, in one action. Reversible, recorded line by line. Above ₹5,000 the fee rules ask for a second approval.'],
        'fees.refund' => ['Refund money', 'Hand money back. The student owes it again from that moment, and it never becomes a negative receipt.'],
        'fees.refund.instalment' => ['Refund instalments', 'On a student’s fee record: tick paid instalments and hand the fee back, with a reason. The school may keep a part - a percentage or an amount. The instalments are then closed and not owed again. Goes into Accounts as Fees refund (Indirect Expenses), and what is kept as Fee refund deduction (Indirect Incomes). The late fee is never refunded.'],
        'fees.tc_adjust' => ['TC taken button (close fees on TC)', 'On Collect fees: tick the dues of a student who took a TC without paying and press TC taken. Those dues are closed and no longer owed; what was assigned at the start and what it came to after the TC are kept for the TC fee adjustments report. Undo brings the dues back. Nothing goes into Accounts - no money moved.'],
        'fees.defaulters.notify' => ['Send notice to fee defaulters', 'On Fee defaulters report: tick late dues and send the parents a notice with the amounts and your own message. Needs that report too.'],
        'reports.fees.demand-slip' => ['Print fee demand slip', 'On Fee dues report and Fee defaulters report: tick unpaid fees and print a demand slip for each student (and on Student fees -> Fee dues, from a row\'s Actions), with the school header - one page a student with a parent’s, a school’s and a bank’s copy, each fee on its own line, the late fee and the total. Needs one of those reports as well.'],
        'fees.receipt.cancel' => ['Cancel a receipt', 'The receipt keeps its number and stays in the series; every payment it made is reversed.'],
        'fees.entry.delete' => ['Delete a fee entry', 'On Fee collection and a student’s fee record: delete a receipt, a waive off or a counter concession, with a reason. The fee is owed again, the entry goes from every list, and from Accounts too. Its receipt number is never used again.'],
        'fees.split' => ['Pay monthly instead of quarterly', 'On a student’s fee record and on Collect fees: turn a quarter (or any longer instalment) into one bill per month for one student, or for all brothers and sisters. The total stays the same, nothing paid is touched, and it can be put back until a monthly bill is paid.'],
        'accounts.entry' => ['Enter income and expenses', 'Record money in and money out, and move money between cash and bank. Without Approve vouchers, a payment above the cashier limit waits for approval.'],
        'accounts.approve' => ['Approve vouchers', 'Pass or refuse an expense above the approval limit, and a cashier’s payment above the cashier limit.'],
        'accounts.journal' => ['Post journal entries', 'Corrections, depreciation and opening balances — entries that move no cash or bank.'],
        'accounts.bank' => ['Bank reconciliation', 'Cheques, bank statements and matching them to the books.'],
        'accounts.lock' => ['Lock and unlock months', 'A locked month takes no new entry and no cancellation. Close and reopen the financial year.'],
        'accounts.companies' => ['Accounts companies', 'Add, change and switch off the companies that keep separate books, and decide which students and staff go to which company.'],
        'accounts.companies.all' => ['See every accounts company', 'Accounts, fee collection and payroll of every company, with no company ticks of their own on Login access. Without it a person works only in the companies ticked for them. Super admin always can.'],
        'accounts.analysis' => ['Accounts analysis', 'Charts of income and expenses across months and heads.'],
        'students.lwtc' => ['LWTC students', 'Students who left without a TC: mark students LWTC from Students, type what each one owes, and make one active again. An LWTC student is on no register, roll or marks list.'],
        'fees.lwtc.collect' => ['Take money from LWTC students', 'On LWTC students: record money received - part payments too - with its date and time. Each one gets its own receipt and goes into Accounts as LWTC fees recovered. Needs LWTC students as well.'],
        'fees.previous_dues' => ['Previous year pending fees', 'On Collect fees: add fees a student did not pay last year (or in an earlier year) to this year’s fees, and remove that line while nothing is paid on it. Last year’s unpaid fees can be brought forward so they are not counted twice. Taking the money needs only Collect fees.'],
        'fees.transport' => ['Transport fees button', 'On Collect fees: give a student a transport fee at their own amount (monthly amount × months, one line), and take it off while nothing is paid on it. Taking the money needs only Collect fees.'],
        'students.tc.dues' => ['Issue a TC with fees due', 'On Transfer certificates: issue a TC although fees are outstanding. A reason is required, and it is kept on the TC with the amount. Needs Transfer certificates (Edit) as well.'],
        'chatbot.use' => ['Ask the school assistant', 'The Help button on every page: how to do a job, where a screen is, and figures from the records the person may already open. It never shows anything their pages would not. A parent asks about their own children only: attendance, fees due, homework and notices.'],
        // Payroll (payroll design §11). Reading the sheets is the Payroll
        // page itself (payroll.view); these are what happens inside it.
        'payroll.structure' => ['Set salaries', 'On Salary setup: the salary components, slabs, templates and each staff member’s salary, from a date. Needs Payroll as well.'],
        'payroll.approve_deductions' => ['Approve salary deductions', 'On Deduction approval: cut, forgive or turn into leave each absent, half day and LWP day. Nothing is cut from a salary until this is done. Needs Payroll as well.'],
        'payroll.prepare' => ['Prepare the salary sheet', 'Make the month’s sheet, rebuild it, and type TDS and other amounts on it before it is approved. Needs Payroll as well.'],
        'payroll.approve' => ['Approve the salary sheet', 'Lock the month’s sheet and number its payslips. After this no figure on it can change. Needs Payroll as well.'],
        'payroll.pay' => ['Pay salaries', 'Record an approved sheet as paid, from the bank or cash, which posts it to the accounts. Needs Payroll as well.'],
        // Inventory (inventory-module.md §3). Reports become a page of their own with M19-13.
        'inventory.approve' => ['Pass or refuse store entries', 'Pass or refuse a damaged or lost entry, a stock count that does not match, or an order to a shop, when it is above the limit in store settings. Needs Stock as well.'],
        'inventory.reports' => ['Store reports', 'The value of the stock, what was bought, and what each department used. Needs Stock as well.'],
        // Front desk (front-desk-module.md §7).
        'frontdesk.visitors.report' => ['Visitor report', 'Front desk -> Visitor report: every visitor between two dates, with who they are, why they came, whom they met, the child for a parent, and how long they stayed. Download in Excel.'],
        'frontdesk.complaints.resolve' => ['Resolve or close complaints', 'On Complaints: mark a complaint Resolved, with what was done, or Closed, with why. The person a complaint is given to can always resolve their own. Needs Complaints as well.'],
        // Staff chat (staff-chat-plan.md 3.1). chat.use, chat.view_logs and
        // chat.settings are pages too (the menu's Chat, Chat log and Chat
        // settings); their line here is the hint under the tick box. Chat
        // settings is a tick of its own, apart from Chat log (owner, 2026-11-13).
        'chat.use' => ['Chat', 'The Chat page and the Chat tab on the mobile app: talk to other staff one-to-one and in groups. Without it Chat is not shown anywhere, and nobody can start a chat with them or add them to a group. Staff only.'],
        'chat.create_group' => ['Make chat groups', 'On Chat: make a new group, give it a name and pick the staff in it. The person who makes a group looks after it. Needs Chat as well.'],
        'chat.send_files' => ['Send files in chat', 'On Chat: send photos, PDF, Word, Excel and the other files allowed on Chat settings. Without it only text can be sent. Needs Chat as well.'],
        'chat.view_logs' => ['Chat log', 'Chat log: read any staff chat, with deleted and changed messages, files and group changes. It is read-only, and opening a chat there is written in the Activity log.'],
        'chat.settings' => ['Chat settings', 'Chat settings: file size, file types, group size, and how long a message can be edited or deleted for everyone.'],
        // Smart class (smart-class-elibrary-plan.md 8, 11.0). For the menu
        // pages, the line here is the hint under the tick box.
        'smartclass.subjects' => ['Smart class books', 'Manage E-library: add, change and remove the E-library classes and the books in them.'],
        'elibrary.view' => ['E-library', 'The E-library page and the E-library tab on the mobile app: every E-library class and every general book (novels, story books), and in them the PDFs meant for them.'],
        'elibrary.manage' => ['Manage E-library: class books', 'Manage E-library: chapters, topics, PDFs and flip books of class books in every E-library class - add, change, remove.'],
        'elibrary.general' => ['Manage E-library: general books', 'Manage E-library: PDFs and flip books of general books like novels and story books - add, change, remove. These have no class.'],
        'elibrary.reports' => ['E-library report', 'Reports -> E-library report: which PDFs were opened, how many times, and by whom.'],
        'elibrary.settings' => ['E-library settings', 'E-library settings: the biggest PDF that can be uploaded, and whether readers may download or print.'],
        'elibrary.child' => ['E-library of my children', 'Parents, on the mobile app: every E-library class and every general book - the PDFs ticked for parents. Without it the E-library tab is not shown.'],
        'games.view' => ['Games', 'The Games item in Smart class. It says “Coming soon” until the first game is added.'],
        'games.manage' => ['Manage Games: class books', 'Manage Games: upload, change and remove the games on class books in every E-library class. Staff only.'],
        'games.general' => ['Manage Games: general books', 'Manage Games: upload, change and remove the games on general books like story books. These have no class. Staff only.'],
        'games.settings' => ['Games settings', 'Games settings: the biggest game zip that can be uploaded. Staff only.'],
        'games.report' => ['Game report', 'Reports -> Game report: which students played which game, how many times, and their best and last score. Staff only.'],
        'games.child' => ['Games of my children', 'Parents, on the mobile app: the Games tile. It says “Coming soon” until the first game is added.'],
        'quiz.view' => ['Quiz', 'The Quiz item in Smart class. It says “Coming soon” until the first quiz is added.'],
        'quiz.child' => ['Quiz of my children', 'Parents, on the mobile app: the Quiz tile. It says “Coming soon” until the first quiz is added.'],
        // Gallery (gallery-plan.md 1). gallery.view is the menu's Gallery page
        // too; its line here is the hint under the tick box.
        'gallery.view' => ['Gallery', 'The Gallery page and the Gallery tab on the mobile app: the school’s photos and YouTube videos, newest first, and saving posts to look at later. Saves are private to each person.'],
        'gallery.manage' => ['Post in Gallery', 'On Gallery: post photos (up to 10 in one post) or a YouTube video, change a post and remove it. Everybody who can see Gallery gets a message on the mobile app for each new post. Needs Gallery as well.'],
        // Staff attendance by location (staff-location-attendance-contract.md
        // 1). Being marked in and out by the app needs no tick: every staff
        // member logged in on the app is.
        'attendance.own' => ['My attendance', 'Staff -> My attendance on the website, and My attendance on the mobile app: their own attendance month by month, with check-in and check-out times, to read only. Every staff role has it to start with.'],
        'attendance.location-settings' => ['Staff attendance settings', 'System -> Staff attendance settings: choose By location / By face / Both, the location boxes, the face boxes and the school timings that decide Present, Late and Half day.'],
        'reports.attendance.location-log' => ['In / out log, Missing check-out, Time outside', 'Reports -> In / out log, Missing check-out and Time outside school: every in and out the staff app sent, with the phone model, IP address and distance. No role has it to start with; give it only to the people who check staff attendance.'],
        // Staff face attendance on Face Desk (staff-face-desk-contract.md 2).
        // No role has any of them to start with.
        'attendance.staff.face' => ['Face attendance: staff', 'Sign in on Face Desk, the app on the office computer, and take staff attendance by face on it once the computer is approved. Every scan is saved under this login.'],
        'attendance.staff.arrival-push' => ['Push when staff come in', 'On the mobile app: a push each time a staff member is marked in for the day, by face or by location, with the time. Tapping it opens today’s staff attendance. The principal’s by default.'],
        'attendance.face.enrol' => ['Register staff faces', 'On Face Desk: the Register faces screen - register, redo or remove an active staff member’s face, which gives them a Face ID. Needs Face attendance: staff as well.'],
        'attendance.face.qr' => ['Face attendance desks', 'Staff -> Face attendance desks: approve or stop the Face Desk computers, and see which active staff still have no face registered.'],
        'reports.attendance.face-log' => ['Staff face attendance log', 'Reports -> Staff face attendance log: every face scan with its small photo, the Face ID it matched and the login that took it. No role has it to start with.'],
        'settings.permissions.system' => ['Give System permissions', 'On Settings -> Permissions and Login access: see the System pages and tick them for a role or a person. Without it those ticks are not shown. Super admin always can.'],
        'settings.appearance.everyone' => ['Set the look for everyone', 'On Theme & fonts: make one theme, text sizes and light or dark everyone’s, replacing what each person chose.'],
    ];

    /** @var list<string>|null */
    private static ?array $names = null;

    /** Whether an ability is for staff only - never a parent's or a student's. */
    public static function isStaffOnly(string $ability): bool
    {
        return Str::is(self::STAFF_ONLY, $ability);
    }

    /** @return list<string> what a role with this code starts with */
    public static function defaults(string $roleCode): array
    {
        // Written in the module's old broad ticks; each becomes the pages
        // and actions it covers (AccountsAbilities::legacy, owner 2026-12-12).
        // So are Exam reports and Payroll, whose entries are ticks of their own (SplitPages).
        $pages = SplitPages::expand(AccountsAbilities::expand(self::DEFAULTS[$roleCode] ?? []));

        // Being given tasks on To-do (TaskService::RECEIVE): every staff role,
        // the school's own ones too, but the two that hand tasks out (owner,
        // 2026-12-11 - it was those roles by name, now a tick).
        if (! in_array($roleCode, self::NOT_TASKED, true)) {
            $pages[] = 'todo.receive';
        }

        // System starts with the principal only (owner, 2026-12-07); any other
        // role is given it on Permissions.
        if ($roleCode !== self::SYSTEM_ROLE) {
            $pages = array_values(array_diff($pages, self::SYSTEM_PAGES));
        }

        // The accountant's dashboard is the money, not the school's
        // attendance (owner, 2026-10-03): their own set of sections in place
        // of the staff one.
        if ($roleCode === 'accountant') {
            $pages = [
                ...array_values(array_diff($pages, DashboardSections::abilities())),
                ...DashboardSections::ACCOUNTANT,
            ];
        }

        // Each page's Add, Edit and Delete (PageActions): everything for the
        // admin and the principal; for every other role - staff and parents -
        // View alone, besides the everyday work a teacher cannot do without
        // (owner, 2026-09-22).
        // A parent reads: the everyday work is staff work, and a parent given
        // Homework is given it to read their children's, not to set it.
        $actions = match (true) {
            in_array($roleCode, self::FULL_ACTIONS, true) => PageActions::forPages($pages),
            $roleCode === 'parent' => [],
            default => [
                ...PageActions::everydayFor($pages),
                ...array_filter(self::SEES[$roleCode] ?? [], fn (string $a) => in_array(PageActions::pageOf($a), $pages, true)),
            ],
        };

        return array_values(array_unique([...$pages, ...$actions]));
    }

    /**
     * What this account may do right now. An account with no role gets
     * nothing - never everything, which is the failure mode that matters.
     *
     * @return list<string>
     */
    public static function for(?User $user): array
    {
        return app(RoleAbilities::class)->for($user);
    }

    /**
     * What the school gave this account, before the licence takes out the
     * modules that are off - what a phone token carries (RoleAbilities::granted).
     * Screens and /auth/me use for(); only tokens are minted from this.
     *
     * @return list<string>
     */
    public static function granted(?User $user): array
    {
        return app(RoleAbilities::class)->granted($user);
    }

    /**
     * Who sees and hands out the System ticks on the permission screens:
     * super admin, and whoever holds SYSTEM_GRANT - the principal by default
     * (owner, 2026-12-07; a tick since 2026-12-11). Anybody else given
     * Settings -> Permissions sees the rest of the list, not System.
     */
    public static function managesSystem(?User $user): bool
    {
        $role = $user?->role;

        return $role !== null && ($role->isSuperAdmin() || self::allows($user, self::SYSTEM_GRANT));
    }

    /** Whether this person sees every accounts company (ALL_COMPANIES). */
    public static function seesEveryCompany(?User $user): bool
    {
        $role = $user?->role;

        return $role !== null && ($role->isSuperAdmin() || self::allows($user, self::ALL_COMPANIES));
    }

    /** A System page, or its Add, Edit or Delete; Menu order and SYSTEM_GRANT too. */
    public static function isSystemTick(string $ability): bool
    {
        return in_array(PageActions::isAction($ability) ? PageActions::pageOf($ability) : $ability, [...self::SYSTEM_PAGES, MenuOrder::ABILITY, self::SYSTEM_GRANT], true);
    }

    /**
     * The permission screens' list as this person may see it: without the
     * System ticks for anybody but super admin and the principal.
     *
     * @param  array<string, list<array<string, mixed>>>  $catalogue
     * @return array<string, list<array<string, mixed>>>
     */
    public static function forViewer(array $catalogue, ?User $viewer): array
    {
        if (self::managesSystem($viewer)) {
            return $catalogue;
        }

        return array_filter(
            array_map(fn (array $rows) => array_values(array_filter($rows, fn (array $row) => ! self::isSystemTick($row['ability']))), $catalogue),
            fn (array $rows) => $rows !== [],
        );
    }

    /** Whether the sidebar shows this person the System group at all (Bank accounts aside). */
    public static function seesSystem(?User $user): bool
    {
        $role = $user?->role;

        if ($role === null) {
            return false;
        }

        // Super admin always; anybody else while they hold a System page.
        return $role->isSuperAdmin()
            || array_intersect([...self::SYSTEM_PAGES, MenuOrder::ABILITY], self::for($user)) !== [];
    }

    public static function allows(?User $user, string $ability): bool
    {
        return in_array($ability, self::for($user), true);
    }

    /**
     * Every ability the application knows - each page in the menu, plus the
     * actions. What super admin holds, and what a Gate is defined for.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return self::$names ??= array_values(array_unique([
            ...collect(Menu::sections())->flatten(1)->pluck('ability')->all(),
            ...PageActions::all(),
            ...array_keys(self::ACTIONS),
            ...DashboardSections::abilities(),
            // Every accounts page, also one whose menu entry waits for its
            // route (Consolidated report, before the routes are read).
            ...AccountsAbilities::pages(),
            // Held, never ticked: while any accounts page they covered is.
            ...AccountsAbilities::DERIVED,
        ]));
    }

    /** Pages nobody ticks on the permission screens: hidden ones and super admin's own. */
    private static function notTicked(string $ability): bool
    {
        return in_array($ability, [...self::HIDDEN, ...self::SUPER_ADMIN_ONLY, ...AccountsAbilities::DERIVED], true);
    }

    /**
     * The permission screen's list: the menu's own groups and entries, then
     * the actions, each with whether it can be ticked at all.
     *
     * $forParents (owner, 2026-11-07): the "Parents' mobile app" box is only
     * a parent role's - false leaves it out for a staff role or a member of
     * staff, true keeps it, null (every list, for a label) keeps everything.
     *
     * @return array<string, list<array{ability: string, label: string, hint: ?string, ready: bool, locked: bool}>>
     */
    public static function catalogue(?bool $forParents = null): array
    {
        $groups = [];
        $seen = [];

        // A module the licence has switched off is not offered: ticking a
        // page nobody can open would only confuse. What the school had ticked
        // for it stays stored (RoleAbilities::forRole), ready for the day the
        // module comes back.
        $disabled = app(License::class)->current()->disabledModules();
        $offered = fn (string $ability) => ! LicenseModules::isOff($ability, $disabled);

        foreach (Menu::sections() as $heading => $items) {
            foreach ($items as $item) {
                // A page that rides on another page's ability (Licence, on
                // School details') is one tick, not two.
                if (isset($seen[$item['ability']]) || ! $offered($item['ability']) || self::notTicked($item['ability'])) {
                    continue;
                }

                $seen[$item['ability']] = true;

                // A box of its own inside the menu group's panel ("Examination ·
                // Consolidated"), as the sidebar has a dropdown for those pages.
                $groups[match (true) {
                    self::isStaffOnly($item['ability']) => __(self::CHAT_GROUP),
                    isset($item['tick_group']) => $heading.' · '.$item['tick_group'],
                    default => $heading,
                }][] = [
                    'ability' => $item['ability'],
                    // Pages sharing one ability (Exam reports) name the tick themselves.
                    'label' => $item['permission'] ?? $item['label'],
                    'hint' => match (true) {
                        $item['ability'] === 'settings.appearance' => __('Each person’s own theme and text sizes, so it is always on.'),
                        $item['ability'] === 'notifications.view' => __('Everybody has their own notifications, so it is always on. The Notices tab inside it follows “Read notices”.'),
                        in_array($item['ability'], self::ALWAYS, true) => __('Everybody who signs in lands here, so it is always on.'),
                        // A page that also says what it is for (Visitor report).
                        isset(self::ACTIONS[$item['ability']]) => __(self::ACTIONS[$item['ability']][1]),
                        default => null,
                    },
                    'ready' => $item['ready'],
                    'locked' => in_array($item['ability'], self::ALWAYS, true),
                    // Add, Edit, Delete - only those this page has.
                    'actions' => array_map(fn (string $action) => [
                        'ability' => PageActions::ability($item['ability'], $action),
                        'label' => PageActions::actionLabel(PageActions::ability($item['ability'], $action)),
                    ], PageActions::of($item['ability'])),
                ];
            }
        }

        // What each person's dashboard carries, a card at a time, boxed the
        // way the dashboard is laid out (DashboardSections::GROUPS). Not
        // locked: only the dashboard page itself is always on.
        foreach (DashboardSections::GROUPS as $heading => $sections) {
            foreach ($sections as $ability) {
                [$label, $hint] = DashboardSections::SECTIONS[$ability];

                $groups[__($heading)][] = [
                    'ability' => $ability,
                    'label' => __($label),
                    'hint' => __($hint),
                    'ready' => true,
                    'locked' => false,
                    'actions' => [],
                ];
            }
        }

        foreach (self::ACTIONS as $ability => [$label, $hint]) {
            // An action that has a menu page of its own too (Staff logins)
            // is ticked once, on the page - the same ability either way.
            if (! $offered($ability) || isset($seen[$ability]) || self::notTicked($ability)) {
                continue;
            }

            // A parent's app screens are boxed together, apart from the
            // staff's actions, so the parent role's ticks are in one place.
            // The chat ticks with the Chat page, in a box of their own.
            $row = [
                'ability' => $ability,
                'label' => __($label),
                'hint' => __($hint),
                'ready' => true,
                'locked' => false,
                'actions' => [],
            ];

            // Under its own page, when that page is on the list.
            if (! in_array($ability, self::PARENT_APP, true) && self::placeUnderPage($groups, $row, self::ACTION_PAGE[$ability] ?? null)) {
                continue;
            }

            $heading = match (true) {
                in_array($ability, self::PARENT_APP, true) => __('Parents’ mobile app'),
                self::isStaffOnly($ability) => __(self::CHAT_GROUP),
                // Fee actions (TC taken, waive, refund...) sit with the Student
                // fees pages, where the school looks for them (owner, 2026-12-08).
                str_starts_with($ability, 'fees.') && isset($groups[__('Student fees')]) => __('Student fees'),
                default => __('Actions inside pages'),
            };

            $groups[$heading][] = $row;
        }

        if ($forParents === false) {
            unset($groups[__('Parents’ mobile app')]);
        }
        // Chat is for staff only: a parent role or a parent's login is never
        // offered it, so nobody can tick it by mistake.
        if ($forParents === true) {
            unset($groups[__(self::CHAT_GROUP)]);
        }

        return $groups;
    }

    /**
     * Put an action's row right under its page's row (and any action already
     * put there), marked `inside` with the page's name. False when the page
     * is not on the list - a licence switched it off, or there is no page.
     *
     * @param  array<string, list<array<string, mixed>>>  $groups
     * @param  array<string, mixed>  $row
     */
    private static function placeUnderPage(array &$groups, array $row, ?string $page): bool
    {
        if ($page === null) {
            return false;
        }

        foreach ($groups as $heading => $rows) {
            $at = null;
            foreach ($rows as $i => $existing) {
                if ($existing['ability'] === $page) {
                    $at = $i;
                    $row['inside'] = $existing['label'];
                } elseif ($at !== null && ($existing['inside'] ?? null) === $row['inside']) {
                    $at = $i;
                }
            }

            if ($at !== null) {
                array_splice($groups[$heading], $at + 1, 0, [$row]);

                return true;
            }
        }

        return false;
    }
}
