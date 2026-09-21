<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A price list that is never matched, only given (M08-02).
 *
 * Scopes answer "which class, which category". Some fees answer neither: the
 * bus fee belongs to the students whose record says `needs_transport`, which
 * is a fact about one child, not about a class. A hostel fee is the same, and
 * so is any optional extra a school sells.
 *
 * So an **add-on** is a structure with no scope at all. `versionFor()` already
 * ignores it - it walks scopes, and there are none - and it is reached only by
 * being assigned to somebody by hand. This flag exists so that publishing one
 * is a deliberate act rather than a missing step: without it, "a price list
 * with nobody scoped to it" is exactly the mistake the publish check is there
 * to catch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_structures', function (Blueprint $table) {
            $table->boolean('is_addon')->default(false)->after('fee_plan_id');
        });
    }

    public function down(): void
    {
        Schema::table('fee_structures', function (Blueprint $table) {
            $table->dropColumn('is_addon');
        });
    }
};
