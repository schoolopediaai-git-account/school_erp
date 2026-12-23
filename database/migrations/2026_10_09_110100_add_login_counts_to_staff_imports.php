<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A staff import now gives every newly added person a login (StaffLoginService
 * ::makeDefaultLogin). How many got one, and how many could not - no email,
 * no role, the email already used - is part of the import's result.
 *
 * Written to be re-run: it checks whether the columns are already there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('staff_imports', 'logins_made_count')) {
            return;
        }

        Schema::table('staff_imports', function (Blueprint $table) {
            $table->unsignedInteger('logins_made_count')->default(0)->after('rejected_count');
            $table->unsignedInteger('logins_skipped_count')->default(0)->after('logins_made_count');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('staff_imports', 'logins_made_count')) {
            Schema::table('staff_imports', function (Blueprint $table) {
                $table->dropColumn(['logins_made_count', 'logins_skipped_count']);
            });
        }
    }
};
