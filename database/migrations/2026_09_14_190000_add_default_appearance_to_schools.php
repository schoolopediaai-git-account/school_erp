<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Theme & fonts "for everyone" (owner, 2026-09-14): the admin can make one look
 * the whole school's.
 *
 *   - `schools.default_appearance`  {brand: copper|forest|royal, sizes: {role: px},
 *                                   mode: light|dark}, sizes only where they
 *                                   differ from the defaults. The look of anyone
 *                                   who has not chosen their own. Null is "as
 *                                   shipped".
 *
 * Additive only. Read and written by AppearanceService alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->json('default_appearance')->nullable()->after('address');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn('default_appearance');
        });
    }
};
