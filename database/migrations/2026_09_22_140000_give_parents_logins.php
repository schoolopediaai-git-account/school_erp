<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A parent's login (Parents -> Login access).
 *
 * guardians.user_id is how a father or a mother signs in; one login per
 * parent, so it is unique. Through the guardian's family_id it reaches every
 * child of the family and nothing else (Support\Access\TeachingScope).
 *
 * "Manage parent logins" is new; admin and principal - the two it is meant
 * for - are given it here when the school has already edited their pages,
 * the same way every earlier new action arrived.
 *
 * Written to be re-run: each step checks whether it already happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('guardians', 'user_id')) {
            Schema::table('guardians', function (Blueprint $table) {
                // nullOnDelete: taking the login away leaves the parent's record.
                $table->foreignId('user_id')->nullable()->unique()->after('family_id')
                    ->constrained()->nullOnDelete();
            });
        }

        $roles = DB::table('roles')
            ->whereIn('code', ['admin', 'principal'])
            ->whereNotNull('abilities_configured_at')
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => 'parents.logins',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'parents.logins')->delete();

        Schema::table('guardians', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
