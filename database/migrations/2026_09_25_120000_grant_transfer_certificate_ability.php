<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Transfer certificates" (students.tc) is a new page, with Add (prepare),
 * Edit (change and issue) and Delete (discard a draft, cancel an issued TC).
 *
 * A role the school has already edited on Settings -> Permissions no longer
 * follows the shipped defaults, so every such role that may edit students is
 * given the page and its three actions once, here: it already changes a
 * student's status, which is what issuing a TC does.
 *
 * Issuing with fees outstanding (students.tc.dues) is the admin's and the
 * principal's only, as in the defaults.
 *
 * insertOrIgnore makes a second run harmless.
 */
return new class extends Migration
{
    private const PAGE = ['students.tc', 'students.tc:add', 'students.tc:edit', 'students.tc:delete'];

    public function up(): void
    {
        $editors = DB::table('roles')
            ->whereNotNull('abilities_configured_at')
            ->whereIn('id', DB::table('role_abilities')->where('ability', 'students.view:edit')->select('role_id'))
            ->pluck('id');

        foreach ($editors as $roleId) {
            foreach (self::PAGE as $ability) {
                $this->grant((int) $roleId, $ability);
            }
        }

        $heads = DB::table('roles')
            ->whereNotNull('abilities_configured_at')
            ->whereIn('code', ['admin', 'principal'])
            ->pluck('id');

        foreach ($heads as $roleId) {
            $this->grant((int) $roleId, 'students.tc.dues');
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', [...self::PAGE, 'students.tc.dues'])->delete();
    }

    private function grant(int $roleId, string $ability): void
    {
        DB::table('role_abilities')->insertOrIgnore([
            'role_id' => $roleId,
            'ability' => $ability,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
