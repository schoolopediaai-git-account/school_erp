<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Admit cards for parents (owner, 2026-11-12). Roles still on the shipped
 * defaults read the two new abilities from Support\Access\Abilities. A role
 * the school already edited on Settings -> Permissions does not follow the
 * defaults, so it is given the same here:
 *
 *  - "Show admit cards to parents" (exams.admit-cards.release) to an edited
 *    admin, principal or vice principal role that can open Admit cards;
 *  - "Admit cards of my children" (admit-cards.child) to every edited role
 *    that already reads its children's exams on the app (exams.child).
 *
 * A parent's phone already signed in gets admit-cards.child as well (see
 * addToPhones).
 *
 * insertOrIgnore on the (role, ability) key, and a token that has it already
 * is not given it twice: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const RELEASE = 'exams.admit-cards.release';

    private const RELEASE_ROLES = ['admin', 'principal', 'vice_principal'];

    private const CHILD = 'admit-cards.child';

    public function up(): void
    {
        $now = now();

        $edited = fn () => DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at');

        $releasers = $edited()
            ->whereIn('code', self::RELEASE_ROLES)
            ->whereIn('id', DB::table('role_abilities')->where('ability', 'exams.admit-cards')->select('role_id'))
            ->pluck('id');

        foreach ($releasers as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::RELEASE, 'created_at' => $now, 'updated_at' => $now]);
        }

        $parents = $edited()
            ->whereIn('id', DB::table('role_abilities')->where('ability', 'exams.child')->select('role_id'))
            ->pluck('id');

        foreach ($parents as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::CHILD, 'created_at' => $now, 'updated_at' => $now]);
        }

        $this->addToPhones();
    }

    /**
     * Phones already signed in carry the abilities they were minted with: a
     * parent's token that reads its children's exams (exams.child) gets admit
     * cards too - or the app would answer 403 missing_ability until the
     * parent signed in again. A parent role the school kept off exams keeps
     * tokens without it, and a token that has it already is left alone.
     */
    private function addToPhones(): void
    {
        $userIds = DB::table('users')
            ->whereIn('role_id', DB::table('roles')->whereNull('deleted_at')->where('code', 'parent')->select('id'))
            ->pluck('id');

        if ($userIds->isEmpty()) {
            return;
        }

        DB::table('personal_access_tokens')
            ->where('tokenable_type', 'App\\Models\\User')
            ->whereIn('tokenable_id', $userIds)
            ->orderBy('id')
            ->each(function (object $token) {
                $held = json_decode((string) $token->abilities, true) ?: [];

                if (in_array('*', $held, true) || ! in_array('exams.child', $held, true) || in_array(self::CHILD, $held, true)) {
                    return;
                }

                DB::table('personal_access_tokens')->where('id', $token->id)->update(['abilities' => json_encode([...$held, self::CHILD])]);
            });
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', [self::RELEASE, self::CHILD])->delete();
        DB::table('user_abilities')->whereIn('ability', [self::RELEASE, self::CHILD])->delete();
    }
};
