<?php

namespace App\Support\Access;

use App\Support\Content\Words;

/**
 * The permission screens, split in two (owner, 2026-12-10): "School ERP"
 * (the website) and "Mobile app", so somebody who is not technical finds a
 * phone screen where the phone shows it.
 *
 * It is the same ticks seen two ways, never two sets of ticks: one ability
 * still opens a web page and its app screen alike (Abilities). The Mobile app
 * tab only lists them in the app's own order - the bottom bar, the Home tiles
 * and More, Smart class, Chat and the Home cards - for the staff's app and
 * the parents' app each, and a row that is also on the website says so.
 *
 * The layout follows the app (school_mobile_app: lib/app/shell.dart and
 * lib/app/destinations.dart). When a screen is added there, add its row here.
 */
class AppCatalogue
{
    /** Groups that only the app shows: they are on the Mobile app tab alone. */
    private const APP_ONLY_GROUPS = ['Parents’ mobile app', 'Dashboard · mobile app only', 'Dashboard · parents'];

    /** A parent's own ticks that sit in a staff group: the app's alone too. */
    private const APP_ONLY_ABILITIES = [
        'attendance.child-leave.ask', 'attendance.child-leave.attach',
        // My profile is on the app only (owner, 2026-12-21).
        'profile.app-edit',
        // attendance.own is on both since 2026-12-15: Staff -> My attendance.
    ];

