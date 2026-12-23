<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Leave for a child. Roles still on the shipped defaults read the two new
 * abilities from Support\Access\Abilities. A role the school already edited
 * on Settings -> Permissions does not follow the defaults, so it is given the
 * same here: asking for the parent, deciding for the heads and the teachers
 * (a teacher decides only for the sections they are class teacher of).
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ASK = 'attendance.child-leave.ask';

    private const DECIDE = 'attendance.child-leave';

    /** @var array<string, list<string>> */
    private const ROLES = [
        'parent' => [self::ASK],
        'admin' => [self::DECIDE],
        'principal' => [self::DECIDE],
        'vice_principal' => [self::DECIDE],
        'coordinator' => [self::DECIDE],
        'head_of_department' => [self::DECIDE],
        'class_teacher' => [self::DECIDE],
        'teacher' => [self::DECIDE],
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
        DB::table('role_abilities')->whereIn('ability', [self::ASK, self::DECIDE])->delete();
        DB::table('user_abilities')->whereIn('ability', [self::ASK, self::DECIDE])->delete();
    }
};
