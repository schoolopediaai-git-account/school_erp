<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The clerk leaves Accounts (Tally plan section 8 q5, owner 2026-10-14):
 * Accounts is the accountant's, the principal's and the auditor's; the clerk
 * keeps Fees collect. A clerk role still on the shipped defaults reads the
 * change from Support\Access\Abilities. The system clerk role the school has
 * already edited on Settings -> Permissions keeps its own list, so its
 * accounts.entry grant is taken away here.
 *
 * Only the system role with the code 'clerk' - never a role the school made
 * itself, whatever it is called. Running it again deletes nothing more.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ABILITY = 'accounts.entry';

    private const ROLE = 'clerk';

    public function up(): void
    {
        $roles = DB::table('roles')->where('code', self::ROLE)->where('is_system', true)->pluck('id');

        if ($roles->isEmpty()) {
            return;
        }

        DB::table('role_abilities')->whereIn('role_id', $roles)->where('ability', self::ABILITY)->delete();
    }

    public function down(): void
    {
        $now = now();

        $roles = DB::table('roles')->where('code', self::ROLE)->where('is_system', true)->whereNotNull('abilities_configured_at')->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::ABILITY, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
};
