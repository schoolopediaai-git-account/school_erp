<?php

namespace App\Support\Dashboard;

use App\Models\User;
use App\Services\AppointmentService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Content\Words;
use App\Support\License\LicenseModules;
use Insidedigit\ErpLicence\License;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Which parts of the dashboard a person sees - the web dashboard, the
 * family dashboard and the app's home, answered in one place.
 *
 * Every section is an ability of its own (`dashboard.<section>`), ticked per
 * role on Settings -> Permissions and per person on Login access, so a school
 * can keep the fee panel off a clerk's first screen without taking Collect
 * fees away from them.
 *
 * A section shows only when **both** hold:
 *
 *   - the section ability - "put this on their dashboard";
 *   - its data ability - the page whose records the section shows. Ticking
 *     "Fee collection" for a teacher who cannot open Fee dues or Collect fees
 *     shows nothing, because the dashboard must never be a side door into a
 *     page the person was kept out of. The finance cards (MONEY) need
 *     none (owner, 2026-12-23): they are totals, not records, so a school
 *     can put them on any role's or person's dashboard without giving an
 *     Accounts or Payroll page. Their links and buttons still need the page.
 *
 * On the web the answer is the person's own abilities (Abilities::allows). Over
 * the API it is the token's (`tokenCan`), exactly as DashboardController gates
 * its blocks - with one allowance for tokens minted before these abilities
 * existed: see sectionAllowed().
 */