    /**
     * The staff's app (teachers, office, gate), heading => rows. A row is
     * [ability, label on the app, what it shows, [action => label on the app],
     * built on the app yet].
     */
    #[Words]
    private const STAFF = [
        'Bottom bar (Attendance, Timetable, Notices)' => [
            ['attendance.mark', 'Attendance: students', 'The Attendance tab: take the register of their classes.', ['edit' => 'Change a register already taken'], true],
            ['attendance.staff.mark', 'Attendance: staff', 'The staff register. With both ticked, the Attendance tab has a Students · Staff switch.', ['edit' => 'Change a register already taken'], true],
            ['timetable.view', 'Timetable', 'The Timetable tab: their own periods for the week.', [], true],
            ['notices.view', 'Notices', 'The Notices tab: read the school’s notices.', [], true],
        ],
        'Home tiles and the More list' => [
            ['students.view', 'Students', 'Find a student and open their details.', ['add' => 'Add student (tile)'], true],
            ['frontdesk.appointments', 'Appointments', 'Parents’ requests to meet the school: confirm, decline or mark as met.', ['add' => 'Write in an appointment', 'edit' => 'Confirm, decline or mark as met'], true],
            ['frontdesk.visitors', 'Visitors', 'The gate’s visitor book: who is inside now and today’s visitors.', ['add' => 'Visitor in', 'edit' => 'Visitor out'], true],
            ['homework.view', 'Homework', 'Homework of their sections.', ['add' => 'Assign homework', 'edit' => 'Change homework', 'delete' => 'Remove homework'], true],
            ['exam.marks.register', 'Marks', 'Type marks for their subjects.', ['edit' => 'Type and change marks'], true],
            ['exams.view', 'Date sheet', 'The published exam date sheet.', [], true],
            ['exams.results', 'Results', 'Exam results.', [], true],
            ['leave.apply', 'My leave', 'Apply for their own leave and see the answer.', [], true],
            ['profile.app-edit', 'My profile: edit', 'Change their own name, mobile and photo. Without it My profile is read only; the password can always be changed.', [], true],
            ['leave.attach', 'My leave: attach a document', 'One photo or PDF with their leave, like a doctor’s note.', [], true],
            ['leave.approve', 'Staff leave', 'Approve or refuse staff leave.', [], true],
            ['attendance.child-leave', 'Student leave', 'Leave requests from parents for a child, to approve or not.', [], true],
            ['staff.view', 'Staff', 'The staff list.', [], true],
            ['gallery.view', 'Gallery', 'The school’s photos and videos.', [], true],
            // Staff attendance by location (staff-location-attendance-contract.md 1, 6).
            ['attendance.own', 'My attendance', 'Their own attendance month by month, with check-in and check-out times and each day’s in / out list. Read only. The app marks them in and out by location by itself.', [], true],
            ['library.own', 'Library books', 'The library books they have taken, and when to return them. The button shows only to staff who are library members.', [], true],
            // The store's approvals on the phone (owner, 2026-12-13): the same
            // ticks as on the School ERP tab's Store group.
            ['inventory.approve', 'Store approvals', 'Pass orders to shops, write-offs and stock counts.', [], true],
            ['inventory.entry', 'Give items asked for', 'Give or refuse what staff asked for from the store.', [], true],
            // Asking the store from the phone (owner, 2026-12-13): the School
            // ERP tab's "Ask the store for items" tick.
            ['inventory.request', 'Ask the store', 'Ask the store for items, see the answer, and take a request back before anything is given.', [], true],
        ],
        // The Director's screens (owner, 2026-12-11, director-app-contract.md 4):
        // the Reports tile and the Approvals tile.
        'Reports and approvals' => [
            ['fees.dues', 'Fee reports', 'Fee collection (date-wise), concessions and waivers, fee summary and head-wise collection.', [], true],
            ['reports.fees.dues', 'Fee due report', 'Who owes what, class by class.', [], true],
            ['reports.fees.defaulters', 'Fee defaulter report', 'Dues that are late.', [], true],
            ['accounts.dashboard', 'Accounts dashboard', 'The headline figures of the accounts.', [], true],
            ['reports.attendance.staff', 'Staff attendance (view only)', 'The staff register for a day or a month, to read only.', [], true],
            ['students.incomplete', 'Student class-wise report', 'How many students each class and section has.', [], true],
            ['fees.relief.approve', 'Approve waive off and concession', 'The Approvals tile: approve or refuse waive offs and concessions above the counter limit.', [], true],
        ],
        'Smart class' => [
            ['elibrary.view', 'E-library', 'Read the E-library books and PDFs.', [], true],
            ['games.view', 'Games', 'The Games tile.', [], true],
            ['quiz.view', 'Quiz', 'The Quiz tile.', [], true],
        ],
        'Chat (on the More list)' => [
            ['chat.use', 'Chat', 'Talk to other staff one-to-one and in groups. Also a Chat tile on Home.', [], true],
            ['chat.create_group', 'Make chat groups', 'Start a new group chat.', [], true],
            ['chat.send_files', 'Send files in chat', 'Send photos and files in a chat.', [], true],
        ],
        'Home screen cards' => [
            ['dashboard.welcome', 'Welcome', 'Their name and today’s date at the top.', [], true],
            ['dashboard.figure-students', 'Students enrolled', 'A figure at the top. Needs Students as well.', [], true],
            ['dashboard.figure-attendance', 'Student attendance', 'A figure at the top. Needs Attendance: students as well.', [], true],
            ['dashboard.figure-staff-attendance', 'Staff attendance', 'A figure at the top. Needs Attendance: staff as well.', [], true],
            ['dashboard.quick-services', 'Quick services', 'The grid of tiles. Each tile still needs its own tick above.', [], true],
            ['dashboard.to-mark', 'Registers today', 'Today’s registers, the ones still to take first.', [], true],
            ['dashboard.leave-notes', 'Student leave', 'Leave requests from parents waiting for an answer.', [], true],
            ['dashboard.appointments', 'Appointments', 'Today’s appointments and the ones waiting.', [], true],
            ['dashboard.store-waiting', 'Store: waiting for you', 'Orders to pass, items asked for and store entries waiting for them.', [], true],
            ['dashboard.leave', 'Pending leave approvals', 'Staff leave waiting for a decision.', [], true],
            ['dashboard.admissions', 'Admissions', 'Students admitted this session, newest first.', [], true],
            ['dashboard.periods', 'My periods today', 'Their own periods today.', [], true],
            ['dashboard.todos', 'My list', 'Their to-do list for today.', [], true],
            ['dashboard.notices', 'Notice board', 'The latest notices.', [], true],
            ['dashboard.events', 'Coming up', 'Events from the notice board.', [], true],
        ],
    ];

