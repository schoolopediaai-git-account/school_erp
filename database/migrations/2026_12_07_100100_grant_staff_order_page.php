<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Staff -> Staff order (staff.order) is a new page. A role the school has
 * already edited on Settings -> Permissions no longer follows the shipped
 * defaults, so the roles the defaults give it to (the office desk) are given
 * it once, here - View for all of them, Edit for admin and principal, as
 * every other page starts.
 *
 * insertOrIgnore on the (role, ability) key, so running it again adds
 * nothing twice.
 */
return new class extends Migration
{
    private const ROLES = [
        'admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department',
        'librarian', 'accountant', 'clerk', 'receptionist',
    ];

    private const FULL_ACTIONS = ['admin', 'principal'];

    public function up(): void
    {
        $roles = DB::table('roles')
            ->whereIn('code', self::ROLES)
            ->whereNotNull('abilities_configured_at')
            ->pluck('code', 'id');

        foreach ($roles as $roleId => $code) {
            $abilities = in_array($code, self::FULL_ACTIONS, true)
                ? ['staff.order', 'staff.order:edit']
                : ['staff.order'];

            foreach ($abilities as $ability) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId,
                    'ability' => $ability,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', ['staff.order', 'staff.order:edit'])->delete();
        DB::table('user_abilities')->whereIn('ability', ['staff.order', 'staff.order:edit'])->delete();
    }
};