final class DashboardSections
{
    /**
     * section ability => [label, what it shows, data abilities (any one is
     * enough; empty: none needed)].
     *
     * The order is the permission screen's order, and roughly the dashboard's.
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>}>
     */
    #[Words]
    public const SECTIONS = [
        'dashboard.welcome' => ['Welcome', 'The greeting with today’s date at the top of the dashboard, on the web and the app.', []],
        'dashboard.figure-students' => ['Students enrolled', 'The Students enrolled figure at the top of the dashboard. On the app it needs Students as well.', []],
        'dashboard.figure-attendance' => ['Student attendance', 'The student attendance figure - today, this week or this month. On the app it needs Student attendance as well.', []],
        'dashboard.figure-staff-attendance' => ['Staff attendance', 'The staff attendance figure. On the app it needs Staff attendance as well.', []],
        'dashboard.figure-leave' => ['Pending leave approvals', 'Staff leave applications waiting for a decision and who is away today, as a figure on the web dashboard.', []],
        'dashboard.leave-notes' => ['Student leave', 'How many leave requests from parents wait for your answer, as a figure on the web dashboard and on the app. Never on a parent’s login. Shows only with Student leave as well.', ['attendance.child-leave']],
        'dashboard.figure-enquiries' => ['Follow ups today', 'Admission enquiries to call today, and the ones missed before, as a figure on the web dashboard. Shows only with Enquiries as well.', ['admissions.enquiries']],
        'dashboard.attendance-chart' => ['Attendance by class', 'The class-by-class attendance graph. Shows only with Students or Student attendance as well.', ['students.view', 'attendance.mark']],
        'dashboard.to-mark' => ['Attendance still to mark', 'Today’s registers, the ones still to mark first. Shows only with Student attendance as well.', ['attendance.mark']],
        'dashboard.fees' => ['Fee collection', 'Collected against billed this session. Shows only with Fee dues or Collect fees as well.', ['fees.dues', 'fees.collect']],
        'dashboard.receipts' => ['Latest fee receipts', 'The last few receipts. Shows only with Collect fees as well.', ['fees.collect']],
        'dashboard.relief-approvals' => ['Waive off approvals', 'How many waive offs and concessions wait for approval this session, on the web and the app. This tick alone is enough; approving still needs “Approve waive off and concession”. The principal and the accountant start with it.', []],
        'dashboard.money-fee-today' => ['Collection of the day', 'Fee receipts in the books today, on the web and the app. This tick alone is enough: no Accounts page is needed to see the figure.', []],
        'dashboard.money-fee-month' => ['Collection of the month', 'Fee income this month, as the Income & Expenditure report reads it, on the web and the app. This tick alone is enough.', []],
        'dashboard.money-other-income' => ['Other income this month', 'Fines, sales, interest, donations and other income this month, on the web and the app. This tick alone is enough.', []],
        'dashboard.money-expenses' => ['Expenses this month', 'Everything spent this month, on the web and the app. This tick alone is enough.', []],
        'dashboard.money-surplus' => ['Surplus this month', 'This month’s income less its expenses, on the web and the app. This tick alone is enough.', []],
        'dashboard.money-cash-bank' => ['Cash and bank now', 'Cash in hand and money in the bank today, on the web and the app. This tick alone is enough.', []],
        'dashboard.money-chart' => ['Income and expense chart', 'Six months of income against expense, as bars, on the web and the app. This tick alone is enough.', []],
        'dashboard.money-approvals' => ['Vouchers waiting for approval', 'How many vouchers wait for approval, on the web and the app. This tick alone is enough; the Review button needs “Approve vouchers”.', []],
        'dashboard.money-vendors' => ['Vendor bills to pay', 'Vendor bills still open, and how much of it is over 30 days old, on the web and the app. This tick alone is enough; the Vendors button needs Vendors.', []],
        'dashboard.payroll' => ['This month’s salary', 'The latest month’s salary sheet: whether it is a draft, approved or paid, its net pay and how many staff are on it, on the web and the app. This tick alone is enough; the link to the sheet needs Payroll.', []],
        'dashboard.admissions' => ['Recent admissions', 'Who was admitted this session, newest first. Shows only with “See every class” as well.', [TeachingScope::ALL]],
        'dashboard.leave' => ['Pending leave approvals', 'Staff leave applications waiting for a decision, on the app. Shows only with “Staff leave: approve or refuse” as well.', ['leave.approve']],
        'dashboard.periods' => ['Today’s periods', 'The person’s own periods today, on the app. Shows only with Timetable as well.', ['timetable.view']],
        'dashboard.notices' => ['Notice board', 'The latest notices. Shows only with “Read notices” as well.', ['notices.view']],
        'dashboard.events' => ['Coming up', 'Events from the notice board. Shows only with “Read notices” as well.', ['notices.view']],
        'dashboard.todos' => ['My to-do list', 'Today’s tasks and the ones handed over. Shows only with To-do as well.', ['todo.use']],
        'dashboard.quick-services' => ['Quick services', 'The grid of shortcuts on the app’s home. Each shortcut still needs its own page.', []],
        'dashboard.library' => ['Library', 'Books lent and returned today, books out, late books and the library’s totals - of the person’s own libraries. Shows only with a Library page as well.', ['library.counter', 'library.books', 'library.reports', 'library.setup']],
        'dashboard.children' => ['My children', 'A parent’s own children, with today’s attendance and this month’s. Only ever shows on a parent’s login.', []],
        'dashboard.child-today' => ['Today’s attendance (child)', 'The child’s attendance today in one big word - Present, Absent or Not marked - on a parent’s app home. Only ever shows on a parent’s login (a teacher switched to Parent reads the parent role’s ticks). Off for parents until ticked. Shows only with Attendance of my children as well.', ['attendance.child']],
        'dashboard.child-fees' => ['My children’s fees', 'The child’s total outstanding fee, what is late and the next date to pay by, on a parent’s app home. Only ever shows on a parent’s login, and only while the school’s licence has Fees. Shows only with Fees of my children as well.', ['fees.child']],
        'dashboard.child-homework' => ['Homework', 'How much homework the child still has to do, and the first few pieces, on a parent’s app home. Only ever shows on a parent’s login. Shows only with Homework as well.', ['homework.view']],
        'dashboard.appointments' => ['Appointments', 'Parents’ appointments confirmed for today, by time, and how many are waiting for an answer - on the web and the app. Shows only with Appointments as well.', ['frontdesk.appointments']],
        'dashboard.child-appointments' => ['My next appointment', 'The child’s next confirmed appointment at school, on a parent’s app home. Only ever shows on a parent’s login. Shows only with Appointments (parents’ app) as well.', ['appointments.child']],
        'dashboard.inventory' => ['Low stock', 'How many store items are running low (at or below their “Remind me below” number), and the lowest few. Shows only with Stock as well.', ['inventory.view']],
        'dashboard.store-waiting' => ['Store: waiting for you', 'Orders to a shop waiting to be passed, items asked for and not given yet, and damaged or lost entries and stock counts waiting - each part only for whoever may act on it, on the web and the app. Shows only with “Pass or refuse store entries” or “Stock in / Stock out” as well.', ['inventory.approve', 'inventory.entry']],
    ];

