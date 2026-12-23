<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A login that was given the shared first password (config/erp.php) - made
 * automatically when staff are added or imported, or reset on Staff ->
 * Staff logins - must choose its own before it can do anything else. This
 * is that "not yet" flag; it clears itself whenever the password changes to
 * something else (User::booted).
 *
 * Existing logins start with it off: nobody is locked out by this migration,
 * and no existing staff member is given a login by it.
 *
 * Written to be re-run: it checks whether the column is already there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'must_change_password')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->after('app_access');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'must_change_password')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('must_change_password');
            });
        }
    }
};
