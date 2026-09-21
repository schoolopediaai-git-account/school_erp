<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Theme & fonts.
 *
 *   - `schools.appearance`  the school's look, set by the admin or principal:
 *                           {brand: copper|forest|royal, sizes: {role: px}}.
 *                           Only sizes that differ from the defaults are kept,
 *                           so a new default reaches every school that never
 *                           changed it. Null is "as shipped".
 *   - `users.theme_mode`    each person's light or dark. Null is light.
 *
 * Both are read by AppearanceService and written nowhere else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->json('appearance')->nullable()->after('address');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('theme_mode', 8)->nullable()->after('remember_token');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('theme_mode');
        });

        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn('appearance');
        });
    }
};
