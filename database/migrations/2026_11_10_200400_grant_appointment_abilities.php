<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Parent appointments (appointments-plan.md §8). Roles still on the shipped
 * defaults read the new abilities from Support\Access\Abilities. A role the
 * school already edited on Settings -> Permissions does not follow the
 * defaults, so it is given the same here:
 *
 *  - the Appointments page for the receptionist (with the everyday Add and
 *    Edit), the admin and the principal (every action);
 *  - asking for one, for the parent - but only while the parent role still
 *    holds students.view, as the parent app screens were given
 *    (2026_11_07_100000_grant_parent_app_screens);
 *  - the two dashboard cards, as every card before them: "Appointments" to
 *    every staff role, "My next appointment" to every role (each shows only
 *    with its page behind it - DashboardSections).
 *
 * Phones already signed in carry the abilities they were minted with, so the
 * receptionist's, admin's, principal's and parent's tokens are given their
 * new abilities too - or the app would answer 403 missing_ability until they
 * signed in again.
 *
 * insertOrIgnore on the (role, ability) key, and a token that has one already
 * is not given it twice: running it again changes nothing.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const DESK = ['frontdesk.appointments', 'frontdesk.appointments:add', 'frontdesk.appointments:edit'];

    private const FULL = [...self::DESK, 'frontdesk.appointments:delete'];

    private const ASK = 'appointments.child';

    private const DESK_CARD = 'dashboard.appointments';

    private const PARENT_CARD = 'dashboard.child-appointments';

    /** @var array<string, list<string>> role => its abilities, and what its phones get */
    private const ROLES = [
        'admin' => [...self::FULL, self::DESK_CARD],
        'principal' => [...self::FULL, self::DESK_CARD],
        'receptionist' => [...self::DESK, self::DESK_CARD],
        'parent' => [self::ASK, self::PARENT_CARD],
    ];

    public function up(): void
    {
        $now = now();
        $grant = fn (int $roleId, string $ability) => DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);

        $roles = DB::table('roles')->whereNull('deleted_at')->where('code', '!=', 'super_admin')->get(['id', 'code', 'abilities_configured_at']);

        foreach ($roles as $role) {
            $edited = $role->abilities_configured_at !== null;
            $isParent = $role->code === 'parent';

            // An edited parent role without students.view was kept off its
            // children's screens on purpose: no asking, no new token rights.
            $parentKeptOut = $edited && $isParent
                && ! DB::table('role_abilities')->where('role_id', $role->id)->where('ability', 'students.view')->exists();

            if ($edited) {
                $grant($role->id, self::PARENT_CARD);

                if (! $isParent) {
                    $grant($role->id, self::DESK_CARD);
                }

                if (! $parentKeptOut) {
                    foreach (self::ROLES[$role->code] ?? [] as $ability) {
                        $grant($role->id, $ability);
                    }
                }
            }

            if ($parentKeptOut || ! isset(self::ROLES[$role->code])) {
                continue;
            }

            $this->addToPhones((int) $role->id, self::ROLES[$role->code]);
        }
    }

    /** @param  list<string>  $abilities */
    private function addToPhones(int $roleId, array $abilities): void
    {
        $userIds = DB::table('users')->where('role_id', $roleId)->pluck('id');

        if ($userIds->isEmpty()) {
            return;
        }

        DB::table('personal_access_tokens')
            ->where('tokenable_type', 'App\\Models\\User')
            ->whereIn('tokenable_id', $userIds)
            ->orderBy('id')
            ->each(function (object $token) use ($abilities) {
                $held = json_decode((string) $token->abilities, true) ?: [];

                // A token that only says "*" can already do everything.
                if (in_array('*', $held, true)) {
                    return;
                }

                $next = array_values(array_unique([...$held, ...$abilities]));

                if ($next !== $held) {
                    DB::table('personal_access_tokens')->where('id', $token->id)->update(['abilities' => json_encode($next)]);
                }
            });
    }

    public function down(): void
    {
        $all = [...self::FULL, self::ASK, self::DESK_CARD, self::PARENT_CARD];

        DB::table('role_abilities')->whereIn('ability', $all)->delete();
        DB::table('user_abilities')->whereIn('ability', $all)->delete();
    }
};
