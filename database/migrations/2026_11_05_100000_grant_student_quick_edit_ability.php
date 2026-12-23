<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Quick edit on the Students list (students.view:quick-edit) is a tick of its
 * own; it rode on Edit until now.
 *
 * So nobody loses it: every edited role holding Edit is given it once, and a
 * person's own choice about Edit is copied to it - given or taken away alike.
 * A role following the defaults needs nothing (PageActions::forPages).
 *
 * insertOrIgnore makes a second run harmless.
 */
return new class extends Migration
{
    private const EDIT = 'students.view:edit';

    private const QUICK_EDIT = 'students.view:quick-edit';

    public function up(): void
    {
        $roles = DB::table('roles')
            ->whereNotNull('abilities_configured_at')
            ->whereIn('id', DB::table('role_abilities')->where('ability', self::EDIT)->select('role_id'))
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => self::QUICK_EDIT,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (DB::table('user_abilities')->where('ability', self::EDIT)->get(['user_id', 'granted']) as $row) {
            DB::table('user_abilities')->insertOrIgnore([
                'user_id' => $row->user_id,
                'ability' => self::QUICK_EDIT,
                'granted' => $row->granted,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::QUICK_EDIT)->delete();
        DB::table('user_abilities')->where('ability', self::QUICK_EDIT)->delete();
    }
};