    /**
     * How Settings -> Permissions lays the cards out: one box per part of the
     * dashboard, in the order the dashboard draws them, so a card is found on
     * the permission screen where it is found on the page. Every section sits
     * in exactly one group (DashboardSectionsTest holds this).
     *
     * @var array<string, list<string>>
     */
    #[Words]
    public const GROUPS = [
        'Dashboard · top of the page' => ['dashboard.welcome', 'dashboard.todos'],
        'Dashboard · key figures' => ['dashboard.figure-students', 'dashboard.figure-attendance', 'dashboard.figure-staff-attendance', 'dashboard.figure-leave', 'dashboard.leave-notes', 'dashboard.figure-enquiries'],
        'Dashboard · attendance' => ['dashboard.attendance-chart', 'dashboard.to-mark'],
        'Dashboard · fees' => ['dashboard.fees', 'dashboard.receipts', 'dashboard.relief-approvals'],
        'Dashboard · collection and expenses' => [
            'dashboard.money-fee-today', 'dashboard.money-fee-month', 'dashboard.money-other-income',
            'dashboard.money-expenses', 'dashboard.money-surplus', 'dashboard.money-cash-bank',
            'dashboard.money-chart', 'dashboard.money-approvals', 'dashboard.money-vendors',
        ],
        'Dashboard · salaries' => ['dashboard.payroll'],
        'Dashboard · library' => ['dashboard.library'],
        'Dashboard · store' => ['dashboard.inventory', 'dashboard.store-waiting'],
        'Dashboard · front desk' => ['dashboard.appointments'],
        'Dashboard · school news' => ['dashboard.admissions', 'dashboard.notices', 'dashboard.events'],
        'Dashboard · mobile app only' => ['dashboard.leave', 'dashboard.periods', 'dashboard.quick-services'],
        'Dashboard · parents' => ['dashboard.children', 'dashboard.child-today', 'dashboard.child-fees', 'dashboard.child-homework', 'dashboard.child-appointments'],
    ];

    /**
     * The figure tiles at the top of the dashboard, one ability each. They
     * were one section, `dashboard.figures`, until 2026-10-03.
     *
     * @var list<string>
     */
    public const FIGURES = [
        'dashboard.figure-students',
        'dashboard.figure-attendance',
        'dashboard.figure-staff-attendance',
        'dashboard.figure-leave',
    ];

    /**
     * The figure tiles that came after the split, each its own section and
     * granted by its own migration - kept out of FIGURES, which is what the
     * old `dashboard.figures` became and must stay as it was.
     *
     * @var list<string>
     */
    public const LATER_FIGURES = [
        // Admission enquiries to call today (M23-25); needs Enquiries as well.
        'dashboard.figure-enquiries',
        // Parents' leave notes waiting for this person's answer (owner,
        // 2026-11-12) - web and app; needs Leave notes as well. The staff
        // "Leave requests" figure stays staff leave only.
        'dashboard.leave-notes',
    ];

    /**
     * "Collection and expenses", a card at a time: the figures read from the
     * books (DashboardMoneyService).
     *
     * @var list<string>
     */
    public const BOOKS_CARDS = [
        'dashboard.money-fee-today',
        'dashboard.money-fee-month',
        'dashboard.money-other-income',
        'dashboard.money-expenses',
        'dashboard.money-surplus',
        'dashboard.money-cash-bank',
        'dashboard.money-chart',
        'dashboard.money-approvals',
        'dashboard.money-vendors',
    ];

