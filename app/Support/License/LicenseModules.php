<?php

namespace App\Support\License;

use App\Support\Access\Abilities;
use Illuminate\Support\Str;
use Insidedigit\ErpLicence\LicenseState;

/**
 * Which abilities each licensed module owns - so a module switched off by the
 * License Admin disappears everywhere at once. Which modules are on is the
 * insidedigit/erp-licence package's to say; what a module means in this ERP
 * is the application's, so it lives here.
 *
 * **Why abilities, and why here.** Every door into a page already asks one
 * ability name: the sidebar entry, the route's `can:`, each button's #[Can],
 * the Permissions screen and the Sanctum token for the same job
 * (Support\Access\Abilities). Taking a module's names out of the one answer
 * to "what may this person do" (RoleAbilities::for) shuts all of those doors
 * together; hiding menu entries alone would leave the addresses open. The
 * dashboard follows on its own, because each of its sections also needs the
 * page behind it (DashboardSections).
 *
 * What the school decided on Settings -> Permissions is not touched: the
 * stored role abilities stay, so switching a module back on restores exactly
 * what everybody had.
 *
 * An ability goes when **any** module that owns it is off - the fee pages
 * with `fees`, a student's ID card with `id_cards` or with `students`
 * (there are no cards without the students on them), the accounts with
 * `accounts` or with `fees`, payroll with `payroll` or with `staff`.
 *
 * A module newer than the school's licence file (library, inventory,
 * front_desk, accounts, payroll, chatbot, staff_chat on a file issued before
 * they were on sale) stays on: LicenseState::hasModule. Not the paid add-ons
 * - Smart class and Gallery (LicenseState::OPT_IN_MODULES): they are on only
 * when the licence names them, so an older file or licence server leaves
 * them off.
 *
 * Never taken away, whatever is off: the dashboard, Theme & fonts and
 * notifications (Abilities::ALWAYS), every Settings page (`settings.*`,
 * Permissions included - the school must always be able to manage itself)
 * and To-do.
 *
 *   module        abilities (patterns; `*` is anything, `:add` actions included)
 *   ------------  ---------------------------------------------------------------
 *   students      students.*, parents.*
 *   attendance    attendance.* (students' and staff's), reports.attendance.*
 *   timetable     timetable.*
 *   academics     academics.*, classes.*, sections.*, subjects.*, sessions.rollover*
 *   exams         exams.*, exam.marks.*, results.*, admit-cards.*
 *   fees          fees.*, accounts.*
 *   homework      homework.*
 *   notices       notices.*
 *   admissions    admissions.*  (the public form at /admission too: 404)
 *   id_cards      students.id-cards*, staff.id-cards*
 *   certificates  students.tc*, students.character*
 *   reports       reports.*
 *   staff         staff.*, payroll.*
 *   leave         leave.*
 *   library       library.*
 *   inventory     inventory.*
 *   front_desk    frontdesk.*, appointments.*  (visitor book, complaints,
 *                 appointments and a parent's asking for one - enquiries
 *                 are admissions')
 *   accounts      accounts.*
 *   payroll       payroll.*
 *   chatbot       chatbot.*  (the Help button and its training page)
 *   staff_chat    chat.*  (staff chat: the Chat page, the app's Chat tab,
 *                 Chat settings and the Chat log - staff-chat-plan.md 3.2)
 *   smart_class     smartclass.*, elibrary.*, games.*, quiz.*  (the whole
 *                   Smart class group: its subjects and all three
 *                   sub-modules - smart-class-elibrary-plan.md 4.2)
 *   smart_elibrary  elibrary.*  (needs smart_class too)
 *   smart_games     games.*     (needs smart_class too)
 *   smart_quiz      quiz.*      (needs smart_class too)
 *   gallery       gallery.*  (the Gallery page, its API and the app's Gallery
 *                 tab - gallery-plan.md 1; a paid add-on, opt-in)
 *   mobile_app    none - the whole /api/v1 answers 403 module_disabled
 */
final class LicenseModules
{
    /** Every module code the License Admin may send, in the admin's order. */
    public const CODES = LicenseState::MODULES;

    /** What config erp.withdrawn_modules starts from: not offered for now (owner, 2026-12-30). */
    public const WITHDRAWN = ['smart_class', 'smart_elibrary', 'smart_games', 'smart_quiz'];

    /** @var array<string, list<string>> module code => ability patterns */
    public const MAP = [
        'students' => ['students.*', 'parents.*'],
        'attendance' => ['attendance.*', 'reports.attendance.*'],
        'timetable' => ['timetable.*'],
        'academics' => ['academics.*', 'classes.*', 'sections.*', 'subjects.*', 'sessions.rollover*'],
        'exams' => ['exams.*', 'exam.marks.*', 'results.*', 'admit-cards.*'],
        'fees' => ['fees.*', 'accounts.*'],
        'homework' => ['homework.*'],
        'notices' => ['notices.*'],
        'admissions' => ['admissions.*'],
        'id_cards' => ['students.id-cards*', 'staff.id-cards*'],
        'certificates' => ['students.tc*', 'students.character*'],
        'reports' => ['reports.*'],
        'staff' => ['staff.*', 'payroll.*'],
        'leave' => ['leave.*'],
        'library' => ['library.*'],
        'inventory' => ['inventory.*'],
        // A parent's appointments.child goes with the front desk that answers it.
        'front_desk' => ['frontdesk.*', 'appointments.*'],
        'accounts' => ['accounts.*'],
        'payroll' => ['payroll.*'],
        'chatbot' => ['chatbot.*'],
        'staff_chat' => ['chat.*'],
        // A sub-module works only when smart_class is on as well: smart_class
        // owns every sub-module's abilities, so switching it off takes them all.
        'smart_class' => ['smartclass.*', 'elibrary.*', 'games.*', 'quiz.*'],
        'smart_elibrary' => ['elibrary.*'],
        'smart_games' => ['games.*'],
        'smart_quiz' => ['quiz.*'],
        // Paid add-on, opt-in like Smart class (gallery-plan.md 7, Q5).
        'gallery' => ['gallery.*'],
        'mobile_app' => [],
    ];

    /** Patterns no module can take away. */
    private const KEPT = ['settings.*', 'todo.*', 'dashboard.*', 'notifications.*'];

    /**
     * Modules taken out of the ERP itself: off for every school and everybody,
     * super admin too, whatever the licence says.
     *
     * @return list<string>
     */
    public static function withdrawn(): array
    {
        return array_values((array) config('erp.withdrawn_modules', self::WITHDRAWN));
    }

    /**
     * The modules this ERP offers - what Settings -> Licence lists.
     *
     * @return list<string>
     */
    public static function offered(): array
    {
        return array_values(array_diff(self::CODES, self::withdrawn()));
    }

    /**
     * The abilities left once the switched-off modules' (and the withdrawn
     * ones') are taken out.
     *
     * @param  list<string>  $abilities
     * @param  list<string>  $disabled  module codes that are off
     * @return list<string>
     */
    public static function strip(array $abilities, array $disabled): array
    {
        return array_values(array_filter($abilities, fn (string $ability) => ! self::isOff($ability, $disabled)));
    }

    /** @param  list<string>  $disabled */
    public static function isOff(string $ability, array $disabled): bool
    {
        if (in_array($ability, Abilities::ALWAYS, true) || Str::is(self::KEPT, $ability)) {
            return false;
        }

        foreach ([...$disabled, ...self::withdrawn()] as $module) {
            $patterns = self::MAP[$module] ?? [];

            if ($patterns !== [] && Str::is($patterns, $ability)) {
                return true;
            }
        }

        return false;
    }
}
