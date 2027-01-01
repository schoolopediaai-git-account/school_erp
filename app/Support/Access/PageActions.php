<?php

namespace App\Support\Access;

use App\Support\Navigation\Menu;

/**
 * A page's permission, split: **View** is the page itself - its menu entry's
 * ability, the route's `can:` - and **Add**, **Edit** and **Delete** are what
 * the page lets you change, each its own ability named `<page>:<action>`
 * (`students.view:add`).
 *
 * Which of the three a page has is written on its menu entry (`actions`), so
 * the sidebar, Settings -> Permissions and the Gates keep reading one list. A
 * page that only shows things has none - View is all there is to give.
 *
 * Each Livewire method that changes something carries `#[Can('<page>:<action>')]`
 * (App\Livewire\Attributes\Can); the API's write routes carry the same name.
 */
class PageActions
{
    public const ADD = 'add';

    public const EDIT = 'edit';

    public const DELETE = 'delete';

    public const ALL = [self::ADD, self::EDIT, self::DELETE];

    /**
     * The few details the Students list changes in place, given apart from
     * the full form's Edit (owner, 2026-11-05).
     */
    public const QUICK_EDIT = 'quick-edit';

    /**
     * Two jobs on Give / take back books, given apart from taking a book
     * back (owner, 2026-12-31): more days on a book, and a library fine
     * removed or marked paid in cash.
     */
    public const RENEW = 'renew';

    public const FINE = 'fine';

    /**
     * What a tick says where "Add", "Edit" and "Delete" would not tell what
     * it does - the library's pages, in the words on their own buttons.
     */
    private const LABELS = [
        'library.counter:add' => 'Give a book',
        'library.counter:edit' => 'Take back a book',
        'library.counter:renew' => 'Give more days',
        'library.counter:fine' => 'Remove a fine or mark it paid',
        'library.counter:delete' => 'Delete a wrong entry',
        'library.books:edit' => 'Edit, and count the books',
        'library.members:add' => 'Add a member',
        'library.members:edit' => 'Stop or allow a member',
        'library.overdue:edit' => 'Send a reminder',
    ];

    /**
     * Seeing a sensitive field in full rather than masked - not a change, but
     * given the same way, as a tick under the page that holds the record
     * (`students.view:aadhaar`). Only the chatbot reads these so far
     * (docs/design/chatbot-no-ai.md 3.1); the screens still mask as they did.
     */
    public const SEE_AADHAAR = 'aadhaar';

    public const SEE_CONTACT = 'contact';

    /** Every action a menu entry may list, in the order they are offered. */
    public const KNOWN = [self::ADD, self::EDIT, self::QUICK_EDIT, self::RENEW, self::FINE, self::DELETE, self::SEE_AADHAAR, self::SEE_CONTACT];

    /**
     * The everyday work that a role keeps by default even though it is not
     * admin: marking attendance, entering marks, a person's own to-do list.
     * Without it a teacher could open the register and not mark it
     * (owner, 2026-09-22). Everything else starts at View for anybody but
     * admin and principal.
     *
     * @var list<string>
     */
    public const EVERYDAY = [
        'todo.use:add', 'todo.use:edit', 'todo.use:delete',
        'attendance.mark:edit',
        'attendance.staff.mark:edit',
        'exam.marks.enter:edit',
        'exam.marks.register:edit',
        'exam.attendance:edit',
        // Setting homework is a teacher's day as much as the register is.
        'homework.view:add', 'homework.view:edit', 'homework.view:delete',
        // The librarian's day: lending and taking back, the books and the
        // members, reminding about late books (LIBRARY_PLAN.md §12).
        'library.counter:add', 'library.counter:edit', 'library.counter:renew', 'library.counter:fine', 'library.counter:delete',
        'library.books:add', 'library.books:edit', 'library.books:delete',
        'library.members:add', 'library.members:edit',
        'library.overdue:edit',
        // The front desk's day: writing an enquiry and its follow ups, a
        // visitor in and out, a complaint and its updates. Removing one
        // stays with admin and principal (front-desk-module.md §7).
        'admissions.enquiries:add', 'admissions.enquiries:edit',
        'frontdesk.visitors:add', 'frontdesk.visitors:edit',
        'frontdesk.complaints:add', 'frontdesk.complaints:edit',
        // Writing in a parent's appointment, and confirming, declining or
        // marking it met (appointments-plan.md §8).
        'frontdesk.appointments:add', 'frontdesk.appointments:edit',
    ];

    /** @var array<string, list<string>>|null page ability => its actions */
    private static ?array $pages = null;

    public static function ability(string $page, string $action): string
    {
        return $page.':'.$action;
    }

    /** @return list<string> the actions this page has, in Add, Edit, Delete (then the "see" ones) order */
    public static function of(string $page): array
    {
        return self::pages()[$page] ?? [];
    }

    /** @return list<string> every action ability of every page */
    public static function all(): array
    {
        return collect(self::pages())
            ->flatMap(fn (array $actions, string $page) => array_map(fn ($a) => self::ability($page, $a), $actions))
            ->values()
            ->all();
    }

    /**
     * Every action of the given pages - what admin and principal start with
     * for the pages they have.
     *
     * @param  list<string>  $pages
     * @return list<string>
     */
    public static function forPages(array $pages): array
    {
        return collect($pages)
            ->flatMap(fn (string $page) => array_map(fn ($a) => self::ability($page, $a), self::of($page)))
            ->values()
            ->all();
    }

    /**
     * The everyday actions of the given pages - what any other role starts
     * with.
     *
     * @param  list<string>  $pages
     * @return list<string>
     */
    public static function everydayFor(array $pages): array
    {
        return array_values(array_filter(
            self::EVERYDAY,
            fn (string $ability) => in_array(self::pageOf($ability), $pages, true),
        ));
    }

    public static function isAction(string $ability): bool
    {
        return str_contains($ability, ':');
    }

    /** "students.view:add" -> "students.view" */
    public static function pageOf(string $ability): string
    {
        return explode(':', $ability, 2)[0];
    }

    /** "students.view:add" -> "Add" */
    public static function actionLabel(string $ability): string
    {
        if (isset(self::LABELS[$ability])) {
            return __(self::LABELS[$ability]);
        }

        return match (explode(':', $ability, 2)[1] ?? '') {
            self::ADD => __('Add'),
            self::EDIT => __('Edit'),
            self::QUICK_EDIT => __('Quick edit'),
            self::DELETE => __('Delete'),
            self::SEE_AADHAAR => __('See full Aadhaar'),
            self::SEE_CONTACT => __('See phone and address'),
            default => __('Change'),
        };
    }

    /** @return array<string, list<string>> */
    private static function pages(): array
    {
        return self::$pages ??= collect(Menu::sections())
            ->flatten(1)
            ->filter(fn (array $entry) => ! empty($entry['actions']))
            ->mapWithKeys(fn (array $entry) => [
                $entry['ability'] => array_values(array_intersect(self::KNOWN, $entry['actions'])),
            ])
            ->all();
    }
}
