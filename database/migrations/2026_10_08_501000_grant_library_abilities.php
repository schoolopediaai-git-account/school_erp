<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The library pages (LIBRARY_PLAN.md §12). Roles still on the shipped
 * defaults read them from Support\Access\Abilities: the librarian gets every
 * library page and its buttons except Library setup; admin and principal get
 * all of it. A role the school already edited on Settings -> Permissions
 * does not follow the defaults, so those three are given the same here,
 * with the dashboard's Library card.
 *
 * insertOrIgnore on the (role, ability) key: running it again, or after a
 * half-finished run, adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const DESK = [
        'library.counter', 'library.counter:add', 'library.counter:edit', 'library.counter:delete',
        'library.books', 'library.books:add', 'library.books:edit', 'library.books:delete',
        'library.members', 'library.members:add', 'library.members:edit', 'library.members:delete',
        'library.overdue', 'library.overdue:edit',
        'library.reports',
        'dashboard.library',
    ];

    private const SETUP = ['library.setup', 'library.setup:add', 'library.setup:edit', 'library.setup:delete'];

    public function up(): void
    {
        $now = now();

        $grants = [
            'librarian' => self::DESK,
            'admin' => [...self::DESK, ...self::SETUP],
            'principal' => [...self::DESK, ...self::SETUP],
        ];

        foreach ($grants as $code => $abilities) {
            $roleId = DB::table('roles')->whereNotNull('abilities_configured_at')->where('code', $code)->value('id');

            if ($roleId === null) {
                continue;
            }

            foreach ($abilities as $ability) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        $all = [...self::DESK, ...self::SETUP];

        DB::table('role_abilities')->whereIn('ability', $all)->delete();
        DB::table('user_abilities')->whereIn('ability', $all)->delete();
    }
};