    /** The parents' app, the same way. Every screen is about their own children. */
    #[Words]
    private const PARENT = [
        'Bottom bar (Attendance, Homework, Notices)' => [
            ['attendance.child', 'Attendance', 'The Attendance tab: each child’s attendance, month by month.', [], true],
            ['homework.view', 'Homework', 'The Homework tab: each child’s homework.', [], true],
            ['notices.view', 'Notices', 'The Notices tab: read the school’s notices.', [], true],
        ],
        'Home tiles' => [
            ['fees.child', 'Fees', 'What is due for each child, what is late, and what was paid.', [], true],
            ['fees.child-receipts', 'Fees: receipts', 'The Receipts tab, and each receipt as a PDF. Without it only paid and due are shown.', [], true],
            ['timetable.child', 'Timetable', 'Each child’s class timetable.', [], true],
            ['exams.child', 'Exams', 'The date sheet of each child’s exams.', [], true],
            ['results.child', 'Results', 'Each child’s published results and report cards.', [], true],
            ['admit-cards.child', 'Admit card', 'Each child’s admit card, once the school shows it to parents.', [], true],
            ['attendance.child-leave.ask', 'Student leave', 'Ask for leave for a child and see the answer.', [], true],
            ['attendance.child-leave.attach', 'Student leave: attach a document', 'One photo or PDF with the leave request, like a doctor’s note.', [], true],
            ['appointments.child', 'Appointments', 'Ask to meet the school on a day and time.', [], true],
            ['library.child', 'Library books', 'The library books issued to each child. The button shows only for a child who is a library member.', [], true],
            ['holidays.view', 'Holidays', 'The school’s holiday list.', [], true],
            ['gallery.view', 'Gallery', 'The school’s photos and videos.', [], true],
            ['profile.app-edit', 'My profile: edit', 'Change their own name, mobile and photo. Without it My profile is read only; the password can always be changed.', [], true],
        ],
        'Smart class' => [
            ['elibrary.child', 'E-library', 'The E-library books and PDFs meant for parents.', [], true],
            ['games.child', 'Games', 'The Games tile.', [], true],
            ['quiz.child', 'Quiz', 'The Quiz tile.', [], true],
        ],
        'Home screen cards' => [
            ['dashboard.children', 'My children', 'The children at the top, to switch between them.', [], true],
            ['dashboard.figure-attendance', 'Attendance', 'The child’s attendance figure. Needs Attendance as well.', [], true],
            ['dashboard.child-fees', 'Fees due', 'The total outstanding fee. Needs Fees as well.', [], true],
            ['dashboard.child-homework', 'Homework', 'Homework still to do. Needs Homework as well.', [], true],
            ['dashboard.child-appointments', 'Next appointment', 'The child’s next confirmed appointment.', [], true],
            ['dashboard.notices', 'Latest notice', 'The newest notice.', [], true],
            ['dashboard.quick-services', 'Tiles', 'The grid of tiles. Each tile still needs its own tick above.', [], true],
        ],
    ];

    /**
     * The "School ERP" tab: everything but what only the app shows.
     *
     * @param  array<string, list<array<string, mixed>>>  $catalogue
     * @return array<string, list<array<string, mixed>>>
     */
    public static function web(array $catalogue): array
    {
        $groups = array_map(
            fn (array $rows) => array_values(array_filter($rows, fn (array $row) => ! in_array($row['ability'], self::APP_ONLY_ABILITIES, true))),
            array_diff_key($catalogue, array_flip(array_map('__', self::APP_ONLY_GROUPS))),
        );

        return array_filter($groups, fn (array $rows) => $rows !== []);
    }

    /**
     * The "Mobile app" tab: the app's screens in the app's order, each a
     * row of the role's own list - nothing the catalogue does not offer
     * (licence, System, parents' or staff's only) is added here.
     *
     * @param  array<string, list<array<string, mixed>>>  $catalogue
     * @return array<string, list<array<string, mixed>>>
     */
    public static function app(array $catalogue, bool $forParents): array
    {
        $offered = [];
        $onWeb = [];

        foreach ($catalogue as $rows) {
            foreach ($rows as $row) {
                $offered[$row['ability']] = $row;
                foreach ($row['actions'] as $action) {
                    $offered[$action['ability']] = $action;
                }
            }
        }

        // What the School ERP tab also lists, by the name it has there.
        foreach (self::web($catalogue) as $rows) {
            foreach ($rows as $row) {
                $onWeb[$row['ability']] = $row['label'];
            }
        }

        $groups = [];

        foreach ($forParents ? self::PARENT : self::STAFF as $heading => $rows) {
            foreach ($rows as [$ability, $label, $hint, $actions, $built]) {
                if (! isset($offered[$ability])) {
                    continue;
                }

                $shared = isset($onWeb[$ability])
                    ? ' '.__('The same tick as “:page” on the School ERP tab.', ['page' => $onWeb[$ability]])
                    : '';

                $groups[__($heading)][] = [
                    'ability' => $ability,
                    'label' => __($label),
                    'hint' => __($hint).$shared,
                    'ready' => $built,
                    'locked' => false,
                    'actions' => array_values(array_filter(array_map(
                        fn (string $action, string $actionLabel) => isset($offered[PageActions::ability($ability, $action)])
                            ? ['ability' => PageActions::ability($ability, $action), 'label' => __($actionLabel)]
                            : null,
                        array_keys($actions),
                        $actions,
                    ))),
                ];
            }
        }

        return $groups;
    }

    /** The heading over the Mobile app tab: whose app this is. */
    public static function title(bool $forParents): string
    {
        return $forParents ? __('Parents’ app') : __('Teachers’ and staff app');
    }
}
