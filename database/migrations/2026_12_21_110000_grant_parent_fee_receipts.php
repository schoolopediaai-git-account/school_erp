<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fee receipts on a parent's app become their own tick (owner, 2026-12-21):
 * fees.child-receipts. Without it a parent sees only what was paid and what
 * is still due.
 *
 * Nothing a parent sees changes on the day:
 *
 *  - a parent role still on the shipped defaults reads it from
 *    Support\Access\Abilities (PARENT_APP);
 *  - a parent role the school already edited is given it here - but only
 *    while it holds fees.child, the Fees screen itself;
 *  - phones already signed in carry the abilities they were minted with, so
 *    a token holding fees.child gets it too.
 *
 * The school then takes it off on Settings -> Permissions to hide receipts.
 * insertOrIgnore on the (role, ability) key: running it again changes nothing.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ABILITY = 'fees.child-receipts';

    private const NEEDS = 'fees.child';

    public function up(): void
    {
        $now = now();

        $parentRoles = DB::table('roles')->whereNull('deleted_at')->where('code', 'parent')->pluck('abilities_configured_at', 'id');

        foreach ($parentRoles as $roleId => $configuredAt) {
            if ($configuredAt !== null) {
                if (! DB::table('role_abilities')->where('role_id', $roleId)->where('ability', self::NEEDS)->exists()) {
                    continue;
                }

                DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::ABILITY, 'created_at' => $now, 'updated_at' => $now]);
            }

            $userIds = DB::table('users')->where('role_id', $roleId)->pluck('id');

            DB::table('personal_access_tokens')
                ->where('tokenable_type', 'App\\Models\\User')
                ->whereIn('tokenable_id', $userIds)
                ->orderBy('id')
                ->each(function (object $token) {
                    $abilities = json_decode((string) $token->abilities, true) ?: [];

                    if (in_array('*', $abilities, true) || ! in_array(self::NEEDS, $abilities, true) || in_array(self::ABILITY, $abilities, true)) {
                        return;
                    }

                    $abilities[] = self::ABILITY;
                    DB::table('personal_access_tokens')->where('id', $token->id)->update(['abilities' => json_encode(array_values($abilities))]);
                });
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::ABILITY)->delete();
        DB::table('user_abilities')->where('ability', self::ABILITY)->delete();
    }
};
