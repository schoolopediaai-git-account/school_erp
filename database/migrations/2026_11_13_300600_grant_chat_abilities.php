<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Staff chat's four abilities (docs/design/staff-chat-plan.md 3.1, 3.2;
 * owner, Q1-Q3, 2026-11-13). Roles still on the shipped defaults read them
 * from Support\Access\Abilities. A role the school already edited on
 * Settings -> Permissions does not follow the defaults, so it is given the
 * same here:
 *
 *  - Chat (chat.use) and Send files in chat (chat.send_files) to every
 *    edited staff role;
 *  - Make chat groups (chat.create_group) to an edited principal, class
 *    teacher, teacher or accountant;
 *  - Chat log and settings (chat.view_logs) to an edited principal.
 *
 * Super admin always has everything and is never stored. Parents and
 * students never get any of these (staff only).
 *
 * Phones already signed in carry the abilities they were minted with, so a
 * staff member's token is given the same chat abilities - or the app would
 * answer 403 missing_ability until they signed in again.
 *
 * insertOrIgnore on the (role, ability) key, and a token that has one
 * already is not given it twice: running it again changes nothing.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const EVERY_STAFF_ROLE = ['chat.use', 'chat.send_files'];

    /** @var array<string, list<string>> role code => what it gets besides EVERY_STAFF_ROLE */
    private const BY_ROLE = [
        'principal' => ['chat.create_group', 'chat.view_logs'],
        'class_teacher' => ['chat.create_group'],
        'teacher' => ['chat.create_group'],
        'accountant' => ['chat.create_group'],
    ];

    private const ALL = ['chat.use', 'chat.send_files', 'chat.create_group', 'chat.view_logs'];

    /**
     * The roles the shipped defaults give chat to (Abilities::DEFAULTS). A
     * role the school made itself and never edited starts with nothing, so
     * its phones get nothing either.
     */
    private const SHIPPED = [
        'admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department', 'teacher',
        'class_teacher', 'librarian', 'counsellor', 'lab_assistant', 'accountant', 'clerk',
        'receptionist', 'transport_incharge', 'hostel_warden', 'nurse', 'security', 'support_staff',
        'store_keeper', 'auditor',
    ];

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereIn('scope', ['system', 'staff'])
            ->get(['id', 'code', 'abilities_configured_at']);

        foreach ($roles as $role) {
            $code = (string) $role->code;
            $edited = $role->abilities_configured_at !== null;

            $abilities = match (true) {
                $code === 'super_admin' => self::ALL,
                $edited || in_array($code, self::SHIPPED, true) => [...self::EVERY_STAFF_ROLE, ...(self::BY_ROLE[$code] ?? [])],
                default => [],
            };

            if ($edited && $code !== 'super_admin') {
                foreach ($abilities as $ability) {
                    DB::table('role_abilities')->insertOrIgnore(['role_id' => $role->id, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);
                }
            }

            if ($abilities !== []) {
                $this->addToPhones((int) $role->id, $abilities);
            }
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
        DB::table('role_abilities')->whereIn('ability', self::ALL)->delete();
        DB::table('user_abilities')->whereIn('ability', self::ALL)->delete();
    }
};
