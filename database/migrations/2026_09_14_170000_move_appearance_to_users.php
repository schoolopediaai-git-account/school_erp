<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Theme & fonts become each person's own (owner, 2026-09-14): everyone picks
 * their colour theme and text sizes, and nobody else's screen changes.
 *
 *   - `users.appearance`  {brand: copper|forest|royal, sizes: {role: px}}, only
 *                         what differs from the defaults. Null is "as shipped".
 *   - `schools.appearance` goes. A look a school had already saved is given to
 *                         every user who has none, so no screen changes the
 *                         day this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('appearance')->nullable()->after('theme_mode');
        });

        $school = DB::table('schools')->whereNotNull('appearance')->value('appearance');

        if ($school) {
            DB::table('users')->whereNull('appearance')->update(['appearance' => $school]);
        }

        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn('appearance');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->json('appearance')->nullable()->after('address');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('appearance');
        });
    }
};