    /**
     * "This month's salary" (payroll design §10, M16-14): the latest salary
     * sheet, from PayrollReportService. Its own box on Permissions.
     *
     * @var list<string>
     */
    public const PAYROLL = ['dashboard.payroll'];

    /**
     * The finance cards: the books, and the salary sheet. Staff roles do not
     * start with them - only admin, principal, director and the accountant (Abilities,
     * which hands out this list) - the same three who hold Payroll by
     * default (payroll design §11). Which block of the page a card belongs
     * to is BOOKS_CARDS or PAYROLL; this is who starts with it.
     *
     * @var list<string>
     */
    public const MONEY = [
        ...self::BOOKS_CARDS,
        ...self::PAYROLL,
    ];

    /**
     * "Waive off approvals" (owner, 2026-12-23): how many waive offs and
     * concessions wait for approval. Its own tick, not every staff role's:
     * the principal and the accountant start with it, the director does not.
     * Who may approve is still fees.relief.approve.
     */
    public const RELIEF = 'dashboard.relief-approvals';

    /**
     * "Today's attendance (child)" on a parent's app home (owner,
     * 2026-12-23): its own tick, apart from "My children". Not in the
     * parent role's defaults - the school ticks it for parents who should
     * see it. Staff roles hold it (BASE) like every other section, but a
     * member of staff switched to Parent reads the parent role's ticks.
     */
    public const CHILD_TODAY = 'dashboard.child-today';

    /**
     * A section that was split, and what it became: an app token minted
     * before the split still carries the old name, and is read as holding
     * every card it became.
     *
     * @var array<string, list<string>>
     */
    public const RETIRED = ['dashboard.figures' => self::FIGURES];

    /**
     * What the accountant's dashboard carries by default (owner, 2026-10-03):
     * the money, nothing of attendance or admissions. The app's quick
     * services stay, so the phone still opens on its shortcuts.
     *
     * @var list<string>
     */
    public const ACCOUNTANT = [
        'dashboard.welcome',
        'dashboard.fees',
        'dashboard.receipts',
        self::RELIEF,
        ...self::MONEY,
        'dashboard.notices',
        'dashboard.events',
        'dashboard.todos',
        'dashboard.quick-services',
    ];

    /**
     * A parent's own children's cards on the app home, each a section since
     * 2026-10-21 (they followed the records alone before). Granted to roles
     * the school already edited by 2026_10_21_100000_grant_parent_child_cards.
     *
     * @var list<string>
     */
    public const CHILD_CARDS = [
        'dashboard.child-fees',
        'dashboard.child-homework',
    ];

    /**
     * Sections that are a parent's own children's: there is nothing to show
     * on a staff login, whatever is ticked.
     *
     * @var list<string>
     */
    public const PARENT_ONLY = [
        'dashboard.children',
        self::CHILD_TODAY,
        ...self::CHILD_CARDS,
        'dashboard.child-appointments',
    ];

    /**
     * Sections that came after app tokens already carried sections. A phone
     * signed in before one existed holds the others but not it, and would
     * lose the card it showed yesterday; a token without it is read against
     * the person's abilities as they stand now (sectionAllowed()). The data
     * abilities are still the token's own.
     *
     * @var list<string>
     */
    private const LATER_THAN_TOKENS = [...self::CHILD_CARDS, 'dashboard.appointments', 'dashboard.child-appointments', 'dashboard.leave-notes', 'dashboard.store-waiting', self::RELIEF, self::CHILD_TODAY];

    /**
     * What a parent's dashboard carries by default - the family dashboard and
     * the parent's app home. Staff roles start with every section.
     *
     * @var list<string>
     */
    public const PARENT = [
        'dashboard.welcome',
        ...self::FIGURES,
        'dashboard.children',
        ...self::CHILD_CARDS,
        // The next appointment at school (appointments-plan.md §7).
        'dashboard.child-appointments',
        'dashboard.notices',
        'dashboard.events',
        'dashboard.quick-services',
    ];

    /**
     * Whether any of these sections is on, for a block drawn from several.
     *
     * @param  list<string>  $visible  visible()
     * @param  list<string>  $sections
     */
    public static function any(array $visible, array $sections): bool
    {
        return array_intersect($visible, $sections) !== [];
    }

