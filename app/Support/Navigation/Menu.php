<?php

namespace App\Support\Navigation;

use Illuminate\Support\Facades\Route;

/**
 * The main menu - and, because of that, the list of pages a role can be given.
 *
 * One entry per job, not per module: marking attendance, reading its reports
 * and declaring holidays are three entries, because a teacher does the first,
 * the office the second and an admin the third.
 *
 * **This is the single definition.** It used to live inline in the app layout;
 * it moved here when Settings → Permissions needed the same list, because a
 * permission screen that kept its own copy of "the pages" would be out of
 * date the first time somebody added a menu entry - and the page they added
 * would be the one nobody could grant. The sidebar, the permission screen and
 * the Gates all read this.
 *
 * Every entry names its `ability`. That name is also the `can:` middleware on
 * the entry's route and the Sanctum token ability for the same job over the
 * API - one vocabulary, three places that cannot disagree.
 *
 * `sidebar` => false keeps a page out of the sidebar while it stays a page a
 * role can be given - a step reached from another page. `library_member` =>
 * true shows it in the sidebar only to staff who are library members. `unless` => ability (or a list)
 * hides the entry from whoever holds one of them (a second, narrower door
 * to a page they already reach from another entry).
 *
 * `actions` lists what the page lets you change - add, edit, delete - each
 * given on its own on Settings -> Permissions as `<ability>:<action>`
 * (Support\Access\PageActions). A page without it only shows things.
 */
