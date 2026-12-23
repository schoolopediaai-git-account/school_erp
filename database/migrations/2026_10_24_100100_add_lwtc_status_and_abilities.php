<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LWTC (owner, 2026-10-24): the student status, and the two abilities.
 *
 *   - student_status LWTC ("LWTC", maps_to LWTC) - a built-in value, so a
 *     school can rename it on Master lists and the code still knows it.
 *   - `students.lwtc`      the LWTC list: mark students, type the due, make
 *                          them active again - admin, principal, accountant,
 *                          clerk.
 *   - `fees.lwtc.collect`  record money received from an LWTC student -
 *                          admin, principal, accountant, and every role that
 *                          already takes fees (fees.collect).
 *
 * A role still on the shipped defaults reads them from Support\Access\
 * Abilities. A role the school already edited on Settings -> Permissions
 * does not follow the defaults, so it is given them here.
 *
 * insertOrIgnore throughout: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const LIST_ROLES = ['admin', 'principal', 'accountant', 'clerk'];

    private const COLLECT_ROLES = ['admin', 'principal', 'accountant'];

    public function up(): void
    {
        LookupBackfill::seed('student_status', [['LWTC', 'LWTC', 'LWTC']]);

        $now = now();
        $configured = fn () => DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at');

        foreach ($configured()->whereIn('code', self::LIST_ROLES)->pluck('id') as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => 'students.lwtc', 'created_at' => $now, 'updated_at' => $now]);
        }

        $collectors = $configured()->whereIn('code', self::COLLECT_ROLES)->pluck('id')
            ->merge($configured()->whereIn('id', DB::table('role_abilities')->where('ability', 'fees.collect')->select('role_id'))->pluck('id'))
            ->unique();

        foreach ($collectors as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => 'fees.lwtc.collect', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * Takes the abilities back. The LWTC status stays: students may hold it,
     * and a lookup in use is not removed by a rollback.
     */
    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', ['students.lwtc', 'fees.lwtc.collect'])->delete();
    }
};
