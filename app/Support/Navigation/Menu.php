<?php

namespace App\Support\Navigation;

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
 */
class Menu
{
    /**
     * @return array<string, list<array{icon: string, label: string, route: ?string, ready: bool, ability: string, active?: list<string>}>>
     */
    public static function sections(): array
    {
        return [
            __('Overview') => [
                ['icon' => 'dashboard', 'label' => __('Dashboard'), 'route' => 'dashboard', 'ready' => true, 'ability' => 'dashboard.view'],
                ['icon' => 'todo', 'label' => __('To-do'), 'route' => 'todos.index', 'ready' => true, 'ability' => 'todo.use'],
            ],
            __('Academics') => [
                ['icon' => 'students', 'label' => __('Students'), 'route' => 'students.index', 'ready' => true, 'ability' => 'students.view',
                    // Named, or the students.* guess would claim the ID cards page too.
                    'active' => ['students.index', 'students.create', 'students.edit']],
                // One Parent ID per family: change a parent here, not on each child.
                ['icon' => 'parents', 'label' => __('Parents'), 'route' => 'parents.index', 'ready' => true, 'ability' => 'parents.view'],
                ['icon' => 'register', 'label' => __('Student ID cards'), 'route' => 'students.id-cards', 'ready' => true, 'ability' => 'students.id-cards'],
                // Classes and sections are what a school teaches, not how the
                // software is configured - they belong next to the students who
                // sit in them, not under System.
                ['icon' => 'classes', 'label' => __('Classes'), 'route' => 'settings.classes', 'ready' => true, 'ability' => 'classes.manage'],
                ['icon' => 'sections', 'label' => __('Sections'), 'route' => 'settings.sections', 'ready' => true, 'ability' => 'sections.manage'],
                ['icon' => 'subjects', 'label' => __('Subjects'), 'route' => 'settings.subjects', 'ready' => true, 'ability' => 'subjects.manage'],
                ['icon' => 'students', 'label' => __('Optional subjects'), 'route' => 'academics.optionals', 'ready' => true, 'ability' => 'academics.optionals'],
                // Marking only. Its reports are under Reports.
                ['icon' => 'attendance', 'label' => __('Student attendance'), 'route' => 'attendance.index', 'ready' => true,
                    'ability' => 'attendance.mark', 'active' => ['attendance.index']],
                // What the timetable is built from.
                ['icon' => 'timetable', 'label' => __('Timetable setup'), 'route' => 'timetable.setup', 'ready' => true, 'ability' => 'timetable.setup',
                    // Generating a routine rewrites the whole school's week, so
                    // it belongs to whoever sets the timetable up, not to
                    // everybody who can read it.
                    'active' => ['timetable.setup', 'timetable.generate']],
                ['icon' => 'timetable', 'label' => __('Timetable'), 'route' => 'timetable.routine', 'ready' => true, 'ability' => 'timetable.view',
                    'active' => ['timetable.routine']],
                // The end of the year: the whole school moves up a class at
                // once, so it is a list somebody reads before anything moves.
                ['icon' => 'sessions', 'label' => __('Promotion'), 'route' => 'academics.rollover', 'ready' => true, 'ability' => 'sessions.rollover',
                    'active' => ['academics.rollover']],
            ],
            // Setting exams up is the admin's and principal's. Marks entry,
            // results and report cards join this group as they land.
            __('Examination') => [
                ['icon' => 'exams', 'label' => __('Exams'), 'route' => 'exams.index', 'active' => ['exams.index'], 'ready' => true, 'ability' => 'exams.setup'],
                ['icon' => 'lists', 'label' => __('Marks distribution'), 'route' => 'exams.marks', 'ready' => true, 'ability' => 'exams.marks'],
                // Only subjects ticked for Exams on Subjects are listed here.
                ['icon' => 'subjects', 'label' => __('Exam subjects'), 'route' => 'exams.subjects', 'ready' => true, 'ability' => 'exams.papers'],
                ['icon' => 'lists', 'label' => __('Grade scales'), 'route' => 'exams.grades', 'ready' => true, 'ability' => 'exams.grades'],
                ['icon' => 'rooms', 'label' => __('Seat plan'), 'route' => 'exams.seating', 'ready' => true, 'ability' => 'exams.seating'],
                ['icon' => 'attendance', 'label' => __('Exam attendance'), 'route' => 'exams.attendance', 'ready' => true, 'ability' => 'exams.attendance'],
                ['icon' => 'register', 'label' => __('Marks entry'), 'route' => 'exams.entry', 'ready' => true, 'ability' => 'exam.marks.enter'],
                ['icon' => 'results', 'label' => __('Results'), 'route' => 'exams.results', 'ready' => true, 'ability' => 'exams.results',
                    'active' => ['exams.results', 'exams.results.card', 'exams.results.cards']],
            ],
            // Staff gets its own group: attendance, leave and payroll all land
            // here, and none of them is academics.
            __('Staff') => [
                ['icon' => 'staff', 'label' => __('Staff directory'), 'route' => 'staff.index', 'ready' => true, 'ability' => 'staff.view',
                    // Named, or the staff.* guess would claim staff.leave as well.
                    'active' => ['staff.index', 'staff.create', 'staff.edit']],
                ['icon' => 'register', 'label' => __('Staff ID cards'), 'route' => 'staff.id-cards', 'ready' => true, 'ability' => 'staff.id-cards'],
                ['icon' => 'check', 'label' => __('Staff attendance'), 'route' => 'attendance.staff', 'ready' => true, 'ability' => 'attendance.staff.mark'],
                ['icon' => 'load', 'label' => __('Teacher load'), 'route' => 'timetable.teachers', 'ready' => true, 'ability' => 'timetable.teachers'],
                ['icon' => 'leave', 'label' => __('Leave'), 'route' => 'staff.leave', 'ready' => true, 'ability' => 'leave.manage'],
                ['icon' => 'payroll', 'label' => __('Payroll'), 'route' => null, 'ready' => false, 'ability' => 'payroll.manage'],
            ],
            // Everything the school says to its own people. Parent and student
            // messaging joins this group with M23.
            __('Communication') => [
                // Everybody: notifications, with the notice board on its
                // Notices tab (reading notices is the notices.view action).
                ['icon' => 'bell', 'label' => __('Notifications'), 'route' => 'notifications.index', 'ready' => true, 'ability' => 'notifications.view',
                    'active' => ['notifications.index', 'notices.index']],
                // Writing: the admin and the principal.
                ['icon' => 'notice', 'label' => __('Notice board'), 'route' => 'communication.notices', 'ready' => true, 'ability' => 'notices.manage'],
                ['icon' => 'lists', 'label' => __('Messages'), 'route' => null, 'ready' => false, 'ability' => 'messages.send'],
            ],
            __('Finance') => [
                ['icon' => 'fees', 'label' => __('Fee setup'), 'route' => 'fees.setup', 'ready' => true, 'ability' => 'fees.setup'],
                ['icon' => 'fees', 'label' => __('Collect fees'), 'route' => 'fees.collect', 'ready' => true, 'ability' => 'fees.collect'],
                ['icon' => 'register', 'label' => __('Fee dues'), 'route' => 'fees.dues', 'ready' => true, 'ability' => 'fees.dues'],
                ['icon' => 'lists', 'label' => __('Concessions'), 'route' => 'fees.concessions', 'ready' => true, 'ability' => 'fees.concession'],
                ['icon' => 'accounts', 'label' => __('Accounts'), 'route' => null, 'ready' => false, 'ability' => 'accounts.view'],
            ],
            // Read-only screens. Fee, exam and admission reports join this group
            // as their modules land.
            __('Reports') => [
                ['icon' => 'register', 'label' => __('Attendance · students'), 'route' => 'reports.attendance.students', 'ready' => true, 'ability' => 'reports.attendance.students'],
                ['icon' => 'staff', 'label' => __('Attendance · staff'), 'route' => 'reports.attendance.staff', 'ready' => true, 'ability' => 'reports.attendance.staff'],
            ],
            __('System') => [
                ['icon' => 'school', 'label' => __('School details'), 'route' => 'settings.school', 'ready' => true, 'ability' => 'settings.school'],
                // The board's rules for results, from the day a circular applies.
                ['icon' => 'lists', 'label' => __('Board rules'), 'route' => 'settings.board', 'ready' => true, 'ability' => 'settings.board'],
                ['icon' => 'sessions', 'label' => __('Academic sessions'), 'route' => 'settings.sessions', 'ready' => true, 'ability' => 'settings.sessions'],
                ['icon' => 'holidays', 'label' => __('Holidays'), 'route' => 'settings.holidays', 'ready' => true, 'ability' => 'settings.holidays'],
                ['icon' => 'bell', 'label' => __('Bell timings'), 'route' => 'settings.bell-timings', 'ready' => true, 'ability' => 'settings.bell-timings'],
                ['icon' => 'rooms', 'label' => __('Rooms'), 'route' => 'settings.rooms', 'ready' => true, 'ability' => 'settings.rooms'],
                ['icon' => 'roles', 'label' => __('Roles'), 'route' => 'settings.roles', 'ready' => true, 'ability' => 'settings.roles'],
                ['icon' => 'key', 'label' => __('Permissions'), 'route' => 'settings.permissions', 'ready' => true, 'ability' => 'settings.permissions'],
                ['icon' => 'lists', 'label' => __('Master lists'), 'route' => 'settings.lists', 'ready' => true, 'ability' => 'settings.lists'],
                ['icon' => 'register', 'label' => __('Activity log'), 'route' => 'settings.activity', 'ready' => true, 'ability' => 'settings.activity'],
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
