<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The front desk pages (front-desk-module.md §7). Roles still on the shipped
 * defaults read them from Support\Access\Abilities. A role the school already
 * edited on Settings -> Permissions does not follow the defaults, so it is
 * given the same here: the pages, and the everyday Add and Edit; Delete and
 * the rest for admin and principal, as the defaults do.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const DESK = [
        'admissions.enquiries', 'admissions.enquiries:add', 'admissions.enquiries:edit',
        'frontdesk.visitors', 'frontdesk.visitors:add', 'frontdesk.visitors:edit',
        'frontdesk.complaints', 'frontdesk.complaints:add', 'frontdesk.complaints:edit',
    ];

    private const HEAD = [...self::DESK, 'admissions.enquiries.reports', 'frontdesk.complaints.resolve'];

    private const FULL = [...self::HEAD, 'admissions.enquiries:delete', 'frontdesk.visitors:delete', 'frontdesk.complaints:delete'];

    /** @var array<string, list<string>> */
    private const ROLES = [
        'admin' => self::FULL,
        'principal' => self::FULL,
        'vice_principal' => self::HEAD,
        'coordinator' => self::HEAD,
        'head_of_department' => self::HEAD,
        'clerk' => self::DESK,
        'receptionist' => self::DESK,
        'security' => ['frontdesk.visitors', 'frontdesk.visitors:add', 'frontdesk.visitors:edit'],
    ];

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')->whereIn('code', array_keys(self::ROLES))->get(['id', 'code']);

        foreach ($roles as $role) {
            foreach (self::ROLES[$role->code] as $ability) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $role->id, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', self::FULL)->delete();
        DB::table('user_abilities')->whereIn('ability', self::FULL)->delete();
    }
};
