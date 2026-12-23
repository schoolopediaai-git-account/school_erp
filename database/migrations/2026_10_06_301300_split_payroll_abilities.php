<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `payroll.manage` becomes six abilities (payroll design §11): view,
 * structure, approve_deductions, prepare, approve and pay.
 *
 * - A role or a person that held `payroll.manage` held all of payroll, so
 *   they get all six.
 * - A role the school has already edited on Settings -> Permissions no longer
 *   follows the shipped defaults, so admin and principal are given all six
 *   and the accountant view, structure, prepare and pay - what
 *   Abilities::DEFAULTS gives them. Roles not yet edited need nothing.
 *
 * Then `payroll.manage` is gone. Safe to run twice: inserts are
 * insertOrIgnore and the old rows are deleted only after.
 */
return new class extends Migration
{
    private const ALL = [
        'payroll.view',
        'payroll.structure',
        'payroll.approve_deductions',
        'payroll.prepare',
        'payroll.approve',
        'payroll.pay',
    ];

    private const ACCOUNTANT = ['payroll.view', 'payroll.structure', 'payroll.prepare', 'payroll.pay'];

    public function up(): void
    {
        $grants = [];

        foreach (DB::table('role_abilities')->where('ability', 'payroll.manage')->pluck('role_id') as $roleId) {
            $grants[(int) $roleId] = self::ALL;
        }

        foreach (['admin' => self::ALL, 'principal' => self::ALL, 'accountant' => self::ACCOUNTANT] as $code => $abilities) {
            $roleId = DB::table('roles')->where('code', $code)->whereNotNull('abilities_configured_at')->value('id');

            if ($roleId !== null) {
                $grants[(int) $roleId] = array_values(array_unique([...($grants[(int) $roleId] ?? []), ...$abilities]));
            }
        }

        foreach ($grants as $roleId => $abilities) {
            foreach ($abilities as $ability) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId,
                    'ability' => $ability,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // A person given (or refused) payroll.manage on their own keeps the
        // same answer for each of the six.
        foreach (DB::table('user_abilities')->where('ability', 'payroll.manage')->get(['user_id', 'granted']) as $row) {
            foreach (self::ALL as $ability) {
                DB::table('user_abilities')->insertOrIgnore([
                    'user_id' => $row->user_id,
                    'ability' => $ability,
                    'granted' => $row->granted,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        DB::table('role_abilities')->where('ability', 'payroll.manage')->delete();
        DB::table('user_abilities')->where('ability', 'payroll.manage')->delete();
    }

    public function down(): void
    {
        foreach (DB::table('role_abilities')->where('ability', 'payroll.approve')->pluck('role_id') as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => 'payroll.manage',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('role_abilities')->whereIn('ability', self::ALL)->delete();
        DB::table('user_abilities')->whereIn('ability', self::ALL)->delete();
    }
};