    /** @return list<string> every section ability */
    public static function abilities(): array
    {
        return array_keys(self::SECTIONS);
    }

    /**
     * The sections this person may see right now, in SECTIONS order.
     *
     * @return list<string>
     */
    public static function visible(User $user): array
    {
        $token = self::tokenOf($user);
        $fallback = $token !== null && ! self::tokenKnowsSections($user);
        $parents = app(ParentScope::class);

        return array_values(array_filter(
            self::abilities(),
            function (string $section) use ($user, $token, $fallback, $parents) {
                if (! self::sectionAllowed($user, $section, $token !== null, $fallback)) {
                    return false;
                }

                // Children are a parent's own - there is nothing to show on a
                // staff login, whatever is ticked.
                if (in_array($section, self::PARENT_ONLY, true) && ! $parents->isParent($user)) {
                    return false;
                }

                // Parents' leave notes waiting for a decision are the
                // deciding teacher's: a parent sends notes, never decides one.
                if ($section === 'dashboard.leave-notes' && $parents->isParent($user)) {
                    return false;
                }

                // With someone named to check appointments, the card is theirs.
                if ($section === 'dashboard.appointments' && ! app(AppointmentService::class)->showsOnDashboard($user)) {
                    return false;
                }

                // A parent reads fees on students.view (their own children's
                // records), which the fees licence does not take away: the
                // card goes with the module itself, as the Fees page does.
                if ($section === 'dashboard.child-fees'
                    && LicenseModules::isOff('fees.collect', app(License::class)->current()->disabledModules())) {
                    return false;
                }

                $data = self::SECTIONS[$section][2];

                return $data === [] || collect($data)->contains(
                    fn (string $ability) => $token !== null ? $user->tokenCan($ability) : Abilities::allows($user, $ability),
                );
            },
        ));
    }

    /**
     * Whether the section ability itself is held.
     *
     * A token minted before the dashboard sections existed carries none of
     * them, and a phone signed in last week would otherwise open on a blank
     * home. Such a token - one holding **no** `dashboard.*` section at all -
     * is read against the person's abilities as they stand now instead. That
     * only ever narrows what the old token already carried: the data abilities
     * are still the token's own, so nothing the token could not reach appears.
     * A token minted after this change carries the sections it was given, and
     * is read as it is - but for a section that came later still
     * (LATER_THAN_TOKENS), which a token lacking it reads the same way.
     */
    private static function sectionAllowed(User $user, string $section, bool $viaToken, bool $fallback): bool
    {
        if (! $viaToken || $fallback) {
            return Abilities::allows($user, $section);
        }

        if ($user->tokenCan($section)) {
            return true;
        }

        // A section newer than the token: the person as they are now.
        if (in_array($section, self::LATER_THAN_TOKENS, true)) {
            return Abilities::allows($user, $section);
        }

        // A token holding no finance card at all - a director's phone signed
        // in before the cards were theirs (owner, 2026-12-23) - reads them as
        // the person is now; they need no data ability. A token that holds
        // some of them is read as it is.
        if (in_array($section, self::MONEY, true) && ! self::tokenHoldsAny($user, self::MONEY)) {
            return Abilities::allows($user, $section);
        }

        // A token minted before a section was split holds the old name.
        foreach (self::RETIRED as $old => $cards) {
            if (in_array($section, $cards, true) && $user->tokenCan($old)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $sections */
    private static function tokenHoldsAny(User $user, array $sections): bool
    {
        foreach ($sections as $section) {
            if ($user->tokenCan($section)) {
                return true;
            }
        }

        return false;
    }

    private static function tokenKnowsSections(User $user): bool
    {
        foreach ([...self::abilities(), ...array_keys(self::RETIRED)] as $section) {
            if ($user->tokenCan($section)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The API token the request came in on, if it did. A web session has
     * none (or Sanctum's transient token for a same-site request), and is
     * read against the person's own abilities.
     */
    private static function tokenOf(User $user): ?PersonalAccessToken
    {
        $token = $user->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token : null;
    }
}
