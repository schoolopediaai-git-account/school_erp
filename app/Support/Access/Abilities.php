<?php

namespace App\Support\Access;

use App\Models\User;
use App\Support\Navigation\Menu;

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

    /** Anybody on the staff with a login. */
    private const BASE = [
        'todo.use',
        // Everybody reads the board; putting a notice up is the school speaking.
        'notices.view',
        'leave.apply',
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
        // Their own subjects' marks (the lists they teach).
        'exam.marks.enter',
        // Any paper's attendance - whoever invigilates.
        'exams.attendance',
    ];

    private const OFFICE = [
        ...self::TEACHER,
        'staff.view',
        // Every student's details and their parents', in one spreadsheet.
        'students.export',
        // Printing identity cards is the office's (M14-05).
        'students.id-cards',
        'staff.id-cards',
        'attendance.staff.mark',
        'reports.attendance.students',
        'reports.attendance.staff',
        'timetable.teachers',
    ];

    private const HEAD = [
        ...self::OFFICE,
        'leave.manage',
        'leave.approve',
        'classes.manage',
        'sections.manage',
        'subjects.manage',
        'timetable.setup',
        'exam.marks.enter',
        // Every class's marks lists, and unlocking a submitted one.
        'exam.marks.all',
        'exam.marks.reopen',
        // Reading results, and the remark on them.
        'exams.results',
        'results.remarks',
    ];

    private const ADMIN = [
        ...self::HEAD,
        // Writing a notice is the school speaking: admin and principal.
        'notices.manage',
        // Handing a task to a teacher or another member of staff.
        'todo.assign',
        // Deciding who may do what: admin and principal (super admin always).
        'settings.permissions',
        // Whether a subject is marked, graded, or marked and shown as a grade.
        'subjects.result',
        // Setting exams up, and every paper's marks and dates: admin and principal.
        'exams.setup',
        'exams.marks',
        'exams.papers',
        'exams.grades',
        'exams.seating',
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
        // Fee heads, plans and price lists: the setup wizard.
        'fees.setup',
        'fees.collect',
        // Who owes what: the dues and defaulter lists.
        'fees.dues',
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
        'fees.receipt.cancel',
        'accounts.view',
        'payroll.manage',
        'messages.send',
    ];

    /**
     * What each role starts with. Super admin is absent on purpose - it always
     * has everything and is never read from here. Student and parent are
     * absent because they do not use the staff application.
     *
     * @var array<string, list<string>>
     */
    private const DEFAULTS = [
        // Making one look the whole school's replaces what everyone chose for
        // themselves: the admin only (owner, 2026-09-14). Super admin always.
        'admin' => [...self::ADMIN, 'settings.appearance.everyone'],
        'principal' => self::ADMIN,
        'vice_principal' => self::HEAD,
        'coordinator' => self::HEAD,
        'head_of_department' => self::HEAD,
        // The class teacher reads the class's results and writes the remarks.
        'class_teacher' => [...self::OFFICE, 'exams.results', 'results.remarks'],
        'teacher' => self::TEACHER,
        'librarian' => self::OFFICE,
        'counsellor' => self::TEACHER,
        'lab_assistant' => self::TEACHER,
        'accountant' => [...self::OFFICE, 'fees.setup', 'fees.collect', 'fees.dues', 'fees.concession', 'fees.waive', 'fees.adjust', 'fees.receipt.cancel', 'accounts.view'],
        'clerk' => self::OFFICE,
        'receptionist' => self::OFFICE,
        'nurse' => self::TEACHER,
        'transport_incharge' => self::BASE,
        'hostel_warden' => self::BASE,
        'security' => self::BASE,
        'support_staff' => self::BASE,
    ];

    /**
     * Things a role can be allowed to do that are not a page of their own.
     *
     * @var array<string, array{0: string, 1: string}> ability => [label, what it means]
     */
    private const ACTIONS = [
        // Was the Notices menu entry; reading is now the Notices tab of
        // Notifications, and still what the API token checks.
        'notices.view' => ['Read notices', 'The Notices tab on Notifications, notices on the dashboard, and on the app.'],
        'leave.apply' => ['Apply for their own leave', 'From the mobile app, for themselves only.'],
        'todo.assign' => ['Assign tasks to staff', 'On To-do: give a task to a teacher or another member of staff who is not an admin, and follow it until it is done. Needs To-do as well.'],
        'students.export' => ['Export students to Excel', 'On Students: every detail of the students listed, with their parents, in one spreadsheet. Aadhaar is masked. Needs Students as well.'],
        'leave.approve' => ['Approve or refuse leave', 'On the Leave page and over the app. Needs Leave as well to do it on screen.'],
        'exams.view' => ['Read the exam date sheet', 'Published exams, their subjects and dates, on the mobile app.'],
        'exam.marks.all' => ['Enter marks for every class', 'On Marks entry: every subject list, not only the ones the person teaches.'],
        'exam.marks.reopen' => ['Reopen submitted marks', 'Unlock a subject list a teacher has submitted, or close and open a whole exam’s marks entry.'],
        'results.manage' => ['Make and publish results', 'On Results: set a result up, make it, and publish it. Needs Results as well.'],
        'results.remarks' => ['Write result remarks', 'On Results: the remark on each student’s report card — for the sections the person is class teacher of. Needs Results as well.'],
        'session.reopen' => ['Reopen a closed session', 'A closed year’s marks and results cannot change. This opens one again — a correction after the year is shut.'],
        'subjects.result' => ['Decide marks or grade', 'On Subjects: whether a subject gets marks, a grade, or marks shown as a grade. Needs Subjects as well.'],
        'fees.concession.approve' => ['Approve a concession', 'A concession that needs approving reduces nobody’s bill until somebody with this says so.'],
        'fees.waive' => ['Waive a late fee', 'On a student’s fee record: give up a fine that has already fallen due. The fee itself is untouched, and the reason is kept.'],
        'fees.adjust' => ['Correct a bill line', 'On a student’s fee record: a correction that is neither a concession nor a waiver — up or down, always with a reason.'],
        'fees.writeoff' => ['Write off a balance', 'Give up everything a student still owes, in one action. Reversible, recorded line by line. Above ₹5,000 the fee rules ask for a second approval.'],
        'fees.refund' => ['Refund money', 'Hand money back. The student owes it again from that moment, and it never becomes a negative receipt.'],
        'fees.receipt.cancel' => ['Cancel a receipt', 'The receipt keeps its number and stays in the series; every payment it made is reversed.'],
        'settings.appearance.everyone' => ['Set the look for everyone', 'On Theme & fonts: make one theme, text sizes and light or dark everyone’s, replacing what each person chose.'],
    ];

    /** @var list<string>|null */
    private static ?array $names = null;

    /** @return list<string> what a role with this code starts with */
    public static function defaults(string $roleCode): array
    {
        return array_values(array_unique(self::DEFAULTS[$roleCode] ?? []));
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
            ...array_keys(self::ACTIONS),
        ]));
    }

    /**
     * The permission screen's list: the menu's own groups and entries, then
     * the actions, each with whether it can be ticked at all.
     *
     * @return array<string, list<array{ability: string, label: string, hint: ?string, ready: bool, locked: bool}>>
     */
    public static function catalogue(): array
    {
        $groups = [];

        foreach (Menu::sections() as $heading => $items) {
            foreach ($items as $item) {
                $groups[$heading][] = [
                    'ability' => $item['ability'],
                    'label' => $item['label'],
                    'hint' => match (true) {
                        $item['ability'] === 'settings.content' => __('The words on every screen. Super admin’s own — the screen turns anybody else away, whatever is ticked here.'),
                        $item['ability'] === 'settings.appearance' => __('Each person’s own theme and text sizes, so it is always on.'),
                        $item['ability'] === 'notifications.view' => __('Everybody has their own notifications, so it is always on. The Notices tab inside it follows “Read notices”.'),
                        in_array($item['ability'], self::ALWAYS, true) => __('Everybody who signs in lands here, so it is always on.'),
                        default => null,
                    },
                    'ready' => $item['ready'],
                    'locked' => in_array($item['ability'], self::ALWAYS, true),
                ];
            }
        }

        foreach (self::ACTIONS as $ability => [$label, $hint]) {
            $groups[__('Actions inside pages')][] = [
                'ability' => $ability,
                'label' => __($label),
                'hint' => __($hint),
                'ready' => true,
                'locked' => false,
            ];
        }

        return $groups;
    }
}
