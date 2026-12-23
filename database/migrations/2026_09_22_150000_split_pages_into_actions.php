<?php

use App\Support\Access\Abilities;
use App\Support\Access\PageActions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pages split into View, Add, Edit and Delete (Support\Access\PageActions).
 *
 * A role that still follows the shipped defaults gets the new defaults on its
 * own: admin and principal every action of their pages, every other role View
 * and the everyday work (marking, marks entry, their to-do list).
 *
 * A role the school has already edited no longer follows the defaults, so it
 * would suddenly be unable to change anything anywhere. It is given, once,
 * what the same rule gives: admin and principal every action of the pages it
 * has now; any other role the everyday actions of those pages.
 *
 * insertOrIgnore makes a second run harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('roles')->whereNotNull('abilities_configured_at')->get(['id', 'code']);

        foreach ($roles as $role) {
            $pages = DB::table('role_abilities')->where('role_id', $role->id)->pluck('ability')->all();

            $actions = in_array($role->code, Abilities::FULL_ACTIONS, true)
                ? PageActions::forPages($pages)
                : PageActions::everydayFor($pages);

            foreach ($actions as $ability) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $role->id,
                    'ability' => $ability,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'like', '%:%')->delete();
        DB::table('user_abilities')->where('ability', 'like', '%:%')->delete();
    }
};