class Menu
{
    /**
     * @return array<string, list<array{icon: string, label: string, route: ?string, ready: bool, ability: string, actions?: list<string>, active?: list<string>, sidebar?: bool, library_member?: bool, unless?: string|list<string>, permission?: string, tick_group?: string, coming_soon?: string, children?: list<array{label: string, route: string, ability?: string, params?: array<string, string>, children?: list<array{label: string, route: string, ability?: string}>}>}>>
     */
    public static function sections(): array
    {
        return [
            __('Overview') => [
                ['icon' => 'dashboard', 'label' => __('Dashboard'), 'route' => 'dashboard', 'ready' => true, 'ability' => 'dashboard.view'],
                ['icon' => 'todo', 'label' => __('To-do'), 'route' => 'todos.index', 'ready' => true, 'ability' => 'todo.use', 'actions' => ['add', 'edit', 'delete']],
            ],
            __('Academics') => [
                // Aadhaar and Contact are not changes: seeing a student's full Aadhaar,
                // and their and their parents' phone and address, unmasked. Only
                // the chatbot reads them so far (docs/design/chatbot-no-ai.md 3.1).
                ['icon' => 'students', 'label' => __('Students'), 'route' => 'students.index', 'ready' => true, 'ability' => 'students.view', 'actions' => ['add', 'edit', 'quick-edit', 'delete', 'aadhaar', 'contact'],
                    // Named, or the students.* guess would claim the ID cards page too.
                    'active' => ['students.index', 'students.create', 'students.edit', 'students.import']],
                // What the records still lack, class by class, and filling it
                // in: View to read the counts, Edit to fill the gaps.
                ['icon' => 'lists', 'label' => __('Incomplete data'), 'route' => 'students.incomplete', 'ready' => true, 'ability' => 'students.incomplete', 'actions' => ['edit'],
                    'active' => ['students.incomplete', 'students.incomplete.list']],
                // Every student's face and their parents', class by class: View to
                // look, Edit to add, change or remove one.
                ['icon' => 'students', 'label' => __('Photographs'), 'route' => 'students.photos', 'ready' => true, 'ability' => 'students.photos', 'actions' => ['edit']],
                // One student's whole time in the school, year by year - every
                // session, TC and LWTC students too. Read only (owner, 2026-12-06).
                ['icon' => 'register', 'label' => __('Student history'), 'route' => 'students.history', 'ready' => true, 'ability' => 'students.history',
                    'active' => ['students.history', 'students.history.print']],
                // Many students' details on one grid, a class and section at a
                // time, saved through the same rules as Edit student.
                ['icon' => 'students', 'label' => __('Bulk edit'), 'route' => 'students.bulk-edit', 'ready' => true, 'ability' => 'students.bulk-edit'],
                // Every change to a student's or parent's record, from any
                // screen: who made it, when, old value and new. Read only.
                ['icon' => 'register', 'label' => __('Student change log'), 'route' => 'students.change-log', 'ready' => true, 'ability' => 'students.change-log'],
                // One Parent ID per family: change a parent here, not on each child.
                ['icon' => 'parents', 'label' => __('Parents'), 'route' => 'parents.index', 'ready' => true, 'ability' => 'parents.view', 'actions' => ['edit'],
                    'active' => ['parents.index', 'parents.login']],
                // Every father's and mother's login on one page: on, off, make, reset.
                ['icon' => 'key', 'label' => __('Parent logins'), 'route' => 'parents.logins', 'ready' => true, 'ability' => 'parents.logins',
                    'permission' => __('Manage parent logins'), 'active' => ['parents.logins']],
                // Set by a teacher to a class-section they teach; read by the
                // section's parents on the app. Web and /api/v1 share it.
                ['icon' => 'lists', 'label' => __('Homework'), 'route' => 'homework.index', 'ready' => true, 'ability' => 'homework.view', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Student ID cards'), 'route' => 'students.id-cards', 'ready' => true, 'ability' => 'students.id-cards', 'actions' => ['edit', 'delete']],
                // Prepare (Add), correct and issue (Edit), discard a draft or
                // cancel an issued one (Delete). Issuing with fees due is the
                // students.tc.dues action on its own.
                ['icon' => 'register', 'label' => __('Transfer certificates'), 'route' => 'students.tc', 'ready' => true, 'ability' => 'students.tc', 'actions' => ['add', 'edit', 'delete']],
                // Issue (Add), change an issued one keeping its number (Edit),
                // cancel an issued one (Delete).
                ['icon' => 'register', 'label' => __('Character certificates'), 'route' => 'students.character', 'ready' => true, 'ability' => 'students.character', 'actions' => ['add', 'edit', 'delete']],
                // Classes and sections are what a school teaches, not how the
                // software is configured - they belong next to the students who
                // sit in them, not under System.
                ['icon' => 'classes', 'label' => __('Classes'), 'route' => 'settings.classes', 'ready' => true, 'ability' => 'classes.manage', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'sections', 'label' => __('Sections'), 'route' => 'settings.sections', 'ready' => true, 'ability' => 'sections.manage', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'subjects', 'label' => __('Subjects'), 'route' => 'settings.subjects', 'ready' => true, 'ability' => 'subjects.manage', 'actions' => ['add', 'edit', 'delete']],
                // Who is class teacher of each section and who teaches each
                // subject - the one place they are set (timetable, marks entry
                // and a teacher's own classes read them).
                ['icon' => 'staff', 'label' => __('Class teachers'), 'route' => 'academics.teachers', 'ready' => true, 'ability' => 'academics.teachers', 'actions' => ['edit']],
                ['icon' => 'students', 'label' => __('Optional subjects'), 'route' => 'academics.optionals', 'ready' => true, 'ability' => 'academics.optionals', 'actions' => ['edit']],
                // Marking only. Its reports are under Reports.
                ['icon' => 'attendance', 'label' => __('Student attendance'), 'route' => 'attendance.index', 'ready' => true,
                    'ability' => 'attendance.mark', 'actions' => ['edit'], 'active' => ['attendance.index', 'attendance.import']],
                // Parents' leave notes for their children, sent from the app:
                // the class teacher approves or refuses them, and an approved
                // note puts the child on Leave in the register. Opening the
                // page is deciding - a teacher sees only the sections they are
                // class teacher of; "See every class" sees them all.
                ['icon' => 'leave', 'label' => __('Student leave'), 'route' => 'attendance.child-leave', 'ready' => true, 'ability' => 'attendance.child-leave'],
                // What the timetable is built from.
                ['icon' => 'timetable', 'label' => __('Timetable setup'), 'route' => 'timetable.setup', 'ready' => true, 'ability' => 'timetable.setup', 'actions' => ['edit'],
                    // Generating a routine rewrites the whole school's week, so
                    // it belongs to whoever sets the timetable up, not to
                    // everybody who can read it.
                    'active' => ['timetable.setup', 'timetable.generate']],
                ['icon' => 'timetable', 'label' => __('Timetable'), 'route' => 'timetable.routine', 'ready' => true, 'ability' => 'timetable.view',
                    'active' => ['timetable.routine']],
                // The end of the year: the whole school moves up a class at
                // once, so it is a list somebody reads before anything moves.
                ['icon' => 'sessions', 'label' => __('Promotion'), 'route' => 'academics.rollover', 'ready' => true, 'ability' => 'sessions.rollover', 'actions' => ['add', 'edit', 'delete'],
                    'active' => ['academics.rollover']],
            ],
            // Online admission: the applications, the paper forms scanned in,
            // and whether the school is taking applications at all. The
            // public form itself is at /admission and needs no login.
            __('Admissions') => [
                // Review an application (Edit also approves or rejects it),
                // remove one (Delete).
                ['icon' => 'students', 'label' => __('Applications'), 'route' => 'admissions.index', 'ready' => true, 'ability' => 'admissions.applications', 'actions' => ['edit', 'delete'],
                    'active' => ['admissions.index', 'admissions.review']],
                // Upload a scanned paper form (Add); the AI reads it into an application.
                ['icon' => 'register', 'label' => __('Scan paper forms'), 'route' => 'admissions.scan', 'ready' => true, 'ability' => 'admissions.scan', 'actions' => ['add']],
                ['icon' => 'settings', 'label' => __('Admission settings'), 'route' => 'admissions.settings', 'ready' => true, 'ability' => 'admissions.settings', 'actions' => ['edit']],
            ],
            // Setting exams up is the admin's and principal's. Marks entry,
            // results and report cards join this group as they land.
            __('Examination') => [
                // Setting an exam up, a menu each as in the old ERP (owner,
                // 2026-12-04): its name, its classes and marks, the subjects.
                ['icon' => 'exams', 'label' => __('Exam name'), 'route' => 'exams.index', 'active' => ['exams.index'], 'ready' => true, 'ability' => 'exams.setup', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'settings', 'label' => __('Exam setup'), 'route' => 'exams.marks', 'ready' => true, 'ability' => 'exams.marks', 'actions' => ['edit', 'delete']],
                // Only subjects ticked for Exams on Subjects are listed here.
                ['icon' => 'subjects', 'label' => __('Exam subjects'), 'route' => 'exams.subjects', 'ready' => true, 'ability' => 'exams.papers', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'lists', 'label' => __('Grade scales'), 'route' => 'exams.grades', 'ready' => true, 'ability' => 'exams.grades', 'actions' => ['add', 'edit', 'delete']],
                // Parked (owner, 2026-09-23): it seats a day's papers, and
                // Exam subjects no longer dates them. The screen, its route
                // and its tests stay for when a date sheet comes back.
                ['icon' => 'rooms', 'label' => __('Seat plan'), 'route' => 'exams.seating', 'ready' => false, 'ability' => 'exams.seating', 'actions' => ['edit']],
                // Out of the sidebar (owner, 2026-09-30): Marks register below
                // enters the same marks. The page, its route and its permission
                // stay - submitting and reopening a subject list live there,
                // and the register's locked-subject note links to it.
                ['icon' => 'register', 'label' => __('Marks entry'), 'route' => 'exams.entry', 'ready' => true, 'sidebar' => false, 'ability' => 'exam.marks.enter', 'actions' => ['edit']],
                // The same marks, cut the other way: a section's students
                // down, every subject across, one part of the result at a
                // time. Its summary and log are tabs of it, not menu entries.
                ['icon' => 'register', 'label' => __('Marks register'), 'route' => 'exams.register', 'ready' => true, 'ability' => 'exam.marks.register', 'actions' => ['edit'],
                    'active' => ['exams.register', 'exams.register.summary', 'exams.register.log']],
                // Days attended out of days counted, as the report card prints
                // them: worked out from Student attendance, corrected by hand.
                ['icon' => 'attendance', 'label' => __('Exam attendance'), 'route' => 'exams.attendance', 'ready' => true, 'ability' => 'exam.attendance', 'actions' => ['edit']],
                // A class's and section's admit cards: each subject's date,
                // time and room typed here, then printed (owner, 2026-10-10).
                // Typing the dates is part of printing the cards, so View is
                // the whole permission - no Add, Edit or Delete.
                ['icon' => 'register', 'label' => __('Admit cards'), 'route' => 'exams.admit-cards', 'ready' => true, 'ability' => 'exams.admit-cards',
                    'active' => ['exams.admit-cards']],
                // Out of the sidebar (owner, 2026-09-30): Exam reports -> Report
                // cards prints the cards now. The page, its route and its
                // permission stay - other screens still link to it.
                ['icon' => 'results', 'label' => __('Results'), 'route' => 'exams.results', 'ready' => true, 'sidebar' => false, 'ability' => 'exams.results', 'actions' => ['add', 'edit', 'delete'],
                    'active' => ['exams.results', 'exams.results.card', 'exams.results.cards']],
                // Out of the Exam reports dropdown, straight under Examination
                // (owner, 2026-12-14). Old "Students Tabulation Report": marks
                // and weak subjects (2026-12-04).
                ['icon' => 'register', 'label' => __('Students tabulation'), 'route' => 'exams.report.tabulation', 'ready' => true, 'ability' => 'exams.report.tabulation'],
                // Printed from the layout of each class (Report layouts).
                ['icon' => 'results', 'label' => __('Report cards'), 'route' => 'exams.report.cards', 'ready' => true, 'ability' => 'exams.report.cards'],
                // The old ERP's exam reports, a page each, as a dropdown in the
                // sidebar (owner, 2026-09-30: "exam reports ke under submenu",
                // "submenu dropdown style karo"). Worked out from the marks when
                // printed (docs/reference/sophia-exam-reports.md). Each entry
                // is its own tick on Permissions (owner, 2026-12-12;
                // Support\Access\SplitPages); the dropdown's own tick is the
                // first entry. Edit: the report notes and the rules the
                // reports go by.
                // The three consolidated reports are a dropdown inside it
                // (owner, 2026-12-14), and a "Consolidated" box on Permissions
                // (`tick_group`) - the dropdown's own tick with them.
                ['icon' => 'register', 'label' => __('Exam reports'), 'permission' => __('Consolidated — all class'), 'route' => 'exams.report.all-class', 'ready' => true, 'ability' => 'exams.reports', 'actions' => ['edit'],
                    'tick_group' => __('Consolidated'),
                    // Every report page but the two above, which light up on their own.
                    'active' => ['exams.report.all-class', 'exams.report.marksheet', 'exams.report.ia-9-10', 'exams.report.combine',
                        'exams.report.udise', 'exams.report.toolsheets', 'exams.report.academic', 'exams.report.activity',
                        'exams.report.notes', 'exams.report.layouts', 'exams.report.layouts.*', 'exams.report.rules'],
                    'children' => [
                        // Out of the menu and off Permissions (owner, 2026-12-14).
                        // The page, its route and its tick stay (Abilities::HIDDEN).
                        // ['label' => __('All marksheet'), 'route' => 'exams.report.marksheet', 'ability' => 'exams.report.marksheet'],
                        // A dropdown inside the dropdown (owner, 2026-12-14). Its
                        // route is the first page's, for the collapsed rail.
                        ['label' => __('Consolidated'), 'route' => 'exams.report.all-class', 'children' => [
                            ['label' => __('All class'), 'route' => 'exams.report.all-class'],
                            ['label' => __('IA and exam'), 'route' => 'exams.report.ia-9-10', 'ability' => 'exams.report.ia-9-10'],
                            ['label' => __('Exams combined'), 'route' => 'exams.report.combine', 'ability' => 'exams.report.combine'],
                        ]],
                        ['label' => __('UDISE+ results'), 'route' => 'exams.report.udise', 'ability' => 'exams.report.udise'],
                        ['label' => __('Toolsheets'), 'route' => 'exams.report.toolsheets', 'ability' => 'exams.report.toolsheets'],
                        // Monthly sheets a class teacher fills by hand (2026-12-09).
                        ['label' => __('Academic sheet'), 'route' => 'exams.report.academic', 'ability' => 'exams.report.academic'],
                        ['label' => __('Activity sheet'), 'route' => 'exams.report.activity', 'ability' => 'exams.report.activity'],
                        ['label' => __('Report notes'), 'route' => 'exams.report.notes', 'ability' => 'exams.report.notes'],
                        // Edit only: the pages themselves turn anybody else away.
                        ['label' => __('Report layouts'), 'route' => 'exams.report.layouts', 'ability' => 'exams.reports:edit'],
                        ['label' => __('Report rules'), 'route' => 'exams.report.rules', 'ability' => 'exams.reports:edit'],
                    ]],
                // Each Exam reports entry, one tick each (SplitPages).
                // All marksheet: off the menu, and off Permissions through
                // Abilities::HIDDEN (owner, 2026-12-14). The entry stays so the
                // page's tick stays known: whoever holds it can still open it.
                ['icon' => 'register', 'label' => __('All marksheet'), 'route' => 'exams.report.marksheet', 'ready' => true, 'sidebar' => false, 'ability' => 'exams.report.marksheet'],
                ['icon' => 'register', 'label' => __('Consolidated — IA and exam'), 'route' => 'exams.report.ia-9-10', 'ready' => true, 'sidebar' => false, 'tick_group' => __('Consolidated'), 'ability' => 'exams.report.ia-9-10'],
                ['icon' => 'register', 'label' => __('Consolidated — exams combined'), 'route' => 'exams.report.combine', 'ready' => true, 'sidebar' => false, 'tick_group' => __('Consolidated'), 'ability' => 'exams.report.combine'],
                ['icon' => 'register', 'label' => __('UDISE+ results'), 'route' => 'exams.report.udise', 'ready' => true, 'sidebar' => false, 'ability' => 'exams.report.udise'],
                ['icon' => 'register', 'label' => __('Toolsheets'), 'route' => 'exams.report.toolsheets', 'ready' => true, 'sidebar' => false, 'ability' => 'exams.report.toolsheets'],
                ['icon' => 'register', 'label' => __('Academic sheet'), 'route' => 'exams.report.academic', 'ready' => true, 'sidebar' => false, 'ability' => 'exams.report.academic'],
                ['icon' => 'register', 'label' => __('Activity sheet'), 'route' => 'exams.report.activity', 'ready' => true, 'sidebar' => false, 'ability' => 'exams.report.activity'],
                ['icon' => 'register', 'label' => __('Report notes'), 'route' => 'exams.report.notes', 'ready' => true, 'sidebar' => false, 'ability' => 'exams.report.notes'],
            ],
            // Staff gets its own group: attendance, leave and payroll all land
            // here, and none of them is academics.
            __('Staff') => [
                ['icon' => 'staff', 'label' => __('Staff directory'), 'route' => 'staff.index', 'ready' => true, 'ability' => 'staff.view', 'actions' => ['add', 'edit', 'delete'],
                    // Named, or the staff.* guess would claim staff.leave as well.
                    'active' => ['staff.index', 'staff.create', 'staff.edit', 'staff.login', 'staff.import']],
                // Every staff login on one page, changed many at a time. The
                // same ability as one person's Login access.
                ['icon' => 'key', 'label' => __('Staff logins'), 'route' => 'staff.logins', 'ready' => true, 'ability' => 'staff.logins',
                    'permission' => __('Manage staff logins'), 'active' => ['staff.logins']],
                // What staff records still lack, designation by designation:
                // View to read the counts, Edit to fill the gaps.
                ['icon' => 'lists', 'label' => __('Staff incomplete data'), 'route' => 'staff.incomplete', 'ready' => true, 'ability' => 'staff.incomplete', 'actions' => ['edit'],
                    'active' => ['staff.incomplete', 'staff.incomplete.list']],
                // Departments and designations in order: the Staff
                // directory lists staff in it (owner, 2026-12-07).
                ['icon' => 'lists', 'label' => __('Staff order'), 'route' => 'staff.order', 'ready' => true, 'ability' => 'staff.order', 'actions' => ['edit']],
                ['icon' => 'register', 'label' => __('Staff ID cards'), 'route' => 'staff.id-cards', 'ready' => true, 'ability' => 'staff.id-cards', 'actions' => ['edit', 'delete']],
                ['icon' => 'check', 'label' => __('Staff attendance'), 'route' => 'attendance.staff', 'ready' => true, 'ability' => 'attendance.staff.mark', 'actions' => ['edit'],
                    'active' => ['attendance.staff', 'attendance.staff.import']],
                // Staff face attendance on Face Desk (staff-face-desk-contract.md
                // 5): Face attendance says where it went (and carries the tick
                // the Face Desk login needs); Face attendance desks approves the
                // computers. Neither is any role's by default.
                ['icon' => 'check', 'label' => __('Face attendance'), 'route' => 'face-kiosk', 'ready' => true, 'ability' => 'attendance.staff.face',
                    'active' => ['face-kiosk', 'face-kiosk.*']],
                ['icon' => 'key', 'label' => __('Face attendance desks'), 'route' => 'attendance.face-qr', 'ready' => true, 'ability' => 'attendance.face.qr'],
                // Their own month, read only (owner, 2026-12-15): the same as the app's.
                ['icon' => 'check', 'label' => __('My attendance'), 'route' => 'attendance.mine', 'ready' => true, 'ability' => 'attendance.own'],
                ['icon' => 'load', 'label' => __('Teacher load'), 'route' => 'timetable.teachers', 'ready' => true, 'ability' => 'timetable.teachers', 'actions' => ['edit']],
                ['icon' => 'leave', 'label' => __('Staff leave'), 'route' => 'staff.leave', 'ready' => true, 'ability' => 'leave.manage', 'actions' => ['add', 'edit', 'delete']],
                // Payroll (M16, docs/design/payroll-module.md §11, §16.3). The
                // page is reading the sheets; setting salaries, approving the
                // month's deductions, preparing, approving and paying are
                // actions of their own (Abilities::ACTIONS), so each child
                // shows only to those who hold its ability.
                ['icon' => 'payroll', 'label' => __('Payroll'), 'permission' => __('Payroll: Salary sheets and payslips'), 'route' => 'payroll.index', 'ready' => true, 'ability' => 'payroll.view',
                    'active' => ['payroll.*'],
                    'children' => [
                        ['label' => __('Salary sheets'), 'route' => 'payroll.index'],
                        ['label' => __('Deduction approval'), 'route' => 'payroll.deductions', 'ability' => 'payroll.approve_deductions'],
                        ['label' => __('Staff advances'), 'route' => 'payroll.advances', 'ability' => 'payroll.advances'],
                        ['label' => __('PF, ESI, PT and TDS'), 'route' => 'payroll.statutory', 'ability' => 'payroll.statutory'],
                        ['label' => __('Payroll reports'), 'route' => 'payroll.reports', 'ability' => 'payroll.reports'],
                        ['label' => __('Salary setup'), 'route' => 'payroll.setup', 'ability' => 'payroll.structure'],
                    ]],
                // Each Payroll entry, one tick each (SplitPages).
                ['icon' => 'payroll', 'label' => __('Staff advances'), 'route' => 'payroll.advances', 'ready' => true, 'sidebar' => false, 'ability' => 'payroll.advances'],
                ['icon' => 'payroll', 'label' => __('PF, ESI, PT and TDS'), 'route' => 'payroll.statutory', 'ready' => true, 'sidebar' => false, 'ability' => 'payroll.statutory'],
                ['icon' => 'payroll', 'label' => __('Payroll reports'), 'route' => 'payroll.reports', 'ready' => true, 'sidebar' => false, 'ability' => 'payroll.reports'],
            ],
            // Everything the school says to its own people. Parent and student
            // messaging joins this group with M23.
            // The library (LIBRARY_PLAN.md §14). The counter comes first: it is
            // the page a librarian opens all day. A librarian sees only their
            // own libraries on every one of these (Support\Access\LibraryScope).
            __('Library') => [
                // Each job its own tick: give (add), take back (edit), more days
                // (renew), fines (fine), a wrong entry (delete).
                ['icon' => 'library', 'label' => __('Give / take back books'), 'route' => 'library.counter', 'ready' => true, 'ability' => 'library.counter', 'actions' => ['add', 'edit', 'renew', 'fine', 'delete']],
                // The Excel import is a step of Books, on the same ability.
                ['icon' => 'subjects', 'label' => __('Books'), 'route' => 'library.books', 'ready' => true, 'ability' => 'library.books', 'actions' => ['add', 'edit', 'delete'],
                    'active' => ['library.books', 'library.import']],
                ['icon' => 'students', 'label' => __('Members'), 'route' => 'library.members', 'ready' => true, 'ability' => 'library.members', 'actions' => ['add', 'edit']],
                // Edit: sending the parents a reminder.
                ['icon' => 'sessions', 'label' => __('Late books'), 'route' => 'library.overdue', 'ready' => true, 'ability' => 'library.overdue', 'actions' => ['edit']],
                // The same page for a class teacher: their own class's late
                // books, read only (LIBRARY_PLAN.md §12). Hidden from whoever
                // already has Late books above ('unless'), so nobody sees both.
                ['icon' => 'sessions', 'label' => __('Late books of my class'), 'route' => 'library.class-late', 'ready' => true, 'ability' => 'library.class-late', 'unless' => 'library.overdue',
                    'permission' => __('Late books of my class (read only)')],
                // Their own books, read only, for a library member ('library_member').
                ['icon' => 'subjects', 'label' => __('My library books'), 'route' => 'library.mine', 'ready' => true, 'ability' => 'library.own', 'library_member' => true],
                ['icon' => 'register', 'label' => __('Reports'), 'route' => 'library.reports', 'ready' => true, 'ability' => 'library.reports'],
                ['icon' => 'settings', 'label' => __('Library setup'), 'route' => 'library.setup', 'ready' => true, 'ability' => 'library.setup', 'actions' => ['add', 'edit', 'delete']],
            ],
            // Smart class (docs/design/smart-class-elibrary-plan.md 3.1, 8):
            // E-library now, Games and Quiz later. Each entry has its own
            // ability, and the whole group goes with the smart_class licence
            // module (LicenseModules). The heading shows only while one entry
            // under it is left for the person.
            //
            // 'ready' => false until each page is built: the sidebar shows the
            // entry greyed with "Soon" and makes no link, so a missing route
            // breaks nothing. The page agents flip it to true with the route.
            __('Smart class') => [
                ['icon' => 'library', 'label' => __('E-library'), 'route' => 'smartclass.elibrary', 'ready' => true, 'ability' => 'elibrary.view'],
                // Manage E-library is one page for three ticks: classes and
                // subjects (smartclass.subjects - Smart class -> Subjects was
                // folded into it, plan 3.3), class subjects' chapters and PDFs
                // (elibrary.manage) and general subjects' (elibrary.general).
                // Whoever has any sees one entry: each later one shows only to
                // those without the ones before ('unless').
                ['icon' => 'lists', 'label' => __('Manage E-library'), 'route' => 'smartclass.elibrary.manage', 'ready' => true, 'ability' => 'elibrary.manage',
                    'permission' => __('Manage E-library: class books')],
                ['icon' => 'lists', 'label' => __('Manage E-library'), 'route' => 'smartclass.elibrary.manage', 'ready' => true, 'ability' => 'elibrary.general', 'unless' => 'elibrary.manage',
                    'permission' => __('Manage E-library: general books')],
                ['icon' => 'lists', 'label' => __('Manage E-library'), 'route' => 'smartclass.elibrary.manage', 'ready' => true, 'ability' => 'smartclass.subjects', 'unless' => ['elibrary.manage', 'elibrary.general'],
                    'permission' => __('Manage E-library: classes and books')],
                // "Coming soon" until there is a game or a quiz to open (plan
                // 11.0): a link all the same, with the badge while
                // SmartClassModules says the person has nothing to open.
                ['icon' => 'results', 'label' => __('Games'), 'route' => 'smartclass.games', 'ready' => true, 'ability' => 'games.view', 'coming_soon' => 'games'],
                // Manage Games (smart-class-games-plan.md 7 Q9, 9.3): games on
                // class books (games.manage) or general books (games.general),
                // one entry for whoever has either. Greyed "Soon" until its
                // page's route is there.
                ['icon' => 'lists', 'label' => __('Manage Games'), 'route' => 'smartclass.games.manage', 'ready' => Route::has('smartclass.games.manage'), 'ability' => 'games.manage',
                    'permission' => __('Manage Games: class books')],
                ['icon' => 'lists', 'label' => __('Manage Games'), 'route' => 'smartclass.games.manage', 'ready' => Route::has('smartclass.games.manage'), 'ability' => 'games.general', 'unless' => 'games.manage',
                    'permission' => __('Manage Games: general books')],
                ['icon' => 'exams', 'label' => __('Quiz'), 'route' => 'smartclass.quiz', 'ready' => true, 'ability' => 'quiz.view', 'coming_soon' => 'quiz'],
            ],
            // Inventory (docs/design/inventory-module.md, M19). Stock in and
            // Stock out are one permission: whoever enters stock does both.
            // Approving large write-offs and the money reports are actions
            // (inventory.approve, inventory.reports in Support\Access\Abilities).
            __('Store') => [
                ['icon' => 'drawer', 'label' => __('Stock'), 'route' => 'inventory.stock', 'ready' => true, 'ability' => 'inventory.view'],
                ['icon' => 'register', 'label' => __('Stock in'), 'route' => 'inventory.stock-in', 'ready' => true, 'ability' => 'inventory.entry',
                    'permission' => __('Stock in, Stock out and Store setup')],
                ['icon' => 'register', 'label' => __('Stock out'), 'route' => 'inventory.stock-out', 'ready' => true, 'ability' => 'inventory.entry'],
                ['icon' => 'lists', 'label' => __('All entries'), 'route' => 'inventory.entries', 'ready' => true, 'ability' => 'inventory.view'],
                // Doosra hissa: selling, returns, damaged or lost, counts, what
                // is still to give against a paid kit, and what to order.
                ['icon' => 'fees', 'label' => __('Sell to a student'), 'route' => 'inventory.sale', 'ready' => true, 'ability' => 'inventory.entry'],
                ['icon' => 'register', 'label' => __('Returns'), 'route' => 'inventory.returns', 'ready' => true, 'ability' => 'inventory.entry'],
                ['icon' => 'register', 'label' => __('Damaged or lost'), 'route' => 'inventory.write-offs', 'ready' => true, 'ability' => 'inventory.entry'],
                ['icon' => 'lists', 'label' => __('Stock count'), 'route' => 'inventory.counts', 'ready' => true, 'ability' => 'inventory.entry'],
                ['icon' => 'lists', 'label' => __('Still to give'), 'route' => 'inventory.handover', 'ready' => true, 'ability' => 'inventory.entry'],
                ['icon' => 'lists', 'label' => __('What to order'), 'route' => 'inventory.shortfall', 'ready' => true, 'ability' => 'inventory.view'],
                ['icon' => 'register', 'label' => __('Pass or refuse'), 'route' => 'inventory.approvals', 'ready' => true, 'ability' => 'inventory.approve'],
                // Teesra hissa: orders to shops, what teachers asked for, a
                // teacher's own "Ask for items", and the store reports.
                ['icon' => 'register', 'label' => __('Orders to shops'), 'route' => 'inventory.orders', 'ready' => true, 'ability' => 'inventory.entry'],
                ['icon' => 'lists', 'label' => __('Asked for'), 'route' => 'inventory.requests', 'ready' => true, 'ability' => 'inventory.entry'],
                ['icon' => 'register', 'label' => __('Ask for items'), 'route' => 'inventory.ask', 'ready' => true, 'ability' => 'inventory.request',
                    'permission' => __('Ask the store for items')],
                ['icon' => 'register', 'label' => __('Store reports'), 'route' => 'inventory.reports', 'ready' => true, 'ability' => 'inventory.view'],
                // The store keeper adds items, units and stores without help
                // (M19-19): Setup rides on inventory.entry; its Settings tab,
                // like Opening stock, needs inventory.settings.
                ['icon' => 'settings', 'label' => __('Store setup'), 'route' => 'inventory.setup', 'ready' => true, 'ability' => 'inventory.entry'],
                ['icon' => 'lists', 'label' => __('Starting stock'), 'route' => 'inventory.opening', 'ready' => true, 'ability' => 'inventory.settings',
                    'permission' => __('Starting stock and store settings')],
            ],
            // The front desk (front-desk-module.md): admission enquiries, who
            // came to the gate, and every complaint until it is resolved -
            // everything reception does, in one group (owner, 2026-10-11).
            // Enquiries keep their admissions.* names, so the licence module
            // `admissions` still owns them; the visitor book and complaints
            // are `front_desk` (Support\License\LicenseModules).
            __('Front desk') => [
                // Add writes an enquiry, Edit is a follow up or a status,
                // Delete removes one (§4).
                ['icon' => 'parents', 'label' => __('Enquiries'), 'route' => 'admissions.enquiries', 'ready' => true, 'ability' => 'admissions.enquiries', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Enquiry report'), 'route' => 'admissions.enquiries.report', 'ready' => true, 'ability' => 'admissions.enquiries.reports'],
                ['icon' => 'register', 'label' => __('Visitor book'), 'route' => 'frontdesk.visitors', 'ready' => true, 'ability' => 'frontdesk.visitors', 'actions' => ['add', 'edit', 'delete']],
                // Every visit between two dates, to read, download and print
                // (gate visitor, owner 2026-11-11). Not the gate's.
                ['icon' => 'register', 'label' => __('Visitor report'), 'route' => 'frontdesk.visitors.report', 'ready' => true, 'ability' => 'frontdesk.visitors.report'],
                ['icon' => 'lists', 'label' => __('Complaints'), 'route' => 'frontdesk.complaints', 'ready' => true, 'ability' => 'frontdesk.complaints', 'actions' => ['add', 'edit', 'delete']],
                // Parent appointments (appointments-plan.md §5): Add writes one
                // in at the desk, Edit confirms / declines / marks it done.
                ['icon' => 'sessions', 'label' => __('Appointments'), 'route' => 'frontdesk.appointments', 'ready' => true, 'ability' => 'frontdesk.appointments', 'actions' => ['add', 'edit', 'delete']],
                // Gallery (gallery-plan.md 3): photo and YouTube posts for
                // every app user. Viewing and saving is gallery.view; posting,
                // editing and removing is its own gallery.manage tick.
                // Here, not under Communication (owner, 2026-12-30).
                ['icon' => 'gallery', 'label' => __('Gallery'), 'route' => 'communication.gallery', 'ready' => true, 'ability' => 'gallery.view'],
            ],
            __('Communication') => [
                // Everybody: notifications, with the notice board on its
                // Notices tab (reading notices is the notices.view action).
                ['icon' => 'bell', 'label' => __('Notifications'), 'route' => 'notifications.index', 'ready' => true, 'ability' => 'notifications.view',
                    'active' => ['notifications.index', 'notices.index']],
                // Writing: the admin and the principal.
                ['icon' => 'notice', 'label' => __('Notice board'), 'route' => 'communication.notices', 'ready' => true, 'ability' => 'notices.manage', 'actions' => ['add', 'edit', 'delete']],
                // Ready-made notices, for everybody who may send one
                // (RoleAbilities gives them View).
                // Staff chat (staff-chat-plan.md 3.2): staff with chat.use,
                // and only while the licence has the staff_chat module.
                ['icon' => 'chat', 'label' => __('Chat'), 'route' => 'chat.index', 'ready' => true, 'ability' => 'chat.use'],
                ['icon' => 'lists', 'label' => __('Messages'), 'route' => null, 'ready' => false, 'ability' => 'messages.send'],
            ],
            // Students' fees, apart from the school's own books (owner,
            // 2026-10-10): setting, collecting and chasing fees is the fee
            // desk's day, Accounts below is the accountant's.
            __('Student fees') => [
                ['icon' => 'fees', 'label' => __('Fee setup'), 'route' => 'fees.setup', 'active' => ['fees.setup', 'fees.setup.import', 'fees.setup.give'], 'ready' => true, 'ability' => 'fees.setup', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'fees', 'label' => __('Collect fees'), 'route' => 'fees.collect', 'ready' => true, 'ability' => 'fees.collect', 'actions' => ['add']],
                // Waive off and concessions above the counter limit, waiting for
                // the principal (owner, 2026-12-07). The counter opens it with
                // Collect fees and sees its own requests; whoever holds
                // fees.relief.approve (owner, 2026-12-11 - the principal by
                // default, the director) decides, and opens it without Collect
                // fees by the second entry ('unless': nobody sees both).
                ['icon' => 'fees', 'label' => __('Waive off approvals'), 'route' => 'fees.relief-requests', 'ready' => true, 'ability' => 'fees.collect'],
                ['icon' => 'fees', 'label' => __('Waive off approvals'), 'route' => 'fees.relief-requests', 'ready' => true, 'ability' => 'fees.relief.approve', 'unless' => 'fees.collect',
                    'permission' => __('Approve waive off and concession')],
                ['icon' => 'register', 'label' => __('Fee dues'), 'route' => 'fees.dues', 'ready' => true, 'ability' => 'fees.dues'],
                ['icon' => 'lists', 'label' => __('Concession setup'), 'route' => 'fees.concessions', 'ready' => true, 'ability' => 'fees.concession', 'actions' => ['add', 'edit', 'delete']],
                // What the government owes for RTE students (design §5.10). Edit
                // is marking what the government pays for a student on Collect fees.
                ['icon' => 'register', 'label' => __('RTE claims'), 'route' => 'fees.rte', 'ready' => true, 'ability' => 'fees.rte', 'actions' => ['edit']],
                // Students who left without a TC (owner, 2026-10-24): their typed
                // due and the money received. The same tick lets a person mark
                // students LWTC on Students; receiving money is fees.lwtc.collect.
                ['icon' => 'register', 'label' => __('LWTC students'), 'route' => 'fees.lwtc', 'ready' => true, 'ability' => 'students.lwtc', 'permission' => __('LWTC students (left without TC)')],
                // Fees taken before the ERP, from the school's own Excel (owner,
                // 2026-11-06): the sheet is made from Fee setup, then checked and
                // imported as receipts, with fine, concession and discount.
                ['icon' => 'lists', 'label' => __('Import old fee payments'), 'route' => 'fees.import', 'active' => ['fees.import', 'fees.import.template'], 'ready' => true, 'ability' => 'fees.import', 'permission' => __('Import old fee payments (from Excel)')],
            ],
            __('Accounts') => [
                // The accountant's menu, in Tally's words (owner, 2026-10-14,
                // Tally plan section 8 q9): Accounts is for an accountant who
                // knows Tally, so it is laid out like Tally - Gateway of
                // Accounts, then Vouchers, Masters, Display, Banking and Setup.
                // It replaced the layman's Income / Expenses / Accounts reports
                // / Accounts setup dropdowns of 2026-10-11. The clerk has no
                // Accounts any more (section 8 q5).
                //
                // Every accounts page, one tick each on Settings -> Permissions
                // (owner, 2026-12-12): each voucher type, master, report,
                // banking tab and setup page, with its own Add, Edit and
                // Delete where it changes something (Support\Access\
                // AccountsAbilities). None shows in the sidebar on its own: the
                // dropdowns below carry them. Listed first so each tick keeps
                // the page's own name, in the order of the dropdowns.
                ['icon' => 'accounts', 'label' => __('Gateway of Accounts'), 'route' => 'accounts.gateway', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.gateway'],
                ['icon' => 'register', 'label' => __('Payment voucher'), 'route' => 'accounts.voucher', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.voucher.payment', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Receipt voucher'), 'route' => 'accounts.voucher', 'params' => ['type' => 'RV'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.voucher.receipt', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Contra voucher'), 'route' => 'accounts.voucher', 'params' => ['type' => 'CV'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.voucher.contra', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Journal voucher'), 'route' => 'accounts.voucher', 'params' => ['type' => 'JV'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.voucher.journal', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Sales voucher'), 'route' => 'accounts.voucher', 'params' => ['type' => 'SV'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.voucher.sales', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Purchase voucher'), 'route' => 'accounts.voucher', 'params' => ['type' => 'PU'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.voucher.purchase', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Debit Note'), 'route' => 'accounts.voucher', 'params' => ['type' => 'DN'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.voucher.debit-note', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Credit Note'), 'route' => 'accounts.voucher', 'params' => ['type' => 'CN'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.voucher.credit-note', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Purchase bill'), 'route' => 'accounts.supplier-bill', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.supplier-bill', 'actions' => ['add']],
                ['icon' => 'register', 'label' => __('Donations'), 'route' => 'accounts.donations', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.donations', 'actions' => ['add']],
                ['icon' => 'register', 'label' => __('Recurring expenses'), 'route' => 'accounts.recurring', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.recurring', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'lists', 'label' => __('Groups & Ledgers'), 'route' => 'accounts.ledgers', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.ledgers', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'parents', 'label' => __('Sundry Creditors'), 'route' => 'accounts.vendors', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.vendors', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'accounts', 'label' => __('Bank accounts'), 'route' => 'accounts.bank-accounts', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.bank-accounts', 'actions' => ['edit']],
                ['icon' => 'lists', 'label' => __('Opening balances'), 'route' => 'accounts.opening-balances', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.opening-balances', 'actions' => ['edit', 'delete']],
                ['icon' => 'lists', 'label' => __('Opening bills'), 'route' => 'accounts.opening-bills', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.opening-bills', 'actions' => ['edit']],
                ['icon' => 'lists', 'label' => __('Fixed assets'), 'route' => 'accounts.assets', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.assets', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Budgets'), 'route' => 'accounts.budgets', 'params' => ['tab' => 'set'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.budgets', 'actions' => ['edit']],
                ['icon' => 'results', 'label' => __('Balance Sheet'), 'route' => 'accounts.reports', 'params' => ['report' => 'balance'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.balance'],
                ['icon' => 'results', 'label' => __('Income & Expenditure'), 'route' => 'accounts.reports', 'params' => ['report' => 'income'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.income'],
                ['icon' => 'results', 'label' => __('Trial Balance'), 'route' => 'accounts.reports', 'params' => ['report' => 'trial'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.trial'],
                ['icon' => 'results', 'label' => __('Group Summary'), 'route' => 'accounts.reports', 'params' => ['report' => 'group'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.group'],
                ['icon' => 'register', 'label' => __('Day Book'), 'route' => 'accounts.daybook', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.daybook'],
                ['icon' => 'results', 'label' => __('Cash Book'), 'route' => 'accounts.reports', 'params' => ['report' => 'cash'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.cash'],
                ['icon' => 'results', 'label' => __('Bank Book'), 'route' => 'accounts.reports', 'params' => ['report' => 'bank'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.bank'],
                ['icon' => 'results', 'label' => __('Ledger Vouchers'), 'route' => 'accounts.reports', 'params' => ['report' => 'ledger'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.ledger'],
                ['icon' => 'results', 'label' => __('Columnar'), 'route' => 'accounts.reports', 'params' => ['report' => 'columnar'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.columnar'],
                ['icon' => 'results', 'label' => __('Receipts & Payments'), 'route' => 'accounts.reports', 'params' => ['report' => 'receipts'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.receipts'],
                ['icon' => 'results', 'label' => __('Outstanding payables'), 'route' => 'accounts.reports', 'params' => ['report' => 'payables'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.payables'],
                ['icon' => 'results', 'label' => __('Outstanding receivables'), 'route' => 'accounts.reports', 'params' => ['report' => 'receivables'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.receivables'],
                ['icon' => 'results', 'label' => __('Cash Flow'), 'route' => 'accounts.reports', 'params' => ['report' => 'cashflow'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.cashflow'],
                ['icon' => 'results', 'label' => __('Funds Flow'), 'route' => 'accounts.reports', 'params' => ['report' => 'fundsflow'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.fundsflow'],
                ['icon' => 'results', 'label' => __('Ratio Analysis'), 'route' => 'accounts.reports', 'params' => ['report' => 'ratios'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.ratios'],
                ['icon' => 'results', 'label' => __('Month-wise comparison'), 'route' => 'accounts.reports', 'params' => ['report' => 'monthly'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.monthly'],
                ['icon' => 'results', 'label' => __('Expense by category'), 'route' => 'accounts.reports', 'params' => ['report' => 'expense'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.expense'],
                ['icon' => 'results', 'label' => __('Budget vs Actual'), 'route' => 'accounts.budgets', 'params' => ['tab' => 'actual'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.budget-actual'],
                ['icon' => 'register', 'label' => __('Charts'), 'route' => 'accounts.analysis', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.analysis'],
                ['icon' => 'accounts', 'label' => __('Accounts dashboard'), 'route' => 'accounts.dashboard', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.dashboard'],
                ...(Route::has('accounts.consolidated')
                    ? [['icon' => 'results', 'label' => __('Consolidated report'), 'route' => 'accounts.consolidated', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.report.consolidated']]
                    : []),
                ['icon' => 'accounts', 'label' => __('Bank reconciliation'), 'route' => 'accounts.bank', 'params' => ['tab' => 'reconcile'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.bank.reconcile', 'actions' => ['edit']],
                ['icon' => 'accounts', 'label' => __('Cheque register'), 'route' => 'accounts.bank', 'params' => ['tab' => 'cheques'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.bank.cheques', 'actions' => ['edit']],
                ['icon' => 'accounts', 'label' => __('Cash closing'), 'route' => 'accounts.bank', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.bank.cash-closing', 'actions' => ['edit']],
                ['icon' => 'accounts', 'label' => __('Petty cash'), 'route' => 'accounts.bank', 'params' => ['tab' => 'petty'], 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.bank.petty', 'actions' => ['edit']],
                ['icon' => 'settings', 'label' => __('Accounts settings'), 'route' => 'accounts.settings', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.settings', 'actions' => ['edit']],
                ['icon' => 'register', 'label' => __('Year-end'), 'route' => 'accounts.yearend', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.yearend'],
                // The companies that keep separate books, and the school's
                // multi-company settings (multi-company plan §6): admin and
                // principal only.
                ['icon' => 'settings', 'label' => __('Companies'), 'route' => 'accounts.companies', 'ready' => true, 'sidebar' => false, 'ability' => 'accounts.companies', 'actions' => ['edit']],
                // Tally's Gateway: the accountant's first page, a keyboard menu
                // beside the year, the period and the cash and bank balances.
                ['icon' => 'accounts', 'label' => __('Gateway of Accounts'), 'route' => 'accounts.gateway', 'ready' => true, 'ability' => 'accounts.gateway'],
                // Entering. Each type opens the voucher screen on that type
                // (?type=); F4-F9 switch it there. Payment needs no address:
                // it is the screen's first type, so the bare screen lights it.
                // A dropdown shows while any of its entries does (layouts/app);
                // its own ability is its first entry's.
                ['icon' => 'register', 'label' => __('Vouchers'), 'route' => 'accounts.voucher', 'ready' => true, 'ability' => 'accounts.voucher.payment',
                    'children' => [
                        ['label' => __('Payment'), 'route' => 'accounts.voucher', 'ability' => 'accounts.voucher.payment'],
                        ['label' => __('Receipt'), 'route' => 'accounts.voucher', 'params' => ['type' => 'RV'], 'ability' => 'accounts.voucher.receipt'],
                        ['label' => __('Contra'), 'route' => 'accounts.voucher', 'params' => ['type' => 'CV'], 'ability' => 'accounts.voucher.contra'],
                        ['label' => __('Journal'), 'route' => 'accounts.voucher', 'params' => ['type' => 'JV'], 'ability' => 'accounts.voucher.journal'],
                        ['label' => __('Sales'), 'route' => 'accounts.voucher', 'params' => ['type' => 'SV'], 'ability' => 'accounts.voucher.sales'],
                        ['label' => __('Purchase'), 'route' => 'accounts.voucher', 'params' => ['type' => 'PU'], 'ability' => 'accounts.voucher.purchase'],
                        ['label' => __('Debit Note'), 'route' => 'accounts.voucher', 'params' => ['type' => 'DN'], 'ability' => 'accounts.voucher.debit-note'],
                        ['label' => __('Credit Note'), 'route' => 'accounts.voucher', 'params' => ['type' => 'CN'], 'ability' => 'accounts.voucher.credit-note'],
                        // A vendor's bill, new or old, in three steps.
                        ['label' => __('Purchase bill'), 'route' => 'accounts.supplier-bill', 'ability' => 'accounts.supplier-bill'],
                        ['label' => __('Donations'), 'route' => 'accounts.donations', 'ability' => 'accounts.donations'],
                        ['label' => __('Recurring expenses'), 'route' => 'accounts.recurring', 'ability' => 'accounts.recurring'],
                    ]],
                // Tally's masters: ledgers and their groups, parties, banks
                // and what the books opened with.
                ['icon' => 'lists', 'label' => __('Masters'), 'route' => 'accounts.ledgers', 'ready' => true, 'ability' => 'accounts.ledgers',
                    'children' => [
                        ['label' => __('Groups & Ledgers'), 'route' => 'accounts.ledgers', 'ability' => 'accounts.ledgers'],
                        ['label' => __('Sundry Creditors'), 'route' => 'accounts.vendors', 'ability' => 'accounts.vendors'],
                        ['label' => __('Bank accounts'), 'route' => 'accounts.bank-accounts', 'ability' => 'accounts.bank-accounts'],
                        ['label' => __('Opening balances'), 'route' => 'accounts.opening-balances', 'ability' => 'accounts.opening-balances'],
                        ['label' => __('Opening bills'), 'route' => 'accounts.opening-bills', 'ability' => 'accounts.opening-bills'],
                        ['label' => __('Fixed assets'), 'route' => 'accounts.assets', 'ability' => 'accounts.assets'],
                        ['label' => __('Budgets'), 'route' => 'accounts.budgets', 'params' => ['tab' => 'set'], 'ability' => 'accounts.budgets'],
                    ]],
                // Tally's Display: every report and register is its own entry,
                // not a tab on its page (owner, 2026-10-11: "user pehele side
                // bar menu main hi dekhe ga"). The Day Book sits here only, not
                // under Vouchers as well, so one page lights one entry.
                ['icon' => 'results', 'label' => __('Display'), 'route' => 'accounts.daybook', 'ready' => true, 'ability' => 'accounts.daybook',
                    'children' => [
                        ['label' => __('Balance Sheet'), 'route' => 'accounts.reports', 'params' => ['report' => 'balance'], 'ability' => 'accounts.report.balance'],
                        ['label' => __('Income & Expenditure'), 'route' => 'accounts.reports', 'params' => ['report' => 'income'], 'ability' => 'accounts.report.income'],
                        ['label' => __('Trial Balance'), 'route' => 'accounts.reports', 'params' => ['report' => 'trial'], 'ability' => 'accounts.report.trial'],
                        ['label' => __('Group Summary'), 'route' => 'accounts.reports', 'params' => ['report' => 'group'], 'ability' => 'accounts.report.group'],
                        ['label' => __('Day Book'), 'route' => 'accounts.daybook', 'ability' => 'accounts.daybook'],
                        ['label' => __('Cash Book'), 'route' => 'accounts.reports', 'params' => ['report' => 'cash'], 'ability' => 'accounts.report.cash'],
                        ['label' => __('Bank Book'), 'route' => 'accounts.reports', 'params' => ['report' => 'bank'], 'ability' => 'accounts.report.bank'],
                        ['label' => __('Ledger Vouchers'), 'route' => 'accounts.reports', 'params' => ['report' => 'ledger'], 'ability' => 'accounts.report.ledger'],
                        ['label' => __('Columnar'), 'route' => 'accounts.reports', 'params' => ['report' => 'columnar'], 'ability' => 'accounts.report.columnar'],
                        ['label' => __('Receipts & Payments'), 'route' => 'accounts.reports', 'params' => ['report' => 'receipts'], 'ability' => 'accounts.report.receipts'],
                        ['label' => __('Outstanding payables'), 'route' => 'accounts.reports', 'params' => ['report' => 'payables'], 'ability' => 'accounts.report.payables'],
                        ['label' => __('Outstanding receivables'), 'route' => 'accounts.reports', 'params' => ['report' => 'receivables'], 'ability' => 'accounts.report.receivables'],
                        ['label' => __('Cash Flow'), 'route' => 'accounts.reports', 'params' => ['report' => 'cashflow'], 'ability' => 'accounts.report.cashflow'],
                        ['label' => __('Funds Flow'), 'route' => 'accounts.reports', 'params' => ['report' => 'fundsflow'], 'ability' => 'accounts.report.fundsflow'],
                        ['label' => __('Ratio Analysis'), 'route' => 'accounts.reports', 'params' => ['report' => 'ratios'], 'ability' => 'accounts.report.ratios'],
                        ['label' => __('Budget vs Actual'), 'route' => 'accounts.budgets', 'params' => ['tab' => 'actual'], 'ability' => 'accounts.report.budget-actual'],
                        ['label' => __('Charts'), 'route' => 'accounts.analysis', 'ability' => 'accounts.analysis'],
                        ['label' => __('Accounts dashboard'), 'route' => 'accounts.dashboard', 'ability' => 'accounts.dashboard'],
                        // Tally's Group Company: several companies side by side
                        // (multi-company plan §6). Listed once its route exists.
                        ...(Route::has('accounts.consolidated')
                            ? [['label' => __('Consolidated report'), 'route' => 'accounts.consolidated', 'ability' => 'accounts.report.consolidated']]
                            : []),
                    ]],
                // The bank and the cash box: matching the bank statement, the
                // cheques, the day's cash count and petty cash.
                ['icon' => 'accounts', 'label' => __('Banking'), 'route' => 'accounts.bank', 'ready' => true, 'ability' => 'accounts.bank.reconcile',
                    'children' => [
                        ['label' => __('Bank reconciliation'), 'route' => 'accounts.bank', 'params' => ['tab' => 'reconcile'], 'ability' => 'accounts.bank.reconcile'],
                        ['label' => __('Cheque register'), 'route' => 'accounts.bank', 'params' => ['tab' => 'cheques'], 'ability' => 'accounts.bank.cheques'],
                        ['label' => __('Cash closing'), 'route' => 'accounts.bank', 'ability' => 'accounts.bank.cash-closing'],
                        ['label' => __('Petty cash'), 'route' => 'accounts.bank', 'params' => ['tab' => 'petty'], 'ability' => 'accounts.bank.petty'],
                    ]],
                // Set once, or once a year.
                ['icon' => 'settings', 'label' => __('Setup'), 'route' => 'accounts.settings', 'ready' => true, 'ability' => 'accounts.settings',
                    'children' => [
                        ['label' => __('Accounts settings'), 'route' => 'accounts.settings', 'ability' => 'accounts.settings'],
                        ['label' => __('Year-end'), 'route' => 'accounts.yearend', 'ability' => 'accounts.yearend'],
                        ['label' => __('Companies'), 'route' => 'accounts.companies', 'ability' => 'accounts.companies'],
                    ]],
            ],
            // Read-only screens. Fee, exam and admission reports join this group
            // as their modules land.
            __('Reports') => [
                ['icon' => 'register', 'label' => __('Attendance · students'), 'route' => 'reports.attendance.students', 'ready' => true, 'ability' => 'reports.attendance.students'],
                ['icon' => 'staff', 'label' => __('Attendance · staff'), 'route' => 'reports.attendance.staff', 'ready' => true, 'ability' => 'reports.attendance.staff'],
                // Staff attendance by location: every in and out with the phone
                // and IP, auto check-outs, time outside. Its own tick, nobody's
                // by default (staff-location-attendance-contract.md 1).
                ['icon' => 'staff', 'label' => __('Staff in / out (location)'), 'route' => 'reports.attendance.location', 'ready' => true, 'ability' => 'reports.attendance.location-log',
                    'children' => [
                        ['label' => __('In / out log'), 'route' => 'reports.attendance.location', 'params' => ['report' => 'log']],
                        ['label' => __('Missing check-out'), 'route' => 'reports.attendance.location', 'params' => ['report' => 'missing']],
                        ['label' => __('Time outside school'), 'route' => 'reports.attendance.location', 'params' => ['report' => 'outside']],
                    ]],
                // Every face scan on the kiosk with its photo, and refused kiosk
                // starts. Its own tick, nobody's by default (staff-face-kiosk-contract.md 1).
                ['icon' => 'staff', 'label' => __('Staff face attendance log'), 'route' => 'reports.attendance.face', 'ready' => Route::has('reports.attendance.face'), 'ability' => 'reports.attendance.face-log'],
                ['icon' => 'fees', 'label' => __('Fee collection'), 'route' => 'reports.fees.collection', 'ready' => true, 'ability' => 'fees.dues'],
                // Unpaid instalments, and only the late ones: a page and a permission each (owner, 2026-12-03).
                ['icon' => 'fees', 'label' => __('Fee dues report'), 'route' => 'reports.fees.dues', 'ready' => true, 'ability' => 'reports.fees.dues'],
                ['icon' => 'fees', 'label' => __('Fee defaulters report'), 'route' => 'reports.fees.defaulters', 'ready' => true, 'ability' => 'reports.fees.defaulters'],
                // One row a payment, with its transaction number (owner, 2026-12-02).
                ['icon' => 'fees', 'label' => __('Fee transactions'), 'route' => 'reports.fees.transactions', 'ready' => true, 'ability' => 'reports.fees.transactions', 'actions' => ['delete']],
                // Receipts split by fee head, student- or class-wise (owner, 2026-11-23).
                ['icon' => 'fees', 'label' => __('Fee collection head-wise'), 'route' => 'reports.fees.head-wise', 'ready' => true, 'ability' => 'fees.dues'],
                ['icon' => 'fees', 'label' => __('Fee collection summary'), 'route' => 'reports.fees.summary', 'ready' => true, 'ability' => 'fees.dues'],
                ['icon' => 'fees', 'label' => __('Concessions and waivers'), 'route' => 'reports.fees.concessions', 'ready' => true, 'ability' => 'fees.dues'],
                // Dues closed because a student took a TC without paying (owner, 2026-11-19).
                ['icon' => 'fees', 'label' => __('TC fee adjustments'), 'route' => 'reports.fees.tc-adjustments', 'ready' => true, 'ability' => 'fees.dues'],
                // Receipts whose payment mode or bank account was changed (owner, 2026-11-20).
                ['icon' => 'fees', 'label' => __('Receipt mode changes'), 'route' => 'reports.fees.mode-changes', 'ready' => true, 'ability' => 'fees.dues'],
                // Fee entries that were deleted, by whom and why (owner, 2026-12-02).
                ['icon' => 'fees', 'label' => __('Deleted fees'), 'route' => 'reports.fees.deleted', 'ready' => true, 'ability' => 'reports.fees.deleted'],
                // Students split by gender, blood group, RTE ... class by class,
                // click to drill down. On Incomplete data's ability (owner, 2026-10-31).
                ['icon' => 'register', 'label' => __('Students · class-wise'), 'route' => 'reports.students.classwise', 'ready' => true, 'ability' => 'students.incomplete'],
                // Who asks the chatbot how much, and how often it could answer
                // (owner, 2026-10-05). The questions themselves can name a
                // student, so it starts with the admin and the principal.
                // Delete: removing questions from it (soft, kept).
                ['icon' => 'chat', 'label' => __('Chatbot usage'), 'route' => 'reports.chatbot.usage', 'ready' => true, 'ability' => 'reports.chatbot', 'actions' => ['delete']],
                // Which E-library PDFs were opened, how often, by whom
                // (smart-class-elibrary-plan.md 9.5).
                ['icon' => 'library', 'label' => __('E-library report'), 'route' => 'reports.elibrary', 'ready' => true, 'ability' => 'elibrary.reports'],
                // Who played which game and their scores (smart-class-games-plan.md 7 Q6, 9.4).
                ['icon' => 'results', 'label' => __('Game report'), 'route' => 'reports.games', 'ready' => Route::has('reports.games'), 'ability' => 'games.report'],
            ],
            // Only the principal starts with these pages; any other role is
            // given them on Permissions (Abilities::SYSTEM_PAGES, seesSystem).
            // Nine are super admin's alone, whatever is ticked
            // (Abilities::SUPER_ADMIN_ONLY). Owner, 2026-12-07.
            __('System') => [
                ['icon' => 'school', 'label' => __('School details'), 'route' => 'settings.school', 'ready' => true, 'ability' => 'settings.school', 'actions' => ['edit', 'delete']],
                // The licence, read-only. Super admin's alone (Abilities::SUPER_ADMIN_ONLY).
                ['icon' => 'key', 'label' => __('Licence'), 'route' => 'settings.licence', 'ready' => true, 'ability' => 'settings.licence'],
                // Push set-up checks and a test push to one login's phone. Super admin's alone.
                ['icon' => 'bell', 'label' => __('Test push'), 'route' => 'settings.push-test', 'ready' => true, 'ability' => 'settings.push-test'],
                // Why pages are slow on this server: PHP, OPcache, Laravel's caches,
                // the database, this request's time. Read-only. Super admin's alone.
                ['icon' => 'search', 'label' => __('Server check'), 'route' => 'settings.server-check', 'ready' => true, 'ability' => 'settings.server-check'],
                // The board's rules for results, from the day a circular applies.
                ['icon' => 'lists', 'label' => __('Board rules'), 'route' => 'settings.board', 'ready' => true, 'ability' => 'settings.board', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'sessions', 'label' => __('Academic sessions'), 'route' => 'settings.sessions', 'ready' => true, 'ability' => 'settings.sessions', 'actions' => ['add', 'edit', 'delete']],
                // The school's bank accounts - bank, account number, IFSC, branch
                // (owner, 2026-10-15). The same page as Accounts -> Bank accounts,
                // on its ability, so it is one tick on Permissions, not two.
                ['icon' => 'accounts', 'label' => __('Bank accounts'), 'route' => 'accounts.bank-accounts', 'ready' => true, 'ability' => 'accounts.bank-accounts'],
                ['icon' => 'holidays', 'label' => __('Holidays'), 'route' => 'settings.holidays', 'ready' => true, 'ability' => 'settings.holidays', 'actions' => ['add', 'delete']],
                ['icon' => 'bell', 'label' => __('Bell timings'), 'route' => 'settings.bell-timings', 'ready' => true, 'ability' => 'settings.bell-timings', 'actions' => ['add', 'edit', 'delete']],
                // How staff attendance is taken - by the app's location, by face
                // on the kiosk, or both - with the switch, range, face boxes and
                // timings (staff-location-attendance-contract.md 5,
                // staff-face-kiosk-contract.md 6).
                // A System page since 2026-12-12 (owner): the principal's by
                // default, a tick under System on Permissions.
                ['icon' => 'settings', 'label' => __('Staff attendance settings'), 'route' => 'settings.attendance-location', 'ready' => true, 'ability' => 'attendance.location-settings'],
                ['icon' => 'rooms', 'label' => __('Rooms'), 'route' => 'settings.rooms', 'ready' => true, 'ability' => 'settings.rooms', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'roles', 'label' => __('Roles'), 'route' => 'settings.roles', 'ready' => true, 'ability' => 'settings.roles', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'key', 'label' => __('Permissions'), 'route' => 'settings.permissions', 'ready' => true, 'ability' => 'settings.permissions', 'actions' => ['edit']],
                // Drag the pages of a group into the school's own order, only
                // within the group (owner, 2026-12-04). A System tick, the
                // principal's by default (owner, 2026-12-11).
                ['icon' => 'lists', 'label' => __('Menu order'), 'route' => 'settings.menu-order', 'ready' => true, 'ability' => 'settings.menu-order'],
                ['icon' => 'lists', 'label' => __('Master lists'), 'route' => 'settings.lists', 'ready' => true, 'ability' => 'settings.lists', 'actions' => ['add', 'edit', 'delete']],
                ['icon' => 'register', 'label' => __('Activity log'), 'route' => 'settings.activity', 'ready' => true, 'ability' => 'settings.activity'],
                // What staff asked the chatbot and it could not answer, the
                // paraphrases it is learning, and its synonyms. Edit: teaching
                // it, approving or rejecting, adding or removing a synonym.
                // Using the chatbot itself is the chatbot.use action.
                ['icon' => 'chat', 'label' => __('Bot training'), 'route' => 'settings.bot-training', 'ready' => true, 'ability' => 'chatbot.train', 'actions' => ['edit']],
                // Staff chat's file size, file types, group size and the edit
                // and delete-for-everyone windows (chat.settings), and the
                // admin's read-only Chat log (chat.view_logs): two ticks of
                // their own (staff-chat-plan.md 3.1, 10.3; owner, 2026-11-13).
                ['icon' => 'chat', 'label' => __('Chat settings'), 'route' => 'settings.chat', 'ready' => true, 'ability' => 'chat.settings'],
                ['icon' => 'register', 'label' => __('Chat log'), 'route' => 'settings.chat-log', 'ready' => true, 'ability' => 'chat.view_logs'],
                // Biggest PDF and allow download (smart-class-elibrary-plan.md
                // 9.4). Not built yet.
                ['icon' => 'library', 'label' => __('E-library settings'), 'route' => 'settings.elibrary', 'ready' => true, 'ability' => 'elibrary.settings'],
                // The biggest game zip (smart-class-games-plan.md 7a): Games' own page and tick.
                ['icon' => 'results', 'label' => __('Games settings'), 'route' => 'settings.games', 'ready' => true, 'ability' => 'games.settings'],
                // The words on every screen. Super admin's alone (M22-08).
                ['icon' => 'lists', 'label' => __('Content'), 'route' => 'settings.content', 'ready' => true, 'ability' => 'settings.content'],
            ],
            // How the application looks - for each person, on their own: colour
            // theme, text sizes, and light or dark (also the moon in the top
            // bar). Everyone has it; nobody's choice reaches anyone else.
            __('Project settings') => [
                ['icon' => 'settings', 'label' => __('Theme & fonts'), 'route' => 'settings.appearance', 'ready' => true, 'ability' => 'settings.appearance'],
            ],
        ];
    }
}
