<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * New tick `library.own`: a member of staff's own library books, on the
 * website and the mobile app (owner, 2026-12-31). Every staff role starts
 * with it; the button itself shows only to library members.
 *
 * - A role the school already edited on Settings -> Permissions keeps its own
 *   list, so every edited staff role is given the tick here.
 * - Phones already signed in: a staff token without the tick is marked
 *   `licence:stripped`, and PhoneTokens::renew() rewrites it to the person's
 *   full list the first time it is used, with no new sign-in.
 *
 * Running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const TICK = 'library.own';

    private const MARK = 'licence:stripped';

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->where('scope', 'staff')
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::TICK, 'created_at' => $now, 'updated_at' => $now]);
        }

        $staffUsers = DB::table('users')
            ->whereIn('role_id', DB::table('roles')->whereIn('scope', ['staff', 'system'])->select('id'))
            ->select('id');

        DB::table('personal_access_tokens')
            ->where('tokenable_type', 'App\Models\User')
            ->whereIn('tokenable_id', $staffUsers)
            ->orderBy('id')
            ->each(function (object $token) {
                $abilities = json_decode((string) $token->abilities, true) ?: [];

                if (array_intersect(['*', self::MARK, self::TICK], $abilities) !== []) {
                    return;
                }

                DB::table('personal_access_tokens')->where('id', $token->id)
                    ->update(['abilities' => json_encode([...$abilities, self::MARK])]);
            });
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::TICK)->delete();
        DB::table('user_abilities')->where('ability', self::TICK)->delete();
    }
};
