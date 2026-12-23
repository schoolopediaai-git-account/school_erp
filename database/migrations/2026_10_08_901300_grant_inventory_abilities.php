<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The inventory pages (docs/design/inventory-module.md §3, M19-17). Roles
 * still on the shipped defaults read them from Support\Access\Abilities. A
 * role the school already edited on Settings -> Permissions does not follow
 * the defaults, so it is given the same here:
 *
 *   store_keeper  the stock, and stock in / stock out
 *   accountant    the stock and the inventory reports
 *   admin, principal  all of it, with Setup's add, edit and delete
 *
 * insertOrIgnore on the (role, ability) key: running it again, or after a
 * half-finished run, adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const DESK = ['inventory.view', 'inventory.entry'];

    private const ALL = [
        'inventory.view', 'inventory.entry', 'inventory.approve', 'inventory.reports',
        'inventory.settings', 'inventory.settings:add', 'inventory.settings:edit', 'inventory.settings:delete',
    ];

    public function up(): void
    {
        $now = now();

        $grants = [
            'store_keeper' => self::DESK,
            'accountant' => ['inventory.view', 'inventory.reports'],
            'admin' => self::ALL,
            'principal' => self::ALL,
        ];

        foreach ($grants as $code => $abilities) {
            $roleId = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')->where('code', $code)->value('id');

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
        DB::table('role_abilities')->whereIn('ability', self::ALL)->delete();
        DB::table('user_abilities')->whereIn('ability', self::ALL)->delete();
    }
};
