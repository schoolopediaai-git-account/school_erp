<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Online admission brings three new pages: Applications
 * (admissions.applications, with Edit and Delete), Scan paper forms
 * (admissions.scan, with Add) and Admission settings (admissions.settings,
 * with Edit).
 *
 * A role the school has already edited on Settings -> Permissions no longer
 * follows the shipped defaults. Such a role is given the admission pages as
 * it holds School details - the admin's and principal's page - with every
 * action of the admission pages, since the people who run the school's set-up also
 * run its admissions. Every other role is left for the school to tick.
 *
 * insertOrIgnore on the (role, ability) key, so running it again adds nothing
 * twice.
 */
return new class extends Migration
{
    private const PAGES = [
        'admissions.applications' => ['edit', 'delete'],
        'admissions.scan' => ['add'],
        'admissions.settings' => ['edit'],
    ];

    public function up(): void
    {
        $roles = DB::table('role_abilities')
            ->whereIn('role_id', DB::table('roles')->whereNotNull('abilities_configured_at')->select('id'))
            ->where('ability', 'settings.school')
            ->pluck('role_id');

        foreach ($roles as $roleId) {
            foreach (self::PAGES as $page => $actions) {
                foreach ([$page, ...array_map(fn ($a) => $page.':'.$a, $actions)] as $ability) {
                    DB::table('role_abilities')->insertOrIgnore([
                        'role_id' => $roleId,
                        'ability' => $ability,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        $abilities = [];

        foreach (self::PAGES as $page => $actions) {
            $abilities = [...$abilities, $page, ...array_map(fn ($a) => $page.':'.$a, $actions)];
        }

        DB::table('role_abilities')->whereIn('ability', $abilities)->delete();
        DB::table('user_abilities')->whereIn('ability', $abilities)->delete();
    }
};
