<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Examination -> Exam attendance (exam.attendance) is a new page. A role the
 * school has already edited on Settings -> Permissions no longer follows the
 * shipped defaults, so it is given the page as it holds Marks register: the
 * page where it has that page, Edit where it has that Edit.
 *
 * insertOrIgnore on the (role, ability) key, so running it again adds
 * nothing twice. A role that has not been edited reads the defaults.
 */
return new class extends Migration
{
    private const COPY = [
        'exam.marks.register' => 'exam.attendance',
        'exam.marks.register:edit' => 'exam.attendance:edit',
    ];

    public function up(): void
    {
        $configured = DB::table('roles')->whereNotNull('abilities_configured_at')->select('id');

        foreach (self::COPY as $from => $to) {
            $roleIds = DB::table('role_abilities')
                ->whereIn('role_id', clone $configured)
                ->where('ability', $from)
                ->pluck('role_id');

            foreach ($roleIds as $roleId) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId,
                    'ability' => $to,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', array_values(self::COPY))->delete();
        DB::table('user_abilities')->whereIn('ability', array_values(self::COPY))->delete();
    }
};
